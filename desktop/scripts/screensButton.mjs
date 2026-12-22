// SCR-01: the recording pill's screens button, in the screens fixture's pill window only (never the screen), light and
// dark, in English and in Urdu, saved under docs/design/screens/desktop/scr-01/:
//   pill-on-<lang>-<theme>.png        a call: screens on, the monitor with its accent dot, its tip "Turn screens off · 3 …"
//   pill-off-<lang>-<theme>.png       a meeting started by hand: screens off, the monitor slashed, "Turn screens on · 0 …"
//   pill-waiting-<lang>-<theme>.png   on, held for an excluded app: the reason in the tip
// The page is the pill's 352 px window, so the tooltip is held to it as in the app.
//   classic-on-<theme>.png, classic-off-<theme>.png   the classic pill's button, on and off
// The Urdu pictures keep the main window's language on this computer (localStorage "echoledger-language"), as the pill
// reads it, with the window right to left (&lang=ur). It fails when the button is missing, its name is not the one
// wanted, the open pill is wider than its window, or the tooltip runs out of the window.
//   node scripts/screensButton.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir, readFile } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.SCR01_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "scr-01");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const UR = JSON.parse(await readFile(join(desktop, "src", "i18n", "ur.json"), "utf8"));
const server = await createServer({ root: desktop, logLevel: "silent", server: { port: 5263, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

const said = (lang, en) => (lang === "ur" ? UR[en] : en);

const open = async ({ theme, lang, screens, v2 = true }) => {
  // The page is the pill's window itself (352 px wide, as the core opens it), so its tooltips are held to that window as
  // they are in the app.
  const page = await browser.newPage({ viewport: { width: 352, height: 372 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
  if (lang === "ur") await page.addInitScript(() => localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" })));
  const flags = v2 ? `&uiflags=${FLAGS},${LAUNCH_FLAGS}` : "";
  await page.goto(`${base}scripts/screens/index.html?screen=controls&theme=${theme}&screens=${screens}${lang === "ur" ? "&lang=ur" : ""}${flags}`);
  await page.waitForSelector(v2 ? "[data-testid=recording-pill-v2]" : "[data-testid=recording-pill]", { timeout: 60_000 });
  await page.addStyleTag({ content: ".screens-canvas { padding: 0 !important; place-content: start !important; gap: 0 !important; } .screens-window:not(:first-child) { display: none !important; }" });
  await page.waitForTimeout(600);
  return page;
};
/** The pill's window: the pill and a row under it (the core's 352 x 84, more for the Urdu pill and its tooltip). */
const pillWindow = (page) => ({ screenshot: (o) => page.screenshot({ ...o, clip: { x: 0, y: 0, width: 352, height: 104 } }) });

for (const theme of ["light", "dark"]) {
  for (const lang of ["en", "ur"]) {
    for (const [screens, name, wanted] of [["on", "on", "Turn screens off"], ["off", "off", "Turn screens on"], ["excluded", "waiting", "Turn screens off"]]) {
      const page = await open({ theme, lang, screens });
      await page.locator(".el-pill__summary").first().click();
      const button = page.getByTestId("pill-screens-v2");
      if (!(await button.count())) {
        problems.push(`${theme} ${lang} ${name}: no screens button in the controls`);
        await page.close();
        continue;
      }
      const label = await button.getAttribute("aria-label");
      if (label !== said(lang, wanted)) problems.push(`${theme} ${lang} ${name}: the button is named "${label}", not "${said(lang, wanted)}"`);
      // Keyboard focus shows its tooltip at once (as Tab would reach it).
      await button.focus();
      await page.getByRole("tooltip").waitFor();
      // Measured once its face is in (Nastaliq arrives after the first frame).
      await page.evaluate(() => document.fonts.ready);
      await page.waitForTimeout(200);
      const sizes = await page.evaluate(() => {
        const win = { left: 0, right: window.innerWidth };
        const pill = document.querySelector("[data-testid=recording-pill-v2]").getBoundingClientRect();
        const tip = document.querySelector("[role=tooltip]").getBoundingClientRect();
        return { win: [win.left, win.right], pill: Math.round(pill.width), tip: [tip.left, tip.right], text: document.querySelector("[role=tooltip]").textContent };
      });
      if (sizes.pill > sizes.win[1] - sizes.win[0]) problems.push(`${theme} ${lang} ${name}: the open pill is ${sizes.pill}px, wider than its window`);
      if (sizes.tip[0] < sizes.win[0] - 0.5 || sizes.tip[1] > sizes.win[1] + 0.5) problems.push(`${theme} ${lang} ${name}: the tooltip runs out of the window`);
      console.log(`${theme} ${lang} ${name}: "${label}", tip "${sizes.text}", open pill ${sizes.pill}px`);
      await pillWindow(page).screenshot({ path: join(out, `pill-${name}-${lang}-${theme}.png`) });
      await page.close();
    }
  }
  // The classic pill: its button on and off (its title is the system's tooltip, not drawn here).
  for (const [screens, name, wanted] of [["on", "on", "Turn screens off"], ["off", "off", "Turn screens on"]]) {
    const page = await open({ theme, lang: "en", screens, v2: false });
    const button = page.getByTestId("pill-screens");
    const label = await button.getAttribute("aria-label").catch(() => null);
    if (label !== wanted) problems.push(`${theme} classic ${name}: the button is named "${label}", not "${wanted}"`);
    await pillWindow(page).screenshot({ path: join(out, `classic-${name}-${theme}.png`) });
    await page.close();
  }
}
await browser.close();
await server.close();
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
