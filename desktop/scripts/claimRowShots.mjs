// The claim step in the main window: the Library's Needs you with the row for the recordings made on this computer before
// this sign-in, in Waiting for another account ("3 recordings made on this computer before you signed in", their days,
// Add to <account>, Keep waiting and Delete), and the question Delete asks first. In English and in Urdu (right to left),
// on a Mac, light and dark, at 1280 × 800, in the screens fixture with &uploads=claim. Each picture is
// docs/design/screens/desktop/claim-step/<scene>-<lang>-<theme>.png, the fixture's window only. The run fails when a scene
// doesn't show, when the row's title or one of its buttons is cut, or when a button runs off the row.
//   node scripts/claimRowShots.mjs            (ONLY=row takes that scene only)
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "claim-step");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5277, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
const WORDS = {
  en: { views: "Library views", needs: /^Needs you/, delete: "Delete", question: "Delete all 3 recordings?" },
  ur: { views: "لائبریری کے ویوز", needs: /^آپ کی توجہ چاہیے/, delete: "حذف کریں", question: "تمام" },
};
const SCENES = ["row", "delete-question"];
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      for (const scene of SCENES.filter((s) => !process.env.ONLY || process.env.ONLY.split(",").includes(s))) {
        const words = WORDS[lang];
        const page = await browser.newPage({ viewport: { width: 1280, height: 800 }, colorScheme: theme, reducedMotion: "reduce" });
        page.setDefaultTimeout(120_000);
        const flags = `${FLAGS},${LAUNCH_FLAGS}${lang === "ur" ? ",v21_urdu&applang=ur" : ""}`;
        await page.goto(`${base}scripts/screens/index.html?screen=library&uploads=claim&uiflags=${flags}&platform=macos&lights=1&theme=${theme}`);
        await page.locator('nav[data-nav="main"]').waitFor();
        if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
        await page.waitForTimeout(800);
        await page.getByRole("list", { name: words.views }).getByRole("button", { name: words.needs }).first().click();
        await page.getByTestId("claim-row").waitFor();
        await page.waitForTimeout(600);
        if (scene === "delete-question") {
          await page.getByTestId("claim-row").getByRole("button", { name: words.delete }).click();
          await page.getByRole("alertdialog").waitFor();
          await page.waitForTimeout(400);
        }
        await page.evaluate(() => document.fonts.ready);
        await page.mouse.move(0, 0);
        await page.waitForTimeout(400);
        const name = `${scene}-${lang}-${theme}`;
        // The row keeps its words and its buttons: the title not cut, every button inside the row and the window.
        const fault = await page.evaluate(() => {
          const row = document.querySelector("[data-testid=claim-row]")?.closest("li");
          if (!row) return "no row";
          const title = row.querySelector(".el-row__title");
          // It takes two lines before it is cut (titleLines 2): wider or taller than its box is cut.
          if (title && (title.scrollWidth > title.clientWidth + 1 || title.scrollHeight > title.clientHeight + 1)) return "its title is cut";
          const box = row.getBoundingClientRect();
          for (const button of row.querySelectorAll("button")) {
            const b = button.getBoundingClientRect();
            if (b.left < box.left - 1 || b.right > box.right + 1 || b.right > window.innerWidth) return `“${button.textContent}” runs off the row`;
            if (button.scrollWidth > button.clientWidth + 1) return `“${button.textContent}” is cut`;
          }
          return null;
        });
        const shown = scene === "row" ? !fault : await page.getByRole("alertdialog").getByText(words.question, { exact: false }).first().isVisible().catch(() => false);
        await page.screenshot({ path: join(out, `${name}.png`) });
        console.log(`${name}: ${fault ?? "row whole"}; shown ${shown}`);
        if (fault) problems.push(`${name}: ${fault}`);
        if (!shown) problems.push(`${name}: the scene didn't show`);
        await page.close();
      }
    }
  }
} finally {
  await browser.close();
  await server.close();
}
if (problems.length) {
  console.error(`\n${problems.join("\n")}`);
  process.exit(1);
}
