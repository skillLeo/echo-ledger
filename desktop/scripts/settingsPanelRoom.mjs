// The Settings list and the page side by side when the window has room for both (v21_panel_flyout, NavShell PUSH_FROM).
// In the screens fixture, a Mac window, dark, English and Urdu (the account's language, so the app speaks it: its words in
// Urdu, right to left):
//   1. every Settings group's page at 780, 860, 899, 900, 945, 1024, 1100 and 1199 px, with the list opened (not pinned)
//      and pinned. From 900 px, and whenever pinned, the list must sit beside the page: the page starts where the list
//      ends (at its left in Urdu), and nothing in the page scrolls sideways or lies past its edges. Below 900 px, opened
//      and not pinned, the list is over the page, raised on its own surface above a dim that shows.
//   2. pictures of Privacy & data with the list open, saved under docs/design/screens/desktop/settings-panel-room/:
//      <prefix>-<width>-<lang>-dark.png at 860, 945 and 1280 px.
//   3. at 945 px, pinned, a stray drag over each page selects none of its words (a page's fields stay selectable).
//   4. in every state above, a row's line under its name (Storage's "774.4 MB") starts where its name starts, at the
//      window's start edge; and in Urdu the list speaks Urdu.
//   5. the full-width Settings list (the new Settings without the new Library: no panel) at 860 and 1280 px: Storage's
//      value at the row's end, its name at the start; pictures <prefix>-list-<width>-<lang>-dark.png.
//   6. Account & plan › Change plan (Business to Pro) at 860 px: each row's name and the line under it start at the row's
//      start edge, whatever their own direction; pictures <prefix>-plan-860-<lang>-dark.png.
// The run fails, listing each page, width and state, when a check does not hold. SETTINGS_PICTURES_ONLY=1 takes the
// pictures of part 2 alone; LANGS=ur (or en) one language.
//   node scripts/settingsPanelRoom.mjs before
//   node scripts/settingsPanelRoom.mjs after
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS as V2_FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.SETTINGS_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "settings-panel-room");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const prefix = process.argv[2] ?? "after";
const HEIGHT = 725;
const PUSH_FROM = 900;
const WIDTHS = [780, 860, 899, 900, 945, 1024, 1100, 1199];
const PICTURES = [860, 945, 1280];
const PRIVACY = { en: "Privacy & data" };
const PICTURES_ONLY = process.env.SETTINGS_PICTURES_ONLY === "1";
const LANGS = (process.env.LANGS ?? "en,ur").split(",");
/** Storage's row in the full-width list, by its name as the app says it. */
const STORAGE = { en: /^Storage$/, ur: /^اسٹوریج$/ };

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5247, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });

const open = async (width, lang, flags = `${V2_FLAGS},${LAUNCH_FLAGS},v21_panel_flyout`, extra = "") => {
  const page = await browser.newPage({ viewport: { width, height: HEIGHT }, colorScheme: "dark", reducedMotion: "reduce" });
  // A busy machine serves the fixture slowly; the waits are for it to load, not a measure of anything.
  page.setDefaultTimeout(120_000);
  // Urdu as the app has it: the account's language (with v21_urdu), not only the window turned right to left.
  await page.goto(`${base}scripts/screens/index.html?screen=settings&theme=dark&uiflags=${flags}${lang === "ur" ? ",v21_urdu&applang=ur" : ""}&platform=macos&lights=1${extra}`);
  await page.locator('nav[data-nav="main"]').waitFor();
  await page.locator("[data-v2=settings]").first().waitFor();
  return page;
};
const list = (page) => page.getByTestId("nav-panel");
/** The list open (a page's own "Show groups" asks for it, as the title row's toggle does). */
const showList = async (page) => {
  // Asked again until it shows: the window may still be switching to the account's language when first asked.
  for (let i = 0; i < 120 && !(await list(page).isVisible().catch(() => false)); i += 1) {
    await page.evaluate(() => window.dispatchEvent(new Event("echoledger:show-panel")));
    await page.waitForTimeout(500);
  }
  await list(page).locator(".el-panel__body li button").first().waitFor();
};
const groups = (page) => list(page).locator(".el-panel__body li button");
const settle = (page) => page.evaluate(() => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r))));

/** Where the list and the page are, and what is wrong with them for the state expected. */
const measure = (page, beside, lang) => page.evaluate(([beside, lang]) => {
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
  // A row's line under its name starts where the name starts (its own direction or not), and Urdu is spoken.
  const text = (e) => { const r = document.createRange(); r.selectNodeContents(e); return r.getBoundingClientRect(); };
  const listRtl = getComputedStyle(panel).direction === "rtl";
  // The line seen is drawn from its data-line (PlacePanels' Row): measured as words in its place, a copy of it with the
  // words in it and nothing drawn.
  for (const line of panel.querySelectorAll(".el-nav-item__line")) {
    const name = line.parentElement.querySelector(".el-nav-item__label");
    const copy = line.cloneNode(false);
    copy.removeAttribute("data-line");
    copy.textContent = line.dataset.line;
    line.replaceWith(copy);
    const box = text(copy);
    copy.replaceWith(line);
    const off = listRtl ? Math.abs(box.right - text(name).right) : Math.abs(box.left - text(name).left);
    if (off > 2) problems.push(`"${line.dataset.line}" is not under "${name.textContent}" at its start (${Math.round(off)} px off)`);
  }
  if (lang === "ur" && !/[\u0600-\u06FF]/.test(panel.querySelector(".el-panel__title")?.textContent ?? "")) problems.push("the list does not speak Urdu");
  if (lang === "ur" && !listRtl) problems.push("the list is not right to left");
  return problems;
}, [beside, lang]);

/** The full-width list (no panel): Storage's name at the row's start, its value at the end; what is wrong. */
const fullList = async (width, lang) => {
  const page = await open(width, lang, `${V2_FLAGS},${LAUNCH_FLAGS}`.split(",").filter((f) => f !== "ui_v2.library").join(","));
  const row = page.locator(".el-shell__main .el-row").filter({ has: page.locator(".el-row__title", { hasText: STORAGE[lang] }) }).first();
  await row.scrollIntoViewIfNeeded();
  await page.waitForTimeout(400);
  const problems = await row.evaluate((r, lang) => {
    const text = (e) => { const g = document.createRange(); g.selectNodeContents(e); return g.getBoundingClientRect(); };
    const title = r.querySelector(".el-row__title");
    const value = r.querySelector(".el-row__value");
    if (!title || !value) return ["Storage's row has no name or value"];
    const rtl = getComputedStyle(r).direction === "rtl";
    const t = text(title), v = text(value), box = r.getBoundingClientRect();
    const out = [];
    if (rtl ? v.right > t.left + 1 : v.left < t.right - 1) out.push(`its value "${value.textContent}" is not at the row's end`);
    if (v.left < box.left - 1 || v.right > box.right + 1) out.push(`its value "${value.textContent}" is past the row's edges`);
    if (lang === "ur" && !rtl) out.push("the list is not right to left");
    if (lang === "ur" && !/[\u0600-\u06FF]/.test(title.textContent)) out.push("the list does not speak Urdu");
    return out;
  }, lang);
  for (const problem of problems) failures.push(`${lang} full-width list ${width} px, Storage: ${problem}`);
  await page.screenshot({ path: join(out, `${prefix}-list-${width}-${lang}-dark.png`) });
  await page.close();
};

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
      for (const problem of await measure(page, beside, lang)) failures.push(`${lang} ${pinned ? "pinned" : "opened"} ${width} px, ${name}: ${problem}`);
      if (pinned && width === 945) {
        const selected = await strayDrag(page);
        if (selected) failures.push(`${lang} 945 px, ${name}: a drag over the page selected "${selected.slice(0, 60)}"`);
      }
    }
  }
  await page.close();
};

/** Change plan's rows: each line (a name, the line under it) at the row's start edge; what is wrong. */
const changePlan = async (width, lang) => {
  const page = await open(width, lang, `${V2_FLAGS},${LAUNCH_FLAGS},v21_panel_flyout`, "&plan=business&plandown=1");
  await page.waitForTimeout(1000);
  await page.evaluate(() => window.dispatchEvent(new CustomEvent("echoledger:open-settings-section", { detail: "plan" })));
  await page.locator("#plans-below [data-testid=plan-pro] button").first().click();
  await page.locator("[data-testid=change-plan-rows]").first().waitFor();
  await page.waitForTimeout(800);
  const problems = await page.evaluate(() => {
    const text = (e) => { const r = document.createRange(); r.selectNodeContents(e); return r.getBoundingClientRect(); };
    const out = [];
    for (const row of document.querySelectorAll("[data-testid=change-plan-rows] .el-change-row")) {
      const main = row.querySelector(".el-change-row__main").getBoundingClientRect();
      const rtl = getComputedStyle(row).direction === "rtl";
      for (const line of row.querySelectorAll(".el-change-row__title, .el-change-row__sub")) {
        const off = rtl ? Math.abs(text(line).right - main.right) : Math.abs(text(line).left - main.left);
        if (off > 2) out.push(`"${line.textContent}" is not at its row's start (${Math.round(off)} px off)`);
      }
    }
    return out;
  });
  for (const problem of problems) failures.push(`${lang} change plan ${width} px: ${problem}`);
  await page.screenshot({ path: join(out, `${prefix}-plan-${width}-${lang}-dark.png`) });
  await page.close();
};

for (const lang of LANGS) {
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
  if (PICTURES_ONLY) continue;
  for (const pinned of [false, true]) await sweep(lang, pinned);
  for (const width of [860, 1280]) await fullList(width, lang);
  await changePlan(860, lang);
}

await browser.close();
await server.close();
console.log(`pictures: ${out}`);
if (failures.length) {
  console.log(`${failures.length} checks failed:\n${failures.join("\n")}`);
  process.exit(1);
}
if (!PICTURES_ONLY) console.log("every Settings page, 780–1199 px, opened and pinned, and the full-width list, English and Urdu: as expected");
