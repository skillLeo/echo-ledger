// The Live Assist card while the server holds a start back (CA-A9), before any session exists: "Starting…" with Stop
// (the menus' word: Stop Call Assistant, or Stop Live Assist without ca_names), no Help me now or modes (nothing runs
// yet); card v2 has that one way out, the card before it Hide too; then the same card when another session turns out to
// be running ("End it and start this one"), card v2's × at the end of that banner (no empty band above it). English and Urdu (right to left), light and dark, card v2 and the card before it, into
// docs/design/screens/desktop/assist-starting/<card>-<lang>-<theme>-<view>.png. The run fails when the starting card
// shows anything to press but its way out, or the question's button is missing.
//   node scripts/assistStarting.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { readFileSync } from "node:fs";
import { FLAGS } from "../src/v2/gallery/cases.mjs";
import { followCard } from "./followCard.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "assist-starting");
const UR = JSON.parse(readFileSync(join(desktop, "src", "i18n", "ur.json"), "utf8"));
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5266, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
try {
  for (const cardName of ["v2", "v1"]) {
    for (const lang of ["en", "ur"]) {
      const say = (words) => (lang === "ur" ? UR[words] ?? words : words);
      for (const theme of ["light", "dark"]) {
        for (const view of ["starting", "question"]) {
          const name = `${cardName}-${lang}-${theme}-${view}`;
          const page = await browser.newPage({ viewport: { width: 560, height: 440 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
          const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
          const flags = `${FLAGS}${cardName === "v2" ? ",ca_card_v2,ca_names" : ""}${urdu}`;
          await page.goto(`${base}scripts/screens/index.html?screen=controls-assist-starting&theme=${theme}&uiflags=${flags}${view === "question" ? "&then=active" : ""}`);
          const card = page.locator("[data-testid=assist-card]").first();
          await card.waitFor({ timeout: 60_000 });
          await page.evaluate(() => document.fonts.ready);
          if (view === "question") await card.getByRole("button", { name: say("End it and start this one") }).waitFor({ timeout: 10_000 }).catch(() => {});
          await page.waitForTimeout(400);
          // Card v2's window follows the card (overlay/follow.rs).
          if (cardName === "v2") await followCard(page, 560, 440);
          const buttons = await card.getByRole("button").evaluateAll((all) => all.map((b) => b.getAttribute("aria-label") ?? b.textContent?.trim()));
          if (view === "starting") {
            if (!(await card.getByText(say("Starting…")).count())) problems.push(`${name}: no Starting…`);
            const stop = say(cardName === "v2" ? "Stop Call Assistant" : "Stop Live Assist");
            const expected = cardName === "v2" ? [stop] : [stop, say("Hide the card")];
            if (JSON.stringify(buttons) !== JSON.stringify(expected)) problems.push(`${name}: buttons ${JSON.stringify(buttons)}`);
          } else {
            if (!buttons.includes(say("End it and start this one"))) problems.push(`${name}: no End it and start this one in ${JSON.stringify(buttons)}`);
            if (await card.getByText(say("Starting…")).count()) problems.push(`${name}: still says Starting…`);
            if (cardName === "v2" && !(await card.getByRole("alert").getByRole("button", { name: say("Hide the card") }).count())) problems.push(`${name}: × not in the banner`);
          }
          await page.screenshot({ path: join(out, `${name}.png`) });
          console.log(`${name}: ${buttons.join(" · ")}`);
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
