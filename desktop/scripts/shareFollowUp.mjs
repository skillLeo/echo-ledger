// V23-11: Settings › Screen-share privacy with ca_privacy_v2: the account's switch first ("Private during calls"), the
// four windows' rows with their state in colour and, for one the account's switch made private, the reason ("Set for
// your account"); the main window's timed hide; Learn more. English and Urdu, light and dark, the page only (the
// screens harness, "share=account": the card private for the account, the captions shown by the person).
// Saved under docs/design/screens/desktop/v23-11-share/.
//   node scripts/shareFollowUp.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "v23-11-share");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5291, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      const page = await browser.newPage({ viewport: { width: 1280, height: 900 }, reducedMotion: "reduce" });
      page.setDefaultTimeout(120_000);
      const urdu = lang === "ur" ? ",v21_urdu&applang=ur" : "";
      await page.goto(`${base}scripts/screens/index.html?screen=settings&plan=pro&platform=windows&theme=${theme}&share=account&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}`);
      await page.locator('[data-v2="settings"], [data-v2="settings-group"]').first().waitFor();
      if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
      // The rail's Settings, then the group that holds Screen-share privacy (the same as the Urdu set's).
      const rows = page.locator(".el-panel .el-nav-list .el-nav-item--row");
      if (!(await rows.count())) await page.locator('.el-rail__item[data-place="settings"]').first().click();
      await rows.nth(2).click();
      await page.locator('[data-setting="share_privacy.calls"]').first().waitFor();
      await page.locator('[data-setting="share_privacy.card"] [data-testid="share-line-reason"]').first().waitFor();
      await page.keyboard.press("Escape");
      await page.evaluate(() => document.querySelector('[data-setting="share_privacy.calls"]')?.scrollIntoView({ block: "center" }));
      await page.locator('[data-setting="share_privacy.learn"] button').first().click();
      await page.locator('[data-testid="share-learn-more"]').waitFor();
      await page.waitForTimeout(600);
      await page.mouse.move(0, 0);
      const name = `settings-${lang}-${theme}`;
      // The group with the switch, the rows and Learn more, and its footnote: the page's part this change is about.
      await page.locator('[data-setting="share_privacy.calls"]').locator("xpath=ancestor::section[1]").screenshot({ path: join(out, `${name}.png`) });
      const at = await page.evaluate(() => `${document.documentElement.lang || "-"}/${document.documentElement.dir || "-"}`);
      if (lang === "ur" && at !== "ur/rtl") problems.push(`${name}: ${at}`);
      await page.close();
    }
  }
} finally {
  await browser.close();
  await server.close();
}
if (problems.length) {
  console.error(problems.join("\n"));
  process.exitCode = 1;
}
