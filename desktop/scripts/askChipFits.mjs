// BA-09: the "is using the microphone" chip in the review window names the app or site on up to two lines and still
// fits the window (overlay::REVIEW_SIZE, read from the core): a known app, a process the system won't name ("An app")
// and a long name that wraps. Light and dark, on a Mac and on Windows, in the screens fixture; the review window only,
// at that size, into docs/design/screens/desktop/share-ask-words/ask-chip-<case>-<platform>-<theme>.png.
// The run fails when the chip's bottom edge comes closer than ROOM px to the window's, its text takes more than two lines,
// the text or a button runs past the chip's edge, or the buttons don't fit one row.
//   node scripts/askChipFits.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir, readFile } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "share-ask-words");
const ROOM = 4;

const overlay = await readFile(join(desktop, "src-tauri", "src", "overlay", "mod.rs"), "utf8");
const size = overlay.match(/pub const REVIEW_SIZE: \(f64, f64\) = \(([\d.]+), ([\d.]+)\);/);
if (!size) throw new Error("REVIEW_SIZE not found in overlay/mod.rs");
const [width, height] = [Number(size[1]), Number(size[2])];

const base = { name: "com.tinyspeck.slackmacgap", app: "Slack", browser: false, site: null, product: null, mark: null, canRule: true, ai: false, assessment: false, v2: false, seconds: 600 };
const CASES = {
  app: base,
  unnamed: { ...base, name: "a protected process", app: null, canRule: false },
  long: { ...base, name: "com.microsoft.teams2", app: "Microsoft Teams (work or school) for Kestrel Foods" },
};

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5296, strictPort: false } });
await server.listen();
const url = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

try {
  for (const [kind, payload] of Object.entries(CASES)) {
    for (const platform of ["macos", "windows"]) {
      for (const theme of ["light", "dark"]) {
        const name = `ask-chip-${kind}-${platform}-${theme}`;
        const page = await browser.newPage({ viewport: { width: 1200, height: 1100 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        page.setDefaultTimeout(30_000);
        await page.addInitScript((p) => Object.defineProperty(Navigator.prototype, "platform", { get: () => p, configurable: true }), platform === "macos" ? "MacIntel" : "Win32");
        await page.goto(`${url}scripts/screens/index.html?screen=controls-card&screens=on&theme=${theme}&platform=${platform}&uiflags=${FLAGS},${LAUNCH_FLAGS}`);
        await page.locator("[data-screens-review]").first().waitFor();
        await page.waitForTimeout(800);
        await page.evaluate((p) => window.fixtureEmit("ask:show", { ...p, id: `ask-${Date.now()}` }), payload);
        await page.locator("[data-testid=ask-chip]").first().waitFor();
        await page.mouse.move(0, 0);
        await page.evaluate(() => document.fonts.ready);
        await page.waitForTimeout(400);
        const m = await page.evaluate(([w, h]) => {
          const win = document.querySelector("[data-screens-review]");
          win.style.width = `${w}px`;
          win.style.height = `${h}px`;
          const top = win.getBoundingClientRect().top;
          const chip = document.querySelector("[data-testid=ask-chip]");
          const text = document.querySelector("[data-testid=ask-text]");
          const lines = Math.round(text.getBoundingClientRect().height / parseFloat(getComputedStyle(text).lineHeight));
          const inner = chip.getBoundingClientRect().right - parseFloat(getComputedStyle(chip).paddingRight);
          const past = [text, ...chip.querySelectorAll(".ask-actions button")].filter((el) => el.getBoundingClientRect().right > inner + 0.5).map((el) => el.textContent);
          const rows = new Set([...chip.querySelectorAll(".ask-actions button")].map((el) => Math.round(el.getBoundingClientRect().top))).size;
          return { bottom: chip.getBoundingClientRect().bottom - top, lines, words: text.textContent, cut: text.scrollHeight > text.clientHeight + 1, past, rows };
        }, [width, height]);
        if (m.bottom + ROOM > height) problems.push(`${name}: the chip ends at ${Math.ceil(m.bottom)} px, the window at ${height}`);
        if (m.lines > 2) problems.push(`${name}: ${m.lines} lines`);
        if (m.cut) problems.push(`${name}: "${m.words}" is cut`);
        if (m.past.length) problems.push(`${name}: past the chip's edge: ${m.past.join(", ")}`);
        if (m.rows > 1) problems.push(`${name}: the buttons take ${m.rows} rows`);
        await page.locator("[data-screens-review]").first().screenshot({ path: join(out, `${name}.png`) });
        console.log(`${name}: "${m.words}", ${m.lines} line(s), bottom ${Math.ceil(m.bottom)} of ${height}`);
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
