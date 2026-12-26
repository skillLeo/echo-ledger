// One run over every Madad screen (MC-14a): right to left, big letters, contrast, keyboard. It finds the pages by itself
// (scripts/screens/madad*.html), opens each look of them (madad-every-screen/looks.mjs) in English, Arabic and Urdu, dark and light, in three
// widths and with letters at 100, 150 and 200%, in the Windows engine (Chromium) and the Mac engine (WebKit), and writes one list, list.md,
// with a small picture for each mistake and whose folder it is.
//   sh ~/EchoLedgerTeam/team-kit/heavy.sh node scripts/madadEveryScreen.mjs <outdir>
//     [--only=page,page:look]  as madadFrame or "madadFrame:a doubt, not heard"   [--quick]  one theme, one engine, the sizes 1440 and 418 at 100%
//     [--langs=en,ar,ur] [--themes=dark,light] [--engines=chromium,webkit] [--jobs=3]
//     [--built=<folder>]  the built pages are kept there and used again
//     [--pictures]  measures nothing: a picture of every look in its widest and narrowest window, the three languages side by side in
//                   <outdir>/index.html, for the eyes of a person and for the readers of each language
//     [--zooms=1,2]  with --pictures: how much bigger the letters are; 2 is a window with every letter twice as big
// What is measured where: the places of all letters and boxes in every size (dark); colours in light and dark; fonts, signs, movement and the
// screen reader's text once for each language; the keyboard in the widest and the narrowest window. Its own proof: madadEveryScreen.test.mjs.
import { build, preview } from "vite";
import { chromium, webkit } from "playwright";
import { existsSync, rmSync } from "node:fs";
import { mkdir, mkdtemp, readdir, rm } from "node:fs/promises";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { endServed, NARROWEST, PAGES, SIZES, standIns, zoomsOf } from "./madad-every-screen/looks.mjs";
import { fit, measureColours, measureKeys, measureLooks, measurePlaces, measureRules, prepare, settle } from "./madad-every-screen/measure.mjs";
import { book, Findings, write } from "./madad-every-screen/report.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2];
if (!out || out.startsWith("--")) throw new Error("give an output folder");
const arg = (name, dflt) => (process.argv.find((a) => a.startsWith(`--${name}=`))?.slice(name.length + 3) ?? dflt).split(/,(?! )/).filter(Boolean);
const quick = process.argv.includes("--quick");
const draw = process.argv.includes("--pictures");
const only = arg("only", "").map((one) => one.split(":"));
const [kept] = arg("built", "");
const langs = arg("langs", "en,ar,ur");
const themes = arg("themes", quick || draw ? "dark" : "dark,light");
const engines = arg("engines", quick || draw ? "chromium" : "chromium,webkit");
const drawnZooms = arg("zooms", "1").map(Number);
await mkdir(out, { recursive: true });

const screens = join(desktop, "scripts/screens");
const found = (await readdir(screens)).filter((name) => /^madad.*\.html$/.test(name)).map((name) => name.slice(0, -5)).filter((name) => !PAGES[name]?.skip);
const pages = found.filter((name) => only.length === 0 || only.some(([page]) => page === name));
if (pages.length === 0) throw new Error(`no such page; there are: ${found.join(", ")}`);
const notes = found.filter((name) => !PAGES[name]).map((name) => `${name} has no looks in madad-every-screen/looks.mjs yet: only its first look was measured.`);

// Built once and for development: only then a word without its place and React's own warnings are errors.
process.env.NODE_ENV = "development";
const built = kept ?? (await mkdtemp(join(tmpdir(), "madad-every-")));
if (!pages.every((name) => existsSync(join(built, `scripts/screens/${name}.html`)))) await build({
  root: desktop, base: "./", mode: "development", logLevel: "error",
  build: { outDir: built, emptyOutDir: true, minify: false, target: "es2022", reportCompressedSize: false, rollupOptions: { input: Object.fromEntries(pages.map((name) => [name, join(screens, `${name}.html`)])) } },
});
// Stopped in the middle, it leaves no built pages behind.
if (!kept) for (const signal of ["SIGINT", "SIGTERM"]) process.once(signal, () => { rmSync(built, { recursive: true, force: true }); process.exit(130); });
const server = await preview({ root: desktop, base: "/", logLevel: "error", build: { outDir: built }, preview: { port: 5261, strictPort: false } });
const base = server.resolvedUrls.local[0];

const findings = new Findings();
const drawn = [];
const notOurs = Object.fromEntries(await Promise.all(pages.map(async (name) => [name, await standIns(name)])));
let looks = 0;
let pictures = 0;
const started = performance.now();

/** Each finding is kept once; its picture is cut out of the page while it stands there. */
async function keep(page, name, look, all, seenIn) {
  for (const finding of all) {
    if (notOurs[name].has(finding.who)) continue;
    const one = findings.add(name, look, finding, seenIn);
    if (!one || !one.at) continue;
    const view = await page.evaluate(() => ({ width: Math.max(innerWidth, document.scrollingElement.scrollWidth), height: Math.max(innerHeight, document.scrollingElement.scrollHeight) }));
    const [x, y, w, h] = one.at;
    // Wholly outside the page there is nothing to show.
    if (x >= view.width || y >= view.height || x + w <= 0 || y + h <= 0) continue;
    // With what stands around it, or nobody finds the place again.
    const left = Math.max(0, Math.min(x - 72, view.width - 240));
    const top = Math.max(0, Math.min(y - 56, view.height - 140));
    const clip = { x: left, y: top, width: Math.max(240, Math.min(w + 144, 720, view.width - left)), height: Math.max(140, Math.min(h + 112, 320, view.height - top)) };
    one.picture = `${String(++pictures).padStart(3, "0")}.png`;
    await page.screenshot({ path: join(out, one.picture), clip, fullPage: true }).catch(() => { one.picture = undefined; });
  }
}

async function measure(browser, engine, name, look, lang, theme) {
  const spec = PAGES[name] ?? { looks: [] };
  const whole = look.whole ?? spec.whole ?? false;
  const { query: more, given } = (await look.with?.(lang)) ?? {};
  const query = [look.query, more, `lang=${lang}`, `theme=${theme}`, `platform=${engine === "webkit" ? "macos" : "windows"}`].filter(Boolean).join("&");
  const sizes = SIZES.filter((size) => (look.sizes ?? SIZES.map((s) => s.name)).includes(size.name)).filter((size, n, all) => !quick || n === 0 || n === all.length - 1).map((size) => ({ ...size, width: look.widths?.[size.name] ?? size.width }));
  const widest = sizes[0];
  const narrowest = sizes[sizes.length - 1];
  const colours = theme !== themes[0];
  let page;
  let errors = [];
  const unanswered = new Set();
  const open = async (size, zoom = 1) => {
    await page?.close();
    page = await browser.newPage({ viewport: { width: Math.max(NARROWEST, Math.round(size.width / zoom)), height: Math.round(size.height / zoom) }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: draw ? 2 : 1 });
    errors = [];
    page.on("pageerror", (e) => errors.push(e.message));
    page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
    if (given) await page.addInitScript((all) => Object.assign(window, all), given);
    await page.goto(`${base}scripts/screens/${name}.html?${query}`);
    await page.waitForSelector(spec.ready ?? "#root > *", { timeout: 30_000 });
    // A place that the trial page gives a width of its own takes the window's here, as it does in the frame.
    if (look.free) await page.addStyleTag({ content: `${look.free} { inline-size: auto !important; }` });
    await prepare(page);
    for (const what of look.open ?? []) await page.locator(what.replace(/^\?/, "")).first().click({ timeout: 1500 }).catch(() => { if (!what.startsWith("?")) unanswered.add(`could not be pressed in this look: ${what}`); });
    if (look.open) await settle(page);
  };
  const tell = (all, size, zoom = 1) => keep(page, name, look.name, all, `${lang} ${size.name}${zoom > 1 ? ` at ${zoom * 100}%` : ""} ${theme}${engine === "webkit" ? " Mac" : ""}`);
  const tellColours = async (size) => {
    const { found: pale, unmeasured } = await measureColours(page);
    await tell(pale, size);
    for (const text of unmeasured) findings.leftOut(name, text);
  };
  try {
    if (draw) {
      for (const size of new Set([widest, narrowest])) for (const zoom of drawnZooms.filter((one) => look.zooms?.includes(one) ?? true)) {
        await open(size, zoom);
        await settle(page);
        const named = zoom === 1 ? size.name : `${size.name}-${zoom * 100}`;
        const file = `${[name, look.name.replace(/\W+/g, "-"), named, theme, lang].join("_")}.png`;
        await page.screenshot({ path: join(out, file) });
        drawn.push({ page: name, look: look.name, size: size.name, zoom, theme, lang, file });
      }
      return;
    }
    // A pop-up is opened again for each window: it may open from another button there.
    for (const size of sizes) {
      if (size === widest || look.open) await open(size);
      if (colours) {
        if (size !== widest && size !== narrowest) continue;
        await fit(page, { width: size.width, height: size.height, whole });
        await tellColours(size);
        looks++;
        continue;
      }
      for (const zoom of zoomsOf(look, { quick, engine, middle: size === sizes[Math.min(1, sizes.length - 1)] })) {
        await fit(page, { width: Math.max(NARROWEST, Math.round(size.width / zoom)), height: Math.round(size.height / zoom), whole });
        const { found: places, shortened } = await measurePlaces(page, { whole });
        await tell(places, size, zoom);
        for (const text of shortened) findings.short(name, text);
        looks++;
      }
    }
    if (!colours) {
      if (sizes.length > 1 || look.open) await open(widest);
      await fit(page, { width: widest.width, height: widest.height, whole });
      await tell(await measureLooks(page, { lang, engine, parts: look.parts ?? spec.parts, app: spec.app }), widest);
      if (engine === "chromium") {
        await tellColours(widest);
        await tell(await measureRules(page, { whole }), widest);
        if (lang !== "ar") {
          // The keyboard moves a page that is higher than its window, so here the window has its own height again.
          await fit(page, { width: widest.width, height: widest.height, whole: true });
          await tell(await measureKeys(page), widest);
          if (narrowest !== widest) { await open(narrowest); await tell(await measureKeys(page), narrowest); }
        }
      }
    }
    await tell([...errors.map((what) => ({ what: `an error of the page: ${what.slice(0, 200)}` })), ...[...unanswered].map((what) => ({ what }))], widest);
  } catch (e) {
    await tell([{ what: `could not be measured: ${e.message.split("\n")[0]}` }], widest);
  } finally {
    await page?.close();
  }
}

/** All looks of one engine, a few pages at a time. */
async function run(engine) {
  const browser = await (engine === "webkit" ? webkit : chromium).launch();
  const waiting = pages.flatMap((name) => (PAGES[name]?.looks ?? [{ name: "first look", query: "" }])
    .filter((look) => only.length === 0 || only.some(([page, one]) => page === name && (!one || one === look.name)))
    // The Mac engine draws the same colours: there only the places are measured, in the first theme.
    .flatMap((look) => langs.flatMap((lang) => (engine === "webkit" ? themes.slice(0, 1) : themes).map((theme) => [name, look, lang, theme]))));
  const worker = async () => { for (let next = waiting.shift(); next; next = waiting.shift()) await measure(browser, engine, ...next); };
  try {
    await Promise.all(Array.from({ length: Number(arg("jobs", "3")[0]) }, worker));
  } finally {
    await browser.close();
  }
}

try {
  await Promise.all(engines.map(run));
} finally {
  await server.close();
  await endServed();
  if (!kept) await rm(built, { recursive: true, force: true });
}
if (draw) {
  await book(out, drawn, langs, found);
  for (const { page, what, first } of findings.all) console.log(`  ${page} · ${what} (${first})`);
  console.log(`\n${drawn.length} pictures: ${join(out, "index.html")}`);
  process.exit(findings.all.length > 0 ? 1 : 0);
}
const all = await write(out, findings, { looks, seconds: (performance.now() - started) / 1000, notes });
for (const owner of new Set(all.map((one) => one.owner[1]))) {
  console.log(`\n${owner}`);
  for (const one of all.filter((o) => o.owner[1] === owner)) console.log(`  ${one.page} · ${one.what} (${one.first}, ${[...one.looks.values()].flat().length} looks)`);
}
console.log(`\n${looks} looks in ${Math.round((performance.now() - started) / 1000)} s, ${all.length} different mistakes: ${join(out, "list.md")}`);
process.exitCode = all.length > 0 ? 1 : 0;
