// The core's two notices that name the assistant (V23-34), with the launch's names (ca_names on): "practice already running"
// (live::active_message), as the main window's notice says it when Get help on this call is refused on the Assistant
// page (Coach without the flag), and screen help's "reconnecting" (screen_help::RECONNECTING) on the card. Each is
// written with the new name and said through words::named, then in the window's language (words::tr, the window's
// t()). The old name is the flag's hidden fallback, without pictures. English and Urdu (right to left), light and dark,
// window-only, into docs/design/screens/desktop/core-names/<notice>-on-<lang>-<theme>.png. The run fails when a picture
// shows the old name, or not the new one, or (in Urdu) the English name.
//   node scripts/coreNameNotices.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { readFileSync } from "node:fs";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "core-names");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const UR = JSON.parse(readFileSync(join(desktop, "src", "i18n", "ur.json"), "utf8"));
const say = (lang, words) => (lang === "ur" ? UR[words] ?? words : words);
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
    // The launch's names (LAUNCH_FLAGS has ca_names): the old name is a hidden fallback, without pictures.
    for (const names of ["on"]) {
      for (const lang of ["en", "ur"]) {
        for (const theme of ["light", "dark"]) {
          const name = `${notice}-${names}-${lang}-${theme}`;
          let text = "";
          let said = "";
          let page;
          if (notice === "practice-running") {
            // The main window on a Mac while a Zoom call records: the Assistant page's Get help on this call, refused.
            page = await browser.newPage({ viewport: { width: 1120, height: 720 }, colorScheme: theme, reducedMotion: "reduce" });
            await page.addInitScript(() => Object.defineProperty(Navigator.prototype, "platform", { get: () => "MacIntel", configurable: true }));
            const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
            await page.goto(`${base}scripts/screens/index.html?screen=library&rec=1&assiststart=practice&theme=${theme}&platform=macos&lights=1&computer=macos&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}`);
            const rail = page.locator('nav[data-nav="main"]');
            await rail.waitFor({ timeout: 60_000 });
            await page.waitForTimeout(2000);
            await rail.locator('[data-place="coach"]').first().click();
            const help = page.getByRole("button", { name: say(lang, "Get help on this call") });
            await help.waitFor({ timeout: 20_000 });
            await help.click();
            const toast = page.locator(".el-toast__message").first();
            await toast.waitFor({ timeout: 10_000 });
            await page.evaluate(() => document.fonts.ready);
            await page.mouse.move(0, 0);
            await page.waitForTimeout(500);
            said = (await toast.textContent()) ?? "";
            // The whole window too, but the 30-day line that says the old name on purpose.
            const notice30 = "Live Assist is now Call Assistant. It works the same.";
            text = (await page.locator("body").innerText()).replace(notice30, "").replace(say("ur", notice30), "");
          } else {
            page = await browser.newPage({ viewport: { width: 560, height: 560 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
            await page.goto(`${base}scripts/screens/screenHelp.html?scene=reconnecting&theme=${theme}&lang=${lang}&names=${names}`);
            const card = page.locator("[data-testid=assist-card]").first();
            await card.waitFor({ timeout: 60_000 });
            await page.evaluate(() => document.fonts.ready);
            await page.waitForTimeout(600);
            text = (await card.textContent()) ?? "";
            said = (await card.getByRole("status").allTextContents()).join(" ");
          }
          if (text.includes(OLD.en) || text.includes(OLD.ur)) problems.push(`${name}: the old name: ${said}`);
          if (!said.includes(NEW[lang])) problems.push(`${name}: not "${NEW[lang]}": ${said}`);
          // An Urdu window says the name in Urdu everywhere, the card's lines around the notice too.
          if (lang === "ur" && text.includes(NEW.en)) problems.push(`${name}: the English name in Urdu: ${text.slice(0, 200)}`);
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
