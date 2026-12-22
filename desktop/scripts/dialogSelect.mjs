// D-235: an open choice list (Select) inside a dialog showed cut off by the dialog's body. The recording page's Move to
// project dialog in the screens fixture with its list open, in English and in Urdu (right to left), light and dark, on a
// Mac window at 1280 × 800. Each picture is docs/design/screens/desktop/d-235/<lang>-<theme>.png, of the fixture's page
// only. The run fails when the list's last option can't be seen (something over it, or the list clipped).
//   node scripts/dialogSelect.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "d-235");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5281, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
const WORDS = {
  en: { actions: "Recording actions", move: "Move to project…", dialog: "Move to project" },
  ur: { actions: "ریکارڈنگ کے اختیارات", move: "پروجیکٹ میں منتقل کریں…", dialog: "پروجیکٹ میں منتقل کریں" },
};
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      const page = await browser.newPage({ viewport: { width: 1280, height: 800 }, reducedMotion: "reduce" });
      page.setDefaultTimeout(120_000);
      const urdu = lang === "ur" ? ",v21_urdu&applang=ur" : "";
      await page.goto(`${base}scripts/screens/index.html?screen=library&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}&platform=macos&lights=1&theme=${theme}`);
      await page.locator('nav[data-nav="main"]').waitFor();
      if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
      await page.waitForTimeout(1000);
      const w = WORDS[lang];
      await page.getByRole("button", { name: w.actions }).first().click();
      await page.getByRole("menuitem", { name: w.move }).click();
      const dialog = page.getByRole("dialog", { name: w.dialog });
      await dialog.waitFor();
      await dialog.getByRole("combobox").first().click();
      const list = page.getByRole("listbox").first();
      await list.waitFor();
      await page.waitForTimeout(400);
      await page.mouse.move(0, 0);
      const name = `${lang}-${theme}`;
      await page.screenshot({ path: join(out, `${name}.png`) });
      // The last option is on top where it is drawn: nothing covers it and nothing clips it.
      const seen = await page.evaluate(() => {
        const options = [...document.querySelectorAll('[role="listbox"] [role="option"]')];
        const last = options.at(-1);
        if (!last) return { ok: false, why: "no options" };
        const box = last.getBoundingClientRect();
        const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
        const body = document.querySelector('[role="dialog"] .el-dialog__body')?.getBoundingClientRect();
        return { ok: !!hit && last.contains(hit), count: options.length, beyondBody: body ? box.bottom > body.bottom : false };
      });
      console.log(`${name}: ${seen.count} options; the last one seen ${seen.ok}; reaches past the dialog's body ${seen.beyondBody}; dir ${await page.evaluate(() => document.documentElement.dir || "-")}`);
      if (!seen.ok) problems.push(`${name}: the list's last option can't be seen`);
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
