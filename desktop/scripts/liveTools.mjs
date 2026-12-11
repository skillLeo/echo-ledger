// UX-10: the Live page is the live tools. One line under its title for Auto-record calls & meetings ("On · Change",
// "set up first · Fix" while the Ready check finds a problem, "&older=1"), then Live Assist, Live Translate, Dictation
// and Captions, with no Record or Voice note of its own (Record is the rail's). In the screens fixture (every v2 flag on,
// 1280 × 800), on a Mac and on Windows, light and dark, in English and right to left (Urdu). Saved under
// docs/design/screens/desktop/ux-10-live/<platform>-<theme>-<lang>[-setup].png; the run fails when the line says other
// words, Change or Fix is missing or not reached by Tab, or the page has a Record of its own.
//   node scripts/liveTools.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "ux-10-live");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const CASES = [
  { platform: "macos", theme: "light", lang: "en" },
  { platform: "macos", theme: "dark", lang: "en" },
  { platform: "windows", theme: "light", lang: "en" },
  { platform: "windows", theme: "dark", lang: "en" },
  { platform: "macos", theme: "light", lang: "ur" },
  { platform: "windows", theme: "light", lang: "ur" },
  { platform: "macos", theme: "light", lang: "en", setup: true },
];
const WANT = {
  en: { on: "Auto-record calls & meetings: On · Change", setup: "Auto-record calls & meetings: set up first · Fix", change: "Change", fix: "Fix", live: "Live" },
  ur: { on: "کالز اور میٹنگز کی خودکار ریکارڈنگ: آن · بدلیں", change: "بدلیں", live: "لائیو" },
};
const strip = (s) => (s ?? "").replace(/[⁦-⁩‎‏]/g, "").replace(/\s+/g, " ").trim();

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5263, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

try {
  for (const c of CASES) {
    const label = `${c.platform}-${c.theme}-${c.lang}${c.setup ? "-setup" : ""}`;
    const words = WANT[c.lang];
    const page = await browser.newPage({ viewport: { width: 1280, height: 800 }, colorScheme: c.theme, reducedMotion: "reduce" });
    page.setDefaultTimeout(120_000);
    const where = c.platform === "windows" ? "&platform=windows" : "&platform=macos&lights=1";
    const urdu = c.lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
    await page.goto(`${base}scripts/screens/index.html?screen=library&theme=${c.theme}&uiflags=${FLAGS}${urdu}${where}${c.setup ? "&older=1" : ""}`);
    const rail = page.locator('nav[data-nav="main"]');
    await rail.waitFor();
    await page.waitForTimeout(1000);
    await rail.locator(".el-rail__item", { hasText: words.live }).first().click();
    await page.getByRole("heading", { level: 1, name: words.live }).waitFor();
    await page.mouse.move(0, 0);
    await page.waitForTimeout(600);
    await page.screenshot({ path: join(out, `${label}.png`) });
    const m = await page.evaluate(() => {
      const line = document.querySelector('[data-testid="live-auto-record"]');
      const main = document.querySelector('[data-v2="live"]');
      const buttons = [...(main?.querySelectorAll("button") ?? [])].map((b) => b.getAttribute("aria-label") ?? b.textContent?.trim());
      return { line: line?.textContent ?? null, action: line?.querySelector("button")?.textContent ?? null, buttons };
    });
    const want = c.setup ? words.setup : words.on;
    const action = c.setup ? words.fix : words.change;
    const own = m.buttons.filter((b) => ["Record", "Voice note", "Stop and save", "ریکارڈ کریں", "وائس نوٹ"].includes(b));
    // Tab reaches the line's action (from the page's title).
    await page.getByRole("heading", { level: 1, name: words.live }).click();
    let reached = false;
    for (let i = 0; i < 8 && !reached; i++) {
      await page.keyboard.press("Tab");
      reached = await page.evaluate(() => document.activeElement?.classList.contains("el-live-auto__action") ?? false);
    }
    console.log(`${label}: "${strip(m.line)}"; ${m.action} ${reached ? "reached by Tab" : "NOT REACHED"}; own Record buttons: ${own.length}`);
    const bad = [strip(m.line) !== want && `its line says "${strip(m.line)}", not "${want}"`, m.action !== action && `its action is ${m.action}`, !reached && "Tab doesn't reach its action",
      own.length && `a Record of its own (${own.join(", ")})`].filter(Boolean);
    if (bad.length) problems.push(`${label}: ${bad.join("; ")}`);
    await page.close();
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
