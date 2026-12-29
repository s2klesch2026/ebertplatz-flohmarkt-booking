import { useEffect, useMemo, useRef, useState } from "preact/hooks";
import { api, recall, remember } from "./api.js";
import { Flea, Squiggle } from "./Doodles.jsx";
import Map from "./Map.jsx";
import { SECTIONS, byId, euro, shortEuro, stands, suggest } from "./stands.js";

const names = (ids) => (ids.length > 1 ? "Stände " : "Stand ") + ids.join(" + ");

/** Liest Buchung und Schritt aus der Adresse und räumt den Schlüssel sofort aus der Adresszeile. */
function fromUrl() {
  const url = new URL(location.href);
  const ref = url.searchParams.get("efb_ref");
  if (!ref) return null;
  const found = { ref, key: url.searchParams.get("efb_key") || "", step: url.searchParams.get("efb_step") || "" };
  ["efb_ref", "efb_key", "efb_step"].forEach((name) => url.searchParams.delete(name));
  history.replaceState(history.state, "", url);
  remember({ ref: found.ref, key: found.key });
  return found;
}

export default function App({ config }) {
  const [state, setState] = useState(null);
  const [failed, setFailed] = useState("");
  const [booking, setBooking] = useState(null);
  const [checking, setChecking] = useState(false);
  const [notice, setNotice] = useState("");
  const link = useRef(undefined);
  if (link.current === undefined) link.current = fromUrl();
  const access = useRef(link.current || recall());

  const refresh = () => api("state").then((next) => { setState(next); setFailed(""); });

  useEffect(() => {
    const back = link.current;
    const load = async () => {
      if (back) {
        try {
          const found = await api(back.step === "cancel" ? "cancel" : "booking", { ref: back.ref, key: back.key });
          if (back.step === "cancel" && found.status === "cancelled") setNotice("Du hast die Zahlung abgebrochen. Es wurde nichts abgebucht, dein Stand ist wieder frei.");
          else if (found.status === "expired") setNotice("Deine Reservierung ist abgelaufen. Es wurde nichts abgebucht. Such dir einfach noch einmal einen Stand aus.");
          else if (found.status === "cancelled") setNotice("Die Zahlung hat nicht geklappt. Es wurde nichts abgebucht. Bitte versuch es noch einmal.");
          else if (found.status !== "held" || (back.step === "demo" && found.mode === "demo")) setBooking(found);
        } catch (e) { setNotice(e.message); }
      } else if (access.current) {
        // Seite neu geladen: bezahlte Buchung weiter anzeigen, Demo-Kasse fortsetzen.
        const found = await api("booking", access.current).catch(() => null);
        if (found && (["paid", "capturing", "review"].includes(found.status) || (found.status === "held" && found.mode === "demo"))) setBooking(found);
        // Zurück-Taste bei PayPal: eigene Reservierung lösen, sonst wirkt der eigene Stand vergeben.
        else if (found?.status === "held") await api("cancel", access.current).catch(() => {});
      }
      await refresh().catch((e) => setFailed(e.message));
    };
    load();
  }, []);

  useEffect(() => {
    if (booking) return undefined;
    const tick = () => { if (!document.hidden) refresh().catch(() => {}); };
    const timer = setInterval(tick, 15000);
    document.addEventListener("visibilitychange", tick);
    // Zurück-Taste von PayPal: Die Seite kommt aus dem Zwischenspeicher und muss wieder bedienbar sein.
    const shown = (e) => { if (e.persisted) location.reload(); };
    addEventListener("pageshow", shown);
    return () => { clearInterval(timer); document.removeEventListener("visibilitychange", tick); removeEventListener("pageshow", shown); };
  }, [booking]);

  const restart = () => { remember(null); access.current = null; setBooking(null); refresh().catch(() => {}); };

  // Solange PayPal noch prüft, regelmäßig nachsehen.
  useEffect(() => {
    if (booking?.status !== "capturing") return undefined;
    const timer = setInterval(() => api("booking", access.current).then((next) => {
      if (["cancelled", "expired"].includes(next.status)) {
        setNotice("PayPal hat die Zahlung abgelehnt. Es wurde nichts abgebucht, dein Stand ist wieder frei. Bitte versuch es noch einmal.");
        restart();
      } else setBooking(next);
    }).catch(() => {}), 10000);
    return () => clearInterval(timer);
  }, [booking?.status]);

  if (failed && !state) {
    return <Message title="Der Plan lädt gerade nicht."><p>{failed}</p><button class="primary" type="button" onClick={() => refresh().catch((e) => setFailed(e.message))}>Noch einmal versuchen</button></Message>;
  }
  if (!state) return <div class="loading" role="status">Standplan wird geladen …</div>;

  const demo = async (path) => {
    setChecking(true);
    try {
      const next = await api(path, access.current);
      if (next.status === "paid") setBooking(next);
      else { setNotice(next.status === "cancelled" ? "Du hast die Zahlung abgebrochen. Dein Stand ist wieder frei." : "Deine Reservierung ist abgelaufen. Such dir einfach noch einmal einen Stand aus."); restart(); }
    } catch (e) { setNotice(e.message); restart(); }
    setChecking(false);
  };

  return (
    <>
      <Header state={state} picking={!booking && state.state === "open"} />
      {booking?.status === "held" ? <Checkout booking={booking} busy={checking} onPay={() => demo("demo/complete")} onCancel={() => demo("cancel")} />
        : booking ? <Result booking={booking} state={state} onRestart={restart} />
        : state.state !== "open" ? <Closed state={state} />
        : <Booking state={state} setState={setState} config={config} access={access} notice={notice} setNotice={setNotice} refresh={refresh} />}
    </>
  );
}

function Header({ state: { event, demo, state }, picking }) {
  return (
    <header class="head">
      <div class="wrap">
        <p class="event">{event.name}</p>
        <h2>{picking ? <>Such dir <Squiggle>deinen Platz</Squiggle> aus.</> : "Dein Platz auf dem Flohmarkt"}</h2>
        {event.date && <p class="when">{[event.date, event.time, event.place].filter(Boolean).join(" · ")}</p>}
        {demo && state === "open" && <p class="test">Testbetrieb: Es wird kein echtes Geld abgebucht.</p>}
      </div>
    </header>
  );
}

const Message = ({ title, children }) => <section class="message"><div class="wrap narrow"><Flea /><h3>{title}</h3>{children}</div></section>;
const Mail = ({ to }) => <a href={`mailto:${to}`}>{to}</a>;

function Closed({ state }) {
  return (
    <Message title={state.state === "soon" ? "Bald geht es los." : "Die Buchung ist gerade geschlossen."}>
      <p>{state.state === "soon" ? <>Stände kannst du ab dem <strong>{state.opens}</strong> buchen.</> : "Sobald Stände für den nächsten Flohmarkt frei sind, kannst du sie hier auf dem Plan aussuchen und direkt bezahlen."}</p>
      {state.contact && <p>Fragen? Schreib uns: <Mail to={state.contact} /></p>}
    </Message>
  );
}

function Tag({ ids, children, total }) {
  return (
    <div class="tag">
      <div class="tagtop"><strong>{ids.join(" + ")}</strong><span>{ids.map((id) => `${byId[id]?.meters} m`).join(" + ")}<br />{SECTIONS[ids[0][0]]?.title}</span></div>
      {children}
      <div class="sum"><span>Gesamt</span><strong>{euro(total)}</strong></div>
    </div>
  );
}
const Line = ({ label, cents }) => <div class="line"><span>{label}</span><span>{euro(cents)}</span></div>;

function Checkout({ booking, busy, onPay, onCancel }) {
  return (
    <section class="message"><div class="wrap narrow">
      <h3>Demo-Kasse</h3>
      <p>Hier geht es später zu PayPal. Jetzt kannst du den Ablauf ohne Geld ausprobieren.</p>
      <Tag ids={booking.stands} total={booking.total}><Line label="Standgebühr" cents={booking.stand} /><Line label="Müllkaution" cents={booking.deposit} /></Tag>
      <button class="primary" type="button" disabled={busy} onClick={onPay}>{busy ? "Einen Moment …" : "Demo-Zahlung bestätigen"}</button>
      <button class="link" type="button" disabled={busy} onClick={onCancel}>Abbrechen</button>
    </div></section>
  );
}

function Result({ booking, state, onRestart }) {
  const paid = booking.status === "paid";
  return (
    <section class="message" role="status"><div class="wrap narrow">
      <Flea happy={paid} />
      <h3>{paid ? `Geschafft, ${booking.name}!` : "Deine Zahlung wird noch geprüft."}</h3>
      <p>{!paid ? "Dein Stand bleibt so lange für dich reserviert. Bitte zahle nicht noch einmal. Sobald PayPal die Zahlung bestätigt, bekommst du eine E-Mail."
        : booking.mailed ? <>{names(booking.stands)} {booking.stands.length > 1 ? "sind" : "ist"} fest für dich gebucht. Die Bestätigung geht an <strong>{booking.email}</strong>.</>
        : <>{names(booking.stands)} {booking.stands.length > 1 ? "sind" : "ist"} fest für dich gebucht. Die Bestätigungsmail konnte gerade nicht verschickt werden. Mach dir am besten einen Screenshot von dieser Seite.</>}</p>
      <Tag ids={booking.stands} total={booking.total}>
        <div class="line"><span>Termin</span><span>{booking.date}</span></div>
        <div class="line"><span>Buchung</span><span>{booking.ref}</span></div>
        <Line label="Standgebühr" cents={booking.stand} /><Line label="Müllkaution" cents={booking.deposit} />
      </Tag>
      {booking.mode !== "live" && <p class="small">Das war eine Testbuchung. Es wurde kein echtes Geld abgebucht.</p>}
      {state.contact && <p class="small">Fragen zur Buchung? <Mail to={state.contact} /></p>}
      {paid && <button class="link" type="button" onClick={onRestart}>Weitere Buchung starten</button>}
    </div></section>
  );
}

function Choice({ label, value, options, onChange }) {
  return (
    <fieldset class="choice"><legend>{label}</legend><div>
      {options.map(([id, title, hint, tone]) => (
        <button type="button" key={id} class={`${tone || ""} ${value === id ? "on" : ""}`} aria-pressed={value === id} onClick={() => onChange(id)}><b>{title}</b>{hint && <span>{hint}</span>}</button>
      ))}
    </div></fieldset>
  );
}

function Booking({ state, setState, config, access, notice, setNotice, refresh }) {
  const [count, setCount] = useState(1);
  const [meters, setMeters] = useState("all");
  const [section, setSection] = useState(null);
  const [selected, setSelected] = useState([]);
  const [step, setStep] = useState("pick");
  const [form, setForm] = useState({ first_name: "", last_name: "", email: "", phone: "", street: "", postal_code: "", city: "Köln" });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const panel = useRef(null);
  const formHead = useRef(null);
  const { taken, prices } = state;

  const free = useMemo(() => stands.filter((s) => !taken[s.id]).sort((a, b) => a.id.localeCompare(b.id, "de", { numeric: true })), [taken]);
  const matching = (area, size = meters) => free.filter((s) => s.section === area && (size === "all" || String(s.meters) === size));
  const price = (id) => prices[byId[id].meters];
  const fee = selected.reduce((sum, id) => sum + price(id), 0);
  const deposit = prices.deposit * selected.length;
  const total = fee + deposit;
  const complete = selected.length === count;

  // Jemand anders war schneller
  useEffect(() => {
    const gone = selected.filter((id) => taken[id]);
    if (!gone.length || busy) return;
    setSelected(selected.filter((id) => !taken[id]));
    setStep("pick");
    setNotice(`${names(gone)} ${gone.length > 1 ? "sind" : "ist"} gerade vergeben worden. Such dir einfach einen anderen Platz aus.`);
  }, [taken]);

  const propose = (area, n, size, keep) => {
    const next = suggest(matching(area, size), n, keep);
    setSelected(next);
    setNotice(next.length < n ? (next.length ? "Hier ist nur noch ein passender Stand frei. Probier einen anderen Bereich oder eine andere Größe." : "Hier ist gerade kein passender Stand frei. Probier einen anderen Bereich oder eine andere Größe.") : "");
  };
  const pickArea = (area) => { setSection(area); setStep("pick"); propose(area, count, meters, area === section ? selected[0] : undefined); };
  const pickCount = (n) => { setCount(n); setStep("pick"); if (section) propose(section, n, meters, selected[0]); };
  const pickSize = (size) => { setMeters(size); setStep("pick"); if (section) propose(section, count, size, selected[0]); };
  const pickStand = (s) => {
    setNotice("");
    setStep("pick");
    if (s.section !== section) { setSection(s.section); setSelected([s.id]); return; }
    if (selected.includes(s.id)) setSelected(selected.filter((id) => id !== s.id));
    else setSelected(selected.length < count ? [...selected, s.id] : [...selected.slice(1), s.id]);
  };

  const toForm = () => { setError(""); setStep("form"); };
  useEffect(() => {
    if (step !== "form") return;
    formHead.current?.focus({ preventScroll: true });
    panel.current?.scrollIntoView({ block: "start", behavior: matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth" });
  }, [step]);

  const submit = async (e) => {
    e.preventDefault();
    if (busy) return;
    setBusy(true);
    setError("");
    const data = new FormData(e.currentTarget);
    try {
      const res = await api("reservations", {
        ...form, stands: selected, total, context: state.context, page: config.page, accepted: data.get("accepted") === "on",
        website: data.get("website") || "", previous: access.current || undefined,
      });
      access.current = { ref: res.ref, key: res.key };
      remember(access.current);
      location.assign(res.url);
    } catch (err) {
      setBusy(false);
      setError(err.message);
      if (err.code === "efb_taken") {
        const ids = selected;
        const next = await api("state").catch(() => null);
        if (next) {
          setState(next);
          setSelected(ids.filter((id) => !next.taken[id]));
        }
        setStep("pick");
        setNotice(err.message);
      } else if (["efb_closed", "efb_price", "efb_changed"].includes(err.code)) refresh().catch(() => {});
    }
  };

  const field = (name, label, props = {}) => (
    <label class="field"><span>{label}</span>
      <input name={name} value={form[name]} onInput={(e) => setForm({ ...form, [name]: e.currentTarget.value })} required maxLength={190} {...props} />
    </label>
  );
  const soldOut = !free.length;

  return (
    <>
      {notice && <div class="notice" role="status"><div class="wrap"><p>{notice}</p><button type="button" aria-label="Hinweis schließen" onClick={() => setNotice("")}>×</button></div></div>}
      <div class={`work ${step}`}>
        <div class="mapside">
          <div class="mapfix">
            <Map section={section} meters={meters} taken={taken} selected={selected} onArea={pickArea} onStand={pickStand} />
            <div class="legend">
              <span><i class="m3" />3 m, {shortEuro(prices[3])}</span><span><i class="m2" />2 m, {shortEuro(prices[2])}</span><span><i class="gone" />vergeben</span>
              {state.plan && <a href={state.plan} target="_blank" rel="noopener">Plan als PDF</a>}
            </div>
          </div>
        </div>

        <div class="panel" ref={panel}>
          {step === "pick" ? (
            <>
              <Choice label="Wie viele Stände?" value={count} onChange={pickCount} options={[[1, "1 Stand"], [2, "2 Stände"]]} />
              <Choice label="Wie groß?" value={meters} onChange={pickSize} options={[["all", "Egal"], ["2", "2 m", shortEuro(prices[2]), "m2"], ["3", "3 m", shortEuro(prices[3]), "m3"]]} />
              <fieldset class="areas"><legend>{soldOut ? "Alles ausgebucht" : "Welcher Bereich?"}</legend>
                {Object.entries(SECTIONS).map(([id, info]) => {
                  const left = matching(id).length;
                  return (
                    <button type="button" key={id} class={section === id ? "on" : ""} aria-pressed={section === id} disabled={!left} onClick={() => pickArea(id)}>
                      <i>{id}</i><span class="what"><b>{info.title}</b><span>{info.text}</span></span><span class="left">{left ? `${left} frei` : "voll"}</span>
                    </button>
                  );
                })}
              </fieldset>
              {section && matching(section).length > 0 && (
                <div class="pickers">
                  {Array.from({ length: count }, (_, i) => (
                    <label class="field" key={i}><span>{count === 1 ? "Dein Stand" : `${i + 1}. Stand`}</span>
                      <select value={selected[i] || ""} disabled={i > selected.length} onChange={(e) => { const next = [...selected]; next[i] = e.currentTarget.value; setSelected(next.filter(Boolean)); setNotice(""); }}>
                        <option value="">Bitte wählen</option>
                        {matching(section).concat(selected[i] && !matching(section).some((s) => s.id === selected[i]) ? [byId[selected[i]]] : []).filter((s) => s.id === selected[i] || !selected.includes(s.id)).map((s) => <option key={s.id} value={s.id}>{s.id}, {s.meters} m</option>)}
                      </select>
                    </label>
                  ))}
                </div>
              )}
              <div class="bar" aria-live="polite">
                {selected.length ? <p><strong>{names(selected)}</strong><span>{complete ? `${euro(total)} mit Kaution` : "Noch einen Stand auswählen"}</span></p>
                  : <p><span>{section ? "Tippe auf einen freien Stand." : "Wähle einen Bereich auf dem Plan."}</span></p>}
                <button class="primary" type="button" disabled={!complete} onClick={toForm}>Weiter</button>
              </div>
            </>
          ) : (
            <form onSubmit={submit}>
              <button class="link back" type="button" onClick={() => setStep("pick")}>← Stand ändern</button>
              <Tag ids={selected} total={total}>
                {selected.map((id) => <Line key={id} label={`Stand ${id}`} cents={price(id)} />)}
                {deposit > 0 && <Line label="Müllkaution" cents={deposit} />}
              </Tag>
              {deposit > 0 && <p class="small">Die Kaution bekommst du zurück, wenn du deinen Platz sauber hinterlässt.</p>}
              <h3 tabIndex={-1} ref={formHead}>Deine Daten</h3>
              <div class="pair">{field("first_name", "Vorname", { autocomplete: "given-name", maxLength: 100 })}{field("last_name", "Nachname", { autocomplete: "family-name", maxLength: 100 })}</div>
              {field("email", "E-Mail", { type: "email", autocomplete: "email", inputMode: "email" })}
              {field("phone", "Telefon (freiwillig)", { type: "tel", autocomplete: "tel", required: false, maxLength: 50 })}
              {field("street", "Straße und Hausnummer", { autocomplete: "street-address" })}
              <div class="pair zip">{field("postal_code", "PLZ", { autocomplete: "postal-code", inputMode: "numeric", maxLength: 12 })}{field("city", "Ort", { autocomplete: "address-level2", maxLength: 100 })}</div>
              <div class="trap" aria-hidden="true"><input name="website" tabIndex={-1} autocomplete="off" /></div>
              <label class="check"><input type="checkbox" name="accepted" required /><span>Ich akzeptiere die {state.rules ? <a href={state.rules} target="_blank" rel="noopener">Flohmarktsatzung</a> : "Flohmarktsatzung"}.</span></label>
              {error && <p class="error" role="alert">{error}</p>}
              <button class="primary" type="submit" disabled={busy || !complete}>{busy ? "Einen Moment …" : `Zahlungspflichtig buchen, ${euro(total)}`}</button>
              <p class="small">Weiter geht es mit PayPal. {selected.length > 1 ? "Deine Stände sind" : "Dein Stand ist"} dann 10 Minuten für dich reserviert.{state.privacy && <> Mehr zum <a href={state.privacy} target="_blank" rel="noopener">Datenschutz</a>.</>}</p>
            </form>
          )}
        </div>
      </div>
    </>
  );
}
