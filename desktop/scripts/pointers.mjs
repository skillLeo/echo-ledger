// The sign of the mouse at every place of every screen, without a mouse (scripts/pointerSweep.js), on the sample screens of
// screenshots.mjs: each page, menu and dialog there, in light and dark, in English and right to left. The goal is an empty list.
//   node scripts/pointers.mjs                          every screen, light, English, Chromium
//   node scripts/pointers.mjs library,menu --dark      only screens whose name starts so, in dark
//   --rtl  the pages from right to left   --webkit  in WebKit (the Mac's)   --part 2/4  the second quarter of the screens
//   --feel  instead: everything with the hand changes its look under the mouse, and its place is at least 24 x 24 points
//   --out <file>  the whole answer as JSON
import { createServer } from "vite";
import * as browsers from "playwright";
import { writeFile } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { SCREENS, HARNESS } from "./screenshots.mjs";
import { pointerSweep } from "./pointerSweep.js";
import { looks, pressable } from "./pointerFeel.js";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const args = process.argv.slice(2);
const has = (name) => args.includes(name);
const after = (name) => (has(name) ? args[args.indexOf(name) + 1] : null);
const only = args[0] && !args[0].startsWith("--") ? args[0].split(",") : null;
const theme = has("--dark") ? "dark" : "light";
const [part, parts] = (after("--part") ?? "1/1").split("/").map(Number);
const workers = Number(after("--workers") ?? 3);

const wanted = [
  ...SCREENS.map(([name, screen, prepare, size]) => ({ name, prepare, size, url: `scripts/screens/index.html?screen=${screen.replace("&", `&theme=${theme}&`)}${screen.includes("&") ? "" : `&theme=${theme}`}` })),
  ...HARNESS.map(([name, query, prepare, size]) => ({ name: `old-${name}`, prepare, size, harness: true, url: `screenshots/harness.html?${query}&theme=${theme}` })),
].filter((s) => !only || only.some((o) => s.name.startsWith(o))).filter((_, i) => i % parts === part - 1);

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5230 + part, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await (has("--webkit") ? browsers.webkit : browsers.chromium).launch();
const answers = [];
const partly = [];
const queue = [...wanted];
/** One of each kind: how it looks with the mouse away and on it. */
async function feel(page) {
  const wrong = [];
  const things = await page.evaluate(pressable);
  for (const t of things) {
    await page.mouse.move(1, 1);
    const before = await page.evaluate(looks, [t.x, t.y]);
    await page.mouse.move(t.x, t.y);
    await page.waitForTimeout(30);
    if (before === (await page.evaluate(looks, [t.x, t.y]))) wrong.push([`no soft colour: ${t.key} "${t.words}"`, [t.x, t.y]]);
    if (t.w < 24 || t.h < 24) wrong.push([`small place ${t.w} x ${t.h}: ${t.key} "${t.words}"`, [t.x, t.y]]);
  }
  await page.mouse.move(1, 1);
  return { places: things.length, wrongPlaces: wrong.length, wrong };
}
async function work() {
  for (let s = queue.shift(); s; s = queue.shift()) {
    const scale = s.size?.scale ?? 1;
    const size = s.size ? { width: Math.round(s.size.width / scale), height: Math.round(s.size.height / scale) } : { width: 1440, height: 900 };
    const page = await browser.newPage({ viewport: size, colorScheme: theme, reducedMotion: "reduce" });
    page.setDefaultTimeout(20_000);
    try {
      await page.goto(base + s.url);
      if (s.harness) await page.waitForSelector("html[data-shot-ready]");
      // A screen that can't be opened as its picture wants it is looked at as far as it came, and named at the end.
      const not = await s.prepare(page).then(() => null, (e) => String(e.message).split("\n")[0]);
      if (not) partly.push(`${s.name}: ${not}`);
      if (has("--rtl")) await page.evaluate(() => { document.documentElement.dir = "rtl"; });
      await page.waitForTimeout(250);
      if (has("--feel")) answers.push({ name: s.name, ...(await feel(page)) });
      else answers.push({ name: s.name, ...(await page.evaluate(pointerSweep)) });
    } catch (e) {
      answers.push({ name: s.name, error: String(e.message).split("\n")[0] });
    }
    await page.close();
  }
}
try {
  await Promise.all(Array.from({ length: workers }, work));
} finally {
  await browser.close();
  await server.close();
}
answers.sort((a, b) => a.name.localeCompare(b.name));
const sum = (key) => answers.reduce((n, a) => n + (a[key] ?? 0), 0);
const kinds = new Map();
for (const a of answers) for (const [what] of a.wrong ?? []) kinds.set(what, [...(kinds.get(what) ?? []), a.name]);
for (const p of partly) console.log(`opened only in part, looked at as it was: ${p}`);
for (const a of answers) if (a.error) console.log(`${a.name}: not looked at, ${a.error}`);
for (const [what, where] of [...kinds].sort((a, b) => b[1].length - a[1].length)) console.log(`${what}   (${where.length}: ${where.slice(0, 3).join(", ")}${where.length > 3 ? " …" : ""})`);
console.log(`${answers.length - answers.filter((a) => a.error).length} of ${wanted.length} screens, ${sum("places")} places looked at, ${sum("wrongPlaces")} places wrong, ${kinds.size} different things wrong`);
if (after("--out")) await writeFile(after("--out"), JSON.stringify(answers, null, 1));
process.exitCode = kinds.size || answers.some((a) => a.error) ? 1 : 0;
