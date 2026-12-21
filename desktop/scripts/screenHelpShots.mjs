// Screen help on the Call Assistant card's window (CA-C1, CA-C2, CA-C4; wireframe 7.7; V23-18), window-only pictures:
// an explanation with the last look and the chips, its Code view, the line to say while it looks, a change with its
// steps and the time line, an SQL write with its amber line, an error with See plans, the secrets question, the limits
// line, the first-time sheet, the list after the call, the project folder's search and the plan's upgrade line;
// English and Urdu, light and dark, into docs/design/screens/desktop/screen-help/<scene>-<lang>-<theme>.png. The run
// fails when a scene misses its main words.
//   node scripts/screenHelpShots.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "screen-help");
const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5271, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
/** Each scene, the button pressed before the picture (if any), and words it must show in English. */
const CODE = ["radio", "Code", "کوڈ"];
const SEARCH = ["button", "Search files", "فائلیں تلاش کریں"];
const SCENES = [
  ["explain", null, "Look closer"],
  ["code", CODE, "Check before you run it."],
  ["looking", null, "Let me take a quick look at this."],
  ["change", CODE, "Steps (for you, not to read out)"],
  ["sql", CODE, "This changes data. Check it before you run it."],
  ["error", null, "You've used this month's screen looks."],
  ["secrets", null, "This screen seems to show a password or key. Send it anyway?"],
  ["limits", null, "3 screen looks left"],
  ["sheet", null, "Turn on screen help?"],
  ["after", null, "Copy all"],
  ["folder", SEARCH, "routes/web.php"],
  ["upgrade", null, "See plans"],
];
const problems = [];
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      for (const [scene, press, words] of SCENES) {
        const page = await browser.newPage({ viewport: { width: 560, height: 900 }, reducedMotion: "reduce", deviceScaleFactor: 2 });
        await page.goto(`${base}scripts/screens/screenHelp.html?scene=${scene === "code" ? "explain" : scene}&theme=${theme}&lang=${lang}`);
        await page.locator('[data-ready="true"]').waitFor({ timeout: 60_000 });
        await page.evaluate(() => document.fonts.ready);
        if (press) await page.getByRole(press[0], { name: lang === "ur" ? press[2] : press[1], exact: true }).click();
        await page.waitForTimeout(300);
        // The window as tall as the card needs: the answer's room keeps its content, never a blank band.
        const slack = await page.evaluate(() => {
          const body = document.querySelector(".el-assist__body");
          if (!body) return 0;
          const used = [...body.children].reduce((sum, el) => sum + el.getBoundingClientRect().height, 0);
          return Math.max(0, Math.floor(body.getBoundingClientRect().height - used - 24));
        });
        if (slack > 0) {
          await page.setViewportSize({ width: 560, height: 900 - slack });
          await page.waitForTimeout(150);
        }
        const name = `${scene}-${lang}-${theme}`;
        const text = await page.locator("[data-testid=assist-card]").textContent();
        if (lang === "en" && !text?.includes(words)) problems.push(`${name}: "${words}" missing`);
        await page.screenshot({ path: join(out, `${name}.png`) });
        console.log(name);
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
