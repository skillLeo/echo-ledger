// STO-C: the person's storage in the main window (contract 2.0.0-al). Settings › Storage at ok, near full and full (the
// bar, what uses it, the hours left, the plan, the safety net, what waits on this computer), the banner under the title
// row at warning, urgent and full, the Free up space sheet, the Library's recordings kept on this computer while the
// storage is full, and a recording whose audio is in the Trash. In English and in Urdu (right to left), on a Mac, light
// and dark, at 1280 × 800, in the screens fixture with &storage=<level>. Each picture is
// docs/design/screens/desktop/sto-c/<scene>-<lang>-<theme>.png. The "-narrow" scenes are the banner at the window's
// smallest size (720 × 560). The run fails when a scene doesn't show, or when the banner doesn't hold its words: every
// line inside the banner, none under its buttons, in every language and at every width; or when the storage note under
// the rail's Record button takes more than two lines, is cut, or runs into Library below it.
//   node scripts/storagePages.mjs            (ONLY=free-up,audio-trash takes those scenes only)
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "sto-c");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
// The repository's folder too: with "&keep=1" the fixture reads the server's Keep recordings for sample (docs/api-samples).
const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5276, strictPort: false, fs: { allow: [join(desktop, "..")] } } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
// [scene, the fixture's screen, its query, what must show]
const SCENES = [
  ["storage-normal", "settings", "&storage=normal", "[data-testid=storage-space][data-level=ok]"],
  ["storage-near", "settings", "&storage=near", "[data-testid=storage-space][data-level=warning]"],
  ["storage-full", "settings", "&storage=full", "[data-testid=storage-space][data-level=full]"],
  ["storage-unlimited", "settings", "&storage=unlimited", "[data-testid=storage-space]"],
  // Settings' list with Storage as its own row after Privacy & data, its line under the name (the person's own days; red
  // when full), and the Storage page from top to bottom in a tall window: usage, plan, Extra storage, Free up space, Keep
  // recordings for (RET-01, "&keep=1") with what is kept, safety net.
  ["settings-list-normal", "settings", "&storage=normal&addons=1&keep=1", ".el-nav-item__line"],
  ["settings-list-full", "settings", "&storage=full&keep=1", ".el-nav-item__line.el-storage-value--full"],
  ["storage-page", "settings", "&storage=normal&addons=1&keep=1", "[data-part=usage] ~ [data-part=plan] ~ [data-part=extra] ~ [data-part=free-up] ~ [data-part=kept] ~ [data-part=safety-net]"],
  ["storage-page-full", "settings", "&storage=full&keep=1", "[data-part=usage] ~ [data-part=plan] ~ [data-part=free-up] ~ [data-part=kept] ~ [data-part=safety-net]"],
  ["banner-warning", "library", "&storage=near", "[data-testid=storage-banner][data-level=warning]"],
  ["banner-urgent", "library", "&storage=urgent", "[data-testid=storage-banner][data-level=urgent]"],
  ["banner-full", "library", "&storage=full", "[data-testid=storage-banner][data-level=full]"],
  ["banner-warning-narrow", "library", "&storage=near", "[data-testid=storage-banner][data-level=warning]"],
  ["banner-full-narrow", "library", "&storage=full", "[data-testid=storage-banner][data-level=full]"],
  ["free-up", "library", "&storage=near", "[data-testid=free-up-sheet] [data-choice=old_audio]"],
  ["row-device-only", "library", "&storage=full&uploads=held", "[data-testid=storage-full-uploads] ~ * [data-testid=held-line], [data-testid=storage-full-uploads] + * [data-testid=held-line]"],
  ["audio-trash", "library", "&storage=normal&audiotrash=1", "[data-testid=audio-trash][data-state=trash]"],
  ["storage-full-off", "settings", "&storage=full&storagedays=0", "[data-testid=storage-safety-net]"],
  ["full-sheet", "library", "&storage=full", "[role=dialog] [data-testid], [role=dialog]"],
  ["record-urgent", "library", "&storage=urgent", "[data-testid=record-storage]"],
  ["pill-urgent", "controls", "&storage=urgent", "[data-testid=pill-storage]"],
  ["pill-not-recorded", "controls", "&storage=full&storagedays=0&pillblocked=1", "[data-testid=pill-blocked]"],
  ["after-call-not-recorded", "controls", "&storage=full&storagedays=0&pillblocked=1&refused=1", "[data-testid=call-not-recorded]"],
  ["after-call-not-recorded-small", "controls", "&storage=full&storagedays=0&pillblocked=1&refused=1&ux12=1", "[data-testid=call-not-recorded]"],
];
/** The pill's window among the fixture's floating windows (scripts/screens/main.tsx): pill, after-call, captions. */
const PILL_WINDOW = 0;
const REVIEW_WINDOW = 1;
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      for (const [scene, fixture, query, must] of SCENES.filter(([scene]) => !process.env.ONLY || process.env.ONLY.split(",").includes(scene))) {
        // The controls' windows stand one over another, taller than the main window: all of them in the page.
        const viewport = scene.endsWith("-narrow") ? { width: 720, height: 560 } : fixture === "controls" ? { width: 1280, height: 1200 }
          : scene.startsWith("storage-page") ? { width: 1280, height: 1500 } : { width: 1280, height: 800 };
        const wholePage = scene.startsWith("settings-list") || scene.startsWith("storage-page");
        const page = await browser.newPage({ viewport, colorScheme: theme, reducedMotion: "reduce" });
        page.setDefaultTimeout(120_000);
        const flags = `${FLAGS},${LAUNCH_FLAGS}${lang === "ur" ? ",v21_urdu&applang=ur" : ""}`;
        // The once-a-day Storage full sheet was seen today in every scene but its own (it would cover the page).
        if (scene !== "full-sheet") {
          await page.addInitScript(() => {
            const now = new Date();
            const day = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, "0")}-${String(now.getDate()).padStart(2, "0")}`;
            window.localStorage.setItem("echoledger-storage-full-sheet", day);
          });
        }
        // The after-call window speaks what the main window keeps on this computer, set before the page loads; its own
        // window is right to left ("&lang=ur": the fixture's floating windows share one page, the pill's beside it).
        if (lang === "ur" && fixture === "controls") {
          await page.addInitScript(() => window.localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" })));
        }
        await page.goto(`${base}scripts/screens/index.html?screen=${fixture}${query}${lang === "ur" && scene.startsWith("after-call") ? "&lang=ur" : ""}&uiflags=${flags}&platform=macos&lights=1&theme=${theme}`);
        if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
        if (fixture === "controls") {
          // One floating window alone: the pill (recording at urgent, or a call not recorded for full storage), or the
          // after-call window with that call's card.
          await page.locator(".screens-window").first().waitFor();
          await page.waitForTimeout(1200);
          if (scene === "pill-not-recorded") await page.evaluate(() => window.fixtureEmit("pill:blocked", {}));
          await page.waitForTimeout(600);
          const shown = await page.evaluate((must) => !!document.querySelector(must), must);
          const name = `${scene}-${lang}-${theme}`;
          await page.mouse.move(0, 0);
          await page.locator(".screens-window").nth(scene.startsWith("after-call") ? REVIEW_WINDOW : PILL_WINDOW).screenshot({ path: join(out, `${name}.png`) });
          console.log(`${name}: shown ${shown}`);
          if (!shown) problems.push(`${name}: the scene didn't show`);
          await page.close();
          continue;
        }
        if (fixture === "settings") {
          await page.locator("[data-v2=settings]").first().waitFor();
          await page.waitForTimeout(1000);
          await page.evaluate((section) => window.dispatchEvent(new CustomEvent("echoledger:open-settings-section", { detail: section })), wholePage ? "storage" : "storage.used");
          await page.waitForTimeout(1500);
          // The row gone to is highlighted for a while: a press anywhere ends it, as it does for a person. Then the page from
          // its top, where the storage block is.
          await page.evaluate(() => window.dispatchEvent(new PointerEvent("pointerdown")));
          await page.waitForTimeout(700);
          await page.evaluate((top) => {
            document.querySelectorAll(".is-highlighted").forEach((el) => el.classList.remove("is-highlighted", "is-fading"));
            document.activeElement?.blur?.();
            if (top) return;
            const block = document.querySelector("[data-testid=storage-space]");
            let box = block?.parentElement;
            while (box && box.scrollHeight <= box.clientHeight + 1) box = box.parentElement;
            // The page's Storage heading in view, under the banner.
            if (box && block) box.scrollTop += block.getBoundingClientRect().top - 190;
          }, wholePage);
        } else {
          // The full sheet shows over the first page by itself: a click on the rail would close it.
          if (scene === "full-sheet") await page.locator("[role=dialog]").first().waitFor();
          else await page.locator('.el-rail__item[data-place="library"]').first().click().catch(() => undefined);
          if (scene !== "full-sheet") await page.locator("[data-row-id]").first().waitFor();
          await page.waitForTimeout(1200);
          // At the smallest window the Library's panel opens over the page as a flyout: closed, as a person would.
          if (scene.endsWith("-narrow")) {
            await page.keyboard.press("Escape");
            await page.waitForTimeout(600);
          }
          if (scene === "free-up") {
            await page.locator("[data-testid=storage-banner] button").first().click();
            await page.locator("[data-testid=free-up-sheet] [data-choice]").first().waitFor();
            await page.waitForTimeout(600);
          }
          if (scene === "audio-trash") {
            await page.locator('button[data-row-id="r5"]').first().click();
            await page.locator("[data-testid=audio-trash]").first().waitFor();
            await page.waitForTimeout(600);
          }
          if (scene === "row-device-only") {
            await page.evaluate(() => document.querySelector("[data-testid=storage-full-uploads]")?.scrollIntoView({ block: "center" }));
          }
        }
        await page.evaluate(() => document.fonts.ready);
        await page.waitForTimeout(500);
        const shown = await page.evaluate((must) => !!document.querySelector(must), must);
        const name = `${scene}-${lang}-${theme}`;
        // The banner holds its words: it grows with them, so no line is cut at its foot or hidden under its buttons.
        const cut = await page.evaluate(() => {
          const banner = document.querySelector("[data-testid=storage-banner]");
          const text = banner?.querySelector(".el-storage-banner__text");
          if (!banner || !text) return null;
          const box = banner.getBoundingClientRect();
          const words = text.getBoundingClientRect();
          if (banner.scrollHeight > banner.clientHeight + 1 || text.scrollHeight > text.clientHeight + 1) return "its words overflow it";
          if (words.top < box.top - 1 || words.bottom > box.bottom + 1) return "a line is outside it";
          for (const button of banner.querySelectorAll("button")) {
            const b = button.getBoundingClientRect();
            const overlaps = b.left < words.right - 1 && b.right > words.left + 1 && b.top < words.bottom - 1 && b.bottom > words.top + 1;
            if (overlaps) return `"${button.textContent}" covers its words`;
          }
          return null;
        });
        if (cut) problems.push(`${name}: the banner is cut: ${cut}`);
        // The storage note under the rail's Record button: two lines at most, none cut, clear of the Library item below.
        const rail = await page.evaluate(() => {
          const note = document.querySelector("[data-testid=record-storage]");
          if (!note) return null;
          const box = note.getBoundingClientRect();
          const lines = Math.round(box.height / parseFloat(getComputedStyle(note).lineHeight));
          if (lines > 2) return `${lines} lines`;
          if (note.scrollHeight > note.clientHeight + 1) return "its words are cut";
          const next = document.querySelector('.el-rail__item[data-place="library"]');
          if (next && box.bottom > next.getBoundingClientRect().top + 1) return "it runs into Library";
          return null;
        });
        if (rail) problems.push(`${name}: the rail's storage note doesn't fit: ${rail}`);
        await page.mouse.move(0, 0);
        await page.screenshot({ path: join(out, `${name}.png`) });
        const dir = await page.evaluate(() => document.documentElement.dir || "-");
        console.log(`${name}: shown ${shown}; dir ${dir}`);
        if (!shown) problems.push(`${name}: the scene didn't show`);
        if (lang === "ur" && dir !== "rtl") problems.push(`${name}: not right to left`);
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
