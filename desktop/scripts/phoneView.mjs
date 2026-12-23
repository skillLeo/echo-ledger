// V23-33: Show on my phone (ca_phone_view). Card v2 in its own window (560 wide, following the card up to 440, as
// overlay/follow.rs does): ⋯ open with Show on my phone (and with it on: its tick), the line while the phone is still
// to open, and while it follows the call; Settings › Call Assistant's Let my phone press Help me now. English and Urdu
// (right to left), light and dark, into docs/design/screens/desktop/phone-view/. The run fails when the item or a line
// is missing, the row of chips leaves the card's foot for the line, an Urdu line has Latin letters (the app's name
// aside), or ⋯ is not whole in the window or scrolls inside.
//   node scripts/phoneView.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { readFileSync } from "node:fs";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";
import { followCard, menuWhole } from "./followCard.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "phone-view");
const UR = JSON.parse(readFileSync(join(desktop, "src", "i18n", "ur.json"), "utf8"));
const say = (lang, en) => (lang === "ur" ? UR[en] : en);
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5266, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
const latin = (text) => /[A-Za-z]/.test(text.replace(/EchoLedger/g, "").replace(/[\u2066-\u2069]/g, ""));
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      const rows = {};
      for (const view of ["menu", "menu-on", "offered", "on"]) {
        const name = `card-${lang}-${theme}-${view}`;
        const page = await browser.newPage({ viewport: { width: 560, height: 440 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
        const phone = view === "menu" ? "takes" : view === "menu-on" ? "on" : view;
        await page.goto(`${base}scripts/screens/index.html?screen=controls-assist-v2&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS},ca_phone_view${urdu}&phone=${phone}`);
        const card = page.locator("[data-testid=assist-card]").first();
        await card.waitFor({ timeout: 60_000 });
        await page.locator("mark.el-assist__key").first().waitFor({ timeout: 10_000 });
        await page.evaluate(() => document.fonts.ready);
        if (view.startsWith("menu")) {
          await page.locator(".el-assist__bar button").first().click();
          const item = page.locator("[data-testid=assist-phone-menu]");
          await item.waitFor({ timeout: 10_000 });
          const words = (await item.innerText()).trim();
          if (words !== say(lang, "Show on my phone")) problems.push(`${name}: the item says ${JSON.stringify(words)}`);
          const checked = await item.getAttribute("aria-checked");
          if (checked !== String(view === "menu-on")) problems.push(`${name}: aria-checked is ${checked}`);
          if ((await item.locator(".el-assist__tick svg").count()) !== (view === "menu-on" ? 1 : 0)) problems.push(`${name}: the tick doesn't follow the state`);
          // The item never has the keyboard's ring in the picture: the pointer opened ⋯.
          await page.evaluate(() => document.activeElement instanceof HTMLElement && document.activeElement.blur());
        } else {
          const line = page.locator("[data-testid=assist-phone]");
          await line.waitFor({ timeout: 10_000 });
          const words = (await line.innerText()).trim();
          const want = say(lang, view === "on" ? "Showing on your phone" : "Open EchoLedger on your phone");
          if (words !== want) problems.push(`${name}: the line says ${JSON.stringify(words)}`);
          if (lang === "ur" && latin(words)) problems.push(`${name}: Latin letters in ${JSON.stringify(words)}`);
        }
        await followCard(page, 560, 440);
        await page.mouse.move(0, 0);
        await page.waitForTimeout(400);
        // ⋯ with Show on my phone in it: whole in the window, nothing scrolled inside it.
        if (view.startsWith("menu")) {
          const cut = await menuWhole(page);
          if (cut) problems.push(`${name}: ${cut}`);
        }
        // The row's room under it to the card's end (the window follows the card, so the line makes both taller).
        const row = await page.locator(".el-assist__chips").boundingBox();
        const whole = await card.boundingBox();
        rows[view] = row && whole ? whole.y + whole.height - (row.y + row.height) : null;
        await page.screenshot({ path: join(out, `${name}.png`) });
        console.log(name);
        await page.close();
      }
      // The chips and Help me now stay at the card's foot, line or no line.
      const at = Object.values(rows).map((r) => `${Math.round(r ?? -1)}`);
      if (new Set(at).size !== 1) problems.push(`${lang}-${theme}: the row leaves the card's foot (${at.join(", ")})`);
    }
  }
  // Settings › Call Assistant, Show on my phone's group.
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      const name = `settings-${lang}-${theme}`;
      const page = await browser.newPage({ viewport: { width: 1280, height: 900 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
      page.setDefaultTimeout(120_000);
      const urdu = lang === "ur" ? ",v21_urdu&applang=ur" : "";
      await page.goto(`${base}scripts/screens/index.html?screen=settings&plan=pro&platform=macos&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS},ca_screen_help,ca_phone_view${urdu}`);
      await page.locator('[data-v2="settings"], [data-v2="settings-group"]').first().waitFor();
      if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
      // The rail's Settings, then Tools & overlays (the launch's name), which holds Call Assistant.
      const groups = page.locator(".el-panel .el-nav-list .el-nav-item--row");
      if (!(await groups.count())) await page.locator('.el-rail__item[data-place="settings"]').first().click();
      await groups.filter({ hasText: say(lang, "Tools & overlays") }).first().click();
      const row = page.locator('[data-setting="assistant.phone_actions"]').first();
      await row.waitFor();
      await page.evaluate(() => document.querySelector('[data-setting="assistant.phone_actions"]')?.scrollIntoView({ block: "center" }));
      await page.mouse.move(0, 0);
      await page.waitForTimeout(600);
      const text = await row.innerText();
      if (!text.includes(say(lang, "Let my phone press Help me now"))) problems.push(`${name}: the row says ${JSON.stringify(text)}`);
      if (lang === "ur" && latin(text)) problems.push(`${name}: Latin letters in ${JSON.stringify(text)}`);
      const on = await row.locator('[role="switch"]').getAttribute("aria-checked");
      if (on !== "true") problems.push(`${name}: the switch is ${on}, not on by default`);
      // Screen help's group and the phone's, with their footnotes: the page this change is about.
      await page.locator('[data-testid="assistant-settings"]').first().screenshot({ path: join(out, `${name}.png`) });
      const dir = await page.evaluate(() => `${document.documentElement.lang || "-"}/${document.documentElement.dir || "-"}`);
      if (lang === "ur" && dir !== "ur/rtl") problems.push(`${name}: ${dir}`);
      console.log(name);
      await page.close();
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
