// Customize the sidebar (sidebar_custom, contract 2.0.0-cg) in the screens fixture, saved under
// docs/design/screens/desktop/sidebar/:
//   rail-en-<theme>.png           the rail as it comes (the person's sidebar, nothing changed)
//   drag-en-<theme>.png           customize mode (right-click on the rail › Customize sidebar…), Ask dragged up: the
//                                 drop line, the bar (Move up · Move down · Reset · Done), Record and Settings locked
//   more-en-<theme>.png           Ask moved up, Activity and Help hidden: ⋯ More lists them (Activity with its count)
//   saved-en-<theme>.png          after Done: Ask in its new place, "Sidebar saved" with Undo
//   settings-en-<theme>.png       Settings › Appearance › Sidebar (settings-end-en-<theme>.png: the rest of it)
//   icons-en-light.png            icons only (Show names under icons off)
//   new-en-light.png              a new item's dot (the Assistant, not seen yet)
//   drag-ur-light.png, settings-ur-dark.png   the app in Urdu, right to left
//   drag-zoom80-en-light.png, drag-zoom125-en-light.png   customize mode at 80% and 125%
// The run fails when customize mode doesn't open from the rail's menu, the bar or an item is cut off or outside the
// window, the drop line doesn't show while dragging, More lacks a hidden item, an item has no name, or icons-only draws one.
//   node scripts/sidebarCustomize.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS as V2_FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.SIDEBAR_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "sidebar");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const WIDTH = 1280;
const HEIGHT = 740;

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5241, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });

const open = async ({ lang = "en", theme = "light", sidebar = "default", zoom = 100, screen = "library" }) => {
  // Zoom as the web view does it (scripts/zoom.mjs): the same window, that much bigger.
  const scale = zoom / 100;
  const page = await browser.newPage({ viewport: { width: Math.round(WIDTH / scale), height: Math.round(HEIGHT / scale) }, deviceScaleFactor: scale, colorScheme: theme, reducedMotion: "reduce" });
  // A busy machine serves the fixture slowly; the waits are for it to load, not a measure of anything.
  page.setDefaultTimeout(120_000);
  const urdu = lang === "ur" ? ",v21_urdu" : "";
  const words = lang === "ur" ? "&lang=ur&applang=ur" : "";
  await page.goto(`${base}scripts/screens/index.html?screen=${screen}&theme=${theme}&uiflags=${V2_FLAGS},${LAUNCH_FLAGS},sidebar_custom${urdu}&platform=macos&lights=1&sidebar=${sidebar}&zoom=${zoom}${words}`);
  await page.locator('nav[data-nav="main"]').waitFor();
  if (screen === "library") {
    // The fixture opens a recording: the Library's list, as the person sees it at rest.
    await page.locator('nav[data-nav="main"] [data-place="library"]').click();
    await page.locator("button[data-row-id]").first().waitFor();
  }
  await page.mouse.move(WIDTH / scale / 2, HEIGHT / scale / 2);
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(400);
  return page;
};

/** Customize mode from the rail's own menu (right-click on its empty part). */
const customize = async (page) => {
  const nav = page.locator('nav[data-nav="main"]');
  const box = await nav.boundingBox();
  await page.mouse.click(box.x + box.width / 2, box.y + box.height - 160, { button: "right" });
  await page.getByRole("menuitem", { name: /^(Customize sidebar|سائیڈ بار)/ }).click();
  await page.getByTestId("customize-bar").waitFor();
  await page.waitForTimeout(250);
};

/** Ask (the 5th of the middle items) lifted and held two places up: the line shows where it goes. */
const dragAsk = async (page) => {
  const items = page.locator(".el-rail__item--edit");
  const ask = await items.nth(4).boundingBox();
  const target = await items.nth(2).boundingBox();
  await page.mouse.move(ask.x + ask.width / 2, ask.y + ask.height / 2);
  await page.mouse.down();
  await page.mouse.move(ask.x + ask.width / 2, ask.y + ask.height / 2 - 8, { steps: 2 });
  await page.mouse.move(target.x + target.width / 2, target.y + target.height / 2 - 6, { steps: 6 });
  await page.getByTestId("sidebar-drop").waitFor();
  await page.waitForTimeout(150);
};

/** What is drawn of the rail and the bar. */
const measure = (page) => page.evaluate(() => {
  const inside = (r) => r.width > 0 && r.left >= 0 && r.top >= 0 && r.right <= innerWidth + 0.5 && r.bottom <= innerHeight + 0.5;
  const rail = document.querySelector(".el-rail");
  const bar = document.querySelector('[data-testid="customize-bar"]');
  const items = [...rail.querySelectorAll(".el-rail__item")].filter((i) => i.getClientRects().length > 0);
  const cut = items.filter((i) => !inside(i.getBoundingClientRect()) && !i.closest(".el-rail__places--edit")).map((i) => i.getAttribute("aria-label"));
  const barCut = bar ? [bar, ...bar.querySelectorAll("button")].some((b) => !inside(b.getBoundingClientRect()) || b.scrollWidth > b.clientWidth + 1) : false;
  return {
    names: items.map((i) => i.getAttribute("aria-label")),
    drawn: [...rail.querySelectorAll(".el-rail__label")].filter((l) => l.getClientRects().length > 0).map((l) => l.textContent.trim()),
    compact: rail.classList.contains("el-rail--compact"),
    cut,
    bar: !!bar,
    barCut,
    locks: rail.querySelectorAll(".el-rail__lock").length,
    dot: !!rail.querySelector('[data-testid="rail-new"]'),
  };
});

const problems = [];
const check = (name, m, { bar = false } = {}) => {
  if (m.names.some((n) => !n)) problems.push(`${name}: an item without a name`);
  if (m.cut.length) problems.push(`${name}: cut off: ${m.cut.join(", ")}`);
  if (bar && !m.bar) problems.push(`${name}: no Customize bar`);
  if (m.barCut) problems.push(`${name}: the bar is cut off`);
  console.log(`${name}: ${m.names.length} items (${m.names.join(" | ")}), ${m.compact ? "icons only" : "with names"}, locks ${m.locks}${m.dot ? ", new dot" : ""}${m.bar ? ", bar" : ""}`);
};
const shot = async (page, name, opts) => {
  await page.screenshot({ path: join(out, `${name}.png`) });
  check(name, await measure(page), opts);
};

try {
  for (const theme of ["light", "dark"]) {
    let page = await open({ theme });
    await shot(page, `rail-en-${theme}`);
    await customize(page);
    await dragAsk(page);
    await shot(page, `drag-en-${theme}`, { bar: true });
    const m = await measure(page);
    if (m.locks < 3) problems.push(`drag-en-${theme}: ${m.locks} locks (Record, Settings, the account)`);
    await page.mouse.up();
    // Done saves (one PUT to the fixture's core) and offers Undo.
    await page.getByTestId("customize-bar").getByRole("button", { name: "Done" }).click();
    await page.getByText("Sidebar saved").waitFor();
    const order = await page.locator('nav[data-nav="main"] .el-rail__places [data-place]').evaluateAll((all) => all.map((b) => b.dataset.place));
    if (order[0] !== "ask" && order[1] !== "ask" && order[2] !== "ask") problems.push(`saved-en-${theme}: Ask did not move up (${order.join(", ")})`);
    await shot(page, `saved-en-${theme}`);
    await page.close();

    page = await open({ theme, sidebar: "custom" });
    await page.getByTestId("rail-more").getByRole("button").click();
    const menu = page.getByRole("menu", { name: "More places" });
    await menu.waitFor();
    const said = (await menu.innerText()).replace(/\s+/g, " ");
    for (const item of ["Activity", "Help"]) if (!said.includes(item)) problems.push(`more-en-${theme}: ${item} is not in More (${said})`);
    await shot(page, `more-en-${theme}`);
    await page.close();

    page = await open({ theme });
    await page.locator('nav[data-nav="main"]').getByRole("button", { name: "Settings", exact: true }).click();
    await page.getByRole("button", { name: /^Appearance/ }).first().click();
    const list = page.getByRole("list", { name: "Sidebar items" });
    await list.waitFor();
    await list.scrollIntoViewIfNeeded();
    await page.waitForTimeout(250);
    await shot(page, `settings-en-${theme}`);
    // The rest of it: Settings and the account locked, names under icons, Customize, Reset to default.
    await page.getByRole("button", { name: "Reset sidebar to default" }).scrollIntoViewIfNeeded();
    await page.waitForTimeout(250);
    await shot(page, `settings-end-en-${theme}`);
    await page.close();
  }
  {
    const page = await open({ sidebar: "icons" });
    await shot(page, "icons-en-light");
    const m = await measure(page);
    if (!m.compact || m.drawn.length) problems.push(`icons-en-light: names drawn (${m.drawn.join(", ")})`);
    await page.close();
  }
  {
    const page = await open({ sidebar: "new" });
    await shot(page, "new-en-light");
    if (!(await measure(page)).dot) problems.push("new-en-light: no new dot");
    await page.close();
  }
  {
    const page = await open({ lang: "ur" });
    await customize(page);
    await dragAsk(page);
    await shot(page, "drag-ur-light", { bar: true });
    await page.mouse.up();
    await page.close();
  }
  {
    const page = await open({ lang: "ur", theme: "dark" });
    await page.locator('nav[data-nav="main"]').getByRole("button", { name: /^(ترتیبات|Settings)/ }).first().click();
    await page.getByRole("button", { name: /^(Appearance|ظاہری)/ }).first().click();
    await page.locator(".el-sidebar-list").first().waitFor();
    await page.locator(".el-sidebar-list").first().scrollIntoViewIfNeeded();
    await page.waitForTimeout(250);
    await shot(page, "settings-ur-dark");
    await page.close();
  }
  for (const zoom of [80, 125]) {
    const page = await open({ zoom });
    await customize(page);
    await dragAsk(page);
    await shot(page, `drag-zoom${zoom}-en-light`, { bar: true });
    await page.mouse.up();
    await page.close();
  }
} finally {
  await browser.close();
  await server.close();
}
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
