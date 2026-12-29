let base = "";
export const setBase = (url) => { base = url; };

/** Hängt richtig an, auch wenn WordPress ohne schöne Permalinks läuft (?rest_route=…). */
export async function api(path, body) {
  let res;
  try {
    res = await fetch(`${base}/${path}`, {
      method: body ? "POST" : "GET",
      cache: "no-store",
      credentials: "omit",
      headers: body ? { "Content-Type": "application/json" } : {},
      body: body ? JSON.stringify(body) : undefined,
    });
  } catch {
    throw new Error("Keine Verbindung. Bitte prüfe dein Internet und versuch es noch einmal.");
  }
  const json = await res.json().catch(() => null);
  if (!res.ok || !json) {
    const error = new Error(json?.message || "Das hat gerade nicht geklappt. Bitte versuch es noch einmal.");
    error.code = json?.code;
    throw error;
  }
  return json;
}

const KEY = "efb-booking";
export const remember = (value) => { try { value ? sessionStorage.setItem(KEY, JSON.stringify(value)) : sessionStorage.removeItem(KEY); } catch { /* privater Modus */ } };
export const recall = () => { try { return JSON.parse(sessionStorage.getItem(KEY)); } catch { return null; } };
