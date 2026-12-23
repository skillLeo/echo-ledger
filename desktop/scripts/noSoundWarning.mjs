// "Can't hear your computer's sound" under the recording pill (a call whose computer sound gave only silence for its
// first 10 s while the call played sound), closed, in both designs, light and dark, in its window at the warning's size
// (overlay::PILL_WARNING_SIZE, 352 x 124), into docs/design/screens/desktop/no-sound/pill-<design>-<theme>.png.
// The run fails when the line, Open System Settings or Try again is missing.
//   node scripts/noSoundWarning.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "no-sound");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5261, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
try {
  for (const design of ["classic", "v2"]) {
    for (const theme of ["light", "dark"]) {
      const name = `pill-${design}-${theme}`;
      const page = await browser.newPage({ viewport: { width: 1200, height: 1100 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
      const flags = design === "v2" ? `&uiflags=${FLAGS},${LAUNCH_FLAGS}` : "";
      await page.goto(`${base}scripts/screens/index.html?screen=controls-nosound&theme=${theme}${flags}`);
      const warning = page.locator("[data-testid=missing-permission]").first();
      await warning.waitFor({ timeout: 60_000 });
      await page.evaluate(() => { document.querySelectorAll(".screens-window")[0].style.height = "124px"; });
      await page.mouse.move(0, 0);
      await page.evaluate(() => document.fonts.ready);
      await page.waitForTimeout(400);
      const text = await warning.textContent();
      if (!text?.includes("Can't hear your computer's sound")) problems.push(`${name}: line missing (${text})`);
      for (const button of ["Open System Settings", "Try again"]) {
        if (!(await warning.getByRole("button", { name: button }).count())) problems.push(`${name}: ${button} missing`);
      }
      await page.locator(".screens-window").first().screenshot({ path: join(out, `${name}.png`) });
      console.log(`${name}: ${text}`);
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
