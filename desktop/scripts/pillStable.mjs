// The recording pill's buttons never move under the pointer: with its controls open, the core's "No microphone:
// recording the other side only." in the name's place, then Paused, then a failed control with Retry, and every button
// stays where it was (a click meant for More once stopped the recording). A call and a voice note, English and Urdu
// windows, light and dark, each step's picture (the pill window at its closed 352 x 84) into docs/design/screens/desktop/pill-stable/<name>.png.
// Opened by a click on its middle (the face stays under the pointer), and a Stop that fails (Retry comes before the
// face, never where it was). Then Stop on a voice note that heard nothing: the pill says so in plain words as it closes,
// both lines, whole (nothing-<look>-<lang>[-withheld]-<theme>).
// The run fails when any button moves by a pixel or more, or the line is missing or cut.
//   node scripts/pillStable.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { readFileSync } from "node:fs";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "pill-stable");
const UR = JSON.parse(readFileSync(join(desktop, "src", "i18n", "ur.json"), "utf8"));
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
        await page.goto(`${base}scripts/screens/index.html?screen=controls&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${lang === "ur" ? "&applang=ur" : ""}${kind === "note" ? "&note=1" : ""}`);
        const pill = page.locator("[data-testid=recording-pill-v2]").first();
        await pill.waitFor({ timeout: 60_000 });
        // The pill window closed, as the core sizes it (overlay::PILL_SIZE, 352 x 84).
        await page.evaluate(() => { document.querySelectorAll(".screens-window")[0].style.height = "84px"; });
        await page.evaluate(() => document.fonts.ready);
        const state = await page.evaluate(() => window.__TAURI_INTERNALS__.invoke("recording_state"));
        const name = `${kind}-${lang}-${theme}`;
        // Opened by a click on the middle of the closed pill: the face stays under the pointer, no button comes there.
        const closed = await page.locator(".el-pill__summary").first().boundingBox();
        const at = { x: closed.x + closed.width / 2, y: closed.y + closed.height / 2 };
        await page.mouse.click(at.x, at.y);
        await page.waitForSelector("#el-pill-controls");
        await page.waitForTimeout(300);
        const under = (point) => page.evaluate(({ x, y }) => {
          const el = document.elementFromPoint(x, y);
          return el?.closest(".el-pill__summary") ? "face" : el?.closest("button")?.getAttribute("aria-label") ?? el?.closest("button")?.textContent ?? "none";
        }, point);
        if ((await under(at)) !== "face") problems.push(`${name} open by click: ${await under(at)} under the pointer`);
        const before = await rects(page);
        const face = await page.locator(".el-pill__summary").first().boundingBox();
        const frame = page.locator(".screens-window").first();
        await frame.screenshot({ path: join(out, `${name}-open.png`) });
        for (const [step, change] of STEPS) {
          await page.evaluate((s) => window.fixtureEmit("recording:state", s), change(state));
          await page.waitForTimeout(300);
          const after = await rects(page);
          for (const b of before) {
            const now = after.find((a) => a.name === b.name || (b.name?.includes("recording") && a.name?.includes("recording")));
            if (!now || Math.abs(now.x - b.x) >= 1 || Math.abs(now.y - b.y) >= 1) problems.push(`${name} ${step}: ${b.name} moved from ${b.x},${b.y} to ${now?.x},${now?.y}`);
          }
          await frame.screenshot({ path: join(out, `${name}-${step}.png`) });
        }
        // Stop fails: "Couldn't stop" with Retry, which never comes where the face was nor under the pointer on Stop.
        await page.evaluate((s) => window.fixtureEmit("recording:state", s), state);
        await page.evaluate(() => {
          const real = window.__TAURI_INTERNALS__.invoke;
          window.__TAURI_INTERNALS__.invoke = (cmd, ...rest) => (cmd === "stop_recording" ? Promise.reject("no") : real(cmd, ...rest));
        });
        await page.waitForTimeout(200);
        const stopBox = await page.getByRole("button", { name: "Stop and save" }).boundingBox();
        const stopAt = { x: stopBox.x + stopBox.width / 2, y: stopBox.y + stopBox.height / 2 };
        await page.mouse.click(stopAt.x, stopAt.y);
        const retry = page.locator(".el-pill__retry").first();
        await retry.waitFor();
        await page.waitForTimeout(300);
        const retryBox = await retry.boundingBox();
        if (retryBox.x < face.x + face.width && retryBox.x + retryBox.width > face.x) problems.push(`${name} retry: Retry where the face was`);
        if ((await under(stopAt)).includes("Retry")) problems.push(`${name} retry: Retry under the pointer on Stop`);
        // What failed is read whole: no ellipsis on the line, and the pill's tooltip says it.
        // In an Urdu window, in Urdu (the catalogue's words), Retry's name too; Retry inset from the pill's side.
        const words = lang === "ur" ? { line: UR["Couldn't stop"], retry: UR["Retry"] } : { line: "Couldn't stop", retry: "Retry" };
        const line = await page.locator(".el-pill__name--problem").first().evaluate((el) => ({ text: el.textContent, cut: el.scrollWidth > el.clientWidth + 1 }));
        if (line.text !== words.line || line.cut) problems.push(`${name} retry: the line is cut or not in its language (${line.text})`);
        if ((await page.locator(".el-pill__summary").first().getAttribute("data-tip")) !== words.line) problems.push(`${name} retry: no tooltip with the line`);
        const inset = await page.evaluate(() => {
          const retry = document.querySelector(".el-pill__retry");
          const pill = document.querySelector(".el-pill").getBoundingClientRect();
          const box = retry.getBoundingClientRect();
          return { name: retry.getAttribute("aria-label"), gap: Math.min(box.left - pill.left, pill.right - box.right) };
        });
        if (inset.name !== words.retry) problems.push(`${name} retry: Retry is named ${inset.name}`);
        if (inset.gap < 2) problems.push(`${name} retry: Retry against the pill's side (${inset.gap})`);
        await frame.screenshot({ path: join(out, `${name}-retry.png`) });
        console.log(`${name}: ${before.map((b) => `${b.name}@${Math.round(b.x)}`).join(" ")}`);
        await page.close();
      }
    }
  }
  // Stop on a voice note that heard nothing: the core's line in the window's language, whole, in both looks.
  // No sound came in, or (withheld) the computer gave only silence, the longer: in the closed pill's window
  // (overlay::PILL_SIZE, 352 x 84), grown to the warning's 132 px only for a line that needs it (three lines in Urdu).
  const NOTHING = {
    en: "Nothing was recorded: no sound came in. Check the microphone.",
    ur: "کچھ ریکارڈ نہیں ہوا: کوئی آواز نہیں آئی۔ مائیکروفون چیک کریں۔",
    "en-withheld": "Nothing was recorded: your computer gave only silence. Allow EchoLedger in System Settings.",
    "ur-withheld": "کچھ ریکارڈ نہیں ہوا: آپ کے کمپیوٹر نے صرف خاموشی دی۔ System Settings میں EchoLedger کو اجازت دیں۔",
  };
  for (const look of ["classic", "v2"]) {
    for (const lang of ["en", "ur", "en-withheld", "ur-withheld"]) {
      for (const theme of ["light", "dark"]) {
        const page = await browser.newPage({ viewport: { width: 1200, height: 1100 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        await page.goto(`${base}scripts/screens/index.html?screen=controls&note=1&theme=${theme}${look === "v2" ? `&uiflags=${FLAGS},${LAUNCH_FLAGS}` : ""}${lang.startsWith("ur") ? "&applang=ur" : ""}`);
        await page.locator(look === "v2" ? "[data-testid=recording-pill-v2]" : "[data-testid=recording-pill]").first().waitFor({ timeout: 60_000 });
        // As the core sizes the pill window: closed (overlay::PILL_SIZE, 84 px), or with the warning's room (132 px) when
        // the page asks for it (a line taller than 84 px).
        await page.evaluate(() => {
          const frame = document.querySelectorAll(".screens-window")[0];
          frame.style.height = "84px";
          const real = window.__TAURI_INTERNALS__.invoke;
          window.__TAURI_INTERNALS__.invoke = (cmd, args, ...rest) => {
            if (cmd === "pill_expanded") frame.style.height = args?.warning ? "132px" : "84px";
            return real(cmd, args, ...rest);
          };
        });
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
        console.log(`${name}: ${text} (${await page.evaluate(() => document.querySelectorAll(".screens-window")[0].style.height)})`);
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
