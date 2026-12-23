// AIX-01: Export ▸ For AI, with screens, in the screens fixture (every v2 flag on, 1280 × 860, Windows' own menus: a
// Mac shows the system's menu, which a browser can't draw), English and Urdu (right to left), light and dark:
//   recording-export-<lang>-<theme>.png   the recording page's Export, with its "For AI, with screens" group (ZIP, PDF)
//   library-menu-<lang>-<theme>.png       a recording's right-click menu with "For AI, with screens" › ZIP, PDF open
// Saved under docs/design/screens/desktop/aix-01/. The run fails when the entry or its two formats are missing, or the
// Urdu page is not right to left.
//   node scripts/aiExportMenus.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "aix-01");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const WORDS = {
  en: { entry: "For AI, with screens", library: "Library" },
  ur: { entry: "AI کے لیے، اسکرینز کے ساتھ", library: "لائبریری" },
};
const strip = (s) => (s ?? "").replace(/[⁦-⁩‎‏]/g, "").replace(/\s+/g, " ").trim();

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5291, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

/** The words of every menu item open now, as drawn. */
const menuWords = (page) => page.evaluate(() => [...document.querySelectorAll('[role="menu"] [role^="menuitem"], [role="menu"] [role="group"]')]
  .map((m) => (m.getAttribute("aria-label") ?? m.textContent ?? "").trim()));

try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      const name = `${lang}-${theme}`;
      const page = await browser.newPage({ viewport: { width: 1280, height: 860 }, colorScheme: theme, reducedMotion: "reduce" });
      page.setDefaultTimeout(120_000);
      await page.addInitScript(() => Object.defineProperty(Navigator.prototype, "platform", { get: () => "Win32", configurable: true }));
      const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
      await page.goto(`${base}scripts/screens/index.html?screen=library&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}&platform=windows`);
      const toolbar = page.locator(".el-recording__actions[role=toolbar]");
      await toolbar.waitFor();
      await page.waitForTimeout(600);
      const dir = await page.evaluate(() => document.documentElement.dir || "ltr");
      if (lang === "ur" && dir !== "rtl") problems.push(`${name}: not right to left`);
      const entry = lang === "en" ? WORDS.en.entry : WORDS.ur.entry;

      // The recording page's Export: the transcript's formats, then the For AI group.
      await toolbar.locator('button[aria-haspopup="menu"]').filter({ has: page.locator("svg") }).last().click();
      await page.locator('[role="menu"]').first().waitFor();
      await page.waitForTimeout(250);
      let words = (await menuWords(page)).map(strip);
      if (!words.some((w) => w.includes(entry))) {
        // The last menu button was another one: open the one whose menu has the transcript's formats.
        await page.keyboard.press("Escape");
        for (const button of await toolbar.locator('button[aria-haspopup="menu"]').all()) {
          await button.click();
          await page.waitForTimeout(200);
          words = (await menuWords(page)).map(strip);
          if (words.some((w) => w.includes(entry))) break;
          await page.keyboard.press("Escape");
        }
      }
      if (!words.some((w) => w.includes(entry))) problems.push(`recording-export-${name}: no "${entry}" group (${words.join(" | ")})`);
      if (!words.includes("ZIP (.zip)") || !words.includes("PDF (.pdf)")) problems.push(`recording-export-${name}: ZIP or PDF missing`);
      await page.mouse.move(0, 0);
      await page.screenshot({ path: join(out, `recording-export-${name}.png`) });
      await page.keyboard.press("Escape");
      await page.waitForTimeout(150);

      // Back to the list: a recording's right-click menu, with For AI, with screens › open.
      await page.getByRole("button", { name: WORDS[lang].library, exact: true }).last().click();
      const rows = page.locator("button[data-row-id]");
      await rows.nth(1).waitFor();
      await page.waitForTimeout(300);
      const box = await rows.nth(1).boundingBox();
      await page.mouse.click(box.x + Math.min(200, box.width / 2), box.y + box.height / 2, { button: "right" });
      const menu = page.locator('[role="menu"]').first();
      await menu.waitFor();
      const item = page.getByRole("menuitem", { name: entry, exact: false }).first();
      if (!(await item.count())) {
        problems.push(`library-menu-${name}: no "${entry}"`);
      } else {
        await item.hover();
        await page.waitForTimeout(350);
        words = (await menuWords(page)).map(strip);
        if (!words.includes("ZIP (.zip)") || !words.includes("PDF (.pdf)")) problems.push(`library-menu-${name}: its ZIP or PDF missing (${words.join(" | ")})`);
      }
      await page.screenshot({ path: join(out, `library-menu-${name}.png`) });
      console.log(`${name}: dir ${dir}`);
      await page.close();
    }
  }
} finally {
  await browser.close();
  await server.close();
}
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
