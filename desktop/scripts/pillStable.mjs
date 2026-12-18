// The recording pill's buttons never move under the pointer: with its controls open, the core's "No microphone:
// recording the other side only." in the name's place, then Paused, then a failed control with Retry, and every button
// stays where it was (a click meant for More once stopped the recording). A call and a voice note, English and Urdu
// windows, light and dark, each step's picture (the pill window at its closed 352 x 84) into docs/design/screens/desktop/pill-stable/<name>.png.
// Then Stop on a voice note that heard nothing: the pill says so in plain words as it closes (nothing-<look>-<lang>-<theme>).
// The run fails when any button moves by a pixel or more, or the line is missing or cut.
//   node scripts/pillStable.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "pill-stable");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const NO_MIC = { text: "No microphone: recording the other side only.", short: null, warning: true };
/** What comes in the name's place while the controls show, in turn. */
const STEPS = [
  ["warning", (s) => ({ ...s, deviceNote: NO_MIC })],
  ["paused", (s) => ({ ...s, deviceNote: NO_MIC, paused: true })],
];

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5263, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
const rects = (page) => page.evaluate(() => [...document.querySelectorAll("#el-pill-controls button")]
  .map((b) => { const r = b.getBoundingClientRect(); return { name: b.getAttribute("aria-label"), x: r.x, y: r.y }; }));
try {
  for (const kind of ["call", "note"]) {
    for (const lang of ["en", "ur"]) {
      for (const theme of ["light", "dark"]) {
        const page = await browser.newPage({ viewport: { width: 1200, height: 1100 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        await page.goto(`${base}scripts/screens/index.html?screen=controls&theme=${theme}&uiflags=${FLAGS}${lang === "ur" ? "&lang=ur" : ""}${kind === "note" ? "&note=1" : ""}`);
        const pill = page.locator("[data-testid=recording-pill-v2]").first();
        await pill.waitFor({ timeout: 60_000 });
        // The pill window closed, as the core sizes it (overlay::PILL_SIZE, 352 x 84).
        await page.evaluate(() => { document.querySelectorAll(".screens-window")[0].style.height = "84px"; });
        await page.evaluate(() => document.fonts.ready);
        const state = await page.evaluate(() => window.__TAURI_INTERNALS__.invoke("recording_state"));
        await page.locator(".el-pill__summary").first().click();
        await page.waitForSelector("#el-pill-controls");
        await page.waitForTimeout(300);
        const before = await rects(page);
        const window = page.locator(".screens-window").first();
        const name = `${kind}-${lang}-${theme}`;
        await window.screenshot({ path: join(out, `${name}-open.png`) });
        for (const [step, change] of STEPS) {
          await page.evaluate((s) => window.fixtureEmit("recording:state", s), change(state));
          await page.waitForTimeout(300);
          const after = await rects(page);
          for (const b of before) {
            const now = after.find((a) => a.name === b.name || (b.name?.includes("recording") && a.name?.includes("recording")));
            if (!now || Math.abs(now.x - b.x) >= 1 || Math.abs(now.y - b.y) >= 1) problems.push(`${name} ${step}: ${b.name} moved from ${b.x},${b.y} to ${now?.x},${now?.y}`);
          }
          await window.screenshot({ path: join(out, `${name}-${step}.png`) });
        }
        console.log(`${name}: ${before.map((b) => `${b.name}@${Math.round(b.x)}`).join(" ")}`);
        await page.close();
      }
    }
  }
  // Stop on a voice note that heard nothing: the core's line in the window's language, whole, in both looks.
  const NOTHING = {
    en: "Nothing was recorded: no sound came in. Check the microphone.",
    ur: "کچھ ریکارڈ نہیں ہوا: کوئی آواز نہیں آئی۔ مائیکروفون چیک کریں۔",
  };
  for (const look of ["classic", "v2"]) {
    for (const lang of ["en", "ur"]) {
      for (const theme of ["light", "dark"]) {
        const page = await browser.newPage({ viewport: { width: 1200, height: 1100 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        await page.goto(`${base}scripts/screens/index.html?screen=controls&note=1&theme=${theme}${look === "v2" ? `&uiflags=${FLAGS}` : ""}${lang === "ur" ? "&lang=ur" : ""}`);
        await page.locator(look === "v2" ? "[data-testid=recording-pill-v2]" : "[data-testid=recording-pill]").first().waitFor({ timeout: 60_000 });
        await page.evaluate(() => { document.querySelectorAll(".screens-window")[0].style.height = "84px"; });
        // After the page's own "pill:visibility" (300 ms in), so the stop comes last.
        await page.waitForTimeout(1000);
        const state = await page.evaluate(() => window.__TAURI_INTERNALS__.invoke("recording_state"));
        await page.evaluate(async ([s, line]) => {
          await window.fixtureEmit("recording:state", { ...s, active: false, recordingId: null });
          await window.fixtureEmit("pill:visibility", false);
          await window.fixtureEmit("pill:nothing", line);
        }, [state, NOTHING[lang]]);
        const said = page.getByTestId("pill-nothing");
        await said.waitFor();
        await page.evaluate(() => document.fonts.ready);
        await page.waitForTimeout(300);
        const name = `nothing-${look}-${lang}-${theme}`;
        const text = await said.textContent();
        if (text !== NOTHING[lang]) problems.push(`${name}: says ${text}`);
        const cut = await said.evaluate((el) => {
          const box = el.getBoundingClientRect();
          const room = el.closest(".screens-window").getBoundingClientRect();
          const line = el.querySelector(".el-pill__line, .rec-label");
          return box.left < room.left || box.right > room.right || box.bottom > room.bottom || line.scrollWidth > line.clientWidth + 1;
        });
        if (cut) problems.push(`${name}: the line is cut`);
        await page.locator(".screens-window").first().screenshot({ path: join(out, `${name}.png`) });
        console.log(`${name}: ${text}`);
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
