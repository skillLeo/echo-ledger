// D-254: in Urdu (right to left) the title row's search sits near the window's left, so ⌘K's results dropped from it
// to the window's top left, where a Mac keeps its window buttons, and the field's clear × sat under them. The Library
// at 1280 × 800 with ⌘K open and a few letters typed, on a Mac (window and full screen) and on Windows, light and dark;
// English on a Mac for comparison. Each picture is docs/design/screens/desktop/d-254/<set>/<lang>-<platform>-<theme>.png.
// With --set=after the run fails when the results or their × meet the Mac window buttons' area.
//   node scripts/paletteMac.mjs --set=before|after
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const set = process.argv.find((a) => a.startsWith("--set="))?.split("=")[1];
if (set !== "before" && set !== "after") throw new Error("--set=before or --set=after");
const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "d-254", set);
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5279, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
// The Mac's window buttons: 6 px from the left, 16 px from the top, 60 × 20 (tokens.css --el-desktop-titlerow-lights-*).
const LIGHTS = { left: 6, top: 16, right: 66, bottom: 36 };
const meets = (box) => !!box && box.x < LIGHTS.right && box.x + box.width > LIGHTS.left && box.y < LIGHTS.bottom && box.y + box.height > LIGHTS.top;
const runs = [["ur", "macos"], ["ur", "macos-full"], ["ur", "windows"], ["en", "macos"]];
try {
  for (const [lang, platform] of runs) {
    for (const theme of ["light", "dark"]) {
      const where = platform === "windows" ? "&platform=windows" : platform === "macos" ? "&platform=macos&lights=1" : "&platform=macos&fullscreen=1";
      const urdu = lang === "ur" ? ",v21_urdu&applang=ur" : "";
      const page = await browser.newPage({ viewport: { width: 1280, height: 800 }, reducedMotion: "reduce" });
      page.setDefaultTimeout(120_000);
      await page.goto(`${base}scripts/screens/index.html?screen=library&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}${where}&theme=${theme}`);
      await page.locator('nav[aria-label], [data-testid="title-row"]').first().waitFor();
      if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
      await page.waitForTimeout(1200);
      await page.locator('.el-rail__item[data-place="library"]').first().click();
      await page.waitForTimeout(500);
      await page.keyboard.press(platform === "windows" ? "Control+k" : "Meta+k");
      const field = page.locator(".palette-input");
      await field.waitFor();
      await field.fill(lang === "ur" ? "ریکارڈ" : "record");
      await page.waitForTimeout(900);
      await page.mouse.move(640, 700);
      const name = `${lang}-${platform}-${theme}`;
      await page.screenshot({ path: join(out, `${name}.png`) });
      const box = await page.locator(".palette").first().boundingBox();
      const clear = await page.locator(".palette-clear").first().boundingBox();
      const titlebar = await page.evaluate(() => document.documentElement.getAttribute("data-titlebar") ?? "-");
      console.log(`${set} ${name}: results at ${box ? `${Math.round(box.x)}..${Math.round(box.x + box.width)}` : "-"}; × at ${clear ? Math.round(clear.x) : "-"}; meet the lights ${meets(box)}/${meets(clear)}; titlebar ${titlebar}`);
      if (set === "after" && platform === "macos" && (meets(box) || meets(clear))) problems.push(`${name}: the results or their × are under the window buttons`);
      await page.close();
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
