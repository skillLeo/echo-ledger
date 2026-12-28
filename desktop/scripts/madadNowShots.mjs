// Pictures and measures of "What now?" when a call ends (flag md_page): the real page of the call window (scripts/screens/madadLive.html)
// with a pretend call from its first message to its end, in the Mac engine (WebKit) and the Windows engine (Chromium, as WebView2). For every
// picture: how long after the end the first facts stood there, page errors, a page that scrolls, words that are cut, buttons that lie on each
// other or are too small to press. With --axe, axe-core looks at each picture too.
//   node scripts/madadNowShots.mjs <outdir> [--only=name,name*] [--engines=chromium,webkit] [--langs=en,ar,ur] [--themes=dark,light] [--axe]
import { mkdir, mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { chromium, webkit } from "playwright";
import { build, preview } from "vite";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2];
if (!out || out.startsWith("--")) throw new Error("give an output folder");
const arg = (name, dflt) => (process.argv.find((a) => a.startsWith(`--${name}=`))?.split("=")[1] ?? dflt).split(",").filter(Boolean);
const only = arg("only", "");
const wanted = (name) => only.length === 0 || only.some((o) => (o.endsWith("*") ? name.startsWith(o.slice(0, -1)) : o === name));
const axe = process.argv.includes("--axe");
await mkdir(out, { recursive: true });

/** The same call, in which nothing was agreed, or where only our user heard the yes. */
const deals = (change) => (message) => (message.type === "agreed.changed" ? { ...message, data: change(message.data) } : message);
const NOTHING = deals(() => ({ state: "none", items: [] }));
const BY_YOU = deals((data) => ({ ...data, items: data.items.map((item) => (item.deal ? { ...item, deal: { ...item.deal, proof: [...item.deal.proof, { kind: "user", text: "", at: "2026-12-22T11:09:00+03:00", said_by: "them" }] } } : item)) }));
/** name, query, the window's size, how many times bigger its text is, what to press before the picture. `asks`: whether the question stands there. */
const SHOTS = [
  { name: "nothing-agreed", query: "page=transcribe&around=picked", size: [1440, 900], asks: true, call: NOTHING, never: /5,000|SAR|ريال|ریال/ },
  { name: "nothing-agreed-read", query: "page=transcribe&around=picked,read", size: [1440, 900], asks: true, call: NOTHING, never: /5,000/ },
  { name: "nothing-agreed-side", query: "page=transcribe&around=picked&side=1", size: [418, 860], asks: true, call: NOTHING, never: /5,000|SAR|ريال|ریال/ },
  { name: "you-heard-the-yes", query: "page=transcribe&around=picked", size: [1440, 900], asks: true, call: BY_YOU },
  { name: "at-the-end", query: "page=transcribe&around=picked", size: [1440, 900], asks: true },
  { name: "read", query: "page=transcribe&around=picked,read", size: [1440, 900], asks: true },
  { name: "change", query: "page=transcribe&around=picked,read", size: [1440, 900], asks: true, press: ".mdn-link" },
  { name: "read-1024", query: "page=transcribe&around=picked,read", size: [1024, 700], asks: true },
  { name: "read-700", query: "page=transcribe&around=picked,read", size: [700, 800], asks: true },
  { name: "read-side", query: "page=transcribe&around=picked,read&side=1", size: [418, 860], asks: true },
  { name: "read-1024-at-200", query: "page=transcribe&around=picked,read", size: [1024, 700], zoom: 2, asks: true },
  { name: "old-question-first", query: "page=asked&around=picked", size: [1440, 900], asks: false },
  { name: "old-question-side", query: "page=asked&around=picked&side=1", size: [418, 860], asks: false },
  { name: "kept", query: "page=transcribe&around=picked,read", size: [1440, 900], asks: true, press: ".mdn-way--small >> nth=1" },
  { name: "switch-off", query: "around=picked,read", size: [1440, 900], asks: null },
];

/** Runs in the page. */
function measure() {
  const problems = [];
  const root = document.scrollingElement;
  if (root.scrollWidth > root.clientWidth || root.scrollHeight > root.clientHeight) problems.push("the page scrolls");
  const says = (el) => (el.getAttribute("aria-label") ?? el.textContent).trim().slice(0, 40);
  for (const el of document.querySelectorAll(":is(.mdn-question, .mdn-heard), :is(.mdn-question, .mdn-heard) *")) {
    if (getComputedStyle(el).position === "absolute" || el.closest("svg, .mdf-only-heard, .mdf-tip")) continue;
    if (el.scrollWidth > el.clientWidth + 1 && el.clientWidth > 0 && getComputedStyle(el).display !== "inline") problems.push(`wider than its place: ${el.className || el.tagName} "${says(el)}"`);
  }
  const [tile, mark] = [".mdn-way--big[data-best] .mdn-tile", ".mdn-way--big[data-best] .mdn-best"].map((of) => document.querySelector(of)).map((el) => el && getComputedStyle(el).color);
  if (tile !== mark) problems.push(`the sign on the marked card is ${tile}, not ${mark}`);
  const buttons = [...document.querySelectorAll(":is(.mdn-question, .mdn-heard) button")].map((el) => [el, el.getBoundingClientRect()]).filter(([, b]) => b.width > 0);
  for (const [el, b] of buttons) if (b.width < 24 || b.height < 24) problems.push(`too small: "${says(el)}" ${Math.round(b.width)} x ${Math.round(b.height)}`);
  for (const [one, a] of buttons) for (const [two, b] of buttons) if (one !== two && !one.contains(two) && !two.contains(one) && Math.min(a.right, b.right) - Math.max(a.left, b.left) > 1 && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 1) problems.push(`"${says(one)}" lies on "${says(two)}"`);
  return problems;
}

process.env.NODE_ENV = "development";
const built = await mkdtemp(join(tmpdir(), "madad-now-"));
const PAGE = "scripts/screens/madadLive.html";
await build({ root: desktop, base: "./", mode: "development", logLevel: "error", build: { outDir: built, emptyOutDir: true, minify: false, target: "es2022", reportCompressedSize: false, rollupOptions: { input: join(desktop, PAGE) } } });
const server = await preview({ root: desktop, base: "/", logLevel: "error", build: { outDir: built }, preview: { port: 5256, strictPort: false } });
const stories = Object.fromEntries(await Promise.all(["en", "ar", "ur"].map(async (lang) => [lang, (await readFile(join(desktop, `../tools/madad-pretend-call/calls/story-${lang}.jsonl`), "utf8")).split("\n").filter(Boolean).map((text) => JSON.parse(text)).filter(({ type }) => type !== undefined)])));
const { words } = JSON.parse(await readFile(join(desktop, "../tokens/words/now.json"), "utf8"));
const table = [];

async function shot(browser, engine, theme, lang, { name, query, size: [width, height], zoom = 1, asks, press, call = (message) => message, never }) {
  const file = `${name}-${lang}-${theme}-${engine === "webkit" ? "mac" : "windows"}.png`;
  const page = await browser.newPage({ viewport: { width: width / zoom, height: height / zoom }, deviceScaleFactor: zoom * (engine === "webkit" ? 2 : 1.5), colorScheme: theme, reducedMotion: "reduce" });
  const wrong = [];
  page.on("pageerror", (e) => wrong.push(e.message));
  page.on("console", (m) => m.type() === "error" && wrong.push(m.text()));
  let ms = null;
  try {
    const story = stories[lang].map(call);
    const end = story.find(({ type, data }) => type === "call.state" && ["after", "ended"].includes(data.state));
    await page.addInitScript((given) => { window.__story = given; }, story);
    await page.goto(`${server.resolvedUrls.local[0]}${PAGE}?core=hand&lang=${lang}&platform=${engine === "webkit" ? "macos" : "windows"}&${query}`);
    await page.waitForFunction(() => window.madadLive !== undefined, undefined, { timeout: 30_000 });
    await page.waitForFunction((at) => { window.madadTo(at); return document.querySelector(".mdw-line") !== null; }, end.at_ms - 1, { timeout: 30_000, polling: 250 });
    if (await page.locator(".mdn").count()) wrong.push("it stands there before the call is over");
    ms = await page.evaluate((ends) => new Promise((done) => {
      const from = performance.now();
      const look = () => (document.querySelector(ends.asks === null ? ".mdp--after" : ends.asks ? ".mdn-question" : ".mdn-heard") || performance.now() - from > 5000 ? done(Math.round(performance.now() - from)) : requestAnimationFrame(look));
      window.madadTo(ends.at);
      look();
    }), { at: story.at(-1).at_ms, asks });
    if (ms > 1000) wrong.push(`the first facts came after ${ms} ms`);
    await page.waitForTimeout(400);
    if (press) { await page.locator(press).click(); await page.waitForTimeout(200); }
    const stands = await page.locator(".mdn-question").count();
    if (!press && stands !== (asks ? 1 : 0)) wrong.push(asks ? "the question is not there" : "there is a question");
    const speaks = await page.evaluate(() => [document.documentElement.lang, document.querySelector(".mdn-title")?.textContent]);
    if (speaks[0] !== lang || (speaks[1] && speaks[1] !== words.title[lang])) wrong.push(`it speaks "${speaks.join(": ")}", not ${lang}`);
    const seen = never && (await page.evaluate(() => document.querySelector(".mdn").textContent)).match(never);
    if (seen) wrong.push(`"${seen[0]}" stands there, and nobody agreed on it`);
    if (asks === null && (await page.locator(".mdn").count())) wrong.push("something of it stands there with the switch off");
    await page.evaluate(() => document.fonts.ready);
    wrong.push(...(await page.evaluate(measure)));
    if (axe && engine === "chromium") {
      await page.addScriptTag({ path: join(desktop, "node_modules/axe-core/axe.min.js") });
      wrong.push(...(await page.evaluate(async () => (await window.axe.run(document.querySelector(".mdn-question, .mdn-heard") ?? document, { runOnly: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa", "best-practice"] })).violations.map((v) => `${v.impact} ${v.id}: ${v.nodes.slice(0, 3).map((n) => n.target.join(" ")).join(" | ")}`))));
    }
    await page.screenshot({ path: join(out, file) });
  } catch (error) {
    wrong.push(String(error.message ?? error).split("\n")[0]);
  } finally {
    await page.close();
  }
  table.push({ picture: file, ms, wrong });
}

try {
  await Promise.all(arg("engines", "chromium,webkit").map(async (engine) => {
    const browser = await { chromium, webkit }[engine].launch();
    try {
      const all = SHOTS.filter(({ name }) => wanted(name)).flatMap((one) => arg("langs", "en,ar,ur").flatMap((lang) => arg("themes", "dark,light").map((theme) => [theme, lang, one])));
      // Three pages at once: more would only wait for each other.
      const next = async () => { for (let one = all.shift(); one; one = all.shift()) await shot(browser, engine, ...one); };
      await Promise.all([next(), next(), next()]);
    } finally {
      await browser.close();
    }
  }));
} finally {
  await server.close();
  await rm(built, { recursive: true, force: true });
}
table.sort((a, b) => a.picture.localeCompare(b.picture));
await writeFile(join(out, "table.json"), JSON.stringify(table, null, 2));
const bad = table.filter(({ wrong }) => wrong.length > 0);
for (const { picture, wrong } of bad) console.log(`${picture}: ${wrong.join(" · ")}`);
console.log(`${table.length} pictures, ${bad.length} with something wrong. The question or the first facts after at most ${Math.max(...table.map(({ ms }) => ms ?? 0))} ms.`);
process.exitCode = bad.length > 0 ? 1 : 0;
