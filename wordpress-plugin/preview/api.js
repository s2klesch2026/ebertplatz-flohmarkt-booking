// Ersetzt src/api.js in der Vorschau: Alles bleibt im Arbeitsspeicher, nichts wird gesendet.
import stands from "../ebertplatz-flohmarkt-booking/data/stands.json";

const byId = Object.fromEntries(stands.map((s) => [s.id, s]));
const prices = { 2: 1500, 3: 2250, deposit: 1000 };
const date = "Samstag, 17. April 2027";
const taken = Object.fromEntries(["A2", "A3", "A11", "B1", "B9", "B17", "B20", "C8", "C12", "C13", "C21", "C33", "C46"].map((id) => [id, "booked"]));
let access = null;
let booking = null;

export const setBase = () => {};
export const remember = (value) => { access = value; };
export const recall = () => access;

const fail = (message, code) => { throw Object.assign(new Error(message), { code }); };
const free = () => booking.stands.forEach((id) => delete taken[id]);

export async function api(path, body) {
  await new Promise((done) => setTimeout(done, path === "state" ? 0 : 350));
  if (path === "state") {
    return {
      state: "open", context: "vorschau", opens: "", demo: true, prices, taken: { ...taken },
      event: { name: "Flohmarkt am Ebertplatz", place: "Ebertplatz, Köln", date, time: "11:00–16:00 Uhr" },
      rules: "", privacy: "", plan: "", contact: "",
    };
  }
  if (path === "reservations") {
    if (!body.accepted) fail("Bitte bestätige die Flohmarktsatzung.");
    if (body.stands.some((id) => taken[id])) fail("Mindestens ein Stand ist gerade vergeben worden. Bitte such dir einen anderen aus.", "efb_taken");
    const stand = body.stands.reduce((sum, id) => sum + prices[byId[id].meters], 0);
    const deposit = prices.deposit * body.stands.length;
    booking = { ref: "EF-VORSCHAU", status: "held", mode: "demo", stands: body.stands, stand, deposit, total: stand + deposit, name: body.first_name, email: body.email, mailed: true, date };
    body.stands.forEach((id) => { taken[id] = "held"; });
    return { ref: booking.ref, key: "vorschau", url: "" };
  }
  if (!booking) fail("Buchung nicht gefunden.");
  if (path === "cancel" && booking.status === "held") { free(); booking = { ...booking, status: "cancelled" }; }
  if (path === "demo/complete") booking = { ...booking, status: "paid" };
  return booking;
}
