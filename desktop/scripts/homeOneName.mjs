// REC-04 follow-ups: Home has one name. In the screens fixture, saved under
// docs/design/screens/desktop/home-one-name/:
//   home-<lang>-<theme>.png        Home's heading (ہوم in Urdu), the page Record's menu and ⌘K call Home
//   live-empty-<lang>-<theme>.png  the sidebar shell's Live before its page: "…start them from Home or the tray."
// The run fails when a heading or the sentence says other words, or "Record page" shows anywhere.
//   node scripts/homeOneName.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.HOME_ONE_NAME_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "home-one-name");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5246, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
const strip = (s) => (s ?? "").replace(/[⁦-⁩‎‏]/g, "").replace(/\s+/g, " ").trim();

const WORDS = {
  en: { home: "Home", live: "Live", sentence: "Until then, start them from Home or the tray." },
  ur: { home: "ہوم", live: "لائیو", sentence: "ہوم یا ٹرے سے شروع کریں۔" },
};

const open = async (lang, theme, screen, flags) => {
  const page = await browser.newPage({ viewport: { width: 1280, height: 800 }, colorScheme: theme, reducedMotion: "reduce" });
  page.setDefaultTimeout(120_000);
  const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
  await page.goto(`${base}scripts/screens/index.html?screen=${screen}&theme=${theme}&uiflags=${flags}${urdu}&platform=windows`);
  return page;
};
const settle = async (page) => {
  await page.mouse.move(900, 700);
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(400);
};
const noRecordPage = async (page, name) => {
  const text = await page.evaluate(() => document.body.innerText);
  if (/Record page|ریکارڈ کا صفحہ/.test(text)) problems.push(`${name}: says Record page`);
};

for (const [lang, theme] of [["en", "light"], ["ur", "light"], ["ur", "dark"]]) {
  const words = WORDS[lang];
  // Home: the new look's Record page, its heading Home.
  let page = await open(lang, theme, "record", "ui_v2.shell,ui_v2.home");
  const heading = page.getByRole("heading", { level: 1, name: words.home, exact: true });
  await heading.waitFor();
  await settle(page);
  await noRecordPage(page, `home-${lang}-${theme}`);
  console.log(`home-${lang}-${theme}: "${strip(await heading.textContent())}"`);
  await page.screenshot({ path: join(out, `home-${lang}-${theme}.png`) });
  await page.close();

  // Live in the sidebar shell before its page: the empty state's sentence names Home.
  page = await open(lang, theme, "library", "ui_v2.shell");
  await page.getByRole("button", { name: words.live, exact: true }).first().click();
  const empty = page.locator(".el-empty").filter({ hasText: words.sentence });
  try {
    await empty.waitFor({ timeout: 60_000 });
  } catch {
    problems.push(`live-empty-${lang}-${theme}: no empty state that says "${words.sentence}"`);
  }
  await settle(page);
  await noRecordPage(page, `live-empty-${lang}-${theme}`);
  console.log(`live-empty-${lang}-${theme}: "${strip(await page.locator(".el-empty").first().textContent().catch(() => ""))}"`);
  await page.screenshot({ path: join(out, `live-empty-${lang}-${theme}.png`) });
  await page.close();
}

await browser.close();
await server.close();
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
