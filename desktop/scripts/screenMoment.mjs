// MOM-01a: Capture screen now on the new design's recording pill, in the screens fixture's pill window only, light and
// dark, saved under docs/design/screens/desktop/mom-01a/:
//   pill-captured-<theme>.png   the camera and the recording's count beside the name, after a kept screen
//   pill-allow-<theme>.png      the controls open, held for the macOS permission: "Allow screen capture", a camera
//                               with a warning mark
//   pill-controls-<theme>.png   the controls open with screens on: Capture screen now (a camera, its keys in its tip)
// MOM-01b, under docs/design/screens/desktop/mom-01b/:
//   pill-menu-auto-<theme>.png      More: "Capture slides automatically" ticked (on by default)
//   pill-menu-auto-off-<theme>.png  the same, turned off for this meeting's app
// It also prints the pill's width with and without the count and with its controls open, and fails when the pill is
// wider than its window or a button is missing.
//   node scripts/screenMoment.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir, readFile } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const shots = join(desktop, "..", "docs", "design", "screens", "desktop");
const out = process.env.MOMENT_OUT ?? join(shots, "mom-01a");
const outAuto = process.env.MOMENT_OUT ?? join(shots, "mom-01b");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const server = await createServer({ root: desktop, logLevel: "silent", server: { port: 5261, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
await mkdir(outAuto, { recursive: true });
const problems = [];
// The pill window's height while its menu shows, as the core sizes it (PILL_OPEN_SIZE), for the menu to fit in.
const overlay = await readFile(join(desktop, "src-tauri", "src", "overlay", "mod.rs"), "utf8");
const openHeight = Number(/pub const PILL_OPEN_SIZE: \(f64, f64\) = \([\d.]+, ([\d.]+)\);/.exec(overlay)?.[1]);
if (!openHeight) problems.push("PILL_OPEN_SIZE not found in overlay/mod.rs");

const open = async (theme, screens, extra = "") => {
  const page = await browser.newPage({ viewport: { width: 1400, height: 900 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
  await page.goto(`${base}scripts/screens/index.html?screen=controls&theme=${theme}&screens=${screens}${extra}&uiflags=${FLAGS},${LAUNCH_FLAGS}`);
  await page.getByTestId("recording-pill-v2").waitFor({ timeout: 60_000 });
  await page.waitForTimeout(600);
  return page;
};
const pillWindow = (page) => page.locator(".screens-window").first();
const widths = (page) => page.evaluate(() => {
  const pill = document.querySelector("[data-testid=recording-pill-v2]");
  return { pill: Math.round(pill.getBoundingClientRect().width), window: Math.round(pill.closest(".screens-window").getBoundingClientRect().width) };
});

for (const theme of ["light", "dark"]) {
  // The camera and the count: the mark lasts a moment (CAPTURE_MARK_MS), so it is held for the picture.
  let page = await open(theme, "on");
  const before = await widths(page);
  await page.evaluate(() => {
    const later = window.setTimeout;
    window.setTimeout = (fn, ms, ...rest) => (ms === 1200 ? 0 : later(fn, ms, ...rest));
    return window.fixtureEmit("screens:captured", { count: 4 });
  });
  await page.getByTestId("pill-shot").waitFor();
  const after = await widths(page);
  if (after.pill > after.window) problems.push(`${theme}: the pill with the count is ${after.pill}px, wider than its ${after.window}px window`);
  await pillWindow(page).screenshot({ path: join(out, `pill-captured-${theme}.png`) });
  console.log(`${theme}: pill ${before.pill}px, with the count ${after.pill}px, window ${after.window}px`);
  await page.close();

  // The controls open: "Allow screen capture" without the permission, Capture screen now with screens on.
  for (const [screens, name, wanted] of [["permission", "allow", "Allow screen capture"], ["on", "controls", "Capture screen now"]]) {
    page = await open(theme, screens);
    await page.locator(".el-pill__summary").first().click();
    const button = page.locator("#el-pill-controls").getByRole("button", { name: wanted, exact: true });
    if (!(await button.count())) problems.push(`${theme}: no "${wanted}" in the controls`);
    const tip = await button.getAttribute("data-tip").catch(() => null);
    console.log(`${theme}: "${wanted}" tip: ${tip}`);
    const sized = await widths(page);
    if (sized.pill > sized.window) problems.push(`${theme}: the open pill (${name}) is ${sized.pill}px, wider than its ${sized.window}px window`);
    console.log(`${theme}: the open pill (${name}) ${sized.pill}px`);
    // The pointer rests on the pill's time (no tooltip), so the controls stay open for the picture.
    await page.locator(".el-pill__time").first().hover();
    await page.waitForTimeout(300);
    await pillWindow(page).screenshot({ path: join(out, `pill-${name}-${theme}.png`) });
    await page.close();
  }

  // The menu's "Capture slides automatically": ticked by default, unticked once turned off for this meeting's app.
  for (const [extra, name, ticked] of [["", "pill-menu-auto", "true"], ["&screensauto=off", "pill-menu-auto-off", "false"]]) {
    page = await open(theme, "on", extra);
    await page.locator(".el-pill__summary").first().click();
    await page.locator("#el-pill-controls").getByRole("button", { name: "More", exact: true }).click();
    const item = page.getByTestId("pill-menu").getByRole("menuitemcheckbox", { name: "Capture slides automatically" });
    if (!(await item.count())) problems.push(`${theme}: no "Capture slides automatically" in the pill's menu`);
    else if ((await item.getAttribute("aria-checked")) !== ticked) problems.push(`${theme}: "Capture slides automatically" should be ${ticked === "true" ? "ticked" : "unticked"} (${name})`);
    const box = await page.getByTestId("pill-menu").boundingBox();
    const frame = await pillWindow(page).boundingBox();
    // The menu and its shadow's first pixels, measured from the window's top, within the open window's height.
    const bottom = box && frame ? Math.ceil(box.y + box.height - frame.y) + 4 : Infinity;
    console.log(`${theme}: the pill's menu ends ${bottom}px down (${name}); the open window is ${openHeight}px`);
    if (bottom > openHeight) problems.push(`${theme}: the pill's menu runs past its ${openHeight}px window (${name}, ${bottom}px)`);
    await page.locator(".el-pill__time").first().hover();
    await page.waitForTimeout(300);
    await pillWindow(page).screenshot({ path: join(outAuto, `${name}-${theme}.png`) });
    await page.close();
  }
}
await browser.close();
await server.close();
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
