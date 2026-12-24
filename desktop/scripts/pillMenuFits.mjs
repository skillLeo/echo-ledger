// BA-07: the call pill's More menu at its longest (8 rows: the call's two choices, Show captions, Show Live Assist card,
// Capture screen now, Capture slides automatically, Hide from screen shares ›, Stop and delete) fits the pill's window
// while it shows (overlay::PILL_OPEN_SIZE, read from the core), with room under its last row for the menu's edge.
// English and Urdu, light and dark, on a Mac and on Windows, in the screens fixture; the pill's window only, at that
// size, into docs/design/screens/desktop/ba-fixes/pill-menu-call-<platform>-<lang>-<theme>.png.
// The run fails when the menu has fewer than 8 rows or its bottom edge comes closer than ROOM px to the window's.
//   node scripts/pillMenuFits.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir, readFile } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "ba-fixes");
/** The menu's border and the start of its shadow stay inside the window. */
const ROOM = 12;

const overlay = await readFile(join(desktop, "src-tauri", "src", "overlay", "mod.rs"), "utf8");
const size = overlay.match(/pub const PILL_OPEN_SIZE: \(f64, f64\) = \(([\d.]+), ([\d.]+)\);/);
if (!size) throw new Error("PILL_OPEN_SIZE not found in overlay/mod.rs");
const [width, height] = [Number(size[1]), Number(size[2])];

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5295, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

try {
  for (const platform of ["macos", "windows"]) {
    for (const lang of ["en", "ur"]) {
      for (const theme of ["light", "dark"]) {
        const name = `pill-menu-call-${platform}-${lang}-${theme}`;
        const page = await browser.newPage({ viewport: { width: 1200, height: 1100 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        page.setDefaultTimeout(30_000);
        await page.addInitScript((p) => Object.defineProperty(Navigator.prototype, "platform", { get: () => p, configurable: true }), platform === "macos" ? "MacIntel" : "Win32");
        const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
        await page.goto(`${base}scripts/screens/index.html?screen=controls-card&screens=on&assist=running&theme=${theme}&platform=${platform}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}`);
        await page.locator("[data-testid=recording-pill-v2]").first().waitFor();
        await page.waitForTimeout(600);
        // A Live Assist session runs and its card is hidden: the core's state says so, and More offers the card.
        await page.evaluate(async () => {
          const w = window;
          const state = await w.__TAURI_INTERNALS__.invoke("recording_state");
          w.fixtureEmit("recording:state", { ...state, assistCardHidden: true });
        });
        await page.waitForTimeout(300);
        await page.locator(".el-pill__summary").first().click();
        await page.waitForTimeout(200);
        if (await page.locator("[role=menu]").count() === 0) await page.locator("[aria-controls=el-pill-more]").first().click();
        await page.locator("[role=menu]").first().waitFor();
        await page.mouse.move(0, 0);
        await page.evaluate(() => document.fonts.ready);
        await page.waitForTimeout(400);
        const m = await page.evaluate(([w, h]) => {
          const win = document.querySelectorAll(".screens-window")[0];
          win.style.width = `${w}px`;
          win.style.height = `${h}px`;
          const top = win.getBoundingClientRect().top;
          const menu = document.querySelector("[role=menu]");
          return { rows: menu.querySelectorAll("[role^=menuitem]").length, bottom: menu.getBoundingClientRect().bottom - top };
        }, [width, height]);
        if (m.rows < 8) problems.push(`${name}: ${m.rows} rows, not the call's 8`);
        if (m.bottom + ROOM > height) problems.push(`${name}: the menu ends at ${Math.ceil(m.bottom)} px, the window at ${height} (needs ${Math.ceil(m.bottom + ROOM)})`);
        await page.locator(".screens-window").first().screenshot({ path: join(out, `${name}.png`) });
        console.log(`${name}: ${m.rows} rows, bottom ${Math.ceil(m.bottom)} of ${height}`);
        // Its "Hide from screen shares" choices take the menu's place: no taller than the window either.
        await page.locator("#el-pill-more [aria-haspopup=menu]").first().click();
        await page.waitForTimeout(300);
        const sub = await page.evaluate(() => {
          const top = document.querySelectorAll(".screens-window")[0].getBoundingClientRect().top;
          return document.querySelector("[role=menu]").getBoundingClientRect().bottom - top;
        });
        if (sub + ROOM > height) problems.push(`${name}: its share choices end at ${Math.ceil(sub)} px, the window at ${height}`);
        await page.locator(".screens-window").first().screenshot({ path: join(out, `${name.replace("pill-menu-call", "pill-menu-shares")}.png`) });
        console.log(`${name}: share choices bottom ${Math.ceil(sub)}`);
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
