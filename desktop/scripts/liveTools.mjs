// UX-10: the Live page is the live tools. One line under its title for Auto-record calls & meetings, with the panel
// foot's status dot ("On · Change"; "Needs setup · Fix" while the Ready check finds a problem, "&older=1"; for a viewer,
// "Recording is off for viewers" with nothing to press), then Live Translate, Dictation and Captions (the Call Assistant
// has its own place in the rail with the launch's names: the page is Tools), with
// no Record or Voice note of its own (Record is the rail's), and no second Auto-record in Live's panel. In the screens
// fixture (every v2 flag on, 1280 × 800, and 1024 wide), on a Mac (its keys) and on Windows, light and dark, in English
// and right to left (Urdu). Saved under docs/design/screens/desktop/ux-10-live/<platform>-<theme>-<lang>[-<width>]
// [-setup|-viewer].png; the run fails when the line says other words, Change or Fix is missing or not reached by Tab, the
// page has a Record of its own, the panel says Call recording, a Mac shows Windows' keys, or Windows a Mac's (⌘). The
// browser says which computer it is on (navigator.platform: the title row's ⌘K or Ctrl+K), so each shot sets it.
//   node scripts/liveTools.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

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
  { platform: "windows", theme: "light", lang: "en", viewer: true },
  { platform: "macos", theme: "light", lang: "en", width: 1024 },
  { platform: "windows", theme: "light", lang: "en", width: 1024 },
];
const WANT = {
  en: { on: "Auto-record calls and meetings: On · Change", setup: "Auto-record calls and meetings: Needs setup · Fix", viewer: "Recording is off for viewers", change: "Change", fix: "Fix", live: "Tools" },
  ur: { on: "کالز اور میٹنگز کی خودکار ریکارڈنگ: آن · بدلیں", change: "بدلیں", live: "ٹولز" },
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
    const label = `${c.platform}-${c.theme}-${c.lang}${c.width ? `-${c.width}` : ""}${c.setup ? "-setup" : c.viewer ? "-viewer" : ""}`;
    const words = WANT[c.lang];
    const page = await browser.newPage({ viewport: { width: c.width ?? 1280, height: 800 }, colorScheme: c.theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
    page.setDefaultTimeout(120_000);
    // The computer the browser says it runs on, as the shot's platform: the title row reads it for its keys.
    await page.addInitScript((name) => Object.defineProperty(Navigator.prototype, "platform", { get: () => name, configurable: true }),
      c.platform === "windows" ? "Win32" : "MacIntel");
    // A Mac's look and its keys (⌘, not Ctrl): the computer is a Mac too.
    const where = c.platform === "windows" ? "&platform=windows" : "&platform=macos&lights=1&computer=macos";
    const urdu = c.lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
    await page.goto(`${base}scripts/screens/index.html?screen=library${c.viewer ? "-viewer" : ""}&theme=${c.theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}${where}${c.setup ? "&older=1" : ""}`);
    const rail = page.locator('nav[data-nav="main"]');
    await rail.waitFor();
    await page.waitForTimeout(1000);
    await rail.locator(".el-rail__item", { hasText: words.live }).first().click();
    await page.getByRole("heading", { level: 1, name: words.live }).waitFor();
    // 1024 wide, Live's panel opens from the rail as a flyout over the page: Escape closes it, so the page is seen.
    const flyout = page.locator('[data-testid="nav-panel"].el-panel--flyout');
    if (await flyout.count()) {
      await page.keyboard.press("Escape");
      await flyout.waitFor({ state: "detached" });
    }
    await page.mouse.move(0, 0);
    await page.waitForTimeout(600);
    // Every face loaded first (the Urdu one too: the screens fetch it as they start).
    await page.evaluate(() => document.fonts.ready);
    // No focus ring left on a picture (the rail's button keeps focus after a click or Escape).
    await page.evaluate(() => document.activeElement?.blur?.());
    await page.screenshot({ path: join(out, `${label}.png`) });
    const m = await page.evaluate(() => {
      const line = document.querySelector('[data-testid="live-auto-record"]');
      const main = document.querySelector('[data-v2="live"]');
      const buttons = [...(main?.querySelectorAll("button") ?? [])].map((b) => b.getAttribute("aria-label") ?? b.textContent?.trim());
      // Keys drawn by CSS from data-keys (the title row's ⌘K) are not in the text: read with it.
      const keys = [...document.querySelectorAll("[data-keys]")].map((k) => k.getAttribute("data-keys")).join(" ");
      return { line: line?.textContent ?? null, action: line?.querySelector("button")?.textContent ?? null, buttons, text: `${document.body.innerText} ${keys}` };
    });
    const want = c.setup ? words.setup : c.viewer ? words.viewer : words.on;
    const action = c.setup ? words.fix : c.viewer ? null : words.change;
    const own = m.buttons.filter((b) => ["Record", "Voice note", "Stop and save", "ریکارڈ کریں", "وائس نوٹ"].includes(b));
    // Tab reaches the line's action (from the page's title); a viewer's line has none.
    await page.getByRole("heading", { level: 1, name: words.live }).click();
    let reached = !action;
    for (let i = 0; i < 8 && !reached; i++) {
      await page.keyboard.press("Tab");
      reached = await page.evaluate(() => document.activeElement?.classList.contains("el-live-auto__action") ?? false);
    }
    console.log(`${label}: "${strip(m.line)}"; ${m.action} ${reached ? "reached by Tab" : "NOT REACHED"}; own Record buttons: ${own.length}`);
    const bad = [strip(m.line) !== want && `its line says "${strip(m.line)}", not "${want}"`, m.action !== action && `its action is ${m.action}`, !reached && "Tab doesn't reach its action",
      own.length && `a Record of its own (${own.join(", ")})`, /Call recording|کال ریکارڈنگ/.test(m.text) && "Live's panel says Call recording",
      c.platform === "macos" && /Ctrl \+/.test(m.text) && "a Mac shows Windows' keys (Ctrl +)",
      c.platform === "windows" && /[⌘⌥⇧⌃]/.test(m.text) && "Windows shows a Mac's keys (⌘)"].filter(Boolean);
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
