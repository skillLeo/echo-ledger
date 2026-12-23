// RD-1: the in-call windows small by default (flag ui_compact_floating): the captions window and the Call Assistant
// card at S, M and L, with the tab shown (the pointer over the window), in light and dark, English and Urdu, in the
// screens fixture. Each window alone at the frame the core gives it ((body + 48) x (32 + body + 40), the body's Urdu
// height for Urdu captions), into docs/design/screens/desktop/rd1/<window>-<size>-<lang>-<theme>.png; the captions at S
// and M again with hiding from screen shares failed (<window>-<size>-warn-…), their warning pinned above the lines.
// The run fails when the body isn't at (24, 32) at its size, a caption line is cut at the body's edge, the tab doesn't
// show, the share warning isn't whole inside the body above the lines, or the card shows what its size doesn't (S the
// answer alone; M adds the question and the chips; L the earlier answers and the card's bar).
//   node scripts/compactFloating.mjs            (WINDOWS=captions takes one window, SIZES=S,M one size)
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";
import { FLOAT_BOX, URDU_CAPTIONS_HEIGHT } from "../src/v2/floating/compactFloating.ts";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "rd1");
const WINDOWS = process.env.WINDOWS ? process.env.WINDOWS.split(",") : ["captions", "assist"];
const SIZES = process.env.SIZES ? process.env.SIZES.split(",") : ["S", "M", "L"];

/** More of the call than the fixture's three lines, so M and L have a history to show. */
const MORE = {
  en: [
    [2, "Thanks for joining. Shall we start with the delivery dates?", 41_000],
    [1, "Sure. The first batch leaves Karachi on the twelfth.", 49_000],
    [2, "And the invoice goes out with it?", 58_000],
    [1, "Yes, the invoice and the packing list together.", 66_000],
    [2, "Can you send the estimate for phase one by Monday?", 82_000],
    [1, "Yes, I will send it on Monday with the timeline.", 97_000],
  ],
  ur: [
    [2, "شکریہ کہ آپ آئے۔ کیا ہم ترسیل کی تاریخوں سے شروع کریں؟", 41_000],
    [1, "جی ضرور۔ پہلی کھیپ بارہ تاریخ کو کراچی سے نکلے گی۔", 49_000],
    [2, "اور انوائس بھی ساتھ جائے گی؟", 58_000],
    [1, "جی ہاں، انوائس اور پیکنگ لسٹ ایک ساتھ۔", 66_000],
    [2, "کیا آپ پیر تک پہلے مرحلے کا تخمینہ بھیج سکتے ہیں؟", 82_000],
    [1, "جی، میں پیر کو ٹائم لائن کے ساتھ بھیج دوں گا۔", 97_000],
  ],
};

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5299, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

try {
  for (const kind of WINDOWS) {
    for (const size of SIZES) {
      for (const warn of kind === "captions" && size !== "L" ? [false, true] : [false]) for (const lang of ["en", "ur"]) {
        for (const theme of ["light", "dark"]) {
          const name = `${kind}-${size}${warn ? "-warn" : ""}-${lang}-${theme}`;
          const urdu = lang === "ur" && kind === "captions" && size !== "L";
          const box = FLOAT_BOX[kind][size];
          const body = { width: box.width, height: urdu ? URDU_CAPTIONS_HEIGHT[size] : box.height };
          const frame = { width: body.width + 48, height: 32 + body.height + 40 };
          // The card's page is its window (the fixture draws it alone); the captions' sits among the controls.
          const viewport = kind === "assist" ? frame : { width: 1400, height: 1100 };
          const page = await browser.newPage({ viewport, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
          page.setDefaultTimeout(30_000);
          await page.addInitScript((p) => Object.defineProperty(Navigator.prototype, "platform", { get: () => p, configurable: true }), "MacIntel");
          // The core's side: the saved size, a size asked for (its news back), the tab's place; and the captions' channel.
          await page.addInitScript(({ size: saved, urdu: u, warn: failed }) => {
            let real;
            const w = window;
            // An event as the core sends it (the card's page has no fixtureEmit): Tauri's mock takes plugin:event|emit.
            w.__emit = (event, payload) => (w.fixtureEmit ? w.fixtureEmit(event, payload) : real.invoke("plugin:event|emit", { event, payload }));
            Object.defineProperty(w, "__TAURI_INTERNALS__", { configurable: true, get: () => real, set(v) {
              real = v;
              let inner = v.invoke;
              Object.defineProperty(v, "invoke", { configurable: true, set(f) { inner = f; }, get: () => (cmd, args, o) => {
                if (cmd === "floating_state") return Promise.resolve({ size: saved, urdu: u });
                if (cmd === "floating_size") { setTimeout(() => w.__emit("floating:size", { size: args.size, urdu: args.urdu }), 0); return Promise.resolve({ size: args.size, urdu: args.urdu }); }
                if (cmd === "floating_tab_rect") return Promise.resolve(null);
                if (cmd === "privacy_window_share" && failed) {
                  return Promise.resolve({ which: "captions", shown: false, inCall: true, chosen: false, toggle: true, v2: true, state: "hidden", line: "could_not_hide",
                    lineWords: "Couldn't hide from screen shares", badge: "Shown in screen shares", switchLabel: "Show this window in screen shares" });
                }
                if (cmd === "subscribe_captions") w.__captions = args.onEvent;
                return inner(cmd, args, o);
              } });
            } });
          }, { size, urdu, warn });
          const appLang = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
          const screenOf = kind === "assist" ? "controls-assist-v2&older=1&share=private" : "controls-card&screens=on&share=private";
          await page.goto(`${base}scripts/screens/index.html?screen=${screenOf}&theme=${theme}&platform=macos&uiflags=${FLAGS},${LAUNCH_FLAGS},ui_compact_floating${appLang}`);
          await page.locator(".el-fwin").first().waitFor();
          await page.waitForTimeout(kind === "assist" ? 1600 : 800);
          // The call in the order it was said, ending with words still coming in.
          if (kind === "captions") await page.evaluate(({ lines, partial }) => {
            const c = window.__captions;
            if (!c) return;
            c.onmessage({ kind: "clear" });
            c.onmessage({ kind: "status", live: true, recording: true, provider: "assemblyai", message: null });
            for (const [channel, text, at] of lines) c.onmessage({ kind: "final", speaker: channel === 2 ? "Client" : "Me", channel, text, startMs: at, endMs: at + 6000 });
            c.onmessage({ kind: "partial", speaker: "Client", channel: 2, text: partial });
          }, { lines: MORE[lang], partial: lang === "ur" ? "ایک تبدیلی: ہمیں گیسٹ چیک آؤٹ بھی چاہیے" : "One change: we want guest checkout as well" });
          await page.evaluate(() => window.__emit("floating:pointer", { inside: true }));
          const win = kind === "assist" ? page.locator("body") : page.locator(".screens-window").filter({ has: page.locator(".el-fwin") }).first();
          if (kind === "assist") await page.locator(".el-assist__answer").first().waitFor();
          // The window is see-through but for the tab and the body: a plain desktop behind it in the picture.
          await win.evaluate((el, f) => {
            el.style.width = `${f.width}px`;
            el.style.height = `${f.height}px`;
            el.style.margin = "0";
            el.style.background = f.dark ? "#2a2b30" : "#e9eaee";
          }, { ...frame, dark: theme === "dark" });
          await page.mouse.move(0, 0);
          await page.evaluate(() => document.fonts.ready);
          await page.waitForTimeout(500);
          const m = await win.evaluate((el) => {
            const at = el.getBoundingClientRect();
            const bodyEl = el.querySelector(".el-fwin__body");
            const b = bodyEl.getBoundingClientRect();
            const tab = el.querySelector(".el-ftab");
            const lines = [...el.querySelectorAll(".el-fcap__line")].map((l) => l.getBoundingClientRect());
            const stack = el.querySelector(".el-fcap__stack")?.getBoundingClientRect();
            const lowest = lines.length ? Math.max(...lines.map((r) => r.bottom)) : 0;
            const w = el.querySelector(".el-fcap__warn")?.getBoundingClientRect();
            const box = el.querySelector(".el-fcap__lines")?.getBoundingClientRect();
            const warnOk = w ? w.top >= b.top && w.bottom <= (box?.top ?? b.bottom) + 0.5 && w.height > 0 && (!stack || stack.top >= w.bottom - 0.5) : null;
            // The card's parts that show (laid out, inside the body).
            const card = {};
            for (const [part, sel] of Object.entries({ answer: ".el-assist__answer", question: ".el-assist__said > .el-assist__question", chips: ".el-assist__chips", help: ".el-assist__help", earlier: ".el-assist__earlier", bar: ".el-assist__bar" })) {
              const e = el.querySelector(sel);
              if (!e) { card[part] = "none"; continue; }
              const r = e.getBoundingClientRect();
              card[part] = r.height === 0 ? "hidden" : r.top >= b.top - 0.5 && r.bottom <= b.bottom + 0.5 ? "in" : "out";
            }
            return { x: b.left - at.left, y: b.top - at.top, w: b.width, h: b.height, tab: getComputedStyle(tab).opacity, cut: stack ? lowest > stack.bottom + 0.5 || lowest > b.bottom - 2 : false, lines: lines.length, warnOk, card };
          });
          if (Math.round(m.x) !== 24 || Math.round(m.y) !== 32) problems.push(`${name}: the body is at (${m.x}, ${m.y}), not (24, 32)`);
          if (Math.round(m.w) !== body.width || Math.round(m.h) !== body.height) problems.push(`${name}: the body is ${m.w}x${m.h}, not ${body.width}x${body.height}`);
          if (m.tab !== "1") problems.push(`${name}: the tab doesn't show (opacity ${m.tab})`);
          if (m.cut) problems.push(`${name}: the newest line runs past the body's edge`);
          if (warn && m.warnOk !== true) problems.push(`${name}: the share warning isn't whole above the lines (${m.warnOk})`);
          if (!warn && m.warnOk !== null) problems.push(`${name}: a share warning shows with nothing wrong`);
          if (kind === "assist") {
            const want = { S: { answer: "in", question: "hidden", chips: "hidden", earlier: "hidden", bar: "hidden" },
              M: { answer: "in", question: "in", chips: "in", help: "in", earlier: "hidden", bar: "hidden" },
              L: { answer: "in", question: "in", chips: "in", help: "in", earlier: "in", bar: "in" } }[size];
            for (const [part, how] of Object.entries(want)) if (m.card[part] !== how) problems.push(`${name}: the card's ${part} is ${m.card[part]}, not ${how}`);
          }
          await win.screenshot({ path: join(out, `${name}.png`), omitBackground: true });
          console.log(`${name}: ${frame.width}x${frame.height}, ${kind === "assist" ? JSON.stringify(m.card) : `${m.lines} lines`}`);
          await page.close();
        }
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
