// V23-27: Check my setup in the main window (the Assistant page's Your setup row, the check running with both meters,
// passing, failing with its fixes, and passing with the speakers heard in the microphone with its headphones tip), at
// 1024 × 700; and the Call Assistant card during a call with "I can't hear the other person yet" (Fix it), the line after
// Fix it on a Mac (Try again) and on Windows (choose the speakers), Your notes while the connection is down, and
// headphones suggested, on the launch's card (card v2), 560 × 440. English and Urdu, light and dark, window only, into
// docs/design/screens/desktop/setup-check/<lang>-<theme>-<scene>.png (or the folder given). The run fails when a scene
// doesn't show, an Urdu window isn't right to left, a banned word shows, or the check's buttons move between running
// and done.
//   node scripts/setupCheck.mjs [out-dir]        (ONLY=pass,notes takes those scenes; LANGS=ur)
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { readFileSync } from "node:fs";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2] ? resolve(process.argv[2]) : join(desktop, "..", "docs", "design", "screens", "desktop", "setup-check");
const UR = JSON.parse(readFileSync(join(desktop, "src", "i18n", "ur.json"), "utf8"));
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const LANGS = process.env.LANGS ? process.env.LANGS.split(",") : ["en", "ur"];
const ONLY = process.env.ONLY ? process.env.ONLY.split(",") : null;
const wanted = (scene) => !ONLY || ONLY.includes(scene);
const BANNED = /undetectable|stealth|invisible to|cheat|bypass/i;

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5291, strictPort: false, fs: { allow: [join(desktop, "..")] } } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

/** The dialog's buttons at its foot (Stop or Check again, then Done): their places. */
const actionPlaces = (page) => page.evaluate(() => [...document.querySelectorAll('[role="dialog"] .el-dialog__actions button')]
  .map((b) => { const r = b.getBoundingClientRect(); return { left: r.left, right: r.right, top: r.top, bottom: r.bottom }; }));
/** Done stays where it was, and Check again covers the whole of Stop's place: nothing moves under the pointer. */
const stayed = (before, after) => before.length === 2 && after.length === 2
  && ["left", "right", "top", "bottom"].every((k) => Math.abs(before[1][k] - after[1][k]) < 1)
  && after[0].left <= before[0].left + 1 && after[0].right >= before[0].right - 1 && Math.abs(after[0].top - before[0].top) < 1;

try {
  for (const lang of LANGS) {
    const say = (words) => (lang === "ur" ? UR[words] ?? words : words);
    for (const theme of ["light", "dark"]) {
      const label = (scene) => `${lang}-${theme}-${scene}`;
      const facts = async (page, scene) => {
        const seen = await page.evaluate(() => ({ text: document.body.innerText, dir: document.documentElement.dir || "ltr" }));
        if (BANNED.test(seen.text)) problems.push(`${label(scene)}: a banned word shows`);
        if (lang === "ur" && seen.dir !== "rtl") problems.push(`${label(scene)}: not right to left`);
      };

      // The main window: the Assistant page's row, then the check running, passing and failing.
      for (const setup of ["run", "pass", "fail", "echo", "call"]) {
        const scenes = setup === "run" ? ["row", "running"] : setup === "call" ? ["row-call"] : [setup];
        if (!scenes.some(wanted)) continue;
        const page = await browser.newPage({ viewport: { width: 1024, height: 700 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        page.setDefaultTimeout(60_000);
        await page.addInitScript(() => Object.defineProperty(Navigator.prototype, "platform", { get: () => "MacIntel", configurable: true }));
        const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
        const rec = setup === "call" ? "&rec=1" : "";
        await page.goto(`${base}scripts/screens/index.html?screen=library&plan=pro&assistant=1&setup=${setup}${rec}&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}&platform=macos&lights=1&computer=macos`);
        if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
        const rail = page.locator('nav[data-nav="main"]');
        await rail.waitFor();
        await page.waitForTimeout(800);
        await rail.locator(".el-rail__item", { hasText: say("Assistant") }).first().click();
        await page.locator('[data-v2="assistant"]').waitFor();
        const row = page.locator(".el-hub-check");
        await row.waitFor();
        await page.evaluate(() => document.fonts.ready);
        if (setup === "run" && wanted("row")) {
          await row.scrollIntoViewIfNeeded();
          await page.mouse.move(0, 0);
          await page.waitForTimeout(500);
          await facts(page, "row");
          await page.screenshot({ path: join(out, `${label("row")}.png`) });
        }
        // During a call: Check can't be pressed, and the row says why.
        if (setup === "call") {
          await row.scrollIntoViewIfNeeded();
          await page.mouse.move(0, 0);
          await page.waitForTimeout(500);
          if (!(await row.getByRole("button", { name: say("Check") }).isDisabled())) problems.push(`${label("row-call")}: Check can be pressed during a call`);
          if (!(await row.innerText()).includes(say("You can check your setup once this call ends."))) problems.push(`${label("row-call")}: no reason`);
          await facts(page, "row-call");
          await page.screenshot({ path: join(out, `${label("row-call")}.png`) });
          await page.close();
          continue;
        }
        await row.getByRole("button", { name: say("Check") }).click();
        const dialog = page.locator('[role="dialog"]');
        await dialog.waitFor();
        await page.mouse.move(0, 0);
        if (setup === "run") {
          await page.waitForTimeout(1200);
          if ((await dialog.locator('[role="meter"]').count()) !== 2) problems.push(`${label("running")}: two meters didn't show`);
          await facts(page, "running");
          await page.screenshot({ path: join(out, `${label("running")}.png`) });
        } else {
          const before = await actionPlaces(page);
          // The verdict's live region is there from the start: its words come with the result.
          await dialog.locator('[role="status"]:not(:empty)').waitFor({ timeout: 10_000 });
          await page.waitForTimeout(500);
          const after = await actionPlaces(page);
          if (!stayed(before, after)) problems.push(`${label(setup)}: the buttons moved ${JSON.stringify(before)} → ${JSON.stringify(after)}`);
          const fixes = await dialog.getByRole("button", { name: say("Open System Audio Recording") }).count();
          if (setup === "fail" && !fixes) problems.push(`${label(setup)}: no System Audio Recording fix`);
          if (setup !== "fail" && fixes) problems.push(`${label(setup)}: a fix on a pass`);
          if ((await dialog.locator(".el-health").count()) !== (setup === "echo" ? 3 : 2)) problems.push(`${label(setup)}: the wrong number of lines`);
          await facts(page, setup);
          await page.screenshot({ path: join(out, `${label(setup)}.png`) });
        }
        await page.close();
      }

      // The card during a call, as it launches (LAUNCH_FLAGS has card v2).
      for (const cardName of ["v2"]) {
        for (const view of ["silent", "fix-mac", "fix-windows", "notes", "headphones"]) {
          const scene = `card-${cardName}-${view}`;
          if (!wanted(view) && !wanted(scene)) continue;
          const page = await browser.newPage({ viewport: { width: 560, height: 440 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
          const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
          const flags = `${FLAGS},${LAUNCH_FLAGS}${urdu}`;
          await page.goto(`${base}scripts/screens/index.html?screen=controls-assist-lines&view=${view}&theme=${theme}&uiflags=${flags}`);
          const card = page.locator("[data-testid=assist-card]").first();
          await card.waitFor({ timeout: 60_000 });
          await page.evaluate(() => document.fonts.ready);
          const must = { silent: "assist-other-silent", "fix-mac": "assist-other-silent", "fix-windows": "assist-other-silent", notes: "assist-offline", headphones: "assist-headphones" }[view];
          await page.locator(`[data-testid=${must}]`).waitFor({ timeout: 10_000 }).catch(() => problems.push(`${label(scene)}: ${must} didn't show`));
          if (view === "fix-mac" || view === "fix-windows") {
            // Fix it pressed (the settings it opens are the system's, not in the picture): the line it leaves.
            const line = page.locator("[data-testid=assist-other-silent]");
            await line.getByRole("button", { name: say("Fix it") }).click();
            const words = view === "fix-mac" ? "I can't hear the other person yet. Once you've allowed it, press Try again."
              : "I can't hear the other person yet. Choose the speakers or headset your call plays through.";
            await page.waitForFunction((w) => document.querySelector("[data-testid=assist-other-silent]")?.textContent?.includes(w), say(words), { timeout: 5_000 })
              .catch(() => problems.push(`${label(scene)}: the line after Fix it didn't show`));
            const button = view === "fix-mac" ? say("Try again") : say("Fix it");
            if ((await line.getByRole("button").allInnerTexts()).join() !== button) problems.push(`${label(scene)}: the wrong button after Fix it`);
          }
          if (view === "notes") {
            await card.getByRole("button", { name: say("Your notes") }).click();
            await page.locator("[data-testid=assist-notes]").waitFor({ timeout: 5_000 }).catch(() => problems.push(`${label(scene)}: the notes didn't open`));
            await page.waitForTimeout(300);
            // The whole box shows in the card's scroll area (its bottom edge too), and notes longer than it scroll
            // inside it, saying there is more below.
            const box = await page.evaluate(() => {
              const notes = document.querySelector("[data-testid=assist-notes]");
              const area = notes?.closest(".el-assist__scroll");
              if (!notes || !area) return null;
              return { inside: notes.getBoundingClientRect().bottom <= area.getBoundingClientRect().bottom + 1, scrolls: notes.scrollHeight > notes.clientHeight + 1,
                below: notes.hasAttribute("data-more-below") };
            });
            if (!box?.inside) problems.push(`${label(scene)}: the notes run past the card's scroll area`);
            if (box?.scrolls && !box.below) problems.push(`${label(scene)}: the notes scroll without saying there is more below`);
            console.log(`${label(scene)}: notes ${box?.scrolls ? "scroll, more below shown" : "fit"}`);
          }
          await page.mouse.move(0, 0);
          await page.waitForTimeout(400);
          await facts(page, scene);
          await page.screenshot({ path: join(out, `${label(scene)}.png`) });
          await page.close();
        }
      }
      console.log(`${label("")}done`);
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
console.log(`Pictures in ${out}`);
