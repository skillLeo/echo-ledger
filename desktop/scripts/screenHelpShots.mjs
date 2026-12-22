// Screen help on the Call Assistant card's window (CA-C1, CA-C2, CA-C4; wireframe 7.7; V23-18), window-only pictures:
// an explanation with the last look and the chips, its Code view, the look kept in screen moments, the line to say
// while it looks, a change with its steps and the time line, an SQL write with its amber line, an error with See plans,
// the secrets question, the limits line, the first-time sheet, the list after the call, the project folder's search,
// the plan's upgrade line, and a small card (the card's answer whole, the panel scrolling under it); English and Urdu,
// light and dark, into docs/design/screens/desktop/screen-help/<scene>-<lang>-<theme>.png. The run fails when a scene
// misses its main words.
//   node scripts/screenHelpShots.mjs [scene …]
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
// Scrollbars drawn as the app draws them (headless hides every scrollbar by default), so a long code line shows its own.
const browser = await chromium.launch({ ignoreDefaultArgs: ["--hide-scrollbars"] });
await mkdir(out, { recursive: true });
/** Each scene, the button pressed before the picture (if any), words it must show in English, and its fixed height
 * (else the window is as tall as the card needs). */
const CODE = ["radio", "Code", "کوڈ"];
/** The tallest window a scene gets before it is cut to the card's height: a change shows its steps, both files and the
 * chips under them whole (in Urdu too); the list after the call scrolls. */
const tallest = (scene) => (scene === "change" ? 1200 : 960);
const SEARCH = ["button", "Search files", "فائلیں تلاش کریں"];
const SCENES = [
  ["explain", null, "Look closer"],
  ["code", CODE, "Check before you run it."],
  ["kept", null, "Kept in screen moments"],
  ["small", null, "Look at screen", 440],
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
// Only the scenes named on the command line, if any (node scripts/screenHelpShots.mjs change code).
const only = process.argv.slice(2);
const problems = [];
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      for (const [scene, press, words, height] of SCENES) {
        if (only.length && !only.includes(scene)) continue;
        const page = await browser.newPage({ viewport: { width: 560, height: height ?? tallest(scene) }, reducedMotion: "reduce", deviceScaleFactor: 2 });
        await page.goto(`${base}scripts/screens/screenHelp.html?scene=${scene === "code" || scene === "small" ? "explain" : scene}&theme=${theme}&lang=${lang}`);
        await page.locator('[data-ready="true"]').waitFor({ timeout: 60_000 });
        await page.evaluate(() => document.fonts.ready);
        if (press) await page.getByRole(press[0], { name: lang === "ur" ? press[2] : press[1], exact: true }).click();
        await page.waitForTimeout(300);
        // The window as tall as the card needs (the part that takes the room left: the panel, or else the answer), never
        // a blank band.
        const slack = height ? 0 : await page.evaluate(() => {
          const room = document.querySelector(".el-assist > .el-sh") ?? document.querySelector(".el-assist__body");
          if (!room || room.children.length === 0) return 0;
          const box = room.getBoundingClientRect();
          const bottom = Math.max(...[...room.children].map((el) => el.getBoundingClientRect().bottom));
          return Math.max(0, Math.floor(box.bottom - bottom - 24));
        });
        // The small card: its own answer whole above the panel, which scrolls.
        if (height) {
          const whole = await page.evaluate(() => {
            const scroll = document.querySelector(".el-assist__scroll");
            const panel = document.querySelector(".el-assist > .el-sh");
            return !!scroll && !!panel && scroll.scrollHeight <= scroll.clientHeight + 1 && panel.scrollHeight > panel.clientHeight;
          });
          if (!whole) problems.push(`${scene}-${lang}-${theme}: the card's answer is cut, or the panel doesn't scroll`);
        }
        if (slack > 0) {
          await page.setViewportSize({ width: 560, height: tallest(scene) - slack });
          await page.waitForTimeout(150);
        }
        const name = `${scene}-${lang}-${theme}`;
        const text = await page.locator("[data-testid=assist-card]").textContent();
        if (lang === "en" && !text?.includes(words)) problems.push(`${name}: "${words}" missing`);
        // The card's one chip row, as a relay that takes every rewrite shows it: its own words only, never the card's
        // (the answer's chips say the same). The call's card after it ends has none: not looked for.
        if (lang === "en" && scene !== "after") {
          const chips = await page.locator(".el-assist__chips").first().textContent({ timeout: 2_000 }).catch(() => "");
          if (!["Shorter", "More detail", "Go deeper"].every((w) => (chips ?? "").includes(w))) problems.push(`${name}: the card's three chips aren't all there`);
        }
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
