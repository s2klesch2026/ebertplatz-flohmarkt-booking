// Baut dist/flohmarkt-vorschau.html: eine einzelne Datei zum Anklicken, ohne WordPress und ohne Internet.
import { build } from "esbuild";
import { mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { resolve } from "node:path";

const minCss = (await build({ entryPoints: ["src/style.css"], bundle: true, minify: true, write: false, target: ["chrome105", "safari16", "firefox110"] })).outputFiles[0].text;
const { outputFiles } = await build({
  entryPoints: ["preview/main.jsx"], bundle: true, minify: true, write: false, format: "iife", target: ["chrome105", "safari16", "firefox110"], jsx: "automatic", jsxImportSource: "preact",
  plugins: [{
    name: "vorschau",
    setup(b) {
      b.onResolve({ filter: /^\.\/api\.js$/ }, () => ({ path: resolve("preview/api.js") }));
      b.onLoad({ filter: /src\/style\.css$/ }, () => ({ contents: minCss, loader: "text" }));
      b.onLoad({ filter: /src\/App\.jsx$/ }, ({ path }) => {
        const source = readFileSync(path, "utf8");
        const contents = source.replace("location.assign(res.url)", "globalThis.efbPreviewNext()");
        if (contents === source) throw new Error("Weiterleitung in App.jsx nicht gefunden");
        return { contents, loader: "jsx" };
      });
    },
  }],
});
const font = readFileSync("ebertplatz-flohmarkt-booking/assets/fonts/work-sans.woff2").toString("base64");
mkdirSync("dist", { recursive: true });
writeFileSync("dist/flohmarkt-vorschau.html", `<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Vorschau: Standbuchung Flohmarkt am Ebertplatz</title>
<style>
@font-face{font-family:"Work Sans Efb";font-weight:100 900;src:url(data:font/woff2;base64,${font}) format("woff2")}
body{margin:0;background:#fff}
.info{margin:0;padding:8px 16px;background:#16211b;color:#fff;font:400 14px/1.4 "Work Sans Efb",system-ui,sans-serif}
</style>
</head>
<body>
<p class="info">Vorschau zum Ausprobieren. Termin und Belegung sind Beispiele, es wird nichts gesendet, gebucht oder gespeichert.</p>
<div id="app"></div>
<script>${outputFiles[0].text.replaceAll("</script", "<\\/script")}</script>
</body>
</html>
`);
