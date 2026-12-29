// Baut assets/booking.js und assets/booking.css. Mit --zip entsteht zusätzlich die Plugin-ZIP.
import { build } from "esbuild";
import "./rough.mjs";
import { copyFileSync, mkdirSync, rmSync } from "node:fs";
import { execFileSync } from "node:child_process";

const out = "ebertplatz-flohmarkt-booking";
await build({
  entryPoints: { booking: "src/main.jsx" },
  outdir: `${out}/assets`,
  bundle: true,
  minify: true,
  format: "iife",
  target: ["chrome100", "safari15.4", "firefox100"],
  jsx: "automatic",
  jsxImportSource: "preact",
});
await build({ entryPoints: { booking: "src/style.css" }, outdir: `${out}/assets`, bundle: true, minify: true, target: ["chrome105", "safari16", "firefox110"] });
mkdirSync(`${out}/assets/fonts`, { recursive: true });
const font = "node_modules/@fontsource-variable/work-sans";
copyFileSync(`${font}/files/work-sans-latin-wght-normal.woff2`, `${out}/assets/fonts/work-sans.woff2`);
copyFileSync(`${font}/LICENSE`, `${out}/assets/fonts/LICENSE.txt`);

if (process.argv.includes("--zip")) {
  mkdirSync("dist", { recursive: true });
  rmSync(`dist/${out}.zip`, { force: true });
  execFileSync("zip", ["-rqX", `dist/${out}.zip`, out]);
}
