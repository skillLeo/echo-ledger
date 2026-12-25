// V23-01: the menus that follow the assistant, drawn from the app's own menu lines for a design review: the menu bar
// icon's menu (a Mac's and Windows') with nothing running, with the card shown and with it hidden; the Dock's with
// nothing running and with the card shown; the Mac menu bar's Call menu; the Windows Jump List's tasks. English and
// Urdu, light and dark, each menu alone (no screen around it). The system draws these menus itself, so they are drawn
// here in its style from the very lines the app gives it:
//   - the tray, the Dock and the Jump List from the core (an ignored test writes them:
//     MENU_LINES_OUT=<file> cargo test tray::tests::the_assistant_menus_for_review -- --ignored),
//   - the Call menu from the page's menu bar model (menuBar.ts) with the assistant's state keys (menuState.ts).
// Saved under docs/design/screens/desktop/v23-01-menus/.
//   node scripts/assistantMenus.mjs <menu-lines.json>
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir, readFile } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "v23-01-menus");
/** V23-11's tray submenu, Show in Screen Shares ›, goes with its own pictures. */
const shareOut = join(desktop, "..", "docs", "design", "screens", "desktop", "v23-11-share");
const linesFile = process.argv[2];
if (!linesFile) throw new Error("usage: node scripts/assistantMenus.mjs <menu-lines.json>");
const core = JSON.parse(await readFile(linesFile, "utf8"));
const ur = JSON.parse(await readFile(join(desktop, "src", "i18n", "ur.json"), "utf8"));
const font = (name) => `url("file://${join(desktop, "src", "assets", "fonts", name)}")`;

const server = await createServer({ root: desktop, logLevel: "error", server: { middlewareMode: true }, appType: "custom" });
const locale = await server.ssrLoadModule("/src/i18n/locale.ts");
const { menuBarModel } = await server.ssrLoadModule("/src/v2/actions/menuBar.ts");
const { assistantMenuState } = await server.ssrLoadModule("/src/v2/actions/menuState.ts");

/** The Call menu as the page draws it now, in `lang`. */
function callMenu(now, lang) {
  locale.applyLanguage(lang, lang === "ur" ? ur : {});
  const bar = menuBarModel({ platform: "macos", state: { ...assistantMenuState(now), assistantNames: true, recording: now !== "off" } });
  const call = bar.menus[6];
  const lines = call.items.map((e) => (e.kind === "separator" ? { kind: "separator" } : { kind: e.kind, label: e.label.replaceAll("&&", "&"), enabled: e.enabled, checked: e.checked ?? null }));
  return { title: call.title, lines };
}

/** A core line in Urdu: the window sends the core these words (coreWords.json), so the catalogue has each. */
const urdu = (lines) => lines.map((l) => (l.label ? { ...l, label: ur[l.label] ?? l.label } : l));

const STYLE = `
@font-face { font-family: "Inter"; src: ${font("inter.ttf")}; }
@font-face { font-family: "EchoLedger Nastaliq"; src: ${font("noto-nastaliq-urdu-arabic.woff2")}; }
* { box-sizing: border-box; margin: 0; }
body { padding: 24px; background: transparent; }
.menu { display: inline-block; min-width: 240px; padding: 5px; }
.mac { font: 13px/1 -apple-system, "SF Pro Text", "Inter", sans-serif; border-radius: 8px; }
.win { font: 14px/1 "Segoe UI Variable Text", "Segoe UI", "Inter", sans-serif; border-radius: 8px; padding: 4px; min-width: 260px; }
.light .mac { background: rgba(246,246,246,.98); color: #1d1d1f; box-shadow: 0 0 0 .5px rgba(0,0,0,.22), 0 10px 30px rgba(0,0,0,.18); }
.dark .mac { background: rgba(40,40,42,.98); color: #f2f2f2; box-shadow: 0 0 0 .5px rgba(255,255,255,.18), 0 10px 30px rgba(0,0,0,.5); }
.light .win { background: #f9f9f9; color: #1a1a1a; box-shadow: 0 0 0 1px rgba(0,0,0,.08), 0 8px 24px rgba(0,0,0,.14); }
.dark .win { background: #2c2c2c; color: #ffffff; box-shadow: 0 0 0 1px rgba(255,255,255,.08), 0 8px 24px rgba(0,0,0,.5); }
.item { display: flex; align-items: center; gap: 8px; white-space: nowrap; }
.mac .item { height: 22px; padding-block: 0; padding-inline: 22px 10px; border-radius: 4px; position: relative; }
.win .item { height: 32px; padding-block: 0; padding-inline: 32px 12px; border-radius: 4px; position: relative; }
.item.off { opacity: .42; }
.item .check { position: absolute; inset-inline-start: 7px; font-size: 11px; }
.win .item .check { inset-inline-start: 11px; }
.item .more { margin-inline-start: auto; padding-inline-start: 24px; opacity: .7; }
.sep { height: 1px; margin: 5px 10px; }
.light .sep { background: rgba(0,0,0,.12); } .dark .sep { background: rgba(255,255,255,.14); }
.title { font-weight: 600; padding: 4px 10px 8px; opacity: .55; font-size: 11px; letter-spacing: .02em; }
[dir=rtl] .item, [dir=rtl] .title { font-family: "EchoLedger Nastaliq", "Inter", sans-serif; }
.mac[dir=rtl] .item { height: 30px; font-size: 13px; } .win[dir=rtl] .item { height: 38px; }
`;

function html(lines, { platform, title, rtl }) {
  const esc = (s) => String(s).replace(/[&<>]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;" })[c]);
  const rows = lines.map((l) => {
    if (l.kind === "separator") return `<div class="sep"></div>`;
    const tick = l.checked ? `<span class="check">✓</span>` : "";
    const more = l.kind === "submenu" ? `<span class="more">${platform === "mac" ? (rtl ? "◂" : "▸") : rtl ? "‹" : "›"}</span>` : "";
    return `<div class="item${l.enabled === false ? " off" : ""}">${tick}<span>${esc(l.label)}</span>${more}</div>`;
  });
  return `${title ? `<div class="title">${esc(title)}</div>` : ""}${rows.join("")}`;
}

await mkdir(out, { recursive: true });
await mkdir(shareOut, { recursive: true });
const browser = await chromium.launch();
try {
  /** Every picture: its file name, its platform's look, and its lines in each language. */
  const pictures = [];
  for (const state of ["none", "card-shown", "card-hidden"]) {
    for (const platform of ["mac", "windows"]) pictures.push({ name: `tray-${platform}-${state}`, platform, en: core[`tray-${platform}-${state}`] });
  }
  for (const state of ["none", "card-shown"]) pictures.push({ name: `dock-mac-${state}`, platform: "mac", en: core[`dock-mac-${state}`] });
  pictures.push({ name: "jumplist-windows", platform: "windows", en: core["jumplist-windows"], title: "Tasks" });
  for (const platform of ["mac", "windows"]) {
    const lines = core[`share-submenu-${platform}`];
    if (lines) pictures.push({ name: `tray-show-in-shares-${platform}`, platform, en: lines.slice(1), title: lines[0].label, dir: shareOut });
  }
  for (const [name, now] of [["menubar-call-mac-none", "off"], ["menubar-call-mac-card-shown", "listening"], ["menubar-call-mac-card-hidden", "card_hidden"]]) {
    pictures.push({ name, platform: "mac", call: now });
  }
  for (const picture of pictures) {
    for (const lang of ["en", "ur"]) {
      for (const theme of ["light", "dark"]) {
        let lines = picture.en;
        let title = picture.title;
        if (picture.call) ({ lines, title } = callMenu(picture.call, lang));
        else if (lang === "ur") {
          lines = urdu(lines);
          title = title && (ur[title] ?? title);
        }
        const page = await browser.newPage({ viewport: { width: 520, height: 900 }, deviceScaleFactor: 2, colorScheme: theme });
        const dir = lang === "ur" ? "rtl" : "ltr";
        await page.setContent(`<!doctype html><html lang="${lang}" class="${theme}"><head><style>${STYLE}</style></head><body>
          <div class="menu ${picture.platform === "mac" ? "mac" : "win"}" dir="${dir}">${html(lines, { platform: picture.platform === "mac" ? "mac" : "win", title, rtl: dir === "rtl" })}</div></body></html>`);
        await page.evaluate(() => document.fonts.ready);
        await page.locator(".menu").screenshot({ path: join(picture.dir ?? out, `${picture.name}-${lang}-${theme}.png`), omitBackground: true });
        await page.close();
      }
    }
  }
} finally {
  await browser.close();
  await server.close();
}
