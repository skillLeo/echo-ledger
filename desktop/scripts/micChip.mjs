// CA-A6, the "Record?" prompt's second look, in the screens fixture: its own window as the core places it at the
// top right (360 x 320), in the light and the dark theme, in English and in Urdu, for an app (Slack), a known meeting
// site (Google Meet in Chrome), an AI site (claude.ai, Never first), a tab whose site can't be told, Meet with a prep
// ready, the menu open, a test page (recording only), the line after Never for claude.ai with Undo, and the line when
// that Never couldn't be saved ("never_failed", no Undo). Saves
// reports/mic-chip/<case>-<theme>-<lang>.png (the window only), and fails (naming the
// picture) when a text of the prompt is cut, it doesn't fit its window, or in Urdu the window isn't right to left.
//   node scripts/micChip.mjs [--out=<folder>] [--only=meet,tab]
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";
import { cutTexts } from "./textOnScreen.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv.find((a) => a.startsWith("--out="))?.split("=")[1] ?? join(desktop, "..", "reports", "mic-chip");
const only = process.argv.find((a) => a.startsWith("--only="))?.split("=")[1]?.split(",");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const REVIEW = 1;
const CASES = [["app"], ["meet"], ["site"], ["tab"], ["prep"], ["menu", "meet"], ["exam"], ["never"], ["never_failed"]];
const DATA = ["Slack", "Google Meet", "claude.ai", "Google Chrome", "Kestrel Foods call", "meet.google.com", "hackerrank.com"];

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5214, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
try {
  for (const [name, mic = name] of CASES) {
    if (only && !only.includes(name)) continue;
    for (const theme of ["light", "dark"]) {
      for (const lang of ["en", "ur"]) {
        const urdu = lang === "ur";
        const shot = `${name}-${theme}-${lang}`;
        const page = await browser.newPage({ viewport: { width: 1200, height: 700 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        page.setDefaultTimeout(120_000);
        page.on("pageerror", (e) => console.error(`${shot}: ${e.message.split("\n")[0]}`));
        await page.addInitScript((urdu) => {
          if (urdu) localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
        }, urdu);
        const flags = `${FLAGS},${LAUNCH_FLAGS}${urdu ? ",v21_urdu" : ""}`;
        await page.goto(`${base}scripts/screens/index.html?screen=controls-card&ux12=1&mic=${mic}&theme=${theme}&uiflags=${flags}${urdu ? "&applang=ur" : ""}`);
        try {
          // The prompt's page sets its own direction, right to left in Urdu (the fixture shows its window alone).
          if (urdu) await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 });
          await page.locator("[data-testid=mic-chip]").waitFor();
          if (name === "never" || name === "never_failed") {
            await page.locator(".el-mic-chip__actions .el-button--primary").click();
            await page.locator(`[data-testid=mic-chip-never][data-kept=${name === "never"}]`).waitFor();
          }
          if (name === "menu") await page.locator(".el-mic-chip__more").click();
          await page.mouse.move(0, 0);
          await page.evaluate(() => document.fonts.ready);
          await page.waitForTimeout(500);
          const window = page.locator(".screens-window").nth(REVIEW);
          const fit = await window.evaluate((frame) => {
            const root = frame.querySelector(".review-root");
            const foot = frame.getBoundingClientRect().bottom;
            const lowest = Math.max(...[...frame.querySelectorAll("[data-hit]")].map((s) => s.getBoundingClientRect().bottom));
            return { over: Math.round(lowest - foot), scrolls: root.scrollHeight > root.clientHeight + 1 };
          });
          if (fit.over > 0 || fit.scrolls) problems.push(`${shot}: past the window's foot by ${fit.over} px${fit.scrolls ? ", the window scrolls" : ""}`);
          await window.screenshot({ path: join(out, `${shot}.png`) });
          const { cut } = await cutTexts(page, ".screens-window:nth-child(2)", DATA);
          for (const c of cut) problems.push(`${shot}: cut ${c.what} “${c.text}”: ${c.why}`);
          console.log(`${shot}.png${cut.length ? ` (${cut.length} cut)` : ""}`);
        } catch (e) {
          problems.push(`${shot}: ${String(e.message).split("\n")[0]}`);
        }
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
