import raw from "../ebertplatz-flohmarkt-booking/data/stands.json";

export const SECTIONS = {
  A: { title: "Passage", text: "Vor Sonne und Regen geschützt", badge: [295, 110] },
  B: { title: "Tiefebene", text: "Am nächsten an der Musik unserer Flohmarkt-DJs", badge: [425, 267.6] },
  C: { title: "Hochebene", text: "Brunnengeplätscher und Kaffeeduft", badge: [530, 281] },
};

export const stands = raw.map((s) => ({
  ...s,
  path: `M${s.points.map((p) => p.join(" ")).join("L")}Z`,
  x: s.points.reduce((n, p) => n + p[0], 0) / s.points.length,
  y: s.points.reduce((n, p) => n + p[1], 0) / s.points.length,
}));
export const byId = Object.fromEntries(stands.map((s) => [s.id, s]));

const distance = (a, b) => Math.hypot(a.x - b.x, a.y - b.y);

/** Vorschlag: nächster passender Stand bzw. das am dichtesten beieinander liegende Paar. */
export function suggest(free, count, keep) {
  const kept = free.find((s) => s.id === keep);
  if (count === 1) return kept ? [kept.id] : free.slice(0, 1).map((s) => s.id);
  if (kept) {
    const next = free.filter((s) => s !== kept).sort((a, b) => distance(kept, a) - distance(kept, b))[0];
    return next ? [kept.id, next.id] : [kept.id];
  }
  let best = free.slice(0, 1);
  let min = Infinity;
  free.forEach((a, i) => free.slice(i + 1).forEach((b) => {
    const d = distance(a, b);
    if (d < min - 0.01) { min = d; best = [a, b]; }
  }));
  return best.map((s) => s.id);
}

const money = new Intl.NumberFormat("de-DE", { style: "currency", currency: "EUR" });
export const euro = (cents) => money.format(cents / 100);
/** 15 € statt 15,00 €, wo Platz knapp ist. */
export const shortEuro = (cents) => (cents % 100 ? euro(cents) : `${cents / 100} €`);
