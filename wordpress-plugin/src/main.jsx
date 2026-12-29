import { render } from "preact";
import { setBase } from "./api.js";
import App from "./App.jsx";

function mount(host) {
  if (host.shadowRoot) return;
  const config = JSON.parse(host.dataset.config);
  setBase(config.api);

  // Volle Fensterbreite, egal wie schmal die Textspalte des Themes ist.
  if (config.wide) {
    const spread = () => {
      // "important", weil Block-Themes ihre Ränder selbst mit !important setzen.
      const set = (name, value) => host.style.setProperty(name, value, "important");
      set("max-width", "none");
      set("margin-right", "0");
      set("margin-left", "0");
      set("width", `${document.documentElement.clientWidth}px`);
      set("margin-left", `${-host.getBoundingClientRect().left}px`);
    };
    spread();
    addEventListener("resize", spread);
  }

  // Shadow DOM: Theme und Plugin können sich gegenseitig nicht verstellen.
  const shadow = host.attachShadow({ mode: "open" });
  const css = Object.assign(document.createElement("link"), { rel: "stylesheet", href: config.css });
  const root = Object.assign(document.createElement("div"), { className: "root" });
  const start = () => { render(<App config={config} />, root); host.style.minHeight = ""; };
  css.onload = start;
  css.onerror = start;
  shadow.append(css, root);
}

document.querySelectorAll(".efb-booking").forEach(mount);
