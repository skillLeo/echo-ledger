// Screen help on the Call Assistant card's window (CA-C1, CA-C2, CA-C4; wireframe 7.7), window-only pictures: the
// answer's Say and Code views, a change with its diff and Apply to my project, the project folder's search, the
// switch's first-time line and the plan's upgrade line; English and Urdu, light and dark, into
// docs/design/screens/desktop/screen-help/<scene>-<lang>-<theme>.png. The run fails when a scene misses its main words.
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
  ["say", null, "Look at screen"],
  ["code", CODE, "OrderController.php"],
  ["change", CODE, "Apply to my project"],
  ["folder", SEARCH, "routes/web.php"],
  ["intro", null, "Nothing is saved."],
  ["upgrade", null, "See plans"],
];
const problems = [];
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      for (const [scene, press, words] of SCENES) {
        const page = await browser.newPage({ viewport: { width: 560, height: 760 }, reducedMotion: "reduce", deviceScaleFactor: 2 });
        await page.goto(`${base}scripts/screens/screenHelp.html?scene=${scene === "code" ? "say" : scene}&theme=${theme}&lang=${lang}`);
        await page.locator('[data-ready="true"]').waitFor({ timeout: 60_000 });
        await page.evaluate(() => document.fonts.ready);
        if (press) await page.getByRole(press[0], { name: lang === "ur" ? press[2] : press[1], exact: true }).click();
        await page.waitForTimeout(300);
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
