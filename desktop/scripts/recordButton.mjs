// REC-01: Record in the rail, one button with the web's ⌄ menu badge at its corner, in the screens fixture. The
// pictures are the rail's top and the menu beside it (Windows draws the page's own menu; a Mac's is the system's,
// outside the page), saved under docs/design/screens/desktop/record-button/:
//   idle-<lang>-<theme>.png              a red dot and the ⌄ badge, "Record" under it
//   menu-<lang>-<theme>.png              a press opened the menu: Record now highlighted, New voice note, Import, Auto-record
//   recording-button-<lang>-<theme>.png  a red square and the badge with the time under it ("1:40")
//   recording-<lang>-<theme>.png         the same with its menu: Stop recording first
//   paused-en-<theme>.png                amber, and its menu says Resume recording (the play glyph); Capture screen now greyed
// The run fails when there is a second button, the badge is missing, not hidden from screen readers, not the web's 20 px
// circle 4 px out past the button's bottom end corner (bottom left right to left) or cut by the rail, a press on it
// opens no menu (on a Mac, asks for no system menu), the menu's first item is not highlighted, a state's look is missing,
// or Capture screen now has another icon than the pill's camera, or is not greyed while paused (and only then).
//   node scripts/recordButton.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS as V2_FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.RECORD_BUTTON_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "record-button");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5241, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

const open = async ({ lang = "en", theme = "light", rec = "", platform = "windows" }) => {
  const page = await browser.newPage({ viewport: { width: 1280, height: 740 }, colorScheme: theme, reducedMotion: "reduce" });
  page.setDefaultTimeout(120_000);
  const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
  await page.goto(`${base}scripts/screens/index.html?screen=library&theme=${theme}&uiflags=${V2_FLAGS},${LAUNCH_FLAGS}${urdu}&platform=${platform}${rec ? `&rec=${rec}` : ""}`);
  await page.locator(`.el-rail__record--${rec === "paused" ? "paused" : rec ? "recording" : "idle"} button`).waitFor();
  await page.mouse.move(640, 370);
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(400);
  return page;
};

/** The rail's top and the menu beside it, when open. */
const shoot = async (page, name) => {
  const box = await page.evaluate(() => {
    const parts = [document.querySelector(".el-rail__record"), document.querySelector('[role="menu"]')].filter(Boolean).map((el) => el.getBoundingClientRect());
    const left = Math.min(...parts.map((r) => r.left));
    const top = Math.min(...parts.map((r) => r.top));
    return { x: Math.max(0, left - 12), y: Math.max(0, top - 12), right: Math.max(...parts.map((r) => r.right)) + 12, bottom: Math.max(...parts.map((r) => r.bottom)) + 12 };
  });
  await page.screenshot({ path: join(out, `${name}.png`), clip: { x: box.x, y: box.y, width: box.right - box.x, height: box.bottom - box.y } });
};

const record = (page) => page.locator(".el-rail__record button");
const check = async (page, name, want) => {
  const seen = await page.evaluate(() => ({
    buttons: document.querySelectorAll(".el-rail__record button").length,
    state: [...document.querySelector(".el-rail__record").classList].find((c) => /--(idle|recording|paused)$/.test(c))?.split("--")[1],
    glyph: document.querySelector(".el-rail__record .el-record__dot") ? "dot" : document.querySelector(".el-rail__record .el-record__stop") ? "square" : "none",
    under: document.querySelector(".el-rail__record .el-rail__label")?.textContent,
    badge: (() => {
      const button = document.querySelector(".el-rail__record button");
      const more = button?.querySelector(".el-record__more");
      if (!more) return null;
      const b = button.getBoundingClientRect();
      const m = more.getBoundingClientRect();
      const rail = document.querySelector(".el-rail").getBoundingClientRect();
      const rtl = getComputedStyle(button).direction === "rtl";
      return {
        hidden: more.getAttribute("aria-hidden") === "true", size: [m.width, m.height], round: getComputedStyle(more).borderRadius,
        out: [rtl ? b.left - m.left : m.right - b.right, m.bottom - b.bottom], inRail: m.left >= rail.left && m.right <= rail.right,
      };
    })(),
  }));
  if (seen.buttons !== 1) problems.push(`${name}: ${seen.buttons} buttons (one, the badge is part of it)`);
  const badge = seen.badge;
  if (!badge) problems.push(`${name}: no ⌄ badge`);
  else {
    if (!badge.hidden) problems.push(`${name}: the badge is not hidden from screen readers`);
    if (badge.size.join() !== "20,20" || !(parseFloat(badge.round) >= 10)) problems.push(`${name}: the badge is ${badge.size.join("×")}, radius ${badge.round} (a 20 px circle)`);
    if (badge.out.join() !== "4,4") problems.push(`${name}: the badge stands ${badge.out.join(", ")} px out (4, 4 as on the web)`);
    if (!badge.inRail) problems.push(`${name}: the rail cuts the badge`);
  }
  if (seen.state !== want.state || seen.glyph !== want.glyph) problems.push(`${name}: ${seen.state} with a ${seen.glyph}`);
  if (want.under && seen.under !== want.under) problems.push(`${name}: "${seen.under}" under it, not "${want.under}"`);
  console.log(`${name}: ${seen.state}, a ${seen.glyph} and ${badge ? `a ${badge.size.join("×")} badge ${badge.out.join(", ")} px out` : "no badge"}, "${seen.under}" under it`);
};
/** Capture screen now in the open menu: the pill's camera (its lens), and whether it is greyed. */
const capture = async (page, name, greyed) => {
  const seen = await page.evaluate(() => {
    const item = [...document.querySelectorAll('[role="menu"] [role^="menuitem"]')].find((m) => /Capture screen now/i.test(m.textContent ?? ""));
    return item ? { camera: !!item.querySelector('svg circle[cx="12"][cy="13"]'), greyed: item.getAttribute("aria-disabled") === "true" } : null;
  });
  if (!seen) return problems.push(`${name}: no Capture screen now`);
  if (!seen.camera) problems.push(`${name}: Capture screen now has another icon than the camera`);
  if (seen.greyed !== greyed) problems.push(`${name}: Capture screen now ${seen.greyed ? "greyed" : "not greyed"}`);
};
const openMenu = async (page, name, first) => {
  await record(page).click();
  await page.getByRole("menu").waitFor();
  await page.waitForTimeout(200);
  const focused = await page.evaluate(() => document.activeElement?.querySelector(".el-menu__label")?.textContent ?? document.activeElement?.textContent);
  if (focused !== first) problems.push(`${name}: the highlighted item is ${focused}, not ${first}`);
  const covers = await page.evaluate(() => {
    const m = document.querySelector('[role="menu"]').getBoundingClientRect();
    const b = document.querySelector(".el-record__more").getBoundingClientRect();
    return m.left < b.right && m.right > b.left && m.top < b.bottom && m.bottom > b.top;
  });
  if (covers) problems.push(`${name}: the menu covers the ⌄ badge`);
};

for (const [lang, theme] of [["en", "light"], ["en", "dark"], ["ur", "light"]]) {
  const page = await open({ lang, theme });
  await check(page, `idle-${lang}-${theme}`, { state: "idle", glyph: "dot" });
  await shoot(page, `idle-${lang}-${theme}`);
  await openMenu(page, `menu-${lang}-${theme}`, lang === "ur" ? "ابھی ریکارڈ کریں" : "Record now");
  await shoot(page, `menu-${lang}-${theme}`);
  await page.close();
}
for (const [lang, theme] of [["en", "light"], ["en", "dark"], ["ur", "light"]]) {
  const page = await open({ lang, theme, rec: "1" });
  await check(page, `recording-${lang}-${theme}`, { state: "recording", glyph: "square", under: "1:40" });
  await shoot(page, `recording-button-${lang}-${theme}`);
  await openMenu(page, `recording-${lang}-${theme}`, lang === "ur" ? "ریکارڈنگ بند کریں" : "Stop recording");
  if (lang === "en") await capture(page, `recording-${lang}-${theme}`, false);
  await shoot(page, `recording-${lang}-${theme}`);
  await page.close();
}
for (const theme of ["light", "dark"]) {
  const page = await open({ theme, rec: "paused" });
  await check(page, `paused-en-${theme}`, { state: "paused", glyph: "square", under: "1:40" });
  await openMenu(page, `paused-en-${theme}`, "Stop recording");
  await capture(page, `paused-en-${theme}`, true);
  await shoot(page, `paused-en-${theme}`);
  await page.close();
}

// A press and a right-click on the badge itself: the page's menu on Windows, the system's on a Mac (its call to the core,
// beside the button as from the button; the fixture draws no system menu).
for (const platform of ["windows", "macos"]) {
  const page = await open({ platform });
  await page.evaluate(() => {
    const internals = window.__TAURI_INTERNALS__;
    const invoke = internals.invoke;
    window.__popups = [];
    internals.invoke = (cmd, args, options) => {
      if (cmd === "native_menu_popup") window.__popups.push(args);
      return invoke(cmd, args, options);
    };
  });
  const badge = page.locator(".el-record__more");
  const box = await badge.boundingBox();
  await page.mouse.click(box.x + box.width - 3, box.y + box.height - 3);
  await page.waitForTimeout(200);
  if (platform === "windows") {
    if (!(await page.getByRole("menu").isVisible())) problems.push("windows: a press on the badge's edge opened no menu");
    await page.keyboard.press("Escape");
    await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2, { button: "right" });
    await page.waitForTimeout(200);
    if (!(await page.getByRole("menu").isVisible())) problems.push("windows: a right-click on the badge opened no menu");
  } else {
    await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2, { button: "right" });
    await page.waitForTimeout(200);
    const popups = await page.evaluate(() => window.__popups.map((p) => ({ first: p.first, items: p.items?.length, x: p.x, y: p.y })));
    if (popups.length !== 2 || !popups.every((p) => p.items > 0) || !popups[0].first) problems.push(`macos: the badge asked for ${popups.length} system menus (2: a press, a right-click)`);
    else console.log(`macos: a press and a right-click on the badge asked for the system menu, ${popups[0].items} items, at ${popups[0].x},${popups[0].y} and ${popups[1].x},${popups[1].y}`);
  }
  await page.close();
}

await browser.close();
await server.close();
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
console.log(`saved in ${out}`);
