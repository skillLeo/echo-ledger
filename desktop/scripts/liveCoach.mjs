// Tools in parts and the Assistant, with the launch's flags (cases.mjs FLAGS: the new names and the Assistant page):
// Tools' overview (three cards, each with its Start: the Call Assistant has its own place in the rail), each tool's own
// page (Live Translate, Dictation, Captions) and the Assistant page, also during a call. In the screens fixture (every
// v2 flag on), light, in English and Urdu, at 1280 × 800, 1024 × 700 and 860 × 700. Saved under
// docs/design/screens/desktop/live-coach/<lang>-<width>-<page>.png (LIVE_COACH_OUT for another folder; LIVE_COACH_BEFORE=1
// shoots only the overview and Coach's place, for a build without them). The run fails when the overview scrolls at 1280 ×
// 800 or 1024 × 700, a card has no Start, or a page says "undetectable", "stealth" or "cheat".
//   node scripts/liveCoach.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.LIVE_COACH_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "live-coach");
const before = process.env.LIVE_COACH_BEFORE === "1";
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const SIZES = [{ width: 1280, height: 800, fits: true }, { width: 1024, height: 700, fits: true }, { width: 860, height: 700, fits: false }];
const WORDS = {
  en: { live: "Tools", coach: "Assistant", translate: "Start translating", dictation: "How to dictate", captions: "Captions settings" },
  ur: { live: "ٹولز", coach: "اسسٹنٹ", translate: "ترجمہ شروع کریں", dictation: "ڈکٹیشن کیسے کریں", captions: "کیپشنز کی ترتیبات" },
};
const NEVER = /undetectable|stealth|cheat/i;
// The page's clock stands still (its timers still run): a call's time reads the same in the rail and on the Assistant
// page, whenever each was drawn.
const FIXED_NOW = new Date("2026-12-15T10:30:00Z");

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5264, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

/** Whether the page's own scroller can scroll (more than a pixel to go). */
const scrolls = (page) => page.evaluate(() => {
  let el = document.querySelector('[data-v2="live"]');
  while (el && el !== document.body) {
    const y = getComputedStyle(el).overflowY;
    if ((y === "auto" || y === "scroll") && el.scrollHeight > el.clientHeight + 1) return true;
    el = el.parentElement;
  }
  return document.scrollingElement.scrollHeight > document.scrollingElement.clientHeight + 1;
});

try {
  for (const lang of ["en", "ur"]) {
    for (const size of SIZES) {
      for (const rec of [false, true]) {
        const w = WORDS[lang];
        const label = (name) => `${lang}-${size.width}-${name}`;
        const page = await browser.newPage({ viewport: { width: size.width, height: size.height }, colorScheme: "light", reducedMotion: "reduce", deviceScaleFactor: 2 });
        page.setDefaultTimeout(120_000);
        await page.clock.setFixedTime(FIXED_NOW);
        await page.addInitScript(() => Object.defineProperty(Navigator.prototype, "platform", { get: () => "MacIntel", configurable: true }));
        const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
        await page.goto(`${base}scripts/screens/index.html?screen=library&theme=light&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}&platform=macos&lights=1&computer=macos${rec ? "&rec=1" : ""}`);
        const rail = page.locator('nav[data-nav="main"]');
        await rail.waitFor();
        await page.waitForTimeout(1000);
        const closeFlyout = async () => {
          const flyout = page.locator('[data-testid="nav-panel"].el-panel--flyout');
          if (await flyout.count()) {
            await page.keyboard.press("Escape");
            await flyout.waitFor({ state: "detached" });
          }
          await page.mouse.move(0, 0);
          await page.waitForTimeout(500);
        };
        const shot = async (name) => {
          // Every face loaded first (the Urdu one too: the screens fetch it as they start).
          await page.evaluate(() => document.fonts.ready);
          // No focus ring left on a picture: the rail's button keeps focus after Escape closed its flyout.
          await page.evaluate(() => document.activeElement?.blur?.());
          await page.screenshot({ path: join(out, `${label(name)}.png`) });
          const text = await page.evaluate(() => document.body.innerText);
          if (NEVER.test(text)) problems.push(`${label(name)}: says ${text.match(NEVER)[0]}`);
        };
        await rail.locator(".el-rail__item", { hasText: w.live }).first().click();
        await page.getByRole("heading", { level: 1, name: w.live }).waitFor();
        await closeFlyout();
        await shot(rec ? "overview-call" : "overview");
        if (!before) {
          const cards = await page.locator(".el-live-card").count();
          const starts = await page.locator(".el-live-card .el-live-card__start").count();
          if (cards !== 3 || starts !== 3) problems.push(`${label("overview")}: ${cards} cards, ${starts} Starts`);
        }
        if (size.fits && await scrolls(page)) problems.push(`${label(rec ? "overview-call" : "overview")}: the overview scrolls`);
        if (!rec && !before) {
          for (const [name, start] of [["translate", w.translate], ["dictation", w.dictation], ["captions", w.captions]]) {
            await page.getByRole("button", { name: start, exact: true }).click();
            await page.waitForTimeout(500);
            await shot(name);
            await page.locator(".el-page__back").click();
            await page.locator(".el-live-cards").waitFor();
          }
        }
        if (!rec) {
          const coach = rail.locator(".el-rail__item", { hasText: w.coach });
          if (await coach.count()) {
            await coach.first().click();
            await page.locator('[data-v2="assistant"]').waitFor();
            await closeFlyout();
            await shot("coach");
          } else if (!before) problems.push(`${label("coach")}: no Assistant in the rail`);
        }
        if (rec && !before) {
          const coach = rail.locator(".el-rail__item", { hasText: w.coach });
          await coach.first().click();
          await page.locator('[data-v2="assistant"]').waitFor();
          await closeFlyout();
          await shot("coach-call");
          // One call, one time: the rail's Record and the Assistant page's call line say the same.
          const railTime = (await page.locator(".el-rail__record").first().innerText()).match(/\d+:\d\d/)?.[0];
          const lineTime = (await page.locator(".el-hub-now").first().innerText()).match(/\d+:\d\d/)?.[0];
          if (!railTime || railTime !== lineTime) problems.push(`${label("coach-call")}: the rail says ${railTime ?? "no time"}, the call line ${lineTime ?? "no time"}`);
        }
        console.log(`${lang} ${size.width}${rec ? " during a call" : ""}: done`);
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
console.log(`saved in ${out}`);
