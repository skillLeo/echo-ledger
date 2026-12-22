// UX-12, the small after-call card, in the screens fixture: the after-call window as before (the interface flag off,
// in both designs) and with the small card (the core's `compact`, the flag on), each at the window's own size, in the
// light and the dark theme, in English and in Urdu. After: the card, the card with the mouse over it (its line paused),
// the card held by the core (its deadline moved on while the mouse rests there), a long name, "Deleted · Undo",
// back-to-back calls in the grouped card, and the card next to a pill at the left and the right edge of a screen.
// Saves docs/design/screens/desktop/ux-12/<before|after>-<state>[-<design>]-<theme>-<lang>.png, and fails (naming the
// picture) when a text of the card is cut, what was done to a call breaks onto two lines, the card does not fit whole
// in its window (its foot and its shadow's room; the window grows as the core grows it when the card asks), or, in
// Urdu, the small card's window isn't right to left.
// The small card speaks what the main window keeps on this computer (localStorage "echoledger-language"), set here
// before the page loads; the window as before is English in either language.
//   node scripts/ux12Card.mjs [--only=after-card,before-card]
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";
import { cutTexts } from "./textOnScreen.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "ux-12");
const only = process.argv.find((a) => a.startsWith("--only="))?.split("=")[1]?.split(",");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

/** The after-call window's place on the fixture's canvas (scripts/screens/main.tsx): pill, after-call window, captions. */
const REVIEW = 1;
/** The names the fixture gives, cut with "…" on purpose when long. */
const DATA = ["Ali", "Muhammad Abdullah Qureshi", "Omar Khan"];
const CARD = "[data-testid=after-call-mini]";
/** The window the core opens for each screen (after_call_card::window_size at 100 %, as scripts/screens/main.tsx draws it). */
const WINDOW_HEIGHT = { "controls-card": 96, "controls-discarded": 96, "controls-group": 168 };

/**
 * The pill near the left or the right edge of a screen 1100 x 240 (the canvas), drawn against that side of its window
 * (`&anchor=`, as the core tells it), the card's window where the core puts it (after_call_card::card_spot for a pill in
 * an outer third, beside the pill as drawn: after_call_card::pill_shape, the top one of its [data-hit] parts padded as
 * hitRegions.ts pads them, not its 352 px window), so the picture shows the card next to the pill.
 */
function atEdge(side) {
  return (page) => page.evaluate((side) => {
    const [W, H, MARGIN, GAP, ROOM, PAD] = [1100, 240, 8, 4, 12, 6];
    const desk = document.querySelector(".screens-canvas");
    const [pill, review, captions] = document.querySelectorAll(".screens-window");
    captions.style.display = "none";
    Object.assign(desk.style, { display: "block", position: "relative", width: `${W}px`, height: `${H}px`, padding: "0", boxSizing: "border-box", outline: "1px dashed GrayText", outlineOffset: "-1px" });
    for (const w of [pill, review]) w.style.position = "absolute";
    const [px, py] = [side === "left" ? MARGIN : W - pill.offsetWidth - MARGIN, 64];
    Object.assign(pill.style, { left: `${px}px`, top: `${py}px` });
    const base = pill.getBoundingClientRect();
    const rects = [...pill.querySelectorAll("[data-hit]")].map((e) => e.getBoundingClientRect()).filter((r) => r.width > 0 && r.height > 0);
    if (!rects.length) throw new Error("the pill draws nothing to stand next to");
    // The pill opens downwards here (high on the screen): its own shape is the one against its window's top.
    const own = rects.reduce((a, b) => (b.top < a.top ? b : a));
    const left = own.left - base.left - PAD;
    const top = own.top - base.top - PAD;
    const right = own.right - base.left + PAD;
    const bottom = own.bottom - base.top + PAD;
    const drawn = { x: px + left, y: py + top, w: right - left, h: bottom - top };
    const [w, h] = [review.offsetWidth, review.offsetHeight];
    const x = side === "left" ? drawn.x + drawn.w + GAP - ROOM : drawn.x - w - GAP + ROOM;
    const y = drawn.y + Math.trunc((drawn.h - h) / 2);
    Object.assign(review.style, { left: `${Math.min(Math.max(x, 0), W - w)}px`, top: `${Math.min(Math.max(y, 0), H - h)}px` });
  }, side);
}

/** [name, fixture screen and switches, what shows, what to do first, the whole canvas in the picture] */
const SCENES = [
  ["before-card", "controls-card&ux12=0", "[data-testid=keep-chip], [data-testid=after-call-card]"],
  ["after-card", "controls-card&ux12=1", CARD],
  ["after-card-hover", "controls-card&ux12=1", CARD, async (page) => {
    await page.locator(CARD).hover({ position: { x: 40, y: 12 } });
    await page.locator(".el-mini--held").waitFor();
  }],
  ["after-card-held", "controls-card&ux12=1&held=1", ".el-mini--held"],
  ["after-card-long", "controls-card&ux12=1&long=1", CARD],
  ["after-deleted", "controls-discarded&ux12=1", "[data-testid=after-call-mini-done]"],
  ["after-group", "controls-group&ux12=1", "[data-testid=call-group]"],
  ["after-card-edge-left", "controls-card&ux12=1&anchor=left", CARD, atEdge("left"), true],
  ["after-card-edge-right", "controls-card&ux12=1&anchor=right", CARD, atEdge("right"), true],
];

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5212, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
try {
  for (const [scene, screen, shows, prepare, desk] of SCENES) {
    if (only && !only.includes(scene)) continue;
    // Before: the card as each design draws it today; after: the small card, the same in both.
    for (const design of scene.startsWith("before") ? ["classic", "v2"] : ["v2"]) {
      for (const theme of ["light", "dark"]) {
        for (const lang of ["en", "ur"]) {
          const urdu = lang === "ur";
          const name = `${scene}${scene.startsWith("before") ? `-${design}` : ""}-${theme}-${lang}`;
          const page = await browser.newPage({ viewport: { width: 1200, height: 700 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
          page.setDefaultTimeout(120_000);
          page.on("pageerror", (e) => console.error(`${name}: ${e.message.split("\n")[0]}`));
          await page.addInitScript((urdu) => {
            if (urdu) localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
          }, urdu);
          const flags = [...(design === "v2" ? [`${FLAGS},${LAUNCH_FLAGS}`] : []), ...(urdu ? ["v21_urdu"] : [])].join(",");
          await page.goto(`${base}scripts/screens/index.html?screen=${screen}&theme=${theme}${flags ? `&uiflags=${flags}` : ""}${urdu ? "&applang=ur" : ""}`);
          try {
            // The small card speaks the main window's language; the window as before is English whatever it is.
            if (urdu && !scene.startsWith("before")) await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 });
            await page.locator(shows).first().waitFor();
            await page.mouse.move(0, 0);
            if (prepare) await prepare(page);
            await page.evaluate(() => document.fonts.ready);
            await page.waitForTimeout(500);
            const window = page.locator(".screens-window").nth(REVIEW);
            // The whole card in its window: every surface and the room for its shadow (the root's padding) above the
            // window's foot, and nothing to scroll.
            if (!scene.startsWith("before")) {
              const fit = await window.evaluate((frame) => {
                const root = frame.querySelector(".review-root");
                const room = Number.parseFloat(getComputedStyle(root).paddingBottom) || 0;
                const foot = frame.getBoundingClientRect().bottom;
                const lowest = Math.max(...[...frame.querySelectorAll("section")].map((s) => s.getBoundingClientRect().bottom));
                return { over: Math.round(lowest + room - foot), scrolls: root.scrollHeight > root.clientHeight + 1, height: Math.round(frame.getBoundingClientRect().height) };
              });
              if (fit.over > 0 || fit.scrolls) problems.push(`${name}: the card is cut off at the window's foot (${fit.over} px past it${fit.scrolls ? ", the window scrolls" : ""})`);
              if (fit.height !== WINDOW_HEIGHT[screen.split("&")[0]]) console.log(`${name}: the window grew to ${fit.height} px`);
            }
            await (desk ? page.locator(".screens-canvas") : window).screenshot({ path: join(out, `${name}.png`) });
            // What was done to a call reads on one line, never broken in two beside the buttons (in Urdu too).
            const broken = await page.evaluate(() => [...document.querySelectorAll(".screens-window:nth-child(2) .el-aftercall__done--row .el-body-strong")].filter((e) => {
              const range = document.createRange();
              range.selectNodeContents(e);
              const line = Number.parseFloat(getComputedStyle(e).lineHeight) || 20;
              const tops = [...range.getClientRects()].map((r) => r.top);
              return tops.length > 1 && Math.max(...tops) - Math.min(...tops) > line / 2;
            }).map((e) => e.textContent));
            for (const b of broken) problems.push(`${name}: “${b}” breaks onto two lines`);
            const { cut } = await cutTexts(page, ".screens-window:nth-child(2)", DATA);
            for (const c of cut) problems.push(`${name}: cut ${c.what} “${c.text}”: ${c.why}`);
            console.log(`${name}.png${cut.length ? ` (${cut.length} cut)` : ""}`);
          } catch (e) {
            problems.push(`${name}: ${String(e.message).split("\n")[0]}`);
          }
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
  for (const p of problems) console.error(p);
  process.exitCode = 1;
}
