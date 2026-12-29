// Nachgestellte PayPal-API. Verhalten per POST /_mode {"mode": "..."} umschalten.
import { createServer } from "node:http";
let mode = "ok"; let n = 0; let captures = 0;
const orders = new Map(); const seen = new Map();
const capture = (o, status = "COMPLETED", value = o.value, currency = "EUR") => {
  o.status = "COMPLETED";
  o.capture ??= { id: `CAP${++n}X${Date.now()}`, status, amount: { value, currency_code: currency } };
  captures++;
};
const view = (o) => ({ id: o.id, status: o.status, purchase_units: [{ payments: o.capture ? { captures: [o.capture] } : undefined }] });
createServer(async (req, res) => {
  let body = ""; for await (const c of req) body += c;
  const send = (code, json) => { res.writeHead(code, { "Content-Type": "application/json" }); res.end(JSON.stringify(json)); };
  if (req.url === "/_mode") { ({ mode } = JSON.parse(body)); return send(200, {}); }
  if (req.url === "/_stats") return send(200, { captures, orders: orders.size });
  if (req.url === "/_settle") { for (const o of orders.values()) if (o.capture?.status === "PENDING") o.capture.status = "COMPLETED"; return send(200, {}); }
  if (req.url === "/v1/oauth2/token") return send(200, { access_token: "t", expires_in: 3000 });
  if (req.url === "/v2/checkout/orders") {
    if (mode === "create-down") return send(500, {});
    const id = `ORDER${++n}X${Date.now()}`;
    orders.set(id, { id, status: "APPROVED", value: JSON.parse(body).purchase_units[0].amount.value });
    return send(200, { id, links: [{ rel: "payer-action", href: `http://127.0.0.1:8099/pay/${id}` }] });
  }
  const m = req.url.match(/^\/v2\/checkout\/orders\/([^/]+)(\/capture)?$/);
  const o = m && orders.get(m[1]);
  if (!o) return send(404, {});
  if (!m[2]) return mode === "down" ? send(503, {}) : send(200, view(o));
  const id = req.headers["paypal-request-id"];
  if (seen.has(id)) return send(201, view(o)); // idempotent wie bei PayPal
  if (mode === "down") return send(503, {});
  if (mode === "declined") return send(422, { details: [{ issue: "INSTRUMENT_DECLINED" }] });
  seen.set(id, 1);
  if (mode === "wrong-amount") capture(o, "COMPLETED", "1.00");
  else if (mode === "wrong-currency") capture(o, "COMPLETED", o.value, "USD");
  else if (mode === "pending") capture(o, "PENDING");
  else capture(o);
  if (mode === "lost") return req.socket.destroy(); // Geld eingezogen, Antwort verloren
  if (mode === "slow") await new Promise((r) => setTimeout(r, 1500));
  return send(201, view(o));
}).listen(8099, "127.0.0.1");
