// The Live Assist card when a start made outside it (the pill's Assist now, the Live page) is refused because a
// practice still runs on this computer: the core's words, "End it and start this one" and Keep running, in English and
// in an Urdu (right to left) window, with × at the end of that banner (no empty bar above it), into
// docs/design/screens/desktop/assist-active/card-<lang>.png. The run fails when a button is missing or out of place.
//   node scripts/assistActive.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { readFileSync } from "node:fs";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "assist-active");
const UR = JSON.parse(readFileSync(join(desktop, "src", "i18n", "ur.json"), "utf8"));
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5262, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
try {
  for (const lang of ["en", "ur"]) {
    const name = `card-${lang}`;
    const page = await browser.newPage({ viewport: { width: 560, height: 440 }, reducedMotion: "reduce", deviceScaleFactor: 2 });
    const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
    await page.goto(`${base}scripts/screens/index.html?screen=controls-assist-active&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}`);
    const card = page.locator("[data-testid=assist-card]").first();
    await card.waitFor({ timeout: 60_000 });
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(400);
    for (const button of [lang === "ur" ? "اسے ختم کر کے یہ شروع کریں" : "End it and start this one"]) {
      if (!(await card.getByRole("button", { name: button }).count())) problems.push(`${name}: ${button} missing`);
    }
    if ((await card.getByRole("button").count()) < 3) problems.push(`${name}: Keep running or Hide missing`);
    if (!(await card.getByRole("alert").getByRole("button", { name: lang === "ur" ? UR["Hide the card"] : "Hide the card" }).count())) problems.push(`${name}: × not in the banner`);
    if (await card.locator(".el-assist__bar").count()) problems.push(`${name}: an empty bar above the banner`);
    await page.screenshot({ path: join(out, `${name}.png`) });
    console.log(`${name}: ${(await card.textContent())?.trim()}`);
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
