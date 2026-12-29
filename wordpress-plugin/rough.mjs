// Erzeugt src/rough.css: aufgeraute Kanten und Linien, vergleichbar mit „Aufrauen“ in Illustrator.
// Fester Startwert, damit jeder Build gleich aussieht.
import { writeFileSync } from "node:fs";

let seed = 7;
const rnd = () => ((seed = (seed * 16807) % 2147483647) - 1) / 2147483646;
const f = (n) => +n.toFixed(2);
const W = 960;

/** Unregelmäßige Punkte: feines Zittern plus leichtes Abdriften, ohne sichtbaren Rhythmus. */
function edge(mid, drift, grain) {
  const points = [[0, mid]];
  let slow = 0;
  for (let x = 4 + rnd() * 6; x < W - 6; x += 2.5 + rnd() * rnd() * 16) {
    slow = slow * 0.9 + (rnd() - 0.5) * drift;
    const fade = Math.min(1, x / 40, (W - x) / 40);
    points.push([f(x), f(mid + (slow + (rnd() - 0.5) * grain) * fade)]);
  }
  return [...points, [W, mid]];
}
const path = (points) => points.map((p) => p.join(" ")).join("L");
const svg = (h, d) => `url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='${W}' height='${h}' viewBox='0 0 ${W} ${h}'%3E%3Cpath d='${d}'/%3E%3C/svg%3E")`;

/** Rechteck mit rauen Kanten als clip-path. Passt sich jeder Größe an. */
function rect(nx, ny, depth) {
  const inset = () => f(rnd() * rnd() * depth);
  const steps = (n) => Array.from({ length: n }, (_, i) => f(((i + 0.5 + (rnd() - 0.5) * 0.8) / n) * 94 + 3));
  const far = (v) => `calc(100% - ${v}px)`;
  return `polygon(${[
    `0.6px 3px`, `3px 0.4px`, ...steps(nx).map((x) => `${x}% ${inset()}px`),
    `${far(3.5)} 0px`, `${far(0.3)} 2.5px`, ...steps(ny).map((y) => `${far(inset())} ${y}%`),
    `${far(0.2)} ${far(3.5)}`, `${far(2.5)} ${far(0.5)}`, ...steps(nx).reverse().map((x) => `${x}% ${far(inset())}`),
    `4px ${far(0.2)}`, `0.4px ${far(2.5)}`, ...steps(ny).reverse().map((y) => `${inset()}px ${y}%`),
  ].join(",")})`;
}

const line = `M${path(edge(1.5, 0.28, 0.6))}L${path(edge(3, 0.28, 0.7).reverse())}Z`;
writeFileSync(new URL("src/rough.css", import.meta.url), `/* Erzeugt von rough.mjs, nicht von Hand ändern. */
:host {
  --rough-edge: ${svg(9, `M0 0H${W}L${path(edge(4.5, 0.8, 1.6).reverse())}Z`)};
  --rough-line: ${svg(5, line)};
  --rough-1: ${rect(11, 4, 1.2)};
  --rough-2: ${rect(9, 5, 1.2)};
  --rough-big: ${rect(34, 20, 1.9)};
}
`);
