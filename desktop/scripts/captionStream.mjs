// PILL-05: the caption window's three calm lines for the one live stream (Connecting…, Captions paused · reconnecting with
// Retry, and Captions aren't available right now with Retry), in the screens fixture's caption window only, light and
// dark, saved under docs/design/screens/desktop/pill-05/:
//   caption-stream-<connecting|reconnecting|unavailable>-<theme>.png
// The run fails when a line is drawn in the error red or Retry shows while connecting.
//   node scripts/captionStream.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.CAPTION_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "pill-05");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const server = await createServer({ root: desktop, logLevel: "silent", server: { port: 5253, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
for (const theme of ["light", "dark"]) {
  for (const stream of ["connecting", "reconnecting", "unavailable"]) {
    const page = await browser.newPage({ viewport: { width: 1400, height: 900 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
    await page.goto(`${base}scripts/screens/index.html?screen=controls&theme=${theme}&stream=${stream}`);
    const line = page.getByTestId("caption-stream");
    await line.waitFor({ timeout: 60_000 });
    const seen = await line.evaluate((el) => {
      const probe = document.createElement("span");
      probe.style.color = "var(--danger)";
      el.appendChild(probe);
      const danger = getComputedStyle(probe).color;
      probe.remove();
      return { color: getComputedStyle(el).color, danger, retry: !!el.querySelector(".caption-retry"), text: el.textContent };
    });
    if (seen.color === seen.danger) problems.push(`${stream} ${theme}: drawn in the error red`);
    if ((stream === "connecting") === seen.retry) problems.push(`${stream} ${theme}: Retry ${seen.retry ? "shown" : "missing"}`);
    const window = page.locator(".screens-window").filter({ has: line });
    await window.screenshot({ path: join(out, `caption-stream-${stream}-${theme}.png`) });
    console.log(`${stream} ${theme}: ${seen.text} (${seen.color})`);
    await page.close();
  }
}
await browser.close();
await server.close();
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
