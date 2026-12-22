// The free meter and Help's support rows, in the screens fixture with every v2 flag on: the profile card's meter on Free
// (52 of 120 free minutes left, Call Assistant's 12 of 15, Free's live allowance) and on Pro, Help › Contact support with WhatsApp support and
// Send feedback, and the Send feedback sheet with Problem chosen and a message, in English and Urdu, light and dark, at
// 1024 × 800. Each picture is docs/design/screens/desktop/meter-support/<scene>-<lang>-<theme>.png; the run fails when a
// scene's words aren't there or an Urdu window isn't right to left.
//   node scripts/meterSupport.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "meter-support");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5281, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

/** The words each scene opens with and must show, per language. */
const WORDS = {
  en: { help: "Help", contact: "Contact support", feedback: "Send feedback", problem: "Problem", free: "52 of 120 free minutes left", pro: "370 of 600 minutes left", nolimit: "Call Assistant: No time limit", whatsapp: "WhatsApp support",
    message: "The upload stopped at 90% on hotel Wi-Fi and didn't start again until I quit the app." },
  ur: { help: "مدد", contact: "سپورٹ سے رابطہ کریں", feedback: "رائے بھیجیں", problem: "مسئلہ", free: "مفت منٹ باقی ہیں", pro: "منٹ باقی ہیں", nolimit: "وقت کی کوئی حد نہیں", whatsapp: "واٹس ایپ سپورٹ",
    message: "ہوٹل کے وائی فائی پر اپ لوڈ 90% پر رک گیا اور ایپ بند کرنے تک دوبارہ شروع نہیں ہوا۔" },
};

const openHelp = async (page, w) => {
  await page.getByRole("button", { name: w.help, exact: true }).first().click();
  await page.getByRole("tab", { name: w.contact }).click();
  await page.getByRole("button", { name: w.feedback }).waitFor();
  await page.waitForTimeout(500);
};

const SCENES = {
  "card-free": { plan: "free", shoot: async (page, w) => {
    const card = page.locator(".el-profile").first();
    await card.getByText(w.free, { exact: false }).waitFor();
    return card;
  } },
  "card-pro": { plan: "pro", shoot: async (page, w) => {
    const card = page.locator(".el-profile").first();
    await card.getByText(w.pro, { exact: false }).first().waitFor();
    return card;
  } },
  // The super admin: the server sends Live Assist with no limit.
  "card-no-limit": { plan: "pro", query: "&assistnolimit=1", shoot: async (page, w) => {
    const card = page.locator(".el-profile").first();
    await card.getByText(w.nolimit, { exact: false }).waitFor();
    return card;
  } },
  "help-contact": { plan: "free", shoot: async (page, w) => {
    await openHelp(page, w);
    await page.getByRole("button", { name: w.whatsapp }).waitFor();
    return page.locator('[data-v2="help"]').first();
  } },
  "feedback-sheet": { plan: "free", shoot: async (page, w) => {
    await openHelp(page, w);
    await page.getByRole("button", { name: w.feedback }).click();
    const sheet = page.getByRole("dialog");
    await sheet.getByRole("button", { name: w.problem }).click();
    await sheet.getByRole("textbox").fill(w.message);
    await page.waitForTimeout(400);
    return null;
  } },
};

try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      for (const [scene, { plan, query = "", shoot }] of Object.entries(SCENES)) {
        const w = WORDS[lang];
        const page = await browser.newPage({ viewport: { width: 1024, height: 800 }, reducedMotion: "reduce" });
        page.setDefaultTimeout(120_000);
        const urdu = lang === "ur" ? `&uiflags=${FLAGS},${LAUNCH_FLAGS},v21_urdu&applang=ur` : `&uiflags=${FLAGS},${LAUNCH_FLAGS}`;
        await page.goto(`${base}scripts/screens/index.html?screen=settings&plan=${plan}&meter=1${query}&platform=macos&lights=1&theme=${theme}${urdu}`);
        await page.locator('[data-v2="settings"], [data-v2="settings-group"]').first().waitFor();
        if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
        await page.waitForTimeout(1000);
        const name = `${scene}-${lang}-${theme}`;
        try {
          const target = await shoot(page, w);
          await page.mouse.move(0, 0);
          if (target) await target.screenshot({ path: join(out, `${name}.png`) });
          else await page.screenshot({ path: join(out, `${name}.png`) });
          const dir = await page.evaluate(() => document.documentElement.dir || "ltr");
          if (lang === "ur" && dir !== "rtl") problems.push(`${name}: the window isn't right to left`);
          console.log(`${name}: ok (${dir})`);
        } catch (e) {
          problems.push(`${name}: ${e instanceof Error ? e.message.split("\n")[0] : e}`);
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
