// V23-08: a practice on the card, in its own window (560 x 440): the question to answer now ("Your turn · Question 2 of
// 8" with Next question at its end, the question, its hint held back until the person has answered), the same once they
// have ("answered": the hint shows), Practice done (Practice again, Close), stopped with this month's Practice time used
// up (Close only) and parked after the server ended it (Practice again, Close), each end with a short log (what went
// well, the pace); card v2 and the card before it,
// English and Urdu (right to left), light and dark, into the folder given (default
// docs/design/screens/desktop/assist-practice/<name>.png). The run fails when a state's words or buttons are missing.
//   node scripts/assistPractice.mjs [out-dir]        (CARDS=v2 takes card v2's alone; ONLY=budget,parked takes those states)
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
  // CARDS=v2 takes card v2's alone.
  for (const card of process.env.CARDS ? process.env.CARDS.split(",") : ["v2", "v1"]) {
    for (const lang of ["en", "ur"]) {
      for (const theme of ["light", "dark"]) {
        for (const state of ["question", "answered", "done", "budget", "parked"]) {
          if (process.env.ONLY && !process.env.ONLY.split(",").includes(state)) continue;
          const ended = state === "done" || state === "budget" || state === "parked";
          const name = `practice-${card}-${lang}-${theme}-${state}`;
          const page = await browser.newPage({ viewport: { width: 560, height: 440 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
          const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
          const flags = `${FLAGS},ca_names${card === "v2" ? ",ca_card_v2" : ""}`;
          await page.goto(`${base}scripts/screens/index.html?screen=controls-assist-practice&theme=${theme}&uiflags=${flags}${urdu}${state === "done" ? "&done=1" : state === "answered" ? "&answered=1" : state === "budget" || state === "parked" ? `&stopped=${state}` : ""}`);
          const area = page.locator(`[data-testid=practice-${ended ? "done" : "question"}]`).first();
          await area.waitFor({ timeout: 60_000 });
          await page.evaluate(() => document.fonts.ready);
          await page.waitForTimeout(400);
          const text = (await area.innerText()).replace(/[\u2066-\u2069]/g, "");
          const buttons = state === "budget" ? ["Close"] : ended ? ["Practice again", "Close"] : ["Next question"];
          // Card v2's end has its buttons at the card's foot, as the practice card's.
          const foot = card === "v2" && ended ? page.locator("[data-testid=practice-done-actions]").first() : area;
          for (const button of buttons) {
            if (!(await foot.getByRole("button", { name: say(lang, button) }).count())) problems.push(`${name}: ${button} missing`);
          }
          if (state === "budget" && (await foot.getByRole("button", { name: say(lang, "Practice again") }).count())) problems.push(`${name}: Practice again shows`);
          // An ended practice's short log: what went well and the pace show.
          const log = card === "v2" ? [say(lang, "What went well"), lang === "ur" ? "پُرسکون اور گرمجوش شروعات۔" : "A calm, warm start."] : [];
          const lines = {
            done: [say(lang, "Practice done"), ...log],
            budget: [say(lang, "Practice stopped"), say(lang, "This month's Practice time is used up. It starts again next month."), ...log],
            parked: [say(lang, "Practice stopped"), say(lang, "This practice has ended. You can start a new one."), ...log],
          }[state] ?? [say(lang, "Your turn · Question :index of :total").replace(":index", "2").replace(":total", "8")];
          for (const words of lines) if (!text.includes(words)) problems.push(`${name}: "${words}" missing in ${JSON.stringify(text)}`);
          // Before the person's answer the card holds the hint back and says why; after it, the hint shows.
          const hold = say(lang, "Answer out loud first. A suggestion shows after you've answered.");
          const cardText = (await page.locator("[data-testid=assist-card]").first().innerText()).replace(/[\u2066-\u2069]/g, "");
          if (state === "question" && !cardText.includes(hold)) problems.push(`${name}: the hold line is missing`);
          if (state === "answered" && cardText.includes(hold)) problems.push(`${name}: the hint is still held back`);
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
