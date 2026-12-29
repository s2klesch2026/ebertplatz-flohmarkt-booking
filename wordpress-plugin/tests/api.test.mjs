// WP_PATH=/pfad/zur/testinstallation node --test tests/api.test.mjs
import { test, before, after, beforeEach } from "node:test";
import assert from "node:assert/strict";
import { execFileSync, spawn } from "node:child_process";
import { setTimeout as wait } from "node:timers/promises";

const dir = import.meta.dirname;
const API = "http://127.0.0.1:8088/wp-json/efb/v1";
const php = (code) => JSON.parse(execFileSync("php", [`${dir}/helper.php`, process.env.WP_PATH, code], { encoding: "utf8" }));
const mock = (path, body) => fetch(`http://127.0.0.1:8099/${path}`, body && { method: "POST", body: JSON.stringify(body) }).then((r) => r.json());
const mode = (m) => mock("_mode", { mode: m });
const settings = (extra) => { if ("mode" in extra) context = `2027-04-17:${extra.mode}`; return php(`update_option('efb_settings', array_merge(get_option('efb_settings'), json_decode('${JSON.stringify(extra)}', true)))`); };
const row = (ref) => php(`$wpdb->get_row("SELECT * FROM {$wpdb->prefix}efb_bookings WHERE ref='${ref}'")`);
const slots = () => php(`$wpdb->get_results("SELECT * FROM {$wpdb->prefix}efb_slots ORDER BY stand_id")`);
const cron = () => php(`do_action('efb_cron')`);
const late = (ref, col = "held_until") => php(`$wpdb->query("UPDATE {$wpdb->prefix}efb_bookings SET ${col}='2020-01-01 00:00:00' WHERE ref='${ref}'")`);
const post = async (path, body) => { const r = await fetch(`${API}/${path}`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) }); return { ...(await r.json()), code: r.status }; };
let n = 0;
let context = "2027-04-17:sandbox";
const guest = (stands, total, extra) => ({ stands, total, context, first_name: "Kim", last_name: "Muster", email: `kim${++n}@example.com`, street: "Weg 1", postal_code: "50668", city: "Köln", accepted: true, ...extra });
const reserve = (stands, total = 2500, extra) => post("reservations", guest(stands, total, extra));
const comeBack = async (b, order) => {
  const token = order ?? row(b.ref).paypal_order_id;
  const r = await fetch(`${API}/paypal/return?ref=${b.ref}&key=${b.key}&token=${token}`, { redirect: "manual" });
  return { code: r.status, url: r.headers.get("location"), status: row(b.ref).status };
};

let child;
before(async () => { child = spawn("node", [`${dir}/paypal-mock.mjs`], { stdio: "inherit" }); await wait(500); });
after(() => child.kill());
beforeEach(async () => {
  php(`array($wpdb->query("DELETE FROM {$wpdb->prefix}efb_bookings"), $wpdb->query("DELETE FROM {$wpdb->prefix}efb_slots"), $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%efb_rl_%'"), delete_option('test_mail_fail'))`);
  settings({ enabled: 1, mode: "sandbox", sandbox_id: "id", sandbox_secret: "secret", event_date: "2027-04-17", opens_at: "", closes_at: "", price_2: 1500, price_3: 2250, deposit: 1000 });
  await mode("ok");
});

test("30 gleichzeitige Buchungen: genau eine gewinnt", async () => {
  const all = await Promise.all(Array.from({ length: 30 }, () => reserve(["A1"])));
  assert.equal(all.filter((r) => r.code === 200).length, 1);
  assert.equal(all.filter((r) => r.code === 409).length, 29);
  assert.equal(slots().length, 1);
});
test("überlappende Paare gleichzeitig: nie halb belegt", async () => {
  const pairs = [["A1", "A2"], ["A2", "A1"], ["A2", "A3"], ["A3", "A1"]];
  const all = await Promise.all(Array.from({ length: 24 }, (_, i) => reserve(pairs[i % 4], 5000)));
  assert.equal(all.filter((r) => r.code === 200).length, 1, JSON.stringify(all.map((r) => r.code)));
  assert.equal(slots().length, 2);
});
test("Paar mit belegtem Stand lässt den freien frei", async () => {
  await reserve(["A1"]);
  assert.equal((await reserve(["A1", "A2"], 5000)).code, 409);
  assert.deepEqual(slots().map((s) => s.stand_id), ["A1"]);
});
test("Zahlung klappt, doppelte Rückkehr bucht nur einmal ab", async () => {
  const b = await reserve(["A1", "A2"], 5000);
  await mode("slow");
  const before = (await mock("_stats")).captures;
  const both = await Promise.all([comeBack(b), comeBack(b), comeBack(b)]);
  assert.ok(both.every((r) => r.code === 303));
  assert.equal((await comeBack(b)).status, "paid");
  assert.equal((await mock("_stats")).captures - before, 1);
  assert.ok(slots().every((s) => s.status === "booked"));
  assert.ok(row(b.ref).mail_customer_at);
});
test("Rückkehr mit fremder Order oder falschem Schlüssel ändert nichts", async () => {
  const b = await reserve(["A1"]);
  assert.equal((await comeBack(b, "FREMD")).status, "held");
  assert.equal((await comeBack({ ...b, key: "falsch" })).status, "held");
  assert.equal((await post("booking", { ref: b.ref, key: "falsch" })).code, 404);
  assert.equal((await post("booking", { ref: [b.ref], key: { a: 1 } })).code, 404);
});
test("abgelehnte Zahlung gibt den Stand frei", async () => {
  const b = await reserve(["A1"]);
  await mode("declined");
  assert.equal((await comeBack(b)).status, "cancelled");
  assert.equal(slots().length, 0);
});
for (const m of ["wrong-amount", "wrong-currency"]) test(`${m} landet in der Prüfung und bleibt belegt`, async () => {
  const b = await reserve(["A1"]);
  await mode(m);
  assert.equal((await comeBack(b)).status, "review");
  assert.equal(slots().length, 1);
});
for (const m of ["lost", "down"]) test(`${m}: Stand bleibt belegt, Cron klärt es ohne doppelte Abbuchung`, async () => {
  const b = await reserve(["A1"]);
  const before = (await mock("_stats")).captures;
  await mode(m);
  assert.equal((await comeBack(b)).status, "capturing");
  assert.equal((await reserve(["A1"])).code, 409);
  await mode("ok"); late(b.ref, "capture_at"); cron();
  assert.equal(row(b.ref).status, "paid");
  assert.equal((await mock("_stats")).captures - before, 1);
});
test("schwebende Zahlung wird später bestätigt", async () => {
  const b = await reserve(["A1"]);
  await mode("pending");
  assert.equal((await comeBack(b)).status, "capturing");
  await mock("_settle", {}); late(b.ref, "capture_at"); cron();
  assert.equal(row(b.ref).status, "paid");
});
test("nach 24 Stunden ohne Antwort: Prüfung statt Freigabe", async () => {
  const b = await reserve(["A1"]);
  await mode("down"); await comeBack(b); late(b.ref, "capture_at"); cron();
  assert.equal(row(b.ref).status, "review");
  assert.equal(slots().length, 1);
});
test("abgelaufen: Stand wird frei; späte Zahlung nur, wenn er noch frei ist", async () => {
  const a = await reserve(["A1"]); late(a.ref); cron();
  assert.equal(slots().length, 0);
  assert.equal((await comeBack(a)).status, "paid");
  const b = await reserve(["A2"]); late(b.ref);
  const c = await reserve(["A2"]);
  assert.equal(c.code, 200);
  const before = (await mock("_stats")).captures;
  assert.equal((await comeBack(b)).status, "expired");
  assert.equal((await mock("_stats")).captures, before);
});
test("Abbrechen gibt frei, bezahlte Buchung lässt sich nicht abbrechen", async () => {
  const b = await reserve(["A1"]);
  assert.equal((await post("cancel", b)).status, "cancelled");
  assert.equal(slots().length, 0);
  assert.equal((await comeBack(b)).status, "cancelled");
  const c = await reserve(["A1"]); await comeBack(c);
  assert.equal((await post("cancel", c)).status, "paid");
  assert.equal(slots().length, 1);
});
test("PayPal beim Start nicht erreichbar: Stand sofort wieder frei", async () => {
  await mode("create-down");
  assert.equal((await reserve(["A1"])).code, 502);
  assert.equal(slots().length, 0);
});
test("Demo-Bestätigung geht nur im Demo-Modus mit Demo-Buchung", async () => {
  const real = await reserve(["A1"]);
  assert.equal((await post("demo/complete", real)).code, 403);
  settings({ mode: "demo" });
  assert.equal((await post("demo/complete", real)).code, 403);
  const demo = await reserve(["A1"]);
  assert.equal(demo.code, 200, "Demo hat einen eigenen Plan");
  settings({ mode: "live" });
  assert.equal((await post("demo/complete", demo)).code, 403);
  settings({ mode: "demo" });
  assert.equal((await post("demo/complete", demo)).status, "paid");
});
test("ungültige Eingaben werden abgelehnt", async () => {
  for (const [body, code] of [
    [guest([], 0), 400], [guest(["A1", "A1"], 5000), 400], [guest(["A1", "B1"], 5750), 400], [guest(["A1", "A2", "A3"], 7500), 400],
    [guest(["Z9"], 2500), 400], [guest([["A1"]], 2500), 400], [guest("A1", 2500), 400], [guest(["A1"], 1), 409],
    [guest(["A1"], 2500, { email: "quatsch" }), 400], [guest(["A1"], 2500, { first_name: "x".repeat(101) }), 400], [guest(["A1"], 2500, { city: ["x"] }), 400],
    [guest(["A1"], 2500, { accepted: false }), 400], [guest(["A1"], 2500, { website: "spam" }), 400],
  ]) assert.equal((await post("reservations", body)).code, code, JSON.stringify(body));
  assert.equal(slots().length, 0);
});
test("höchstens zwei offene Reservierungen je E-Mail; Neustart ersetzt die alte", async () => {
  const mail = { email: "eine@example.com" };
  const a = await reserve(["A1"], 2500, mail); await reserve(["A2"], 2500, mail);
  assert.equal((await reserve(["A3"], 2500, mail)).code, 429);
  assert.equal((await reserve(["A1"], 2500, { ...mail, previous: a })).code, 200);
});
test("geschlossen ohne Termin, in der Vergangenheit, vor Start, nach Ende, ohne Zugangsdaten", async () => {
  for (const s of [{ enabled: 0 }, { enabled: 1, event_date: "" }, { event_date: "2026-09-19" }, { event_date: "2027-04-17", opens_at: "2027-04-01T10:00" }, { opens_at: "", closes_at: "2026-01-01T10:00" }, { closes_at: "", sandbox_id: "" }]) {
    settings(s);
    assert.equal((await reserve(["A1"])).code, 403, JSON.stringify(s));
  }
});
test("gesperrte Stände sind nicht buchbar, in keinem Modus", async () => {
  php(`EFB_DB::block('2027-04-17','A1')`);
  assert.equal((await reserve(["A1"])).code, 409);
  settings({ mode: "demo" });
  assert.equal((await reserve(["A1"])).code, 409);
  php(`EFB_DB::unblock('2027-04-17','A1')`);
  assert.equal((await reserve(["A1"])).code, 200);
});
test("Mailfehler ändert die Buchung nicht und wird sichtbar", async () => {
  php(`update_option('test_mail_fail', 1)`);
  const b = await reserve(["A1"]);
  assert.equal((await comeBack(b)).status, "paid");
  assert.notEqual(row(b.ref).mail_failed, "0");
});
test("verschobener Termin nimmt Buchungen mit", async () => {
  const b = await reserve(["A1"]); await comeBack(b);
  assert.equal(php(`EFB_DB::move_event('2027-04-17','2027-05-01')`), true);
  assert.equal(row(b.ref).event_key, "2027-05-01:sandbox");
  assert.equal(slots()[0].event_key, "2027-05-01:sandbox");
});
test("Weiterleitung bleibt auf der eigenen Seite", async () => {
  const b = await reserve(["A1"], 2500, { page: 999999 });
  assert.ok((await comeBack(b)).url.startsWith("http://127.0.0.1:8088/?efb_ref="));
});

test("höchstens zwei Reservierungen je E-Mail, auch gleichzeitig", async () => {
  const all = await Promise.all(["A1", "A2", "A3", "A4", "A5", "A6"].map((id) => reserve([id], 2500, { email: "eine@example.com" })));
  assert.equal(all.filter((r) => r.code === 200).length, 2);
  assert.equal(all.filter((r) => r.code === 429).length, 4);
});
test("Formular vom alten Termin wird abgelehnt", async () => {
  settings({ event_date: "2027-05-01" });
  assert.equal((await reserve(["A1"])).code, 409);
  assert.equal(slots().length, 0);
});
test("404 bei der Nachfrage gibt keinen Stand frei", async () => {
  const b = await reserve(["A1"]);
  await mode("wrong-amount"); await comeBack(b);
  php(`$wpdb->query("UPDATE {$wpdb->prefix}efb_bookings SET paypal_order_id='WEG' WHERE ref='${b.ref}'")`);
  assert.equal(php(`EFB_Payment::reconcile(EFB_DB::find(${row(b.ref).id}))`), "review");
  assert.match(row(b.ref).note, /1.00/);
  assert.equal(slots().length, 1);
});
test("stornierte Buchung wird bei der Nachfrage nicht mehr eingezogen", async () => {
  const b = await reserve(["A1"]);
  await mode("down"); await comeBack(b); late(b.ref, "capture_at"); cron();
  const before = (await mock("_stats")).captures;
  await mode("ok");
  const { id } = row(b.ref);
  // veraltete Kopie im Status review, inzwischen storniert
  assert.equal(php(`call_user_func(function(){ $old = EFB_DB::find(${id}); EFB_DB::cancel(${id}, array('review')); return EFB_Payment::reconcile($old); })`), "cancelled");
  assert.equal((await mock("_stats")).captures, before);
});
test("Cron arbeitet reihum, alte Fälle blockieren neue nicht", async () => {
  const b = await reserve(["A1"]); await mode("pending"); await comeBack(b);
  php(`array_map(function($i) use ($wpdb) { $r = (array) $wpdb->get_row("SELECT * FROM {$wpdb->prefix}efb_bookings WHERE ref='${b.ref}'"); unset($r['id']); $r['ref']="X$i"; $r['paypal_order_id']="X$i"; $r['stand_ids']="B$i"; $r['capture_at']=EFB_DB::now(-7200); $wpdb->insert($wpdb->prefix.'efb_bookings',$r); return $wpdb->insert($wpdb->prefix.'efb_slots',array('event_key'=>$r['event_key'],'stand_id'=>"B$i",'status'=>'held','booking_id'=>$wpdb->insert_id)); }, range(100,121))`);
  php(`$wpdb->query("UPDATE {$wpdb->prefix}efb_bookings SET capture_at='" . EFB_DB::now(-3600) . "' WHERE ref='${b.ref}'")`);
  await mock("_settle", {}); cron(); cron();
  assert.equal(row(b.ref).status, "paid");
});
test("Sperre bei belegtem Stand ändert auch andere Modi nicht", async () => {
  await reserve(["A1"]);
  assert.equal(php(`EFB_DB::block('2027-04-17','A1')`), false);
  assert.equal(slots().length, 1);
});
test("E-Mail-Adresse wird nie still verändert", async () => {
  const r = await reserve(["A1"], 2500, { email: "kim%20platz@example.com" });
  assert.ok(r.code === 400 || row(r.ref).email === "kim%20platz@example.com");
});
test("fehlgeschlagene Mails werden je Empfänger gemerkt", async () => {
  php(`update_option('test_mail_fail', 1)`);
  const b = await reserve(["A1"]); await comeBack(b);
  assert.equal(row(b.ref).mail_failed, "3");
  php(`delete_option('test_mail_fail')`);
  php(`EFB_Mailer::send(${row(b.ref).id}, 'customer', true)`);
  assert.equal(row(b.ref).mail_failed, "2");
});
test("IP-Bremse greift", async () => {
  php(`set_transient('efb_rl_' . md5(wp_salt() . floor(time() / 600) . '127.0.0.1'), 40, 600)`);
  assert.equal((await reserve(["A1"])).code, 429);
});
