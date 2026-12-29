import { SECTIONS } from "./stands.js";

// Umrisse der Bereiche aus dem bisherigen Tool, Gebäudekanten nachgezeichnet nach dem gedruckten Standplan.
export const AREAS = {
  A: "M208.6 252.2C205.7 257 204.7 262.8 206.1 268.2L244.8 430.9C246.8 439.3 253.8 445.7 262.3 446.9 270.9 448.2 279.4 444.1 283.8 436.7L397.7 241.4 440.2 167.1C445.9 157.1 442.6 144.3 432.6 138.4L338.1 82C328.2 76.1 315.3 79.2 309.2 89.1Z",
  B: "M420.3 264.3C415.6 260.2 409.2 258.3 403 259.3 396.7 260.3 391.3 264.1 388 269.5L260 487C258.1 490.3 257.1 494 257.1 497.8V513.3C257.1 525 266.6 534.5 278.3 534.5H425.2C436.9 534.5 446.4 525 446.4 513.3V296.8C446.4 290.7 443.8 284.9 439.2 280.8Z",
  C: "M468.8 280.1C458.7 280.1 450.5 288.3 450.5 298.4V541.4C450.5 551.5 458.7 559.7 468.8 559.7H737.2C747.3 559.7 755.5 551.5 755.5 541.4V512C755.5 501.9 747.3 493.7 737.2 493.7H655.2C645.1 493.7 636.9 485.5 636.9 475.4V298.4C636.9 288.3 628.7 280.1 618.6 280.1Z",
};

const LEFT = "347 40 347 62 296 152 317 193 294 230 266 231 212 160.5 190 178 244 248 288 322.6 266 363.5 230 369 175 370 62 371.5 62 399 175 398 181.5 408 260 408 285 452 278 461.5 310.5 522.5 329 522.5 322 556";
const RIGHT = "369 40 370 75.5 385.5 101.7 492 100 492 126 415 125.5 378.5 190 385 198.6 365 234.4 392 281.3 414 281.3 422 294.8 490 293.7 514.3 334.6 543.8 335.5 567 296.3 524 221.5";
const RIGHT2 = "594.5 221 576.8 252.4 609.8 307.8 674 306.4 680.5 291.6 747 291.3 765.6 259 811.6 260.4 820.5 274.5 1400 274.5";
const BOTTOM = "387 556 395 522.5 490 522.6 515 477 563 477 602.7 544.7 670.5 545.3 677 530.6 759.7 530 782.4 488.7 816 488.7 824 502 1400 502";
const BUSHES = [[425, 350, 6.5], [434, 357, 5], [456, 343, 5.500], [462, 365, 7], [429, 374, 4.500], [452, 372, 4], [424, 455, 7], [434, 463, 5], [463, 440, 6], [472, 449, 7.500], [448, 474, 5.500], [412, 478, 5]];
const reverse = (list) => { const n = list.split(" "); const out = []; for (let i = n.length - 2; i >= 0; i -= 2) out.push(n[i], n[i + 1]); return out.join(" "); };

const FLOOR = `M${LEFT}L${BOTTOM}L${reverse(RIGHT2)}L${reverse(RIGHT)}Z`;
const ROOF = "M347 40 347 62 296 152 317 193 294 230 266 231 212 160.5 190 178 244 248 288 322.6 266 363.5 230 369 62 371.5 62 399 175 398 181.5 408 260 408 285 452 392 281.3 365 234.4 385 198.6 378.5 190 415 125.5 492 126 492 100 385.5 101.7 370 75.5 369 40Z";
const RAMPS = ["266 231 212 160.5 190 178 244 248", "175 370 62 371.5 62 399 175 398", "415 101.3 492 100 492 126 415 125.5"];
const BEDS = [
  "400 360.6 416 330.5 432.4 330.5 436.8 325.8 468.6 325.8 484.9 353.2 469.5 382.7 439 383.3 437 388.6 413 389.2",
  "450 422 481 422.4 498.4 449.9 483 477.8 465.4 477.8 457.7 492.9 392 493.8 382.5 477.5 409 435.6 441 435.8",
];
const COLUMNS = "359 114 382 151.5 361 190 340 228.5 318 266.5 362 266 340 304 319 342.5 298 380.5 385 303.5 363 342 274 267 297 305 210 382 254 381.5 276.5 419 299 456.5".split(" ").map(Number);
const SPOKES = Array.from({ length: 14 }, (_, i) => {
  const a = (i / 14) * Math.PI * 2 + 0.1;
  const r = i % 2 ? 23 : 32;
  const [x, y] = [660 + Math.cos(a) * r, 447 + Math.sin(a) * r];
  const [dx, dy] = [-Math.sin(a) * 4, Math.cos(a) * 4];
  return `M660 447L${x.toFixed(1)} ${y.toFixed(1)}M${(x - dx).toFixed(1)} ${(y - dy).toFixed(1)}l${(2 * dx).toFixed(1)} ${(2 * dy).toFixed(1)}`;
}).join("");

// Mindestens 30 px, beim Hineinzoomen höchstens 40 px Durchmesser
const clampBadge = (scale) => Math.min(Math.max(1, 15 / (10 * (scale || 1))), 20 / (10 * (scale || 1)));

export default function Plan({ section, scale }) {
  // Beschriftung bleibt lesbar: auf kleinen Plänen größer, dafür nur das Wichtigste.
  const small = scale < 1.1;
  const font = Math.min(24, Math.max(13 / Math.max(scale, 1.5), 12 / (scale || 1)));
  const Label = ({ x, y, children, anchor = "middle", minor }) => !(minor && small) && <text class="place" font-size={font} x={x} y={y} text-anchor={anchor}>{children}</text>;
  const badge = clampBadge(scale);
  return (
    <g class="base" aria-hidden="true">
      <path class="floor" d={FLOOR} />
      <path class="roof" d={ROOF} />
      {RAMPS.map((d) => <path class="ramp" d={`M${d}Z`} />)}
      {section && <path class="area" d={AREAS[section]} />}
      {BEDS.map((d) => <path class="bed" d={`M${d}Z`} />)}
      {BUSHES.map(([x, y, r]) => <circle class="bush" cx={x} cy={y} r={r} />)}
      {[LEFT, RIGHT, RIGHT2, BOTTOM].map((d) => <path class="wall" d={`M${d}`} />)}
      {COLUMNS.map((n, i) => i % 2 === 0 && <circle class="column" cx={n} cy={COLUMNS[i + 1]} r="1.8" />)}
      <circle class="water" cx="660" cy="447" r="37" />
      <path class="spokes" d={SPOKES} />
      <circle class="hub" cx="660" cy="447" r="3" />
      <rect class="kiosk" x="696" y="295" width="37.5" height="31.7" />
      <Label minor x="715" y="338">Gastronomie</Label>
      <Label minor x="703" y="451" anchor="start">Brunnen</Label>
      <Label x="358" y="24">Neusser Straße ↑</Label>
      <Label x="356" y="573">Eigelstein ↓</Label>
      <Label minor x="559" y={212 - font * 1.15}>Rampe Neusser</Label>
      <Label minor x="559" y="212">Straße / Metropolis</Label>
      <Label minor x="785" y="274">WC</Label>
      <Label minor x="414" y="511">WC</Label>
      <Label minor x="825" y="26" anchor="end">▲ Norden</Label>
      {Object.entries(SECTIONS).map(([id, { badge: [x, y] }]) => (
        <g class={`badge ${section === id ? "on" : ""}`}><g transform={`translate(${x} ${y}) scale(${badge})`}><circle r="10" /><text y="4.1" text-anchor="middle">{id}</text></g></g>
      ))}
    </g>
  );
}
