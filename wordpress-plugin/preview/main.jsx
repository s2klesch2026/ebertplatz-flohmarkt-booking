import { render } from "preact";
import css from "../src/style.css";
import App from "../src/App.jsx";

const shadow = document.getElementById("app").attachShadow({ mode: "open" });
const root = Object.assign(document.createElement("div"), { className: "root" });
shadow.append(Object.assign(document.createElement("style"), { textContent: css }), root);
const start = () => render(<App config={{ page: 0 }} />, root);
// Statt der Weiterleitung zur Kasse: Oberfläche neu starten, sie findet die Reservierung selbst.
globalThis.efbPreviewNext = () => { render(null, root); start(); scrollTo(0, 0); };
start();
