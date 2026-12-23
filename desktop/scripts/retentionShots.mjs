// Settings › Storage › Keep recordings for and What to delete (STO-A), in the screens fixture with every v2 flag on and the
// account saying how long recordings are kept (&keep=1: the server's docs/api-samples/settings_retention_locked.json, 14
// days chosen, 7, 14 and 30 open, 60 and 90 in Pro, Never delete in Business), on a
// Mac window of 1280 × 800, English and Urdu ("&applang=ur" with v21_urdu), light and dark. Each picture is
// docs/v2/design-review/RET-01/desktop/<scene>-<lang>-<theme>.png:
//   row       Storage's page at Keep recordings for: the two rows and the line under them
//   choices   Keep recordings for's choices open: 60 and 90 days with Pro's tag, Custom…, Never delete with Business's
//   custom    Custom… with 21 days typed, and the line saying what goes
//   confirm   7 days chosen: what the server would move to Trash now, asked before it is saved
// The group is opened by its place in the panel and the row by its id, never by an English name, so the same run works
// in either language; the run fails when a scene doesn't show. KEEP_SCENES=confirm,choices takes only those.
//   node scripts/retentionShots.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.KEEP_OUT ?? join(desktop, "..", "docs", "v2", "design-review", "RET-01", "desktop");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
// The repository's folder too: the fixture reads the server's sample from docs/api-samples.
const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5291, strictPort: false, fs: { allow: [join(desktop, "..")] } } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
const scenes = (process.env.KEEP_SCENES ?? "row,choices,custom,confirm").split(",").map((s) => s.trim()).filter(Boolean);
/** Storage's place among the panel's groups (its own row, after Privacy & data). */
const STORAGE_GROUP = 4;

const openStorage = async (page) => {
  const rows = page.locator(".el-panel .el-nav-list .el-nav-item--row");
  if (!(await rows.count())) await page.locator('.el-rail__item[data-place="settings"]').first().click();
  await rows.nth(STORAGE_GROUP).click();
  await page.locator('[data-v2="settings-group"]').first().waitFor();
  await page.waitForTimeout(400);
  const row = page.locator('[id="setting-storage.retention"]');
  await row.waitFor();
  await row.evaluate((el) => el.scrollIntoView({ block: "center" }));
  return row;
};

try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      for (const scene of scenes) {
        const page = await browser.newPage({ viewport: { width: 1280, height: 800 }, colorScheme: theme, reducedMotion: "reduce" });
        page.setDefaultTimeout(120_000);
        const urdu = lang === "ur" ? ",v21_urdu" : "";
        await page.goto(`${base}scripts/screens/index.html?screen=settings&keep=1&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}&platform=macos&lights=1&theme=${theme}${lang === "ur" ? "&applang=ur" : ""}`);
        await page.locator('[data-v2="settings"], [data-v2="settings-group"]').first().waitFor();
        if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
        await page.waitForTimeout(800);
        const row = await openStorage(page);
        if (scene !== "row") {
          await row.getByRole("combobox").click();
          await page.getByRole("listbox").waitFor();
        }
        if (scene === "custom") {
          await page.locator('[role="listbox"] [role="option"]').nth(5).click();
          const dialog = page.getByRole("dialog");
          await dialog.waitFor();
          await dialog.locator("input").fill("21");
        }
        if (scene === "confirm") {
          await page.getByRole("option").first().click();
          await page.getByRole("alertdialog").waitFor();
        }
        await page.mouse.move(0, 0);
        await page.evaluate(() => document.fonts.ready);
        await page.waitForTimeout(500);
        const name = `${scene}-${lang}-${theme}`;
        await page.screenshot({ path: join(out, `${name}.png`) });
        const at = await page.evaluate(() => `${document.documentElement.lang || "-"}/${document.documentElement.dir || "-"}`);
        console.log(`${name}: ${at}`);
        if (lang === "ur" && at !== "ur/rtl") problems.push(`${name}: the window is ${at}, not ur/rtl`);
        await page.close();
      }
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
