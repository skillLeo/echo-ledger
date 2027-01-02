// The sign of the mouse at every place of every screen, without a mouse (scripts/pointerSweep.js): the app's pages in both looks, the
// call window in every moment of a call, the small windows; each menu, drop-down and dialog that a button opens is opened once; in light
// and dark, in English and right to left. The goal is an empty list.
//   node scripts/pointers.mjs                          every screen, light, English, Chromium
//   node scripts/pointers.mjs library,menu --dark      only screens whose name starts so, in dark
//   --set new|call|old   only the new look (src/v2/gallery/cases.mjs), the call window (madad-every-screen/looks.mjs) or the older screens
//   --opens  each thing that opens something is pressed once, and what opens is looked at too
//   --rtl  the pages from right to left   --webkit  in WebKit (the Mac's)   --part 2/4  the second quarter of the screens
//   --feel  instead: everything with the hand changes its look under the mouse, and its place is at least 24 x 24 points
//   --out <file>  the whole answer as JSON
import { createServer } from "vite";
import * as browsers from "playwright";
import { writeFile } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { CASES } from "../src/v2/gallery/cases.mjs";
import { endServed, PAGES } from "./madad-every-screen/looks.mjs";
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

const sets = after("--set")?.split(",") ?? ["new", "call", "old"];
const lang = has("--rtl") ? "ur" : "en";
const BIG = { width: 1440, height: 900 };
const old = [
  ...SCREENS.map(([name, screen, prepare, size]) => ({ name, prepare, size, url: `scripts/screens/index.html?screen=${screen.replace("&", `&theme=${theme}&`)}${screen.includes("&") ? "" : `&theme=${theme}`}` })),
  ...HARNESS.map(([name, query, prepare, size]) => ({ name: `old-${name}`, prepare, size, ready: "html[data-shot-ready]", url: `screenshots/harness.html?${query}&theme=${theme}` })),
].map((s) => ({ ...s, turn: has("--rtl") }));
const fresh = CASES.filter(([, , , langs]) => langs.includes(lang) || lang === "ur").map(([name, kind, path, langs, step]) => ({
  name: `new-${name}`, url: `${path}&theme=${theme}${kind === "gallery" && langs.includes(lang) ? `&lang=${lang}` : ""}`, turn: has("--rtl") && !(kind === "gallery" && langs.includes("ur")), size: { width: 1280, height: 800 },
  prepare: async (page) => { await page.waitForTimeout(kind === "gallery" ? 700 : 2200); await step?.(page, "en"); },
}));
// The call window gets a saved call; what a look opens is pressed as its own check does.
const call = Object.entries(PAGES).filter(([, spec]) => !spec.skip).flatMap(([name, spec]) => spec.looks.map((look) => ({
  name: `call-${name}-${look.name.replace(/\W+/g, "-")}`, size: look.sizes && !look.sizes.includes("1440") ? { width: 1024, height: 700 } : BIG, ready: spec.ready ?? "#root > *",
  address: async () => {
    const { query, given } = (await look.with?.(lang)) ?? {};
    return { url: `scripts/screens/${name}.html?${[look.query, query, `lang=${lang}`, `theme=${theme}`, `platform=${has("--webkit") ? "macos" : "windows"}`].filter(Boolean).join("&")}`, given };
  },
  prepare: async (page) => { await page.waitForTimeout(300); for (const what of look.open ?? []) await page.locator(what.replace(/^\?/, "")).first().click({ timeout: 1500 }).catch(() => undefined); },
})));
const wanted = [...(sets.includes("new") ? fresh : []), ...(sets.includes("call") ? call : []), ...(sets.includes("old") ? old : [])]
  .filter((s) => !only || only.some((o) => s.name.startsWith(o))).filter((_, i) => i % parts === part - 1);

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5230 + part, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await (has("--webkit") ? browsers.webkit : browsers.chromium).launch();
const answers = [];
const partly = [];
const queue = [...wanted];
/** Each thing that opens something, one of a kind, pressed once: what opens is looked at, then Esc closes it. */
async function opened(page, name) {
  const all = await page.evaluate(() => {
    const seen = new Set();
    return [...document.querySelectorAll("[aria-haspopup]:not([aria-haspopup=false]), [aria-expanded=false], summary, [role=combobox]")].flatMap((el, n) => {
      const r = el.getBoundingClientRect();
      const kind = `${el.tagName}.${String(el.className).split(" ")[0]}.${(el.getAttribute("aria-label") ?? el.textContent).replace(/\d+/g, "").slice(0, 24)}`;
      if (seen.has(kind) || r.width < 2 || r.height < 2 || el.matches(":disabled,[aria-disabled=true]") || r.top < 0 || r.top > innerHeight || r.left < 0 || r.left > innerWidth) return [];
      seen.add(kind);
      el.setAttribute("data-opens-n", String(n));
      return [{ n, kind }];
    });
  });
  const out = [];
  for (const { n, kind } of all.slice(0, 24)) {
    const before = await page.evaluate(() => document.querySelectorAll("[role=menu],[role=listbox],[role=dialog],[role=alertdialog],[open]").length);
    if (!(await page.locator(`[data-opens-n="${n}"]`).click({ timeout: 1200 }).then(() => true, () => false))) continue;
    await page.waitForTimeout(200);
    const now = await page.evaluate(() => document.querySelectorAll("[role=menu],[role=listbox],[role=dialog],[role=alertdialog],[open]").length);
    if (now > before) out.push({ name: `${name} > ${kind.split(".").pop()}`, ...(await page.evaluate(pointerSweep, 8)) });
    await page.keyboard.press("Escape");
    await page.waitForTimeout(80);
  }
  return out;
}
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
      const { url = s.url, given } = (await s.address?.()) ?? {};
      if (given) await page.addInitScript((all) => Object.assign(window, all), given);
      await page.goto(base + url);
      if (s.ready) await page.waitForSelector(s.ready);
      // A screen that can't be opened as its picture wants it is looked at as far as it came, and named at the end.
      const not = await s.prepare(page).then(() => null, (e) => String(e.message).split("\n")[0]);
      if (not) partly.push(`${s.name}: ${not}`);
      if (s.turn) await page.evaluate(() => { document.documentElement.dir = "rtl"; });
      await page.waitForTimeout(250);
      if (has("--feel")) answers.push({ name: s.name, ...(await feel(page)) });
      else answers.push({ name: s.name, ...(await page.evaluate(pointerSweep)) });
      if (has("--opens") && !has("--feel")) answers.push(...(await opened(page, s.name)));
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
  await endServed?.();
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
