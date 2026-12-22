// UX-05: the Library panel's foot is one status line, and Shared has two places, With me and By me. In the screens
// fixture, saved under docs/design/screens/desktop/panel-status/:
//   ok-<lang>-<theme>.png        "✓ Synced · Auto-record on" under Trash
//   details-<lang>-<theme>.png   a press opened its details: when it synced, Sync now, Auto-record calls & meetings
//   failed-<lang>-<theme>.png    "3 recordings didn't upload · Try again"
//   waiting-<lang>-<theme>.png   "Server maintenance: 2 waiting", nothing to press (details-waiting-en-light: why)
//   update-<lang>-<theme>.png    "1 waiting to upload · Update" (the server wants a newer EchoLedger)
//   details-failed-ur-light.png  a problem's details start with its words in full (the Urdu line is cut short)
//   setup-<lang>-<theme>.png     "Calls won't record · Fix"
//   viewer-<lang>-<theme>.png    a viewer's: "Recording is off for viewers" with a grey dot, no Fix (the Ready check fails)
//   recording-<lang>-<theme>.png "● Recording · Zoom · 1:40"
//   shared-by-me-<lang>-<theme>.png  Shared's tabs With me · By me, By me open: My links, then Request links
//   group-plus-<lang>-light.png  the sidebar's groups, Labels hovered: its title's one + (New label), no "+ New label"
//                                row under labels (the row is there only while a group is empty)
// The run fails when the foot has a second line, a state says the wrong words (Urdu: an English word), maintenance has
// something to press, the details don't say when it synced or why uploads wait, Shared has other tabs, a group has a
// "+ New …" row while it has rows, or a title's + shows without hover or focus, or doesn't on hover or focus.
//   node scripts/panelStatus.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS as V2_FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.PANEL_STATUS_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "panel-status");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5243, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
const strip = (s) => (s ?? "").replace(/[⁦-⁩‎‏]/g, "").replace(/\s+/g, " ").trim();

const open = async ({ lang = "en", theme = "light", screen = "library", extra = "" }) => {
  const page = await browser.newPage({ viewport: { width: 1280, height: 740 }, colorScheme: theme, reducedMotion: "reduce" });
  page.setDefaultTimeout(120_000);
  const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
  await page.goto(`${base}scripts/screens/index.html?screen=${screen}&theme=${theme}&uiflags=${V2_FLAGS},${LAUNCH_FLAGS}${urdu}&platform=windows${extra}`);
  await page.locator(".el-panel-status").waitFor();
  await page.mouse.move(900, 600);
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(400);
  return page;
};

/** The panel's foot (and the menu above it, when open). */
const shootFoot = async (page, name) => {
  const box = await page.evaluate(() => {
    const parts = [document.querySelector(".el-panel__foot"), document.querySelector('[role="menu"]')].filter(Boolean).map((el) => el.getBoundingClientRect());
    const left = Math.min(...parts.map((r) => r.left));
    const top = Math.min(...parts.map((r) => r.top));
    return { x: Math.max(0, left - 8), y: Math.max(0, top - 8), right: Math.max(...parts.map((r) => r.right)) + 8, bottom: Math.min(window.innerHeight, Math.max(...parts.map((r) => r.bottom)) + 8) };
  });
  await page.screenshot({ path: join(out, `${name}.png`), clip: { x: box.x, y: box.y, width: box.right - box.x, height: box.bottom - box.y } });
};

/** Right to left, the words are Urdu's: no English word on the line (a name such as Zoom aside). */
const URDU = /^[^A-Za-z]*(Zoom[^A-Za-z]*)?$/;

const checkLine = async (page, name, want) => {
  const seen = await page.evaluate(() => {
    const status = document.querySelector(".el-panel-status");
    const box = status.getBoundingClientRect();
    // What it shows: the hidden live region beside the line is for screen readers.
    const shown = status.cloneNode(true);
    shown.querySelector('[data-testid="panel-status-said"]')?.remove();
    return {
      text: shown.textContent,
      height: Math.round(box.height),
      old: document.querySelectorAll('[data-testid="sidebar-synced"], [data-testid="sidebar-uploads"], .el-shell__status').length,
    };
  });
  const text = strip(seen.text);
  if (want instanceof RegExp ? !want.test(text) : text !== want) problems.push(`${name}: says "${text}", not "${want}"`);
  if (seen.height > 36) problems.push(`${name}: ${seen.height} px high (one 32 px line)`);
  if (seen.old) problems.push(`${name}: the old Synced / Ready lines are still there`);
  console.log(`${name}: "${text}", ${seen.height} px`);
};

for (const [lang, theme] of [["en", "light"], ["en", "dark"], ["ur", "light"]]) {
  const page = await open({ lang, theme });
  await checkLine(page, `ok-${lang}-${theme}`, lang === "ur" ? "سنک ہو گیا · خودکار ریکارڈنگ آن" : "Synced · Auto-record on");
  await shootFoot(page, `ok-${lang}-${theme}`);
  await page.locator(".el-panel-status__line").click();
  await page.getByRole("menu").waitFor();
  await page.waitForTimeout(200);
  const title = strip(await page.locator(".el-menu__title").textContent());
  if (!(lang === "ur" ? URDU.test(title) : /^Synced (just now|\d+ min ago|at )/.test(title))) problems.push(`details-${lang}-${theme}: its title says "${title}"`);
  await shootFoot(page, `details-${lang}-${theme}`);
  await page.close();
}
const STATES = [
  ["failed", "library", "&failed=3", "3 recordings didn't upload · Try again"],
  ["waiting", "library-maintenance", "", "Server maintenance: 2 waiting"],
  ["setup", "library", "&older=1", "Calls won't record · Fix"],
  ["viewer", "library-viewer", "&older=1", "Recording is off for viewers"],
  ["recording", "library", "", /^Recording · Zoom · 1:4\d$/],
];
for (const [state, screen, extra, want] of STATES) {
  for (const [lang, theme] of [["en", "light"], ["en", "dark"], ["ur", "light"]]) {
    const name = `${state}-${lang}-${theme}`;
    const page = await open({ lang, theme, screen, extra });
    if (state === "recording") {
      await page.evaluate(() => window.startCall());
      await page.locator(".el-panel-status--recording").waitFor();
      await page.waitForTimeout(300);
    }
    await checkLine(page, name, lang === "ur" ? URDU : want);
    // Uploads the server holds for maintenance: nothing to press, and the details say why.
    if (state === "waiting" && (await page.locator(".el-panel-status__action").count())) problems.push(`${name}: has an action`);
    // A viewer has nothing to fix: no action, a grey dot, and no Setup dot on the rail.
    if (state === "viewer") {
      if (await page.locator(".el-panel-status__action").count()) problems.push(`${name}: has an action`);
      if (!(await page.locator(".el-panel-status .el-status--idle .el-status__dot").count())) problems.push(`${name}: no grey dot`);
      if (lang === "en" && (await page.getByRole("button", { name: /needs setup/ }).count())) problems.push(`${name}: Setup has its dot`);
    }
    await shootFoot(page, name);
    // A problem's details start with its whole sentence: in Urdu the failed line is cut short ("… اپ…").
    if (state === "failed" && lang === "ur") {
      const full = strip(await page.locator(".el-panel-status__text").textContent());
      await page.locator(".el-panel-status__line").click();
      await page.getByRole("menu").waitFor();
      await page.waitForTimeout(200);
      const title = strip(await page.locator(".el-menu__title").textContent());
      if (!title.startsWith(full) || !title.includes("نہیں ہوئیں")) problems.push(`details-failed-ur-light: its title says "${title}", not "${full}" first`);
      await shootFoot(page, "details-failed-ur-light");
    }
    if (state === "waiting" && lang === "en" && theme === "light") {
      await page.locator(".el-panel-status__line").click();
      await page.getByRole("menu").waitFor();
      await page.waitForTimeout(200);
      const title = strip(await page.locator(".el-menu__title").textContent());
      // Each thing once: the line says why, so the details don't say it again.
      if (!title.startsWith("Server maintenance: 2 waiting") || title.includes("the server is in maintenance")) problems.push(`details-waiting-en-light: its title says "${title}"`);
      await shootFoot(page, "details-waiting-en-light");
    }
    await page.close();
  }
}
for (const [lang, theme] of [["en", "light"], ["en", "dark"], ["ur", "light"]]) {
  const page = await open({ lang, theme, screen: "library-refused" });
  await checkLine(page, `update-${lang}-${theme}`, lang === "ur" ? URDU : "1 waiting to upload · Update");
  await shootFoot(page, `update-${lang}-${theme}`);
  await page.close();
}
for (const [lang, theme] of [["en", "light"], ["en", "dark"], ["ur", "light"]]) {
  const page = await open({ lang, theme });
  await page.getByRole("button", { name: lang === "ur" ? "شیئر شدہ" : "Shared", exact: true }).click();
  const tabs = page.getByRole("tablist").last();
  await tabs.waitFor();
  const names = (await tabs.getByRole("tab").allTextContents()).map(strip);
  const want = lang === "ur" ? ["میرے ساتھ", "میری طرف سے"] : ["With me", "By me"];
  if (names.length !== 2 || !names.every((n, i) => n.startsWith(want[i]))) problems.push(`shared-${lang}-${theme}: tabs ${names.join(" | ")}`);
  await tabs.getByRole("tab").nth(1).click();
  await page.waitForTimeout(400);
  const titles = (await page.locator(".el-shared-by-me h2").allTextContents()).map(strip);
  console.log(`shared-by-me-${lang}-${theme}: ${names.join(" · ")}; ${titles.join(", ")}`);
  if (titles.length !== 2) problems.push(`shared-by-me-${lang}-${theme}: ${titles.length} sections`);
  await page.screenshot({ path: join(out, `shared-by-me-${lang}-${theme}.png`) });
  await page.close();
}

/** Each group with a + in its title (My views, Labels): its rows, whether it has a "+ New …" row, and its +'s opacity. */
const groups = (page) => page.evaluate(() => [...document.querySelectorAll(".el-nav-section")].filter((s) => s.querySelector(".el-nav-section__add")).map((s) => ({
  name: s.getAttribute("aria-label"),
  rows: s.querySelectorAll(".el-nav-list > li.el-nav-row").length,
  addRow: !!s.querySelector(".el-nav-item--add"),
  plus: getComputedStyle(s.querySelector(".el-nav-section__add")).opacity,
})));
for (const lang of ["en", "ur"]) {
  const name = `group-plus-${lang}-light`;
  const page = await open({ lang });
  const seen = await groups(page);
  console.log(`${name}: ${seen.map((g) => `${g.name} ${g.rows} rows${g.addRow ? " + row" : ""}, + ${g.plus}`).join("; ")}`);
  if (seen.length !== 2) problems.push(`${name}: ${seen.length} groups with a + in the title`);
  for (const g of seen) {
    if (g.addRow !== (g.rows === 0)) problems.push(`${name}: ${g.name} has ${g.rows} rows and ${g.addRow ? "a" : "no"} "+ New" row`);
    if (g.plus !== "0") problems.push(`${name}: ${g.name}'s + shows without hover or focus`);
  }
  const labels = page.getByRole("region", { name: lang === "ur" ? "لیبلز" : "Labels" });
  const plus = labels.locator(".el-nav-section__add");
  // Keyboard: Tab from the title reaches the +, which shows.
  await labels.locator(".el-nav-section__title").focus();
  await page.keyboard.press("Tab");
  const focused = await plus.evaluate((el) => document.activeElement === el && getComputedStyle(el).opacity);
  if (focused !== "1") problems.push(`${name}: Tab from the title ${focused === false ? "doesn't reach the +" : "reaches a + that doesn't show"}`);
  await page.evaluate(() => document.activeElement?.blur());
  await labels.locator(".el-nav-list").hover();
  await page.waitForTimeout(200);
  const hovered = await plus.evaluate((el) => getComputedStyle(el).opacity);
  if (hovered !== "1") problems.push(`${name}: hovering Labels doesn't show its +`);
  const box = await page.locator('[data-testid="nav-panel"]').boundingBox();
  await page.screenshot({ path: join(out, `${name}.png`), clip: { x: box.x, y: box.y, width: box.width, height: Math.min(box.height, 560) } });
  await page.close();
}

await browser.close();
await server.close();
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
console.log(`saved in ${out}`);
