// BA-04: every setting's description can be read in full at the main window's default size (945 × 719). Opens each
// settings page of the new look in the screens fixture (English and Urdu, on a Mac and on Windows), lists any
// description that is cut, and saves the pages the report named (Recording › Calls, Microphone & audio) into
// docs/design/screens/desktop/ba-fixes/descriptions-<page>-<lang>-<theme>.png, window only.
// The run fails when a description is cut.
//   node scripts/settingsDescriptions.mjs            (LANGS=ur takes one language, SHOTS=0 only checks)
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "ba-fixes");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const LANGS = process.env.LANGS ? process.env.LANGS.split(",") : ["en", "ur"];
const SHOTS = process.env.SHOTS !== "0";
const PAGES = ["voice", "captions", "assistant", "calls", "transcription.language", "privacy", "lock", "security", "share_privacy",
  "notifications", "mic", "screen", "storage", "appearance", "shortcuts", "profile", "plan", "devices", "about"];
// The two rows the report named, scrolled into view for the pictures.
const PICTURES = { calls: "calls.ask_unknown", mic: "mic.far_side_warning" };

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5293, strictPort: false, fs: { allow: [join(desktop, "..")] } } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
let checked = 0;

try {
  for (const platform of ["macos", "windows"]) {
    for (const lang of LANGS) {
      const theme = "light";
      const page = await browser.newPage({ viewport: { width: 945, height: 719 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
      page.setDefaultTimeout(60_000);
      const nav = platform === "macos" ? "MacIntel" : "Win32";
      await page.addInitScript((p) => Object.defineProperty(Navigator.prototype, "platform", { get: () => p, configurable: true }), nav);
      const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
      await page.goto(`${base}scripts/screens/index.html?screen=settings&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}&platform=${platform}&computer=${platform}`);
      if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
      await page.locator("[data-v2=settings]").first().waitFor();
      await page.waitForTimeout(800);
      for (const id of PAGES) {
        await page.evaluate((section) => window.dispatchEvent(new CustomEvent("echoledger:open-settings-section", { detail: section })), id);
        await page.waitForTimeout(500);
        const cut = await page.evaluate(() =>
          [...document.querySelectorAll(".el-row__meta-text")]
            .filter((el) => el.closest("[data-v2]") && el.getClientRects().length > 0)
            .filter((el) => el.scrollHeight > el.clientHeight + 1 || el.scrollWidth > el.clientWidth + 1)
            .map((el) => `${el.closest(".el-row")?.querySelector(".el-row__title")?.textContent ?? "?"}: ${el.textContent}`));
        checked += 1;
        for (const c of cut) problems.push(`${platform} ${lang} ${id}: cut "${c}"`);
        if (SHOTS && platform === "macos" && PICTURES[id]) {
          await page.evaluate((row) => document.querySelector(`[data-setting="${row}"]`)?.scrollIntoView({ block: "center" }), PICTURES[id]);
          for (const shade of ["light", "dark"]) {
            if (shade === "dark") await page.emulateMedia({ colorScheme: "dark" });
            await page.evaluate((s) => { document.documentElement.dataset.theme = s; }, shade);
            await page.waitForTimeout(300);
            await page.screenshot({ path: join(out, `descriptions-${id}-${lang}-${shade}.png`) });
          }
          await page.emulateMedia({ colorScheme: "light" });
          await page.evaluate(() => { document.documentElement.dataset.theme = "light"; });
        }
      }
      await page.close();
    }
  }
} finally {
  await browser.close();
  await server.close();
}

console.log(`${checked} pages checked`);
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
