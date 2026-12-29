import { useEffect, useLayoutEffect, useRef, useState } from "preact/hooks";
import Plan, { AREAS } from "./Plan.jsx";
import { SECTIONS, byId, stands } from "./stands.js";

const VIEW = { x: 170, y: 8, w: 665, h: 577 };
const MAX = 7;
const clamp = (n, lo, hi) => Math.min(hi, Math.max(lo, n));
const calm = () => matchMedia("(prefers-reduced-motion: reduce)").matches;
const press = (run) => (e) => { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); run(); } };

export default function Map({ section, meters, taken, selected, onArea, onStand }) {
  const scroller = useRef(null);
  const [size, setSize] = useState({ w: 0, h: 0 });
  const [zoom, setZoom] = useState(1);
  const target = useRef(null); // Bildpunkt, der nach dem Zoomen an seiner Stelle bleiben soll
  const pinch = useRef(null);
  const drag = useRef(null);
  const moved = useRef(false);

  // Bei Zoom 1 passt der ganze Platz hinein.
  const fit = Math.min(size.w / VIEW.w, size.h / VIEW.h) || 0;
  const scale = fit * zoom;
  const stage = { w: Math.max(size.w, VIEW.w * scale), h: Math.max(size.h, VIEW.h * scale) };
  const offset = { x: (stage.w - VIEW.w * scale) / 2, y: (stage.h - VIEW.h * scale) / 2 };

  useLayoutEffect(() => {
    const watch = new ResizeObserver(([entry]) => setSize({ w: entry.contentRect.width, h: entry.contentRect.height }));
    watch.observe(scroller.current);
    return () => watch.disconnect();
  }, []);

  useLayoutEffect(() => {
    const t = target.current;
    if (!t || !scale) return;
    target.current = null;
    scroller.current.scrollTo({
      left: offset.x + (t.x - VIEW.x) * scale - t.atX,
      top: offset.y + (t.y - VIEW.y) * scale - t.atY,
      behavior: "instant",
    });
  });

  const pointAt = (atX, atY) => ({
    x: (scroller.current.scrollLeft + atX - offset.x) / scale + VIEW.x,
    y: (scroller.current.scrollTop + atY - offset.y) / scale + VIEW.y,
    atX, atY,
  });
  const zoomTo = (next, atX = size.w / 2, atY = size.h / 2) => {
    target.current = pointAt(atX, atY);
    setZoom(clamp(next, 1, MAX));
  };

  // Ausgewählter Bereich füllt den Ausschnitt.
  useEffect(() => {
    if (!fit) return;
    if (!section) { setZoom(1); return; }
    const own = stands.filter((s) => s.section === section);
    const xs = own.flatMap((s) => s.points.map((p) => p[0]));
    const ys = own.flatMap((s) => s.points.map((p) => p[1]));
    const [x1, x2, y1, y2] = [Math.min(...xs), Math.max(...xs), Math.min(...ys), Math.max(...ys)];
    const next = Math.max(size.w < 600 ? 3.3 : 1, Math.min(size.w / (x2 - x1 + 44), size.h / (y2 - y1 + 44)) / fit);
    const first = byId[selected[0]];
    const full = (x2 - x1) * fit * next <= size.w && (y2 - y1) * fit * next <= size.h;
    target.current = { x: full || !first ? (x1 + x2) / 2 : first.x, y: full || !first ? (y1 + y2) / 2 : first.y, atX: size.w / 2, atY: size.h / 2 };
    setZoom(clamp(next, 1, MAX));
  }, [section, Boolean(fit)]);

  // Auswahl über Liste oder Vorschlag: Stand ins Bild holen, falls er außerhalb liegt.
  useEffect(() => {
    const s = byId[selected.at(-1)];
    const el = scroller.current;
    if (!s || !scale || target.current) return;
    const x = offset.x + (s.x - VIEW.x) * scale - el.scrollLeft;
    const y = offset.y + (s.y - VIEW.y) * scale - el.scrollTop;
    if (x < 30 || y < 50 || x > size.w - 30 || y > size.h - 30) {
      el.scrollTo({ left: el.scrollLeft + x - size.w / 2, top: el.scrollTop + y - size.h / 2, behavior: calm() ? "instant" : "smooth" });
    }
  }, [selected.join()]);

  // Mausrad mit Strg und Zwei-Finger-Zoom brauchen nicht-passive Listener.
  const live = useRef({});
  live.current = { zoom, zoomTo, scale, pointAt };
  useEffect(() => {
    const el = scroller.current;
    const at = (x, y) => { const r = el.getBoundingClientRect(); return [x - r.left, y - r.top]; };
    const spread = (t) => Math.hypot(t[0].clientX - t[1].clientX, t[0].clientY - t[1].clientY);
    const middle = (t) => at((t[0].clientX + t[1].clientX) / 2, (t[0].clientY + t[1].clientY) / 2);
    const wheel = (e) => {
      if (!e.ctrlKey && !e.metaKey) return;
      e.preventDefault();
      live.current.zoomTo(live.current.zoom * Math.exp(-clamp(e.deltaY, -60, 60) / 150), ...at(e.clientX, e.clientY));
    };
    const start = (e) => {
      if (e.touches.length !== 2) return;
      pinch.current = { d: spread(e.touches), zoom: live.current.zoom, point: live.current.pointAt(...middle(e.touches)) };
    };
    const move = (e) => {
      if (e.touches.length !== 2 || !pinch.current) return;
      e.preventDefault();
      const [atX, atY] = middle(e.touches);
      target.current = { ...pinch.current.point, atX, atY };
      setZoom(clamp((pinch.current.zoom * spread(e.touches)) / pinch.current.d, 1, MAX));
    };
    const end = (e) => { if (e.touches.length < 2) pinch.current = null; };
    el.addEventListener("wheel", wheel, { passive: false });
    el.addEventListener("touchstart", start, { passive: true });
    el.addEventListener("touchmove", move, { passive: false });
    el.addEventListener("touchend", end);
    el.addEventListener("touchcancel", end);
    return () => {
      el.removeEventListener("wheel", wheel);
      el.removeEventListener("touchstart", start);
      el.removeEventListener("touchmove", move);
      el.removeEventListener("touchend", end);
      el.removeEventListener("touchcancel", end);
    };
  }, []);

  // Mit der Maus ziehen
  const down = (e) => {
    moved.current = false;
    if (e.pointerType !== "mouse" || e.button) return;
    const el = scroller.current;
    drag.current = { x: e.clientX, y: e.clientY, left: el.scrollLeft, top: el.scrollTop };
  };
  const over = (e) => {
    const d = drag.current;
    if (!d) return;
    if (!e.buttons) { drag.current = null; return; }
    if (Math.hypot(e.clientX - d.x, e.clientY - d.y) > 5) moved.current = true;
    if (moved.current) scroller.current.scrollTo({ left: d.left + d.x - e.clientX, top: d.top + d.y - e.clientY, behavior: "instant" });
  };
  const click = (run) => () => { if (!moved.current) run(); };

  // Auf kleinen Karten erst den Bereich wählen, dann den Stand: sonst sind die Tippziele zu klein.
  const direct = section || size.w >= 600;
  const labels = scale >= 1.6;
  const pin = 1 / (scale || 1);

  return (
    <div class="map">
      <div class={`scroller ${zoom > 1.01 ? "zoomed" : ""}`} ref={scroller} onPointerDown={down} onPointerMove={over} onPointerUp={() => { drag.current = null; }} onPointerLeave={() => { drag.current = null; }}>
        <svg
          width={stage.w}
          height={stage.h}
          viewBox={scale ? `${VIEW.x - offset.x / scale} ${VIEW.y - offset.y / scale} ${stage.w / scale} ${stage.h / scale}` : "170 8 665 577"}
          role="group"
          aria-label="Standplan"
        >
          <defs>
            <pattern id="efb-hatch" width="3" height="3" patternUnits="userSpaceOnUse" patternTransform="rotate(45)"><path d="M0 0V3" stroke="#9aa39d" stroke-width="1" /></pattern>
          </defs>
          <Plan section={section} scale={scale} />
          {Object.keys(SECTIONS).map((id) => id !== section && (
            <path key={id} class="hit" d={AREAS[id]} role="button" tabIndex={0} aria-label={`Bereich ${id}, ${SECTIONS[id].title}, auswählen`} onClick={click(() => onArea(id))} onKeyDown={press(() => onArea(id))} />
          ))}
          <g class={direct ? "" : "quiet"}>
            {stands.map((s) => {
              const state = taken[s.id];
              const on = selected.includes(s.id);
              const fits = meters === "all" || String(s.meters) === meters;
              const usable = !state && fits;
              const active = usable && section === s.section;
              return (
                <g key={s.id} class={`stand m${s.meters} ${state && !on ? "gone" : ""} ${fits ? "" : "misfit"} ${section && section !== s.section ? "far" : ""} ${on ? "on" : ""} ${usable ? "usable" : ""}`}>
                  <path
                    d={s.path}
                    {...(active ? { role: "button", tabIndex: 0, "aria-pressed": on, "aria-label": `Stand ${s.id}, ${s.meters} Meter, frei` } : { "aria-hidden": "true" })}
                    onClick={usable ? click(() => onStand(s)) : undefined}
                    onKeyDown={active ? press(() => onStand(s)) : undefined}
                  />
                  {state && !on && <path d={s.path} fill="url(#efb-hatch)" class="hatch" />}
                  {labels && <text x={s.x} y={s.y + 1.9} text-anchor="middle">{s.id}</text>}
                </g>
              );
            })}
          </g>
          {selected.map((id) => byId[id]).map((s) => (
            <g key={s.id} class="pin" transform={`translate(${s.x} ${s.y - 5}) scale(${pin})`} aria-hidden="true">
              <path d="M0 0C-2 -3 -4 -6 -7 -8.500C-13 -8 -19 -8 -23 -10C-28 -13 -28 -32 -23 -36C-15 -39.500 15 -39 23 -36.500C28 -32 28 -14 23 -10C19 -8 13 -8.500 7 -8.500C5 -6 2 -3 0 0Z" /><text y="-17" text-anchor="middle">{s.id}</text>
            </g>
          ))}
        </svg>
      </div>
      <div class="zoom" role="group" aria-label="Plan zoomen">
        <button type="button" aria-label="Vergrößern" disabled={zoom >= MAX} onClick={() => zoomTo(zoom * 1.5)}>+</button>
        <button type="button" aria-label="Verkleinern" disabled={zoom <= 1.01} onClick={() => zoomTo(zoom / 1.5)}>−</button>
        {zoom > 1.01 && <button type="button" class="all" onClick={() => zoomTo(1)}>Alles</button>}
      </div>
    </div>
  );
}
