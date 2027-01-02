// Pictures and measures of "Everybody said yes" in the call window: scripts/screens/madadYes.html in the Mac engine (WebKit) and the
// Windows engine (Chromium, as WebView2). For every picture: page errors, a page that scrolls, words wider than their place, buttons
// too small to press. Then one walk with the keyboard alone: yes, no and ask again, and the sign during the call. With --axe,
// axe-core looks at each picture too.
//   node scripts/madadYesShots.mjs <outdir> [--only=name,name*] [--engines=chromium,webkit] [--langs=en,ar,ur] [--themes=dark,light] [--axe]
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
const SIGN = ".mdy-sign";
const SHOTS = [
  ["ask", "show=ask", 1440, 900],
  ["ask-1024", "show=ask", 1024, 700],
  ["ask-1024-at-200", "show=ask", 1024, 700, 2],
  ["ask-side", "show=ask", 418, 860],
  ["two-1024", "show=two", 1024, 700],
  ["read-only-1024", "show=read-only", 1024, 700],
  ["starting-1024", "show=starting", 1024, 700],
  ["starting-side", "show=starting", 418, 860],
  ["failed-1024", "show=failed", 1024, 700],
  ["failed-side", "show=failed", 418, 860],
  ["refused-1024", "show=refused", 1024, 700],
  ["stopped-1024", "show=stopped", 1024, 700],
  ["live", "show=live", 1024, 700],
  ["live-sign", "show=live", 1024, 700, 1, [SIGN]],
  ["live-no", "show=live", 1024, 700, 1, [SIGN, ".mdy-about .mdy-end button"]],
  ["live-side", "show=live", 418, 860, 1, [SIGN]],
];
/** The other side reads another language than our user, as in most calls. */
const THEIR = { en: "ar", ar: "ur", ur: "en" };

/** Runs in the page. */
function measure() {
  const root = document.scrollingElement;
  const problems = [];
  if (root.scrollWidth > root.clientWidth || root.scrollHeight > root.clientHeight) problems.push("the page scrolls");
  const box = document.querySelector(".mdy") ?? document.querySelector(".mdy-about");
  if (!box && document.querySelector(".mdp")) problems.push("the step is not there");
  for (const el of box?.querySelectorAll("*") ?? []) if (!el.closest("svg") && el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).display !== "inline") problems.push(`wider than its place: ${el.textContent.trim().slice(0, 40)}`);
  for (const b of box?.querySelectorAll("button") ?? []) {
    const r = b.getBoundingClientRect();
    if (r.height < 38 || r.width < 32) problems.push(`"${b.textContent}" is ${Math.round(r.width)} x ${Math.round(r.height)}`);
    const narrow = document.querySelector(".mdf[data-side], .mdf[data-stacked]") !== null;
    if (r.right > innerWidth || r.left < 0 || (!narrow && r.bottom > innerHeight)) problems.push(`"${b.textContent}" leaves the window`);
  }
  const step = document.querySelector(".mdy")?.getBoundingClientRect();
  // Start waits for this step, so its first words are seen as the window opens, and its answers too.
  const room = document.querySelector(".mdf-middle")?.getBoundingClientRect().bottom ?? innerHeight;
  if (step && step.top + 40 > room) problems.push(`the step begins at ${Math.round(step.top)}, and the page is seen down to ${Math.round(room)}`);
  // With very large text there is no room for all of it; there the page scrolls.
  const large = document.querySelector(".mdf[data-stacked]:not([data-side])") !== null;
  const last = [...document.querySelectorAll(".mdy-question button, .mdy-others button")].at(-1)?.getBoundingClientRect();
  if (last && !large && last.bottom > room) problems.push(`the last answer ends at ${Math.round(last.bottom)}, and the page is seen down to ${Math.round(room)}`);
  return { problems, step: step && [Math.round(step.width), Math.round(step.height)] };
}

// Built once for all pictures, and for development: only then a word without its place and React's own warnings are errors.
process.env.NODE_ENV = "development";
const built = await mkdtemp(join(tmpdir(), "madad-yes-"));
await build({ root: desktop, base: "./", mode: "development", logLevel: "error", build: { outDir: built, emptyOutDir: true, minify: false, reportCompressedSize: false, rollupOptions: { input: join(desktop, "scripts/screens/madadYes.html") } } });
const server = await preview({ root: desktop, base: "/", logLevel: "error", build: { outDir: built }, preview: { port: 5246, strictPort: false } });
const base = server.resolvedUrls.local[0];
const report = [];

async function open(browser, engine, query, width, height, zoom = 1) {
  const page = await browser.newPage({ viewport: { width: Math.round(width / zoom), height: Math.round(height / zoom) }, deviceScaleFactor: 1.5 * zoom, reducedMotion: "reduce" });
  const errors = [];
  page.on("pageerror", (e) => errors.push(e.message));
  page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
  await page.goto(`${base}scripts/screens/madadYes.html?${query}&platform=${engine === "webkit" ? "macos" : "windows"}`);
  await page.waitForSelector(".mdy, .mdy-sign", { timeout: 30000 });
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
  const step = await open(browser, engine, "show=ask&lang=en&their=ar&theme=dark", 1024, 700);
  await tabTo(step.page, engine, "Someone said no");
  await step.page.keyboard.press("Enter");
  expect(await focus(step.page), "This call is not recorded");
  await tabTo(step.page, engine, "Ask again");
  await step.page.keyboard.press("Space");
  expect(await focus(step.page), "Nothing is recorded yet");
  await tabTo(step.page, engine, "Everybody said yes");
  await step.page.keyboard.press("Enter");
  expect(await pressed(step.page), ["no", "again", "yes:record_and_translate"]);
  const live = await open(browser, engine, "show=live&lang=en&their=ar&theme=dark", 1024, 700);
  await tabTo(live.page, engine, "They said yes");
  await live.page.keyboard.press("Enter");
  await tabTo(live.page, engine, "Someone said no");
  await live.page.keyboard.press("Enter");
  expect(await focus(live.page), "Go on with the call");
  await live.page.keyboard.press("Escape");
  expect([await live.page.locator(".mdy-about").count(), await focus(live.page)], [0, "They said yes"]);
  expect(await pressed(live.page), []);
  report.push({ picture: `keyboard-${engine}`, errors: [...step.errors, ...live.errors], problems, axe: [] });
  await Promise.all([step.page.close(), live.page.close()]);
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
