// Pictures and measures of "Read only" in the call window: scripts/screens/madadReadOnly.html in the Mac engine (WebKit) and the
// Windows engine (Chromium, as WebView2). For every picture: page errors, a page that scrolls, words wider than their place, buttons
// too small to press. Then one walk with the keyboard alone: the choice, its yes, and Record while a call is read only. With --axe,
// axe-core looks at each picture too.
//   node scripts/madadReadOnlyShots.mjs <outdir> [--only=name,name*] [--engines=chromium,webkit] [--langs=en,ar,ur] [--themes=dark,light] [--axe]
import { mkdir, mkdtemp, rm, writeFile } from "node:fs/promises";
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

/** name, query, the window's size, how many times bigger its text is, what to press before the picture. */
const PANEL = '.mdf-tab >> nth=1';
const SHOTS = [
  ["choose", "show=choose", 1440, 900],
  ["choose-1024", "show=choose", 1024, 700],
  ["choose-record-1024", "show=choose&keep=recording", 1024, 700],
  ["choose-1024-at-200", "show=choose", 1024, 700, 2],
  ["choose-side", "show=choose", 418, 860],
  ["why-1024", "show=choose&says=no_connection", 1024, 700],
  ["opening-1024", "show=choose&says=opening", 1024, 700],
  ["live", "show=live", 1440, 900],
  ["live-agreed", "show=live", 1440, 900, 1, [PANEL]],
  ["live-1024", "show=live", 1024, 700],
  ["live-low", "show=live", 1024, 640],
  ["live-side", "show=live", 418, 860],
  ["untranslated", "show=live&untranslated=1", 1440, 900],
  ["untranslated-1024", "show=live&untranslated=1", 1024, 700],
  ["untranslated-low", "show=live&untranslated=1", 1024, 640],
  ["untranslated-side", "show=live&untranslated=1", 418, 860],
  ["untranslated-1024-at-200", "show=live&untranslated=1", 1024, 700, 2],
  ["untranslated-tiny", "show=live&untranslated=1", 418, 350],
  ["paused-1024", "show=paused", 1024, 700],
  ["asks-1024", "show=live&asks=1", 1024, 700],
  ["asks-low", "show=live&asks=1", 1024, 640],
  ["asks-side", "show=live&asks=1", 418, 860],
  ["asks-low-at-200", "show=live&asks=1", 1024, 700, 2],
  ["asks-side-at-200", "show=live&asks=1", 418, 860, 2],
];
/** The other side reads another language than our user, as in most calls. */
const THEIR = { en: "ar", ar: "ur", ur: "en" };

/** Runs in the page. */
function measure() {
  const root = document.scrollingElement;
  const problems = [];
  if (root.scrollWidth > root.clientWidth || root.scrollHeight > root.clientHeight) problems.push("the page scrolls");
  const box = document.querySelector(".mdk") ?? document.querySelector(".mdk-strip");
  if (!box) problems.push("the choice or the strip is not there");
  // A closed hint is seen by nobody, so it makes nothing too wide; open it is measured below.
  for (const tip of document.querySelectorAll(".mdk-line > .mdf-tip:not([data-whole])")) tip.style.display = "none";
  // One line in a low window ends in "…"; everything else has its whole words.
  const cut = (el) => getComputedStyle(el).textOverflow === "ellipsis";
  for (const el of [box, ...(box?.querySelectorAll("*") ?? [])]) if (!el.closest("svg") && !cut(el) && el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).display !== "inline") problems.push(`wider than its place: ${el.textContent.trim().slice(0, 40)}`);
  const place = document.querySelector(".mdf-strip-cards")?.getBoundingClientRect();
  if (box?.matches(".mdk-strip") && place) for (const el of box.querySelectorAll("strong, span, button")) { const r = el.getBoundingClientRect(); if (r.height > 0 && !el.closest(".mdf-tip") && (r.bottom > place.bottom + 1 || r.top < place.top - 1)) problems.push(`out of the strip: ${el.textContent.trim().slice(0, 40)}`); }
  const plain = box?.querySelector(".mdk-plain");
  if (location.search.includes("untranslated=1") && !(plain && plain.scrollWidth <= plain.clientWidth + 1 && plain.getBoundingClientRect().height > 0)) problems.push("the line about the translation is not there, or is cut");
  const words = box?.querySelector(".mdk-words > strong")?.getBoundingClientRect();
  for (const b of box?.querySelectorAll("button") ?? []) {
    const r = b.getBoundingClientRect();
    if (words && r.left < words.right && words.left < r.right && r.top < words.bottom && words.top < r.bottom) problems.push(`"${b.textContent}" lies on the words`);
    if (r.height < 32 || r.width < 32) problems.push(`"${b.textContent}" is ${Math.round(r.width)} x ${Math.round(r.height)}`);
    if (r.right > innerWidth || r.left < 0) problems.push(`"${b.textContent}" leaves the window`);
  }
  const step = document.querySelector(".mdk")?.getBoundingClientRect();
  // Start waits for the step under the choice, so its press is seen as a whole window opens.
  const room = document.querySelector(".mdf-middle")?.getBoundingClientRect().bottom ?? innerHeight;
  if (step && step.bottom > room) problems.push(`the choice ends at ${Math.round(step.bottom)}, and the page is seen down to ${Math.round(room)}`);
  const asks = [...document.querySelectorAll(".mdy-question button")].at(-1)?.getBoundingClientRect();
  if (asks && !document.querySelector(".mdf[data-side], .mdf[data-stacked]") && asks.bottom > room) problems.push("the last yes is out of sight");
  return { problems, step: step && [Math.round(step.width), Math.round(step.height)] };
}

// Built once for all pictures, and for development: only then a word without its place and React's own warnings are errors.
process.env.NODE_ENV = "development";
const built = await mkdtemp(join(tmpdir(), "madad-readonly-"));
await build({ root: desktop, base: "./", mode: "development", logLevel: "error", build: { outDir: built, emptyOutDir: true, minify: false, reportCompressedSize: false, rollupOptions: { input: join(desktop, "scripts/screens/madadReadOnly.html") } } });
const server = await preview({ root: desktop, base: "/", logLevel: "error", build: { outDir: built }, preview: { port: 5248, strictPort: false } });
const base = server.resolvedUrls.local[0];
const report = [];

async function open(browser, engine, query, width, height, zoom = 1) {
  const page = await browser.newPage({ viewport: { width: Math.round(width / zoom), height: Math.round(height / zoom) }, deviceScaleFactor: 1.5 * zoom, reducedMotion: "reduce" });
  const errors = [];
  page.on("pageerror", (e) => errors.push(e.message));
  page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
  await page.goto(`${base}scripts/screens/madadReadOnly.html?${query}&platform=${engine === "webkit" ? "macos" : "windows"}`);
  await page.waitForSelector(".mdk, .mdk-strip", { timeout: 30000 });
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(120);
  return { page, errors };
}

async function shoot(browser, engine, theme, lang, [name, query, width, height, zoom, press = []]) {
  const { page, errors } = await open(browser, engine, `${query}&lang=${lang}&their=${THEIR[lang]}&theme=${theme}`, width, height, zoom);
  try {
    for (const what of press) await page.locator(what).first().click();
    await page.mouse.move(2, 2);
    const picture = `${name}-${lang}-${theme}-${engine}.png`;
    await page.screenshot({ path: join(out, picture) });
    const row = { picture, errors, ...(await page.evaluate(measure)), axe: [] };
    if (axe && engine === "chromium") {
      await page.addScriptTag({ path: join(desktop, "node_modules/axe-core/axe.min.js") });
      row.axe = await page.evaluate(async () => (await window.axe.run(document, { runOnly: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa", "best-practice"] })).violations.map((v) => `${v.impact} ${v.id}: ${v.nodes.slice(0, 3).map((n) => n.target.join(" ")).join(" | ")}`));
    }
    report.push(row);
  } finally {
    await page.close();
  }
}

/** Tab until the button with this name has the focus. WebKit skips buttons on Tab unless Option is held, as Safari does. */
async function tabTo(page, engine, name) {
  for (let i = 0; i < 80; i++) {
    if (await page.evaluate((n) => document.activeElement?.tagName === "BUTTON" && document.activeElement.textContent.trim() === n, name)) return;
    await page.keyboard.press(engine === "webkit" ? "Alt+Tab" : "Tab");
  }
  throw new Error(`"${name}" cannot be reached with the keyboard`);
}

async function walk(browser, engine) {
  const problems = [];
  const expect = (is, should) => { if (JSON.stringify(is) !== JSON.stringify(should)) problems.push(`${JSON.stringify(is)} in place of ${JSON.stringify(should)}`); };
  const focus = (page) => page.evaluate(() => document.activeElement?.textContent.trim());
  const pressed = (page) => page.evaluate(() => window.__pressed);
  const step = await open(browser, engine, "show=choose&keep=recording&lang=en&their=ar&theme=dark", 1024, 700);
  await tabTo(step.page, engine, "Record");
  await step.page.keyboard.press("ArrowRight");
  expect(await focus(step.page), "Read only");
  expect(await step.page.locator(".mdy-head h3").textContent(), "Nothing is heard yet");
  await tabTo(step.page, engine, "Everybody said yes");
  await step.page.keyboard.press("Enter");
  expect(await pressed(step.page), ["nothing", "yes:translate"]);
  const live = await open(browser, engine, "show=live&asks=1&lang=en&their=ar&theme=dark", 1024, 700);
  expect(await focus(live.page), "Go on reading");
  await live.page.keyboard.press("Enter");
  expect([await live.page.locator(".mdk-strip button").count(), await pressed(live.page)], [0, ["go_on"]]);
  // A low window has one line that may end in "…": a press shows all of it, inside the window, and Escape takes it away.
  const low = await open(browser, engine, "show=live&lang=en&their=ar&theme=dark", 1024, 640);
  const whole = low.page.locator(".mdk-line > .mdf-tip");
  await low.page.locator(".mdk-line > button").focus();
  await low.page.keyboard.press("Enter");
  const box = await whole.boundingBox();
  expect([await whole.isVisible(), box.x >= 0 && box.y >= 0 && box.x + box.width <= 1024], [true, true]);
  await low.page.screenshot({ path: join(out, `whole-line-${engine}.png`) });
  report.push({ picture: `keyboard-${engine}`, errors: [...step.errors, ...live.errors, ...low.errors], problems, axe: [] });
  await Promise.all([step.page.close(), live.page.close(), low.page.close()]);
}

try {
  await Promise.all(arg("engines", "chromium,webkit").map(async (engine) => {
    const browser = await (engine === "webkit" ? webkit : chromium).launch();
    const waiting = arg("themes", "dark,light").flatMap((theme) => arg("langs", "en,ar,ur").flatMap((lang) => SHOTS.filter(([name]) => wanted(name)).map((shot) => [theme, lang, shot])));
    const worker = async () => { for (let next = waiting.shift(); next; next = waiting.shift()) await shoot(browser, engine, ...next); };
    try {
      await Promise.all([worker(), worker(), worker(), wanted("keyboard") ? walk(browser, engine) : null]);
    } finally {
      await browser.close();
    }
  }));
} finally {
  await server.close();
  await rm(built, { recursive: true, force: true });
}
report.sort((a, b) => a.picture.localeCompare(b.picture));
await writeFile(join(out, "measures.json"), JSON.stringify(report, null, 2));
const bad = report.filter((r) => r.errors.length + r.problems.length + r.axe.length > 0);
for (const r of bad) console.log(`${r.picture}\n  ${[...r.errors, ...r.problems, ...r.axe].join("\n  ")}`);
console.log(`${report.length} pictures and walks, ${bad.length} with something wrong`);
process.exitCode = bad.length > 0 ? 1 : 0;
