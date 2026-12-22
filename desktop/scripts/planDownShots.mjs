// Lower plans (contract 2.0.0-ap): Settings › Plan & usage with the plans below Business and a move waiting to start
// (with Cancel this change and its question),
// Change plan on Pro (what changes, storage over Pro's first, the box to tick), on Free (Move to Free, nothing to pay),
// Free asked for (when it starts), Storage's Change plan (both groups) and someone who may not change the plan. In
// English and in Urdu (right to left), on a Mac, light and dark, at 1280 × 800, in the screens fixture with
// &plan=business&plandown=1 and the launch's flags (the side bar as people will see it). Each picture is
// docs/design/screens/desktop/plan-down/<scene>-<lang>-<theme>.png. The run fails when a scene doesn't show, when the
// Urdu window isn't right to left, or when the sheet's words run out of it.
//   node scripts/planDownShots.mjs            (ONLY=change-pro,change-free takes those scenes only; LANGS=ur one language)
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "plan-down");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5277, strictPort: false, fs: { allow: [join(desktop, "..")] } } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
// [scene, query, settings section, the lower plan's card to press (or "storage" for Storage's Change plan), what must show]
const SCENES = [
  ["plan-card-next", "&plannext=1", "plan", null, ".el-plan-card__next"],
  ["cancel-change-ask", "&plannext=1", "plan", "cancel", "[role=alertdialog]"],
  ["plan-page", "", "plan", null, "#plans-below [data-testid=plan-pro]"],
  ["change-pro", "", "plan", "pro", "[data-testid=change-plan-rows] [data-row=storage]:first-child"],
  ["change-free", "", "plan", "free", "[data-testid=change-plan-rows]"],
  ["change-free-done", "", "plan", "free", "[data-testid=change-plan-done]"],
  ["storage-change-plan", "&storage=normal", "storage", "storage", "[data-testid=change-plan] [role=radiogroup]"],
  ["change-member", "&planmember=1", "plan", "pro", "[data-testid=change-plan] .el-change-plan__note"],
  ["storage-change-plan-waiting", "&storage=normal&plannext=1", "storage", "storage", "[data-testid=change-plan] .el-change-plan__waiting"],
];
try {
  for (const lang of (process.env.LANGS ?? "en,ur").split(",")) {
    for (const theme of ["light", "dark"]) {
      for (const [scene, query, section, press, must] of SCENES.filter(([scene]) => !process.env.ONLY || process.env.ONLY.split(",").includes(scene))) {
        const page = await browser.newPage({ viewport: { width: 1280, height: 800 }, colorScheme: theme, reducedMotion: "reduce" });
        page.setDefaultTimeout(120_000);
        await page.addInitScript(() => {
          const now = new Date();
          const day = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, "0")}-${String(now.getDate()).padStart(2, "0")}`;
          window.localStorage.setItem("echoledger-storage-full-sheet", day);
        });
        const flags = `${FLAGS},${LAUNCH_FLAGS}${lang === "ur" ? ",v21_urdu&applang=ur" : ""}`;
        await page.goto(`${base}scripts/screens/index.html?screen=settings&plan=business&plandown=1${query}&uiflags=${flags}&platform=macos&lights=1&theme=${theme}`);
        if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
        await page.locator("[data-v2=settings]").first().waitFor();
        await page.waitForTimeout(1000);
        await page.evaluate((s) => window.dispatchEvent(new CustomEvent("echoledger:open-settings-section", { detail: s })), section);
        await page.waitForTimeout(1500);
        await page.evaluate(() => window.dispatchEvent(new PointerEvent("pointerdown")));
        await page.waitForTimeout(500);
        await page.evaluate(() => document.querySelectorAll(".is-highlighted").forEach((el) => el.classList.remove("is-highlighted", "is-fading")));
        if (press === "cancel") {
          await page.locator("#setting-plan\\.cancel-change button").first().click();
          await page.locator("[role=alertdialog]").first().waitFor();
          await page.waitForTimeout(600);
        } else if (scene === "plan-page") {
          await page.evaluate(() => document.querySelector("#plans-below")?.scrollIntoView({ block: "center" }));
        } else if (press === "storage") {
          await page.locator("[data-part=plan] button").first().click();
        } else if (press) {
          await page.locator(`#plans-below [data-testid=plan-${press}] button`).first().click();
        }
        if (press && press !== "cancel") {
          await page.locator("[data-testid=change-plan]").first().waitFor();
          await page.waitForTimeout(800);
        }
        if (scene === "change-free-done") {
          await page.locator("[data-testid=change-plan-confirm] input").click();
          await page.locator(".el-dialog__actions .el-button--primary").click();
          await page.locator("[data-testid=change-plan-done]").waitFor();
        }
        await page.evaluate(() => document.fonts.ready);
        await page.waitForTimeout(500);
        const shown = await page.evaluate((m) => !!document.querySelector(m), must);
        // The sheet holds its words: nothing wider than the dialog, no row's value pushed out.
        const spill = await page.evaluate(() => {
          const dialog = document.querySelector(".el-dialog");
          if (!dialog) return null;
          const box = dialog.getBoundingClientRect();
          for (const el of dialog.querySelectorAll(".el-change-row, .el-plan-pick, .el-change-plan__confirm, .el-dialog__actions > *")) {
            const r = el.getBoundingClientRect();
            if (r.left < box.left - 1 || r.right > box.right + 1) return `${el.className} runs out of the sheet`;
          }
          return null;
        });
        const name = `${scene}-${lang}-${theme}`;
        await page.mouse.move(0, 0);
        await page.screenshot({ path: join(out, `${name}.png`) });
        const dir = await page.evaluate(() => document.documentElement.dir || "-");
        console.log(`${name}: shown ${shown}; dir ${dir}`);
        if (!shown) problems.push(`${name}: the scene didn't show`);
        if (spill) problems.push(`${name}: ${spill}`);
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
