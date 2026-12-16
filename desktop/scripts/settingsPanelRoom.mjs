// The Settings list and the page side by side when the window has room for both (v21_panel_flyout, NavShell PUSH_FROM).
// In the screens fixture, a Mac window, dark, English and Urdu:
//   1. every Settings group's page at 780, 860, 899, 900, 945, 1024, 1100 and 1199 px, with the list opened (not pinned)
//      and pinned. From 900 px, and whenever pinned, the list must sit beside the page: the page starts where the list
//      ends (at its left in Urdu), and nothing in the page scrolls sideways or lies past its edges. Below 900 px, opened
//      and not pinned, the list is over the page, raised on its own surface above a dim that shows.
//   2. pictures of Privacy & data with the list open, saved under docs/design/screens/desktop/settings-panel-room/:
//      <prefix>-<width>-<lang>-dark.png at 860, 945 and 1280 px.
//   3. at 945 px, pinned, a stray drag over each page selects none of its words (a page's fields stay selectable).
// The run fails, listing each page, width and state, when a check does not hold.
//   node scripts/settingsPanelRoom.mjs before
//   node scripts/settingsPanelRoom.mjs after
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS as V2_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.SETTINGS_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "settings-panel-room");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const prefix = process.argv[2] ?? "after";
const HEIGHT = 725;
const PUSH_FROM = 900;
const WIDTHS = [780, 860, 899, 900, 945, 1024, 1100, 1199];
const PICTURES = [860, 945, 1280];
const PRIVACY = { en: "Privacy & data" };

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5247, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });

const open = async (width, lang) => {
  const page = await browser.newPage({ viewport: { width, height: HEIGHT }, colorScheme: "dark", reducedMotion: "reduce" });
  // A busy machine serves the fixture slowly; the waits are for it to load, not a measure of anything.
  page.setDefaultTimeout(120_000);
  await page.goto(`${base}scripts/screens/index.html?screen=settings&theme=dark&uiflags=${V2_FLAGS},v21_panel_flyout&platform=macos&lights=1${lang === "ur" ? "&lang=ur" : ""}`);
  await page.locator('nav[data-nav="main"]').waitFor();
  await page.locator("[data-v2=settings]").first().waitFor();
  return page;
};
const list = (page) => page.getByTestId("nav-panel");
/** The list open (a page's own "Show groups" asks for it, as the title row's toggle does). */
const showList = async (page) => {
  if (!(await list(page).isVisible().catch(() => false))) await page.evaluate(() => window.dispatchEvent(new Event("echoledger:show-panel")));
  await list(page).locator(".el-panel__body li button").first().waitFor();
};
const groups = (page) => list(page).locator(".el-panel__body li button");
const settle = (page) => page.evaluate(() => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r))));

/** Where the list and the page are, and what is wrong with them for the state expected. */
const measure = (page, beside) => page.evaluate((beside) => {
  const panel = document.querySelector('[data-testid="nav-panel"]');
  const main = document.querySelector(".el-shell__main");
  if (!panel || !main) return ["the list or the page is missing"];
  const rtl = getComputedStyle(main).direction === "rtl";
  const p = panel.getBoundingClientRect();
  const m = main.getBoundingClientRect();
  const problems = [];
  const flyout = panel.classList.contains("el-panel--flyout");
  const scrim = document.querySelector('[data-testid="panel-scrim"]');
  if (beside) {
    if (flyout) problems.push("the list is over the page");
    if (scrim) problems.push("the page is dimmed");
    if (main.hasAttribute("inert")) problems.push("the page is inert");
    if (rtl ? p.left < m.right - 1 : p.right > m.left + 1) problems.push(`the page starts under the list (list ${Math.round(p.left)}–${Math.round(p.right)}, page ${Math.round(m.left)}–${Math.round(m.right)})`);
    const sideways = [main, ...main.querySelectorAll("*")].filter((e) => {
      const s = getComputedStyle(e);
      return (e === main || /auto|scroll/.test(s.overflowX)) && e.scrollWidth > e.clientWidth + 1;
    });
    if (sideways.length) problems.push(`scrolls sideways: ${sideways.slice(0, 3).map((e) => e.className || e.tagName).join(", ")}`);
    const past = [...main.querySelectorAll("*")].filter((e) => {
      const r = e.getBoundingClientRect();
      const s = getComputedStyle(e);
      if (r.width <= 1 || r.height <= 1 || s.visibility === "hidden" || s.clipPath !== "none" || e.closest("[hidden], [aria-hidden='true']")) return false;
      return r.left < m.left - 1 || r.right > m.right + 1;
    });
    if (past.length) problems.push(`past the page's edges: ${past.slice(0, 3).map((e) => `${e.className || e.tagName} ${Math.round(e.getBoundingClientRect().left)}–${Math.round(e.getBoundingClientRect().right)}`).join(", ")}`);
  } else {
    if (!flyout) problems.push("the list is not over the page");
    if (!scrim) problems.push("no dim on the page");
    else {
      const alpha = (c) => { const a = c.match(/\/\s*([\d.]+)\)|rgba\([^)]*,\s*([\d.]+)\)/); return a ? Number(a[1] ?? a[2]) : 1; };
      if (alpha(getComputedStyle(scrim).backgroundColor) < 0.3) problems.push(`the dim is too faint to see (${getComputedStyle(scrim).backgroundColor})`);
    }
    if (getComputedStyle(panel).backgroundColor === getComputedStyle(document.querySelector(".el-shell")).backgroundColor
      || getComputedStyle(panel).backgroundColor === getComputedStyle(main).backgroundColor) problems.push("the list has the page's own surface");
    if (!main.hasAttribute("inert")) problems.push("the page behind it can be used");
  }
  return problems;
}, beside);

/** A stray drag down and across the page's rows: what it selected (nothing, as in the system's own settings). */
const strayDrag = async (page) => {
  // From inside the first group of rows (the page's header was never selectable), down and across the rest.
  const group = await page.locator(".el-shell__main .el-group").first().boundingBox();
  if (!group) return "";
  const main = await page.locator(".el-shell__main").boundingBox();
  await page.evaluate(() => window.getSelection()?.removeAllRanges());
  await page.mouse.move(group.x + 4, group.y + 4);
  await page.mouse.down();
  await page.mouse.move(main.x + main.width / 2, main.y + Math.min(main.height - 8, 500), { steps: 8 });
  await page.mouse.up();
  return page.evaluate(() => window.getSelection()?.toString().trim() ?? "");
};

const failures = [];
const sweep = async (lang, pinned) => {
  const page = await open(WIDTHS[0], lang);
  if (pinned) {
    await showList(page);
    // The pin is the head's first button (Settings has no ⋯ there), before ⊟.
    const pin = list(page).locator(".el-panel__head button").first();
    if (lang === "en" && (await pin.getAttribute("aria-label")) !== "Pin the panel") throw new Error("the head's first button is not the pin");
    await pin.click();
  }
  for (const width of WIDTHS) {
    await page.setViewportSize({ width, height: HEIGHT });
    await settle(page);
    await showList(page);
    const count = await groups(page).count();
    for (let i = 0; i < count; i += 1) {
      await showList(page);
      const name = (await groups(page).nth(i).innerText()).split("\n")[0];
      await groups(page).nth(i).click();
      await page.waitForTimeout(250);
      // Over the page, a choice closes the list; open again it is over the page that was chosen.
      await showList(page);
      await settle(page);
      const beside = pinned || width >= PUSH_FROM;
      for (const problem of await measure(page, beside)) failures.push(`${lang} ${pinned ? "pinned" : "opened"} ${width} px, ${name}: ${problem}`);
      if (pinned && width === 945) {
        const selected = await strayDrag(page);
        if (selected) failures.push(`${lang} 945 px, ${name}: a drag over the page selected "${selected.slice(0, 60)}"`);
      }
    }
  }
  await page.close();
};

for (const lang of ["en", "ur"]) {
  for (const width of PICTURES) {
    const page = await open(width, lang);
    await showList(page);
    // The fourth group in either language (its Urdu name as drawn may differ from the catalogue's).
    const privacy = groups(page).nth(3);
    if (lang === "en" && (await privacy.innerText()).split("\n")[0] !== PRIVACY.en) throw new Error("the fourth group is not Privacy & data");
    await privacy.click();
    await page.waitForTimeout(400);
    await showList(page);
    await page.waitForTimeout(400);
    await page.screenshot({ path: join(out, `${prefix}-${width}-${lang}-dark.png`) });
    await page.close();
  }
  for (const pinned of [false, true]) await sweep(lang, pinned);
}

await browser.close();
await server.close();
console.log(`pictures: ${out}`);
if (failures.length) {
  console.log(`${failures.length} checks failed:\n${failures.join("\n")}`);
  process.exit(1);
}
console.log("every Settings page, 780–1199 px, opened and pinned, English and Urdu: as expected");
