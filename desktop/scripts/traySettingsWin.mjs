// PARITY 37-39: Settings › Shortcuts & start-up on Windows at the main window's default size (945 × 719), scrolled to
// its Taskbar rows (Show in the notification area, Show timer on the icon, Show count on the taskbar icon). English and
// Urdu (right to left),
// light and dark, in the screens fixture, window only, into docs/design/screens/desktop/tray-settings-win/
// startup-<lang>-<theme>.png. The run fails when the rows or their title don't show, a row's words are cut, or the
// Mac's Menu bar & Dock shows on Windows.
//   node scripts/traySettingsWin.mjs            (LANGS=ur takes one language)
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "tray-settings-win");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const LANGS = process.env.LANGS ? process.env.LANGS.split(",") : ["en", "ur"];
const IDS = ["app.tray_icon", "app.tray_timer", "app.taskbar_badge"];

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5294, strictPort: false, fs: { allow: [join(desktop, "..")] } } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

try {
  for (const lang of LANGS) {
    for (const theme of ["light", "dark"]) {
      const name = `startup-${lang}-${theme}`;
      const page = await browser.newPage({ viewport: { width: 945, height: 719 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
      page.setDefaultTimeout(60_000);
      await page.addInitScript(() => Object.defineProperty(Navigator.prototype, "platform", { get: () => "Win32", configurable: true }));
      const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
      await page.goto(`${base}scripts/screens/index.html?screen=settings&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}&platform=windows`);
      if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
      await page.locator("[data-v2=settings]").first().waitFor();
      await page.waitForTimeout(1000);
      await page.evaluate((id) => window.dispatchEvent(new CustomEvent("echoledger:open-settings-section", { detail: id })), IDS[0]);
      await page.waitForTimeout(1500);
      const seen = await page.evaluate((ids) => {
        const rows = ids.map((id) => {
          const el = document.querySelector(`[data-setting="${id}"]`) ?? document.getElementById(`setting-${id}`);
          if (!el) return null;
          const texts = [...el.querySelectorAll(".el-row__title, .el-row__meta-text")];
          return { id, cut: texts.some((x) => x.scrollWidth > x.clientWidth + 1 || x.scrollHeight > x.clientHeight + 1), words: el.textContent };
        });
        // Only the page's own scroll area moves, so the rows sit in the middle of the window.
        const first = document.querySelector(`[data-setting="${ids[0]}"]`) ?? document.getElementById(`setting-${ids[0]}`);
        let area = first?.parentElement ?? null;
        while (area && !(/(auto|scroll)/.test(getComputedStyle(area).overflowY) && area.scrollHeight > area.clientHeight + 1)) area = area.parentElement;
        if (first && area) area.scrollTop += first.getBoundingClientRect().top - area.getBoundingClientRect().top - area.clientHeight / 2;
        const titles = [...document.querySelectorAll("h3")].map((h) => h.textContent ?? "");
        return { rows, titles };
      }, IDS);
      seen.rows.forEach((row, i) => {
        if (!row) problems.push(`${name}: ${IDS[i]} didn't show`);
        else if (row.cut) problems.push(`${name}: ${row.id}'s words are cut: ${row.words}`);
      });
      const tray = lang === "ur" ? "ٹاسک بار" : "Taskbar";
      const dock = lang === "ur" ? "مینو بار اور Dock" : "Menu bar & Dock";
      if (!seen.titles.includes(tray)) problems.push(`${name}: no "${tray}" title (${seen.titles.join(" | ")})`);
      if (seen.titles.includes(dock)) problems.push(`${name}: the Mac's "${dock}" shows on Windows`);
      await page.mouse.move(0, 0);
      await page.evaluate(() => document.fonts.ready);
      await page.waitForTimeout(600);
      await page.screenshot({ path: join(out, `${name}.png`) });
      console.log(`${name}: done`);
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
