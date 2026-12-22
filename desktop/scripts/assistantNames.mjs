// V23-02: the Call Assistant's names (ca_names, with the launch's other flags: the Assistant page is its hub) in the
// main window: the rail (Library, Projects, Assistant, Ask, Tools, Activity, Settings, the headset and the wrench), the
// Assistant page's header and the Tools page, at 1280 × 800 and
// 1024 × 700, English and Urdu, light and dark, into the folder given (default
// docs/design/screens/desktop/assistant-names/<lang>-<theme>-<width>-<page>.png). The run fails when the rail's order or
// words are not the new ones, a rail item is wider than the 72 px rail, or a page still says "Live Assist".
//   node scripts/assistantNames.mjs [out-dir]
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2] ? resolve(process.argv[2]) : join(desktop, "..", "docs", "design", "screens", "desktop", "assistant-names");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const SIZES = [{ width: 1280, height: 800 }, { width: 1024, height: 700 }];
const WORDS = {
  en: { rail: ["Library", "Projects", "Assistant", "Ask", "Tools", "Activity"], title: "Call Assistant", tools: "Tools" },
  ur: { rail: ["لائبریری", "پروجیکٹس", "اسسٹنٹ", "پوچھیں", "ٹولز", "سرگرمی"], title: "کال اسسٹنٹ", tools: "ٹولز" },
};

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5267, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      for (const size of SIZES) {
        const w = WORDS[lang];
        const label = (name) => `${lang}-${theme}-${size.width}-${name}`;
        const page = await browser.newPage({ viewport: { width: size.width, height: size.height }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        page.setDefaultTimeout(120_000);
        await page.addInitScript(() => Object.defineProperty(Navigator.prototype, "platform", { get: () => "MacIntel", configurable: true }));
        const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
        await page.goto(`${base}scripts/screens/index.html?screen=library&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}&platform=macos&lights=1&computer=macos`);
        const rail = page.locator('nav[data-nav="main"]');
        await rail.waitFor();
        await page.waitForTimeout(1000);
        const items = await rail.locator(".el-rail__item .el-rail__label").allTextContents();
        const shown = items.map((s) => s.trim()).filter((s) => w.rail.includes(s));
        if (JSON.stringify(shown) !== JSON.stringify(w.rail)) problems.push(`${label("rail")}: ${JSON.stringify(items)}`);
        const wide = await rail.locator(".el-rail__item").evaluateAll((els) => els.filter((el) => el.scrollWidth > 72.5).map((el) => el.textContent));
        if (wide.length) problems.push(`${label("rail")}: wider than 72 px: ${wide.join(", ")}`);
        const closeFlyout = async () => {
          const flyout = page.locator('[data-testid="nav-panel"].el-panel--flyout');
          if (await flyout.count()) { await page.keyboard.press("Escape"); await flyout.waitFor({ state: "detached" }); }
          // Escape is a key: the rail item clicked would show its keyboard focus ring. Nobody is tabbing here.
          await page.evaluate(() => document.activeElement instanceof HTMLElement && document.activeElement.blur());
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
          if (/Live Assist/.test(text) && !/Live Assist is now Call Assistant/.test(text)) problems.push(`${label(name)}: still says Live Assist`);
        };
        await rail.locator(".el-rail__item", { hasText: w.rail[2] }).first().click();
        await page.locator('[data-v2="assistant"]').waitFor();
        await closeFlyout();
        const title = (await page.locator('[data-v2="assistant"] h1').first().textContent())?.trim();
        if (title !== w.title) problems.push(`${label("assistant")}: its title is ${title}`);
        await shot("assistant");
        await rail.locator(".el-rail__item", { hasText: w.tools }).first().click();
        await page.getByRole("heading", { level: 1, name: w.tools }).waitFor();
        await closeFlyout();
        await shot("tools");
        const cards = await page.locator(".el-live-card").count();
        if (cards !== 3) problems.push(`${label("tools")}: ${cards} cards, not Live Translate, Dictation and Captions`);
        console.log(`${label("")}done`);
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
