// R3 (contract 2.0.0-cc, flag request_messages): a request link's message page in the new design. On a Mac and on
// Windows, in English and Urdu ("&applang=ur"), light and dark, three pictures each:
//   sheet     the Request files sheet scrolled to its Message page (Message limit, Voice-note limit, Name required,
//             Email required), See your request links still in the footer;
//   links     Shared › By me › Request links: each link's submissions and what its page asks;
//   settings  Message settings… on a link, at the link's own values.
//   submissions  Shared › Submissions (the Library's Submissions row current): what came with no project, each with its
//             message drawn from the server's cleaned HTML, its voice notes and its files (one in Trash, one moved);
//   long-cut  a message too long for the list ("&longmessage=1"): its first words and Show more;
//   long-whole  the same card once Show more was pressed;
//   project   a project's Submissions tab (Acme Holdings), what came through its own request links.
// Each picture is docs/design/screens/desktop/request-messages/<platform>-<lang>-<theme>-<shot>.png.
//   node scripts/requestMessages.mjs [long]      with "long", only the two pictures of a long message
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "request-messages");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5274, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const words = (en, ur) => new RegExp(`^(${en}|${ur})$`);
let count = 0;
const onlyLong = process.argv.includes("long");

async function shared(platform, lang, theme, more = "") {
  const page = await browser.newPage({ viewport: { width: 1280, height: 860 }, reducedMotion: "reduce" });
  page.setDefaultTimeout(120_000);
  // Menus and key hints follow navigator.platform, which is this Mac's unless it says otherwise.
  await page.addInitScript((p) => Object.defineProperty(Navigator.prototype, "platform", { get: () => p, configurable: true }), platform === "macos" ? "MacIntel" : "Win32");
  const where = `${platform === "windows" ? "&platform=windows" : "&platform=macos&lights=1"}&theme=${theme}`;
  await page.goto(`${base}scripts/screens/index.html?screen=library&uiflags=${FLAGS},${LAUNCH_FLAGS},v21_urdu,request_messages${where}&applang=${lang}${more}`);
  await page.locator('nav[data-nav="main"]').waitFor();
  await page.waitForTimeout(1200);
  await page.getByRole("button", { name: words("Shared", "شیئر شدہ") }).first().click();
  await page.locator("[data-v2=shared]").waitFor();
  await page.waitForTimeout(400);
  return page;
}
async function shot(page, name) {
  await page.mouse.move(0, 0);
  await page.waitForTimeout(400);
  await page.screenshot({ path: join(out, `${name}.png`) });
  count += 1;
}

try {
  for (const platform of ["macos", "windows"]) {
    for (const lang of ["en", "ur"]) {
      for (const theme of ["light", "dark"]) {
        const name = `${platform}-${lang}-${theme}`;
        let page = await shared(platform, lang, theme, "&longmessage=1");
        await page.getByRole("tab", { name: /Submissions|موصول پیغامات/ }).click();
        const long = page.locator(".el-submission").first();
        const more = long.getByRole("button", { name: words("Show more", "مزید دکھائیں") });
        await more.scrollIntoViewIfNeeded();
        await shot(page, `${name}-long-cut`);
        await more.click();
        await more.waitFor({ state: "detached" });
        await shot(page, `${name}-long-whole`);
        await page.close();
        if (onlyLong) continue;

        page = await shared(platform, lang, theme);
        await page.getByRole("button", { name: words("New request link", "نیا درخواست کا لنک") }).click();
        const sheet = page.locator(".el-sheet").first();
        await sheet.waitFor();
        const group = sheet.getByRole("region", { name: words("Message page", "پیغام کا صفحہ") });
        await group.scrollIntoViewIfNeeded();
        await shot(page, `${name}-sheet`);
        await page.close();

        page = await shared(platform, lang, theme);
        // The tab's name is isolated pieces in Urdu (FSI … PDI · its count), so no ^ here.
        await page.getByRole("tab", { name: /By me|میری طرف سے/ }).click();
        const links = page.getByRole("list", { name: words("Request links", "درخواست کے لنکس") });
        await links.scrollIntoViewIfNeeded();
        await shot(page, `${name}-links`);
        await links.getByRole("button", { name: lang === "ur" ? /Send me your voice notes.*کے مزید اختیارات/ : "More for Send me your voice notes" }).click();
        await page.getByRole("menuitem", { name: words("Message settings…", "پیغام کی ترتیبات…") }).click();
        await page.getByRole("dialog", { name: words("Message settings", "پیغام کی ترتیبات") }).waitFor();
        await shot(page, `${name}-settings`);
        await page.close();

        page = await shared(platform, lang, theme);
        await page.getByRole("tab", { name: /Submissions|موصول پیغامات/ }).click();
        await page.locator(".el-submission").first().waitFor();
        await shot(page, `${name}-submissions`);
        await page.close();

        page = await browser.newPage({ viewport: { width: 1280, height: 860 }, reducedMotion: "reduce" });
        page.setDefaultTimeout(120_000);
        await page.addInitScript((p) => Object.defineProperty(Navigator.prototype, "platform", { get: () => p, configurable: true }), platform === "macos" ? "MacIntel" : "Win32");
        await page.goto(`${base}scripts/screens/index.html?screen=projects&uiflags=${FLAGS},${LAUNCH_FLAGS},v21_urdu,request_messages${platform === "windows" ? "&platform=windows" : "&platform=macos&lights=1"}&theme=${theme}&applang=${lang}`);
        await page.locator('nav[data-nav="main"]').waitFor();
        await page.waitForTimeout(1200);
        await page.getByTestId("nav-panel").getByRole("button", { name: "Acme Holdings", exact: true }).click();
        await page.getByRole("tab", { name: /Submissions|موصول پیغامات/ }).click();
        await page.locator(".el-submission").first().waitFor();
        await shot(page, `${name}-project`);
        await page.close();
      }
    }
  }
} finally {
  await browser.close();
  await server.close();
}
console.log(`${count} pictures in ${out}`);
