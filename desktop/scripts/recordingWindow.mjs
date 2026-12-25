// A recording in a window of its own (the row menu's "Open in new window", the desktop only): the window's page at its
// first size (960 × 720, recording_window.rs), and narrowed to its least (560 × 420). In the screens fixture, r5's, saved
// as docs/design/screens/desktop/recording-window/<platform>-<lang>-<theme>-<state>.png, <state> one of:
//   page     the recording page without the list and without Back; the system's title bar sits above it
//   narrow   the same at the window's least size
// Mac and Windows, light and dark in English; the Mac in Urdu (right to left), light and dark. Fails when anything of the
// Library (its list, its Back) shows in the window.
//   node scripts/recordingWindow.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.RECORDING_WINDOW_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "recording-window");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const SIZES = { page: [960, 720], narrow: [560, 420] };
const SETS = [
  ["macos", "en", "light"], ["macos", "en", "dark"], ["windows", "en", "light"], ["windows", "en", "dark"],
  ["macos", "ur", "light"], ["macos", "ur", "dark"],
];

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5293, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });

try {
  for (const [platform, lang, theme] of SETS) {
    for (const [state, [width, height]] of Object.entries(SIZES)) {
      const page = await browser.newPage({ viewport: { width, height }, colorScheme: theme, reducedMotion: "reduce" });
      page.setDefaultTimeout(180_000);
      await page.addInitScript((p) => Object.defineProperty(Navigator.prototype, "platform", { get: () => p, configurable: true }), platform === "macos" ? "MacIntel" : "Win32");
      const urdu = lang === "ur" ? "&lang=ur&applang=ur" : "";
      await page.goto(`${base}scripts/screens/index.html?screen=recording-window&theme=${theme}&platform=${platform}${urdu}&uiflags=${FLAGS},${LAUNCH_FLAGS},v21_urdu,row_menu_v2`);
      await page.locator("[data-v2='recording-window'] .el-page__head").first().waitFor();
      await page.evaluate(() => document.fonts.ready);
      await page.waitForTimeout(800);
      if (await page.locator(".el-lib-list, .el-page__back").count()) throw new Error(`${platform}-${lang}-${theme}-${state}: the Library shows in the window`);
      const file = join(out, `${platform}-${lang}-${theme}-${state}.png`);
      await page.screenshot({ path: file });
      console.log(file);
      await page.close();
    }
  }
} finally {
  await browser.close();
  await server.close();
}
