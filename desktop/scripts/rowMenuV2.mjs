// The rows with one menu (flag row_menu_v2): no hover buttons or tick box, one arrow under the time, the app's own menu
// from the arrow, a right-click or Shift+F10, kept inside the window (8 px from every edge, flipped up or left, and its
// sub-menus too), and selection mode from the menu's Select. In the screens fixture's Library, 1280 × 800, saved as
// docs/design/screens/desktop/row-menu-v2/<platform>-<lang>-<theme>-<state>.png, <state> one of:
//   hover        the pointer on a row: its arrow shows, the time stays
//   arrow        the arrow's menu, just below it, right edges lined up
//   right-click  a right-click in the middle of a row: the menu at the pointer
//   flipped      a right-click near the window's bottom-right corner: the menu opens up and to the left, and its
//                "Move to project" sub-menu opens to the left
//   keyboard     Shift+F10 on the focused row: the menu from its arrow
//   selecting    the menu's Select, then a second row clicked: tick boxes on every row and the top bar
// Mac and Windows, light and dark in English; the Mac in Urdu (right to left), light and dark.
//   node scripts/rowMenuV2.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir, readFile } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.ROW_MENU_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "row-menu-v2");
const ur = JSON.parse(await readFile(join(desktop, "src", "i18n", "ur.json"), "utf8"));
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const WIDTH = 1280;
const HEIGHT = 800;
const SETS = [
  ["macos", "en", "light"], ["macos", "en", "dark"], ["windows", "en", "light"], ["windows", "en", "dark"],
  ["macos", "ur", "light"], ["macos", "ur", "dark"],
];
const only = process.argv.find((a) => a.startsWith("--only="))?.split("=")[1]?.split(",");

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5291, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });

const word = (lang, en) => (lang === "ur" ? ur[en] ?? en : en);
const settle = (page) => page.evaluate(() => document.fonts.ready).then(() => page.waitForTimeout(500));

async function open(platform, lang, theme) {
  const page = await browser.newPage({ viewport: { width: WIDTH, height: HEIGHT }, colorScheme: theme, reducedMotion: "reduce" });
  page.setDefaultTimeout(180_000);
  // The menu shows this system's keys from navigator.platform, which is this Mac's unless it says otherwise.
  await page.addInitScript((p) => Object.defineProperty(Navigator.prototype, "platform", { get: () => p, configurable: true }), platform === "macos" ? "MacIntel" : "Win32");
  const where = platform === "windows" ? "&platform=windows" : "&platform=macos&lights=1";
  const urdu = lang === "ur" ? "&lang=ur&applang=ur" : "";
  await page.goto(`${base}scripts/screens/index.html?screen=library&theme=${theme}${where}${urdu}&uiflags=${FLAGS},${LAUNCH_FLAGS},v21_urdu,row_menu_v2`);
  // The fixture opens a recording; its Back (the last "Library" in the window) shows the list.
  await page.getByRole("button", { name: word(lang, "Library"), exact: true }).last().click();
  await page.locator(".el-rec--menu-v2").first().waitFor();
  await page.evaluate(() => document.querySelectorAll("*").forEach((el) => { if (el.scrollTop) el.scrollTop = 0; }));
  await page.mouse.move(0, 0);
  await page.evaluate(() => (document.activeElement instanceof HTMLElement ? document.activeElement.blur() : undefined));
  await settle(page);
  return page;
}

/** The list's rows wholly in the window, top to bottom. */
const rows = async (page) => {
  const all = page.locator(".el-lib-list li.el-rec--menu-v2");
  const shown = [];
  for (let i = 0; i < (await all.count()); i++) {
    const box = await all.nth(i).boundingBox();
    if (box && box.y >= 0 && box.y + box.height <= HEIGHT) shown.push({ row: all.nth(i), box });
  }
  return shown;
};

const menu = (page) => page.locator(".el-menu--row").first();

const STATES = {
  async hover(page) {
    const [, second] = await rows(page);
    await second.row.hover({ position: { x: second.box.width / 2, y: second.box.height / 2 } });
  },
  async arrow(page) {
    const [, second] = await rows(page);
    await second.row.hover();
    await second.row.locator(".el-rec__chevron").click();
    await menu(page).waitFor();
  },
  async "right-click"(page) {
    const shown = await rows(page);
    const { box } = shown[Math.min(2, shown.length - 1)];
    await page.mouse.click(box.x + box.width * 0.45, box.y + box.height / 2, { button: "right" });
    await menu(page).waitFor();
  },
  async flipped(page, lang) {
    const shown = await rows(page);
    const { box } = shown[shown.length - 1];
    // Near the corner the menu can't open towards: bottom-right in English, bottom-left in Urdu.
    const x = lang === "ur" ? box.x + 24 : box.x + box.width - 24;
    await page.mouse.click(x, box.y + box.height / 2, { button: "right" });
    await menu(page).waitFor();
    await menu(page).getByRole("menuitem", { name: word(lang, "Move to project") }).hover();
    await page.locator(".el-menu--row .el-menu").first().waitFor();
  },
  async keyboard(page) {
    const [first] = await rows(page);
    await first.row.locator("button[data-row-id]").focus();
    await page.keyboard.press("Shift+F10");
    await menu(page).waitFor();
  },
  async selecting(page, lang) {
    const [first, second] = await rows(page);
    await first.row.locator(".el-rec__chevron").click({ force: true });
    await menu(page).getByRole("menuitem", { name: word(lang, "Select") }).click();
    // In selection mode a click ticks a row (a Ctrl-click on this Mac would be a right-click).
    await second.row.locator("button[data-row-id]").click();
    await page.mouse.move(0, 0);
  },
};

try {
  for (const [platform, lang, theme] of SETS) {
    for (const [state, go] of Object.entries(STATES)) {
      if (only && !only.includes(state)) continue;
      const page = await open(platform, lang, theme);
      await go(page, lang, platform);
      await settle(page);
      const file = join(out, `${platform}-${lang}-${theme}-${state}.png`);
      await page.screenshot({ path: file });
      if (state === "flipped" || state === "right-click" || state === "arrow") {
        // The menu must sit inside the window, 8 px from every edge.
        const box = await menu(page).boundingBox();
        if (!box || box.x < 8 || box.y < 8 || box.x + box.width > WIDTH - 8 || box.y + box.height > HEIGHT - 8) {
          throw new Error(`${file}: the menu is not 8 px inside the window (${JSON.stringify(box)})`);
        }
      }
      console.log(file);
      await page.close();
    }
  }
} finally {
  await browser.close();
  await server.close();
}
