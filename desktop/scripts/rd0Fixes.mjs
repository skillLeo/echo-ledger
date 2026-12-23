// RD-0 fixes: Settings › Calls and Settings › Microphone at the main window's default size (945 × 719), where a
// setting's description used to end in "…" (BA-04), and the Assistant page's three type cards at 800 × 600, whose Urdu
// lines used to leave one word alone on the last line. English and Urdu (right to left), light and dark, on a Mac, in
// the screens fixture, window only, into docs/design/screens/desktop/rd0-fixes/<scene>-<lang>-<theme>.png.
// The run fails when a scene doesn't show, a description named below is still cut, or a card line doesn't wrap evenly.
//   node scripts/rd0Fixes.mjs            (ONLY=calls,hub takes those scenes; LANGS=ur)
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "rd0-fixes");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const LANGS = process.env.LANGS ? process.env.LANGS.split(",") : ["en", "ur"];
const ONLY = process.env.ONLY ? process.env.ONLY.split(",") : null;
const RAIL = { en: "Assistant", ur: "اسسٹنٹ" };

/** Scene, window size, and the settings whose descriptions must show whole (none: the Assistant page). */
const SCENES = [
  ["calls", { width: 945, height: 719 }, ["calls.ask_unknown"]],
  ["mic", { width: 945, height: 719 }, ["mic.far_side_warning"]],
  ["hub", { width: 800, height: 600 }, []],
].filter(([scene]) => !ONLY || ONLY.includes(scene));

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5291, strictPort: false, fs: { allow: [join(desktop, "..")] } } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

try {
  for (const lang of LANGS) {
    for (const theme of ["light", "dark"]) {
      for (const [scene, size, settings] of SCENES) {
        const name = `${scene}-${lang}-${theme}`;
        const page = await browser.newPage({ viewport: size, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        page.setDefaultTimeout(60_000);
        await page.addInitScript(() => Object.defineProperty(Navigator.prototype, "platform", { get: () => "MacIntel", configurable: true }));
        const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
        const screen = scene === "hub" ? "library&plan=pro&assistant=1" : "settings";
        await page.goto(`${base}scripts/screens/index.html?screen=${screen}&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}&platform=macos&lights=1&computer=macos`);
        if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);

        if (scene === "hub") {
          const rail = page.locator('nav[data-nav="main"]');
          await rail.waitFor();
          await page.waitForTimeout(800);
          await rail.locator(".el-rail__item", { hasText: RAIL[lang] }).first().click();
          await page.locator(".el-hub-choices").waitFor();
          const wraps = await page.evaluate(() => [...document.querySelectorAll(".el-hub-choice__line")].map((el) => getComputedStyle(el).textWrap || getComputedStyle(el).textWrapStyle));
          if (!wraps.length) problems.push(`${name}: no type card lines`);
          if (wraps.some((w) => !/pretty/.test(w))) problems.push(`${name}: a type card line doesn't wrap evenly (${wraps.join(", ")})`);

        } else {
          await page.locator("[data-v2=settings]").first().waitFor();
          await page.waitForTimeout(1000);
          await page.evaluate((id) => window.dispatchEvent(new CustomEvent("echoledger:open-settings-section", { detail: id })), settings[0]);
          await page.waitForTimeout(1500);
          for (const id of settings) {
            const row = await page.evaluate((id) => {
              const el = document.querySelector(`[data-setting="${id}"]`);
              const meta = el?.querySelector(".el-row__meta-text");
              if (!el || !meta) return null;
              // Only the page's own scroll area moves (scrollIntoView would also shift clipped boxes no one can scroll).
              let area = el.parentElement;
              while (area && !(/(auto|scroll)/.test(getComputedStyle(area).overflowY) && area.scrollHeight > area.clientHeight + 1)) area = area.parentElement;
              if (area) area.scrollTop += el.getBoundingClientRect().top - area.getBoundingClientRect().top - area.clientHeight / 2 + el.getBoundingClientRect().height / 2;
              const row = el.closest(".el-row") ?? el.querySelector(".el-row") ?? el;
              return { twoLines: row.classList.contains("el-row--meta-2"), cut: meta.scrollHeight > meta.clientHeight + 1 || meta.scrollWidth > meta.clientWidth + 1, text: meta.textContent };
            }, id);
            if (!row) problems.push(`${name}: ${id} didn't show`);
            else {
              if (!row.twoLines) problems.push(`${name}: ${id}'s description is still one line`);
              if (row.cut) problems.push(`${name}: ${id}'s description is cut: ${row.text}`);
            }
          }
        }
        // The title row stays put: only the page scrolls, never a box that holds the title row too.
        const shifted = await page.evaluate(() => {
          const title = document.querySelector('[data-testid="title-row"], .el-titlerow, .el-title-row') ?? document.querySelector('[role="search"], .el-titlerow__search')?.parentElement;
          const boxes = [document.scrollingElement, ...document.querySelectorAll("*")].filter((el) => el && el.scrollTop > 0 && (!title || el.contains(title)));
          return boxes.map((el) => `${el.tagName.toLowerCase()}.${String(el.className).split(" ")[0]} ${Math.round(el.scrollTop)}px (overflow ${getComputedStyle(el).overflowY})`);
        });
        if (shifted.length) problems.push(`${name}: a box holding the title row scrolled: ${shifted.join("; ")}`);
        await page.mouse.move(0, 0);
        await page.evaluate(() => document.fonts.ready);
        await page.waitForTimeout(600);
        await page.screenshot({ path: join(out, `${name}.png`) });
        console.log(`${name}: done`);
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
