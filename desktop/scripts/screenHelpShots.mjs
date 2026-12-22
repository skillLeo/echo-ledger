// Screen help on the Call Assistant card's window (CA-C1, CA-C2, CA-C4; wireframe 7.7; V23-18), window-only pictures:
// an explanation with the last look and the chips, its Code view, the look kept in screen moments, the line to say
// while it looks, a change with its steps and the time line, an SQL write with its amber line, an error with See plans,
// the secrets question, the limits line, the first-time sheet, the list after the call, the project folder's search,
// the plan's upgrade line, a small card (the card's answer whole, the panel scrolling under it), ⋯ at its longest, and a
// three-line answer after a look on the card at its default size (560 × 360) and at its smallest (320 × 344, the look
// played: its answer brought into sight by the panel itself); the project folder (V23-29): a change's plan with the folder connected, its
// diff before Apply, the change applied with Undo, looks without files when no Go deeper is left, looks without files on
// a plan without the folder (its line with See plans), the folder's upgrade line on Pro, a long change's Show all, and an
// applied change's Undo kept after the next look; English and Urdu, light and dark, into
// docs/design/screens/desktop/screen-help/<scene>-<lang>-<theme>.png.
// Each window is as the core makes it (overlay/follow.rs): it follows the card, at most the card's own 360
// (ASSIST_SIZE), or 620 while screen help shows an answer (SCREEN_ANSWER_MOST), both read from the core; "small", "menu",
// the folder's search and the "fit" cards at the size the person dragged it to. The run fails when a scene misses its
// main words, an answer's chips are below the fold (its Code view aside), the small card's answer is cut, ⋯ scrolls, a
// card shows more than one chip row or a row other than Shorter · More detail · Go deeper (D3: Explain in Urdu is in ⋯
// only), or a "fit" card loses a minimum (the look's answer under its looked line, the card's answer under its question).
//   node scripts/screenHelpShots.mjs [scene-or-prefix …]   (only those scenes, e.g. change code, or project-)
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { readFileSync } from "node:fs";
import { caFlagsFolder } from "../src/v2/gallery/cases.mjs";
import { followCard } from "./followCard.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
// The harness draws card v2 with screen help and the project folder; the name is the one flag it takes, and the launch
// has it on ("&names=on": Call Assistant). CA_FLAGS_ON=1 writes the same into docs/design/screens/desktop/ca-flags-on/screen-help.
const allOn = caFlagsFolder("screen-help");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", allOn ?? "screen-help");
// The most the window grows to unless the person dragged it: the core's own numbers.
const core = (file) => readFileSync(join(desktop, "src-tauri", "src", "overlay", file), "utf8");
const OWN = Number(core("mod.rs").match(/pub const ASSIST_SIZE: \(f64, f64\) = \([\d.]+, ([\d.]+)\);/)[1]);
const ANSWERING = Number(core("follow.rs").match(/pub const SCREEN_ANSWER_MOST: f64 = ([\d.]+);/)[1]);
const UR = JSON.parse(readFileSync(join(desktop, "src", "i18n", "ur.json"), "utf8"));
/** D3: one chip row, these three; Explain in Urdu is ⋯'s Screen answer in Urdu. */
const ROW = ["Shorter", "More detail", "Go deeper"];
const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5271, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
// Scrollbars drawn as the app draws them (headless hides every scrollbar by default), so a long code line shows its own.
const browser = await chromium.launch({ ignoreDefaultArgs: ["--hide-scrollbars"] });
await mkdir(out, { recursive: true });
/** Each scene, the button pressed before the picture (if any), words it must show in English, the height the person
 * dragged the window to (else the core's own most: the window follows the card, overlay/follow.rs), whether the panel is
 * scrolled to its end (the diff and its Apply), its width (else
 * 560), and how it must fit ("whole": the panel with no scroll of its own; "min": the minimums kept, the panel scrolling
 * as a whole where they don't all fit). */
const CODE = ["radio", "Code", "کوڈ"];
const SEARCH = ["button", "Search files", "فائلیں تلاش کریں"];
// Only the scenes named on the command line, if any: a scene's name or the start of it (change code, or project-).
const only = process.argv.slice(2);
const MORE = ["button", "More", "مزید"];
const SCENES = [
  ["explain", null, "Look closer"],
  ["code", CODE, "Check before you run it."],
  ["kept", null, "Kept in screen moments"],
  ["small", null, "Look at screen", 400],
  ["looking", null, "Let me take a quick look at this."],
  ["change", CODE, "Steps (for you, not to read out)"],
  ["sql", CODE, "This changes data. Check it before you run it."],
  ["error", null, "You've used this month's screen looks."],
  ["secrets", null, "This screen seems to show a password or key. Send it anyway?"],
  ["limits", null, "3 screen looks left"],
  ["sheet", null, "Turn on screen help?"],
  ["after", null, "Copy all"],
  ["folder", SEARCH, "routes/web.php", 520, true],
  ["upgrade", null, "See plans"],
  ["menu", MORE, "Screen answer in Urdu", 440],
  ["project-plan", null, "When a look sends your files, it uses one Go deeper."],
  ["project-diff", CODE, "Writes only these files in shop. Undo puts them back.", null, true],
  ["project-applied", CODE, "Applied to your project", null, true],
  ["project-files-off", null, "No Go deeper left: looks go without your files."],
  ["project-locked", null, "Connect project folder isn't in your plan."],
  ["project-upgrade", null, "Connect project folder comes with Business."],
  ["project-long", CODE, "Show all of the change to apply it.", null, true],
  ["project-kept", null, "Applied to your project: app/Http/Controllers/OrderController.php"],
  ["fit", null, "ten to a page", 360, false, 560, "whole"],
  ["fit-min", null, "ten to a page", 344, false, 320, "min"],
].filter(([scene]) => only.length === 0 || only.some((named) => scene.startsWith(named)));
const problems = [];
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      for (const [scene, press, words, dragged, end, width = 560, fit] of SCENES) {
        const page = await browser.newPage({ viewport: { width, height: dragged ?? OWN }, reducedMotion: "reduce", deviceScaleFactor: 2 });
        const drawn = scene === "code" || scene === "small" ? "explain" : scene.startsWith("fit") ? "fit" : scene;
        // The smallest card plays its look: the answer comes after the line to say, and the panel brings it into sight
        // by itself (never scrolled here).
        const plays = scene === "fit-min";
        await page.goto(`${base}scripts/screens/screenHelp.html?scene=${drawn}&theme=${theme}&lang=${lang}&names=on${plays ? "&look=1" : ""}`);
        await page.locator('[data-ready="true"]').waitFor({ timeout: 60_000 });
        await page.evaluate(() => document.fonts.ready);

        if (press) await page.getByRole(press[0], { name: lang === "ur" ? press[2] : press[1], exact: true }).click();
        // The window as tall as the card needs (it follows the card), never a blank band under it, at most its own
        // height or the one for a screen answer.
        const answering = await page.evaluate(() => window.__screenAnswer === true);
        const most = dragged ?? (answering ? ANSWERING : OWN);
        await followCard(page, width, most);
        // The look's answer comes now (the card's window as it was while it looked): the panel scrolls by itself, and
        // the picture is taken while its scrollbar still shows from that.
        if (plays) {
          await page.evaluate(() => window.__answer());
          await page.locator(".el-sh__answer").waitFor({ timeout: 10_000 });
          await page.waitForTimeout(120);
        }
        // The part of the panel that scrolls: between its controls and its foot during the call, else the panel itself.
        if (end) {
          await page.evaluate(() => (document.querySelector(".el-sh__scroll") ?? document.querySelector(".el-assist > .el-sh"))?.scrollTo({ top: 1e6 }));
          await page.waitForTimeout(300);
        }
        const name = `${scene}-${lang}-${theme}`;
        // The small card and the "fit" ones: the look's answer never less than the looked line and two lines of it (the
        // middle's minimum, as drawn), the card's own answer never less than its question and first line (its minimum).
        const kept = fit || scene === "small" ? await page.evaluate(() => {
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
        if (kept && !kept.middle) problems.push(`${name}: the look's answer has less than the looked line and two lines`);
        if (kept && !kept.answer) problems.push(`${name}: the card's answer has less than its question and first line`);
        // The small card: its own answer whole above the panel, whose middle scrolls between its controls and its foot,
        // both whole inside the card.
        if (kept && !fit && !(kept.answerWhole && kept.middleScrolls && kept.footIn)) problems.push(`${name}: the card's answer is cut, the panel doesn't scroll, or its foot is cut`);
        // The default size: everything whole, with no scroll of the panel's own (its controls and the look in sight).
        if (kept && fit === "whole" && !kept.panelWhole) problems.push(`${name}: the panel scrolls as a whole at the default size`);
        // The look played: its looked line at the top of what scrolls (or as far as it scrolls), its answer in sight.
        if (plays) {
          const sight = await page.evaluate(() => {
            const looked = document.querySelector(".el-sh__looked-block");
            const answer = document.querySelector(".el-sh__answer");
            const scroller = [document.querySelector(".el-sh__scroll"), document.querySelector(".el-assist > .el-sh")]
              .find((el) => el && el.scrollHeight > el.clientHeight + 1 && /(auto|scroll)/.test(getComputedStyle(el).overflowY));
            if (!looked || !answer || !scroller) return { top: false, inSight: false };
            const box = scroller.getBoundingClientRect();
            const gap = looked.getBoundingClientRect().top - box.top - (parseFloat(getComputedStyle(scroller).paddingTop) || 0);
            const end = scroller.scrollTop + scroller.clientHeight >= scroller.scrollHeight - 1;
            return { top: scroller.scrollTop > 0 && (Math.abs(gap) <= 2 || end), inSight: answer.getBoundingClientRect().top < Math.min(box.bottom, window.innerHeight) };
          });
          if (!sight.top || !sight.inSight) problems.push(`${name}: the look's answer didn't come into sight by itself (${JSON.stringify(sight)})`);
        }
        // An answer's chips above the fold (its Code view scrolls in the panel: the code first).
        const fold = await page.evaluate(() => {
          const chips = document.querySelector("[data-testid=screen-help-chips]");
          return chips ? chips.getBoundingClientRect().bottom <= window.innerHeight : true;
        });
        if (!dragged && press !== CODE && !fold) problems.push(`${name}: the screen answer's chips are below the fold`);
        // ⋯ whole: no scroll inside it, the minutes left and Show on my phone shown.
        if (scene === "menu") {
          const whole = await page.evaluate(() => {
            const menu = document.querySelector(".el-assist__menu--v2");
            return !!menu && menu.scrollHeight <= menu.clientHeight + 1 && !!menu.querySelector("[data-testid=assist-minutes]") && !!menu.querySelector("[data-testid=assist-phone-menu]");
          });
          if (!whole) problems.push(`${name}: ⋯ scrolls or has no minutes line or Show on my phone`);
        }
        // D3: at most one chip row on the card (under the call's answer, or under screen help's while it is the latest),
        // and only the three; Explain in Urdu never in a row.
        const say = (words) => (lang === "ur" ? UR[words] ?? words : words);
        const rows = await page.locator(`[data-testid=assist-card] [role=group][aria-label="${say("Change this answer")}"]`).evaluateAll((all) =>
          all.filter((row) => row.getClientRects().length > 0).map((row) => [...row.querySelectorAll("button")].map((b) => b.textContent?.trim())));
        if (rows.length > 1) problems.push(`${name}: ${rows.length} chip rows`);
        for (const row of rows) if (JSON.stringify(row) !== JSON.stringify(ROW.map(say))) problems.push(`${name}: chips ${JSON.stringify(row)}`);
        if (await page.locator("[data-testid=assist-card] .el-button").getByText(say("Explain in Urdu"), { exact: true }).count()) problems.push(`${name}: Explain in Urdu outside ⋯`);
        const text = await page.locator("[data-testid=assist-card]").textContent();
        if (lang === "en" && !text?.includes(words)) problems.push(`${name}: "${words}" missing`);
        await page.screenshot({ path: join(out, `${name}.png`) });
        console.log(rows.length ? `${name}: ${rows[0].join(" · ")}` : name);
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
