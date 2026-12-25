// Pictures and measures of the deal of a call (MC-11a): scripts/screens/madadAgreed.html in the Mac engine (WebKit) and the Windows engine
// (Chromium, as WebView2). For every picture: page errors, sideways scrolling, and what is cut off without "…". With --axe, axe-core runs too.
//   node scripts/madadAgreedShots.mjs <outdir> [--only=name,name*] [--engines=chromium,webkit] [--langs=en,ar,ur] [--themes=dark,light] [--axe] [--jobs=4]
import { build, preview } from "vite";
import { chromium, webkit } from "playwright";
import { mkdir, mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2];
if (!out || out.startsWith("--")) throw new Error("give an output folder");
const arg = (name, dflt) => (process.argv.find((a) => a.startsWith(`--${name}=`))?.split("=")[1] ?? dflt).split(",").filter(Boolean);
const only = arg("only", "");
const wanted = (name) => only.length === 0 || only.some((o) => (o.endsWith("*") ? name.startsWith(o.slice(0, -1)) : o === name));
const axe = process.argv.includes("--axe");
await mkdir(out, { recursive: true });

/** name, board, the window's size, and the state of the deal at which the call is stopped. */
const SHOTS = [
  ["agreed-1440", "window", 1440, 900, "agreed"],
  ["agreed-1180", "window", 1180, 720, "agreed"],
  ["reading-1440", "window", 1440, 900, "reading_back"],
  ["side-430", "window", 430, 860, "agreed"],
  ["panel", "panel", 1480, 900],
  ["picture", "picture", 1360, 760],
];

/** The saved call, and where to stop it: two messages after the deal got its state, so its card or its sentence is there. */
async function call(lang, state) {
  const all = (await readFile(join(desktop, `../tools/madad-pretend-call/calls/story-${lang}.jsonl`), "utf8")).split("\n").filter(Boolean).map((text) => JSON.parse(text));
  const events = all.filter(({ type }) => type !== undefined);
  const at = events.findIndex((e) => e.type === "agreed.changed" && e.data.state === state);
  const here = state ? events.slice(0, at + 4) : events;
  return { whole: events, saved: { at_ms: here[here.length - 1].at_ms, me: { en: "Khalid", ar: "خالد", ur: "خالد" }[lang], events: here } };
}

/** Runs in the page. */
function measure() {
  const problems = [];
  const root = document.scrollingElement;
  if (root.scrollWidth > root.clientWidth) problems.push(`page wider than the window by ${root.scrollWidth - root.clientWidth}`);
  const shortened = [];
  for (const box of document.querySelectorAll(".mdg, .mdc")) {
    const place = `${box.closest("[data-shot]")?.dataset.shot ?? ""} ${box.className}`;
    const edge = box.getBoundingClientRect();
    if (box.scrollHeight > box.clientHeight + 1) problems.push(`${place}: ${box.scrollHeight - box.clientHeight} too high for its place`);
    for (const el of box.querySelectorAll("*")) {
      const b = el.getBoundingClientRect();
      if (b.width < 1 || b.height < 1 || el.closest("svg, [role=tooltip]") || el.closest(".mdc") !== box.closest(".mdc")) continue;
      const cut = el.parentElement && getComputedStyle(el.parentElement).textOverflow === "ellipsis";
      if (!cut && (b.left < edge.left - 0.5 || b.right > edge.right + 0.5)) problems.push(`${place}: ${el.className || el.tagName} leaves its box`);
      if (el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).display !== "inline") {
        if (getComputedStyle(el).textOverflow === "ellipsis") shortened.push(`${place}: ${el.textContent.slice(0, 40)}`);
        else problems.push(`${place}: ${el.className || el.tagName} is wider than its place`);
      }
    }
  }
  return { problems: [...new Set(problems)], shortened };
}

// Built once, for development: only then a word without its place and React's own warnings are errors.
process.env.NODE_ENV = "development";
const built = await mkdtemp(join(tmpdir(), "madad-agreed-"));
await build({ root: desktop, base: "./", mode: "development", logLevel: "error", build: { outDir: built, emptyOutDir: true, minify: false, target: "es2022", reportCompressedSize: false, rollupOptions: { input: join(desktop, "scripts/screens/madadAgreed.html") } } });
const server = await preview({ root: desktop, base: "/", logLevel: "error", build: { outDir: built }, preview: { port: 5251, strictPort: false } });
const base = server.resolvedUrls.local[0];
const report = [];

async function shoot(browser, engine, theme, lang, [name, board, width, height, state]) {
  const page = await browser.newPage({ viewport: { width, height }, deviceScaleFactor: 1.5, colorScheme: theme, reducedMotion: "reduce" });
  const errors = [];
  page.on("pageerror", (e) => errors.push(e.message));
  page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
  try {
    const given = await call(lang, state);
    await page.addInitScript(({ saved, whole }) => Object.assign(window, { __saved: saved, __whole: whole }), given);
    await page.goto(`${base}scripts/screens/madadAgreed.html?board=${board}&lang=${lang}&theme=${theme}`);
    await page.waitForSelector(board === "picture" ? "[data-ready] img" : ".mdg, .mdc, .mdf", { timeout: 20000 });
    // The side view has no panel: there the deal is the green card.
    if (board === "window" && !name.startsWith("side")) {
      // In a narrow window the panel opens over the page.
      const tab = page.locator(".mdf-tab").nth(1);
      if (!(await tab.isVisible().catch(() => false))) await page.locator("[data-icon=panel]").first().click({ timeout: 3000 }).catch(() => {});
      await tab.click({ timeout: 3000 }).catch(() => errors.push("the tab Agreed cannot be reached"));
    }
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(120);
    const picture = `${name}-${lang}-${theme}-${engine}.png`;
    await page.screenshot({ path: join(out, picture), fullPage: board !== "window" });
    const row = { picture, errors, ...(await page.evaluate(measure)) };
    if (axe && engine === "chromium") {
      await page.addScriptTag({ path: join(desktop, "node_modules/axe-core/axe.min.js") });
      row.axe = await page.evaluate(async () => (await window.axe.run(document, { runOnly: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"] })).violations.map((v) => `${v.impact} ${v.id}: ${v.nodes.slice(0, 3).map((n) => n.target.join(" ")).join(" | ")}`));
    }
    report.push(row);
  } catch (e) {
    report.push({ picture: `${name}-${lang}-${theme}-${engine}`, errors: [...errors, e.message.split("\n")[0]], problems: [], shortened: [] });
  } finally {
    await page.close();
  }
}

/** Every picture of one engine, a few pages at a time. */
async function run(engine) {
  const browser = await (engine === "webkit" ? webkit : chromium).launch();
  const waiting = arg("themes", "dark,light").flatMap((theme) => arg("langs", "en,ar,ur").flatMap((lang) => SHOTS.filter(([name]) => wanted(name)).map((shot) => [theme, lang, shot])));
  const worker = async () => { for (let next = waiting.shift(); next; next = waiting.shift()) await shoot(browser, engine, ...next); };
  try {
    await Promise.all(Array.from({ length: Number(arg("jobs", "4")[0]) }, worker));
  } finally {
    await browser.close();
  }
}

try {
  await Promise.all(arg("engines", "chromium,webkit").map(run));
} finally {
  await server.close();
  await rm(built, { recursive: true, force: true });
}
report.sort((a, b) => a.picture.localeCompare(b.picture));
await writeFile(join(out, "measures.json"), JSON.stringify(report, null, 2));
let bad = 0;
for (const r of report) {
  const wrong = [...r.errors, ...r.problems, ...(r.axe ?? [])];
  if (wrong.length > 0) bad++;
  console.log(`${wrong.length ? "WRONG" : "ok   "} ${r.picture}${r.shortened.length ? `, ends in "…": ${r.shortened.length}` : ""}${wrong.length ? `\n      ${wrong.join("\n      ")}` : ""}`);
}
console.log(`${report.length} pictures, ${bad} with something wrong`);
process.exitCode = bad > 0 ? 1 : 0;
