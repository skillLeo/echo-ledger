// Pictures and measures of the cards of a call and of the web page that follows one (MC-13a): scripts/screens/madadWeb.html
// in the Mac engine (WebKit) and the Windows engine (Chromium, as WebView2). For every picture: page errors, sideways
// scrolling, and in each card what is cut off without "…". With --axe, axe-core runs on each page too.
//   node scripts/madadWebShots.mjs <outdir> [--only=name,name*] [--engines=chromium,webkit] [--langs=en,ar,ur] [--themes=dark,light] [--axe] [--jobs=4]
import { build, preview } from "vite";
import { chromium, webkit } from "playwright";
import { mkdir, mkdtemp, rm, writeFile } from "node:fs/promises";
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

/** name, query, the window's size. */
const SHOTS = [
  // The strip's width is the window's without the side panel.
  ["cards-1440", "board=cards&buttons=1", 1116, 900],
  ["cards-1024", "board=cards&buttons=1", 1024, 700],
  ["cards-web", "board=cards&digits=local", 1116, 900],
  ["cards-row", "board=cards&place=row", 1024, 700],
  ["cards-side", "board=cards&place=side&buttons=1", 418, 860],
];

/** Runs in the page. */
function measure() {
  const problems = [];
  const root = document.scrollingElement;
  if (root.scrollWidth > root.clientWidth) problems.push(`page wider than the window by ${root.scrollWidth - root.clientWidth}`);
  const shortened = [];
  for (const card of document.querySelectorAll(".mdc")) {
    const name = `${card.closest("[data-shot]")?.dataset.shot} ${card.className}`;
    const box = card.getBoundingClientRect();
    for (const el of card.querySelectorAll("*")) {
      const b = el.getBoundingClientRect();
      if (b.width < 1 || b.height < 1 || el.closest("svg") !== null && el.tagName !== "svg") continue;
      if (b.bottom > box.bottom + 0.5 || b.top < box.top - 0.5 || b.left < box.left - 0.5 || b.right > box.right + 0.5) {
        // A line that ends in "…" is longer than its box, and that is said below.
        if (el.tagName !== "BDI" || !el.parentElement || getComputedStyle(el.parentElement).textOverflow !== "ellipsis") problems.push(`${name}: ${el.className || el.tagName} leaves the card (${Math.round(b.bottom - box.bottom)} below)`);
      }
      if (el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).display !== "inline") {
        if (getComputedStyle(el).textOverflow === "ellipsis") shortened.push(`${name}: ${el.textContent.slice(0, 40)}`);
        else problems.push(`${name}: ${el.className || el.tagName} is wider than its place`);
      }
    }
    const parts = [...card.querySelectorAll(".mdc-main > *, .mdc-proofs > *")].map((el) => [el, el.getBoundingClientRect()]);
    for (const [a, r] of parts) for (const [b, q] of parts) if (a !== b && a.parentElement === b.parentElement && r.top < q.top && r.bottom > q.top + 0.5) problems.push(`${name}: ${a.className} lies on ${b.className}`);
  }
  return { problems: [...new Set(problems)], shortened };
}

// Built once, for development: only then a word without its place and React's own warnings are errors.
process.env.NODE_ENV = "development";
const built = await mkdtemp(join(tmpdir(), "madad-web-"));
await build({ root: desktop, base: "./", mode: "development", logLevel: "error", build: { outDir: built, emptyOutDir: true, minify: false, target: "es2022", reportCompressedSize: false, rollupOptions: { input: join(desktop, "scripts/screens/madadWeb.html") } } });
const server = await preview({ root: desktop, base: "/", logLevel: "error", build: { outDir: built }, preview: { port: 5246, strictPort: false } });
const base = server.resolvedUrls.local[0];
const report = [];

async function shoot(browser, engine, theme, lang, [name, query, width, height]) {
  const page = await browser.newPage({ viewport: { width, height }, deviceScaleFactor: 1.5, colorScheme: theme, reducedMotion: "reduce" });
  const errors = [];
  page.on("pageerror", (e) => errors.push(e.message));
  page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
  try {
    await page.goto(`${base}scripts/screens/madadWeb.html?${query}&lang=${lang}&theme=${theme}`);
    await page.waitForSelector(".mdc", { timeout: 30000 });
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(120);
    const picture = `${name}-${lang}-${theme}-${engine}.png`;
    await page.screenshot({ path: join(out, picture), fullPage: true });
    const row = { picture, errors, ...(await page.evaluate(measure)) };
    if (axe && engine === "chromium") {
      await page.addScriptTag({ path: join(desktop, "node_modules/axe-core/axe.min.js") });
      row.axe = await page.evaluate(async () => (await window.axe.run(document, { runOnly: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"] })).violations.map((v) => `${v.impact} ${v.id}: ${v.nodes.slice(0, 3).map((n) => n.target.join(" ")).join(" | ")}`));
    }
    report.push(row);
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
