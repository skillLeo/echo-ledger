// V23-23: the practice card in its own window (560 x 440): how they should ask (levels), the question with Explain in
// Urdu and the hint's key words open (question), listening with its time and the line that a pause is fine
// (listening), Good and Try with the pace and one English fix, the better answer open (feedback), and Practice done
// (end), and stopped part-way with this month's Practice time used up (stopped); English and Urdu (right to left),
// light and dark, into the folder given (default
// docs/design/screens/desktop/practice/<name>.png). The run fails when a state's words or buttons are missing, or a
// number score shows anywhere.
//   node scripts/practiceCard.mjs [out-dir]       (ONLY=stopped,end takes those states)
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { readFileSync } from "node:fs";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2] ? resolve(process.argv[2]) : join(desktop, "..", "docs", "design", "screens", "desktop", "practice");
const UR = JSON.parse(readFileSync(join(desktop, "src", "i18n", "ur.json"), "utf8"));
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const say = (lang, english) => (lang === "ur" ? UR[english] : english);

// What each state must show (its words) and offer (its buttons), and what it presses first.
const STATES = {
  levels: { words: ["How should they ask?", "Gentle", "Real", "Tough"], buttons: ["Start practice"] },
  question: { words: ["The interviewer asks:", "Words to use"], buttons: ["Repeat", "Explain in Urdu", "Show more", "Say it in Urdu first", "I'm done"], press: ["Explain in Urdu", "Show a hint"] },
  listening: { words: ["Listening. Answer when you're ready.", "It's fine to pause. You can say “Let me think for a second.”"], buttons: ["Show a hint", "I'm done"], wait: 3_400 },
  feedback: { words: ["Good:", "Try:", "Pace: calm", "English:", "A better answer"], buttons: ["Try again", "Next question", "Hide the better answer"], press: ["Show a better answer"] },
  end: { words: ["Practice done", "What went well", "Practice these again"], buttons: ["Practice these :count again", "Start the call", "Close"] },
  stopped: { words: ["Practice stopped", "This month's Practice time is used up. It starts again next month.", "What went well"], buttons: ["Start the call", "Close"], absent: ["Practice again", "Practice these :count again"] },
};
const ONLY = process.env.ONLY ? process.env.ONLY.split(",") : null;

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5269, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      for (const [state, want] of Object.entries(STATES)) {
        if (ONLY && !ONLY.includes(state)) continue;
        const name = `practice-${lang}-${theme}-${state}`;
        const page = await browser.newPage({ viewport: { width: 560, height: 440 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
        await page.goto(`${base}scripts/screens/index.html?screen=controls-practice-card&state=${state}&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}`);
        const card = page.locator("[data-testid=practice-card]").first();
        await card.waitFor({ timeout: 60_000 });
        await page.waitForSelector(state === "levels" ? "[data-testid=practice-levels]" : state === "end" || state === "stopped" ? "[data-testid=practice-done]" : state === "feedback" ? "[data-testid=practice-feedback]" : "[data-testid=practice-question]", { timeout: 30_000 });
        for (const button of want.press ?? []) await card.getByRole("button", { name: say(lang, button) }).click();
        // The pointer off the card: a button pressed in place (Show a hint becomes Show more) is not drawn hovered.
        await page.mouse.move(0, 0);
        await page.evaluate(() => document.fonts.ready);
        await page.waitForTimeout(want.wait ?? 400);
        const text = (await card.innerText()).replace(/[\u2066-\u2069]/g, "");
        for (const words of want.words) if (!text.includes(say(lang, words).replace(/[\u2066-\u2069]/g, ""))) problems.push(`${name}: "${words}" missing in ${JSON.stringify(text)}`);
        // The buttons' words, without the isolates round their numbers.
        const named = (await card.getByRole("button").allInnerTexts()).map((b) => b.replace(/[\u2066-\u2069]/g, "").trim());
        for (const button of want.buttons) {
          if (!named.includes(say(lang, button).replace(":count", "2"))) problems.push(`${name}: ${button} missing in ${JSON.stringify(named)}`);
        }
        for (const button of want.absent ?? []) {
          if (named.some((b) => b.startsWith(say(lang, button).replace(":count", "").trim()))) problems.push(`${name}: ${button} shows`);
        }
        if (/score|points|\d+\s*\/\s*10|\d+\s*%/i.test(text)) problems.push(`${name}: a number score shows`);
        await page.screenshot({ path: join(out, `${name}.png`) });
        console.log(`${name}: ${text.replace(/\s+/g, " ").trim()}`);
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
