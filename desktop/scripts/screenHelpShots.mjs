// Screen help on the Call Assistant card's window (CA-C1, CA-C2, CA-C4; wireframe 7.7; V23-18), window-only pictures:
// an explanation with the last look and the chips, its Code view, the look kept in screen moments, the line to say
// while it looks, a change with its steps and the time line, an SQL write with its amber line, an error with See plans,
// the secrets question, the limits line, the first-time sheet, the list after the call, the project folder's search,
// the plan's upgrade line, a small card (the card's answer whole, the panel scrolling under it), and a three-line answer
// after a look on the card at its default size (560 × 360) and at its smallest (320 × 344, as it opens and with the
// panel scrolled to the answer); the project folder
// (V23-29): a change's plan with the folder connected, its diff before Apply, the change applied with Undo, looks without
// files when no Go deeper is left, looks without files on a plan without the folder (its line with See plans), the
// folder's upgrade line on Pro, a long change's Show all, and an applied change's
// Undo kept after the next look; English and Urdu, light and dark, into
// docs/design/screens/desktop/screen-help/<scene>-<lang>-<theme>.png. The run fails when a scene misses its main words.
//   node scripts/screenHelpShots.mjs [scene-or-prefix …]   (only those scenes, e.g. change code, or project-)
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
/** Each scene, the button pressed before the picture (if any), words it must show in English, its fixed height (else
 * the window is as tall as the card needs), whether the panel is scrolled to its end (the diff and its Apply; "panel":
 * the panel as a whole, on the smallest card), its width (else 560), and how it must fit ("whole": the panel with no
 * scroll of its own; "min": the minimums kept, the panel scrolling as a whole where they don't all fit). */
const CODE = ["radio", "Code", "کوڈ"];
/** The tallest window a scene gets before it is cut to the card's height: a change shows its steps, both files and the
 * chips under them whole (in Urdu too); the list after the call scrolls. */
const tallest = (scene) => (scene === "change" ? 1200 : 960);
const SEARCH = ["button", "Search files", "فائلیں تلاش کریں"];
// Only the scenes named on the command line, if any: a scene's name or the start of it (change code, or project-).
const only = process.argv.slice(2);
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
  ["project-plan", null, "When a look sends your files, it uses one Go deeper."],
  ["project-diff", CODE, "Writes only these files in shop. Undo puts them back.", null, true],
  ["project-applied", CODE, "Applied to your project", null, true],
  ["project-files-off", null, "No Go deeper left: looks go without your files."],
  ["project-locked", null, "Connect project folder isn't in your plan."],
  ["project-upgrade", null, "Connect project folder comes with Business."],
  ["project-long", CODE, "Show all of the change to apply it.", null, true],
  ["project-kept", null, "Applied to your project: app/Http/Controllers/OrderController.php"],
  ["fit", null, "ten to a page", 360, false, 560, "whole"],
  ["fit-min", null, "Look at screen", 344, false, 320, "min"],
  ["fit-min-scrolled", null, "ten to a page", 344, "panel", 320, "min"],
].filter(([scene]) => only.length === 0 || only.some((named) => scene.startsWith(named)));
const problems = [];
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      for (const [scene, press, words, height, end, width = 560, fit] of SCENES) {
        const page = await browser.newPage({ viewport: { width, height: height ?? tallest(scene) }, reducedMotion: "reduce", deviceScaleFactor: 2 });
        const drawn = scene === "code" || scene === "small" ? "explain" : scene.startsWith("fit") ? "fit" : scene;
        await page.goto(`${base}scripts/screens/screenHelp.html?scene=${drawn}&theme=${theme}&lang=${lang}`);
        await page.locator('[data-ready="true"]').waitFor({ timeout: 60_000 });
        await page.evaluate(() => document.fonts.ready);
        if (press) await page.getByRole(press[0], { name: lang === "ur" ? press[2] : press[1], exact: true }).click();
        // The part of the panel that scrolls: between its controls and its foot during the call, else the panel itself.
        if (end) {
          // "panel": the smallest card's panel, one scroll, brought to the look's answer.
          await page.evaluate((whole) => {
            const panel = document.querySelector(".el-assist > .el-sh");
            const middle = document.querySelector(".el-sh__scroll");
            const answer = document.querySelector(".el-sh__answer");
            if (whole && panel && answer) panel.scrollTop += answer.getBoundingClientRect().top - panel.getBoundingClientRect().top;
            else (middle ?? panel)?.scrollTo({ top: 1e6 });
          }, end === "panel");
        }
        await page.waitForTimeout(300);
        // The window as tall as the card needs (the part that takes the room left: the panel, or else the answer), never
        // a blank band. A short card (up to 400) is laid out tighter, so it is measured again at its new height.
        const blank = () => page.evaluate(() => {
          const room = document.querySelector(".el-assist > .el-sh > .el-sh__scroll") ?? document.querySelector(".el-assist > .el-sh") ?? document.querySelector(".el-assist__body");
          if (!room || room.children.length === 0) return 0;
          const box = room.getBoundingClientRect();
          const bottom = Math.max(...[...room.children].map((el) => el.getBoundingClientRect().bottom));
          return Math.max(0, Math.floor(box.bottom - bottom - 24));
        });
        const slack = height ? 0 : await blank();
        // A card of a fixed height: the look's answer never less than the looked line and two lines of it (the middle's
        // minimum, as drawn), the card's own answer never less than its question and first line (its minimum).
        const kept = height ? await page.evaluate(() => {
          const min = (el) => parseFloat(getComputedStyle(el).minBlockSize) || 0;
          const answer = document.querySelector(".el-assist > .el-assist__scroll");
          const middle = document.querySelector(".el-sh__scroll");
          const panel = document.querySelector(".el-assist > .el-sh");
          const card = document.querySelector(".el-assist")?.getBoundingClientRect();
          const foot = document.querySelector(".el-sh > .el-sh__foot")?.getBoundingClientRect();
          // The looked line (and what else stands above the answer), then two lines of the answer.
          const say = document.querySelector(".el-sh__say");
          const top = document.querySelector(".el-sh__answer") ?? say;
          const fewLines = !!middle && !!say && !!top
            && middle.clientHeight + 1 >= top.getBoundingClientRect().top - middle.getBoundingClientRect().top + middle.scrollTop + 2 * parseFloat(getComputedStyle(say).lineHeight);
          return {
            middle: fewLines && (min(middle) > 0 || middle.scrollHeight <= middle.clientHeight + 1),
            answer: !!answer && answer.clientHeight + 1 >= min(answer),
            answerWhole: !!answer && answer.scrollHeight <= answer.clientHeight + 1,
            middleScrolls: !!middle && middle.scrollHeight > middle.clientHeight,
            panelWhole: !!panel && !!card && panel.scrollHeight <= panel.clientHeight + 1 && panel.getBoundingClientRect().bottom <= card.bottom + 1,
            footIn: !foot || (!!card && foot.bottom <= card.bottom),
          };
        }) : null;
        if (kept && !kept.middle) problems.push(`${scene}-${lang}-${theme}: the look's answer has less than the looked line and two lines`);
        if (kept && !kept.answer) problems.push(`${scene}-${lang}-${theme}: the card's answer has less than its question and first line`);
        // The small card: its own answer whole above the panel, whose middle scrolls between its controls and its foot,
        // both whole inside the card.
        if (kept && !fit && !(kept.answerWhole && kept.middleScrolls && kept.footIn)) {
          problems.push(`${scene}-${lang}-${theme}: the card's answer is cut, the panel doesn't scroll, or its foot is cut`);
        }
        // The default size: everything whole, with no scroll of the panel's own (its controls and the look in sight).
        if (kept && fit === "whole" && !kept.panelWhole) problems.push(`${scene}-${lang}-${theme}: the panel scrolls as a whole at the default size`);
        if (slack > 0) {
          let tall = tallest(scene) - slack;
          await page.setViewportSize({ width, height: tall });
          await page.waitForTimeout(150);
          for (let again = 0, more = await blank(); more > 0 && again < 3; again++, more = await blank()) {
            tall -= more;
            await page.setViewportSize({ width, height: tall });
            await page.waitForTimeout(150);
          }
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
