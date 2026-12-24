// Labels v2 on the rows (flag labels_v2, with row_menu_v2): in the screens fixture's Library, saved as
// docs/design/screens/desktop/labels-v2/<lang>-<theme>-<state>.png, <state> one of:
//   chips        the rows at rest, 1280 wide: each row's labels as chips (mark and name)
//   narrow       the same at 800 wide (the list narrower than 720): the marks alone, named on hover
//   list         a row's menu with its Labels list open: the search field, each label's mark, ticks
//   search       "fo" typed in the field: the labels that match
//   create       a name no label has typed: Create label "Lahore"
//   key-l        L on a focused row: the Labels list on its own, under the row's arrow
//   selection    two rows ticked, the top bar's Labels: the list for both
// On the Mac, light and dark, in English and in Urdu (right to left).
//   node scripts/labelsV2.mjs [--only=list,create]
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir, readFile } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.LABELS_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "labels-v2");
const ur = JSON.parse(await readFile(join(desktop, "src", "i18n", "ur.json"), "utf8"));
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const HEIGHT = 800;
const SETS = [["en", "light"], ["en", "dark"], ["ur", "light"], ["ur", "dark"]];
const only = process.argv.find((a) => a.startsWith("--only="))?.split("=")[1]?.split(",");

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5293, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });

const word = (lang, en) => (lang === "ur" ? ur[en] ?? en : en);
const settle = (page) => page.evaluate(() => document.fonts.ready).then(() => page.waitForTimeout(500));

async function open(lang, theme, width = 1280) {
  const page = await browser.newPage({ viewport: { width, height: HEIGHT }, colorScheme: theme, reducedMotion: "reduce" });
  page.setDefaultTimeout(180_000);
  const urdu = lang === "ur" ? "&lang=ur&applang=ur" : "";
  await page.goto(`${base}scripts/screens/index.html?screen=library&theme=${theme}&platform=macos&lights=1${urdu}&uiflags=${FLAGS},${LAUNCH_FLAGS},v21_urdu,row_menu_v2,labels_v2`);
  // The fixture opens a recording; its Back (the last "Library" in the window) shows the list.
  await page.getByRole("button", { name: word(lang, "Library"), exact: true }).last().click();
  await page.locator(".el-rec--menu-v2").first().waitFor();
  await page.evaluate(() => document.querySelectorAll("*").forEach((el) => { if (el.scrollTop) el.scrollTop = 0; }));
  await page.mouse.move(0, 0);
  await page.evaluate(() => (document.activeElement instanceof HTMLElement ? document.activeElement.blur() : undefined));
  await settle(page);
  return page;
}

/** The first row that carries a label (its chips are what the pictures show). */
const labelled = (page) => page.locator(".el-lib-list li.el-rec--menu-v2:has(.el-rec__label)").first();
const labelsList = (page, lang) => page.getByRole("menu", { name: word(lang, "Labels") });
const field = (page, lang) => page.getByRole("textbox", { name: word(lang, "Search labels") });

async function rowLabels(page, lang) {
  const row = labelled(page);
  await row.hover();
  await row.locator(".el-rec__chevron").click();
  // A hover opens it (a click after the hover would close it again).
  await page.locator(".el-menu--row").first().getByRole("menuitem", { name: word(lang, "Labels") }).hover();
  await labelsList(page, lang).waitFor();
}

const STATES = {
  chips: async () => undefined,
  narrow: async () => undefined,
  list: rowLabels,
  async search(page, lang) {
    await rowLabels(page, lang);
    await field(page, lang).fill(lang === "ur" ? "ان" : "fo");
  },
  async create(page, lang) {
    await rowLabels(page, lang);
    await field(page, lang).fill(lang === "ur" ? "لاہور" : "Lahore");
  },
  async "key-l"(page, lang) {
    await labelled(page).locator("button[data-row-id]").focus();
    await page.keyboard.press("l");
    await labelsList(page, lang).waitFor();
  },
  async selection(page, lang) {
    const rows = page.locator(".el-lib-list li.el-rec--menu-v2");
    await rows.nth(0).locator(".el-rec__chevron").click({ force: true });
    await page.locator(".el-menu--row").first().getByRole("menuitem", { name: word(lang, "Select") }).click();
    await labelled(page).locator("button[data-row-id]").click();
    // The top bar's Labels (the sidebar's Labels heading has the same name).
    await page.locator('[role="toolbar"] button[aria-haspopup="menu"]', { hasText: word(lang, "Labels") }).click();
    await labelsList(page, lang).waitFor();
  },
};

try {
  for (const [lang, theme] of SETS) {
    for (const [state, go] of Object.entries(STATES)) {
      if (only && !only.includes(state)) continue;
      const page = await open(lang, theme, state === "narrow" ? 800 : 1280);
      await go(page, lang);
      await settle(page);
      const file = join(out, `${lang}-${theme}-${state}.png`);
      await page.screenshot({ path: file });
      console.log(file);
      await page.close();
    }
  }
} finally {
  await browser.close();
  await server.close();
}
