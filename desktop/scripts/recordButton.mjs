// REC-01: Record in the rail, one button with no arrow, in the screens fixture. The pictures are the rail's top and
// the menu beside it (Windows draws the page's own menu; a Mac's is the system's, outside the page), saved under
// docs/design/screens/desktop/record-button/:
//   idle-<lang>-<theme>.png        a red dot, "Record" under it
//   menu-<lang>-<theme>.png        a press opened the menu: Record now highlighted, New voice note, Import, Auto-record
//   recording-<lang>-<theme>.png   a red square with the time under it ("1:40"), and its menu: Stop recording first
//   paused-en-<theme>.png          amber, and its menu says Resume recording (the play glyph); Capture screen now greyed
// The run fails when there is an arrow, the menu's first item is not highlighted, a state's look is missing, or Capture
// screen now has another icon than the pill's camera, or is not greyed while paused (and only then).
//   node scripts/recordButton.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS as V2_FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.RECORD_BUTTON_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "record-button");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5241, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

const open = async ({ lang = "en", theme = "light", rec = "" }) => {
  const page = await browser.newPage({ viewport: { width: 1280, height: 740 }, colorScheme: theme, reducedMotion: "reduce" });
  page.setDefaultTimeout(120_000);
  const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
  await page.goto(`${base}scripts/screens/index.html?screen=library&theme=${theme}&uiflags=${V2_FLAGS},${LAUNCH_FLAGS}${urdu}&platform=windows${rec ? `&rec=${rec}` : ""}`);
  await page.locator(`.el-rail__record--${rec === "paused" ? "paused" : rec ? "recording" : "idle"} button`).waitFor();
  await page.mouse.move(640, 370);
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(400);
  return page;
};

/** The rail's top and the menu beside it, when open. */
const shoot = async (page, name) => {
  const box = await page.evaluate(() => {
    const parts = [document.querySelector(".el-rail__record"), document.querySelector('[role="menu"]')].filter(Boolean).map((el) => el.getBoundingClientRect());
    const left = Math.min(...parts.map((r) => r.left));
    const top = Math.min(...parts.map((r) => r.top));
    return { x: Math.max(0, left - 12), y: Math.max(0, top - 12), right: Math.max(...parts.map((r) => r.right)) + 12, bottom: Math.max(...parts.map((r) => r.bottom)) + 12 };
  });
  await page.screenshot({ path: join(out, `${name}.png`), clip: { x: box.x, y: box.y, width: box.right - box.x, height: box.bottom - box.y } });
};

const record = (page) => page.locator(".el-rail__record button");
const check = async (page, name, want) => {
  const seen = await page.evaluate(() => ({
    buttons: document.querySelectorAll(".el-rail__record button").length,
    state: [...document.querySelector(".el-rail__record").classList].find((c) => /--(idle|recording|paused)$/.test(c))?.split("--")[1],
    glyph: document.querySelector(".el-rail__record .el-record__dot") ? "dot" : document.querySelector(".el-rail__record .el-record__stop") ? "square" : "none",
    under: document.querySelector(".el-rail__record .el-rail__label")?.textContent,
  }));
  if (seen.buttons !== 1) problems.push(`${name}: ${seen.buttons} buttons (one, no arrow)`);
  if (seen.state !== want.state || seen.glyph !== want.glyph) problems.push(`${name}: ${seen.state} with a ${seen.glyph}`);
  if (want.under && seen.under !== want.under) problems.push(`${name}: "${seen.under}" under it, not "${want.under}"`);
  console.log(`${name}: ${seen.state}, a ${seen.glyph}, "${seen.under}" under it`);
};
/** Capture screen now in the open menu: the pill's camera (its lens), and whether it is greyed. */
const capture = async (page, name, greyed) => {
  const seen = await page.evaluate(() => {
    const item = [...document.querySelectorAll('[role="menu"] [role^="menuitem"]')].find((m) => /Capture screen now/i.test(m.textContent ?? ""));
    return item ? { camera: !!item.querySelector('svg circle[cx="12"][cy="13"]'), greyed: item.getAttribute("aria-disabled") === "true" } : null;
  });
  if (!seen) return problems.push(`${name}: no Capture screen now`);
  if (!seen.camera) problems.push(`${name}: Capture screen now has another icon than the camera`);
  if (seen.greyed !== greyed) problems.push(`${name}: Capture screen now ${seen.greyed ? "greyed" : "not greyed"}`);
};
const openMenu = async (page, name, first) => {
  await record(page).click();
  await page.getByRole("menu").waitFor();
  await page.waitForTimeout(200);
  const focused = await page.evaluate(() => document.activeElement?.querySelector(".el-menu__label")?.textContent ?? document.activeElement?.textContent);
  if (focused !== first) problems.push(`${name}: the highlighted item is ${focused}, not ${first}`);
};

for (const [lang, theme] of [["en", "light"], ["en", "dark"], ["ur", "light"]]) {
  const page = await open({ lang, theme });
  await check(page, `idle-${lang}-${theme}`, { state: "idle", glyph: "dot" });
  await shoot(page, `idle-${lang}-${theme}`);
  await openMenu(page, `menu-${lang}-${theme}`, lang === "ur" ? "ابھی ریکارڈ کریں" : "Record now");
  await shoot(page, `menu-${lang}-${theme}`);
  await page.close();
}
for (const [lang, theme] of [["en", "light"], ["en", "dark"], ["ur", "light"]]) {
  const page = await open({ lang, theme, rec: "1" });
  await check(page, `recording-${lang}-${theme}`, { state: "recording", glyph: "square", under: "1:40" });
  await openMenu(page, `recording-${lang}-${theme}`, lang === "ur" ? "ریکارڈنگ بند کریں" : "Stop recording");
  if (lang === "en") await capture(page, `recording-${lang}-${theme}`, false);
  await shoot(page, `recording-${lang}-${theme}`);
  await page.close();
}
for (const theme of ["light", "dark"]) {
  const page = await open({ theme, rec: "paused" });
  await check(page, `paused-en-${theme}`, { state: "paused", glyph: "square", under: "1:40" });
  await openMenu(page, `paused-en-${theme}`, "Stop recording");
  await capture(page, `paused-en-${theme}`, true);
  await shoot(page, `paused-en-${theme}`);
  await page.close();
}

await browser.close();
await server.close();
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
console.log(`saved in ${out}`);
