// V23-08: a practice on the card, in its own window (560 x 440): the question to answer now ("Your turn · Question 2 of
// 8", the question, its hint, Next question) and Practice done (Practice again, Close); card v2 and the card before it,
// English and Urdu (right to left), light and dark, into the folder given (default
// docs/design/screens/desktop/assist-practice/<name>.png). The run fails when a state's words or buttons are missing.
//   node scripts/assistPractice.mjs [out-dir]
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { readFileSync } from "node:fs";
import { FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2] ? resolve(process.argv[2]) : join(desktop, "..", "docs", "design", "screens", "desktop", "assist-practice");
const UR = JSON.parse(readFileSync(join(desktop, "src", "i18n", "ur.json"), "utf8"));
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const say = (lang, english) => (lang === "ur" ? UR[english] : english);

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5268, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
try {
  for (const card of ["v2", "v1"]) {
    for (const lang of ["en", "ur"]) {
      for (const theme of ["light", "dark"]) {
        for (const state of ["question", "done"]) {
          const name = `practice-${card}-${lang}-${theme}-${state}`;
          const page = await browser.newPage({ viewport: { width: 560, height: 440 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
          const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
          const flags = `${FLAGS},ca_names${card === "v2" ? ",ca_card_v2" : ""}`;
          await page.goto(`${base}scripts/screens/index.html?screen=controls-assist-practice&theme=${theme}&uiflags=${flags}${urdu}${state === "done" ? "&done=1" : ""}`);
          const area = page.locator(`[data-testid=practice-${state}]`).first();
          await area.waitFor({ timeout: 60_000 });
          await page.evaluate(() => document.fonts.ready);
          await page.waitForTimeout(400);
          const text = (await area.innerText()).replace(/[\u2066-\u2069]/g, "");
          const buttons = state === "question" ? ["Next question"] : ["Practice again", "Close"];
          for (const button of buttons) {
            if (!(await area.getByRole("button", { name: say(lang, button) }).count())) problems.push(`${name}: ${button} missing`);
          }
          const words = state === "question" ? say(lang, "Your turn · Question :index of :total").replace(":index", "2").replace(":total", "8") : say(lang, "Practice done");
          if (!text.includes(words)) problems.push(`${name}: "${words}" missing in ${JSON.stringify(text)}`);
          await page.screenshot({ path: join(out, `${name}.png`) });
          console.log(`${name}: ${text.replace(/\s+/g, " ").trim()}`);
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
