// The core's two notices that name the assistant (V23-34), with ca_names on and off: the card's "practice already
// running" (live::active_message) and screen help's "reconnecting" (screen_help::RECONNECTING), each written with the
// new name and said through words::named, so "Live Assist" without the flag. English and Urdu (right to left), light
// and dark, window-only, into docs/design/screens/desktop/core-names/<notice>-<names>-<lang>-<theme>.png. The run
// fails when a picture with the flag on shows the old name, or one with it off shows the new name in place of the old.
//   node scripts/coreNameNotices.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "core-names");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const OLD = { en: "Live Assist", ur: "لائیو اسسٹ" };
const NEW = { en: "Call Assistant", ur: "کال اسسٹنٹ" };

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5273, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
try {
  for (const notice of ["practice-running", "reconnecting"]) {
    for (const names of ["on", "off"]) {
      for (const lang of ["en", "ur"]) {
        for (const theme of ["light", "dark"]) {
          const name = `${notice}-${names}-${lang}-${theme}`;
          const page = await browser.newPage({ viewport: { width: 560, height: notice === "reconnecting" ? 560 : 440 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
          if (notice === "practice-running") {
            const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
            await page.goto(`${base}scripts/screens/index.html?screen=controls-assist-active&theme=${theme}&uiflags=${FLAGS},ca_card_v2${names === "on" ? ",ca_names" : ""}${urdu}`);
          } else {
            await page.goto(`${base}scripts/screens/screenHelp.html?scene=reconnecting&theme=${theme}&lang=${lang}&names=${names}`);
          }
          const card = page.locator("[data-testid=assist-card]").first();
          await card.waitFor({ timeout: 60_000 });
          await page.evaluate(() => document.fonts.ready);
          await page.waitForTimeout(600);
          const text = (await card.textContent()) ?? "";
          const said = notice === "reconnecting" ? (await card.getByRole("status").allTextContents()).join(" ") : text;
          if (names === "on" && (text.includes(OLD.en) || text.includes(OLD.ur))) problems.push(`${name}: the old name with ca_names on: ${said}`);
          // Urdu's practice line is the app's own, with no name (card.ts sessionActiveWords).
          const named = !(notice === "practice-running" && lang === "ur");
          if (named && !said.includes((names === "on" ? NEW : OLD)[lang])) problems.push(`${name}: not "${(names === "on" ? NEW : OLD)[lang]}": ${said}`);
          if (names === "off" && said.includes(NEW[lang])) problems.push(`${name}: the new name with ca_names off: ${said}`);
          await page.screenshot({ path: join(out, `${name}.png`) });
          console.log(`${name}: ${said.trim().slice(0, 120)}`);
          await page.close();
        }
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
