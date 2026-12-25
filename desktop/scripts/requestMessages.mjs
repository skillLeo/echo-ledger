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
//   table, table-narrow, table-narrow-wide  a message with a table of six columns and one of twelve months
//             ("&widetable=1"), at 1280 and at the window's narrowest, 720, where the second scrolls inside the card:
//             measured against the card (tableProblems below), and the script fails when anything is wrong. Drawn by
//             each system's own engine: WebKit for macOS, Chromium for Windows;
//   project   a project's Submissions tab (Acme Holdings), what came through its own request links.
// Each picture is docs/design/screens/desktop/request-messages/<platform>-<lang>-<theme>-<shot>.png.
//   node scripts/requestMessages.mjs [macos | windows] [long] [table]      one platform; only those pictures
import { createServer } from "vite";
import { chromium, webkit } from "playwright";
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
let mac;
await mkdir(out, { recursive: true });
const words = (en, ur) => new RegExp(`^(${en}|${ur})$`);
let count = 0;
const platforms = ["macos", "windows"].filter((name, _i, all) => !all.some((p) => process.argv.includes(p)) || process.argv.includes(name));
const only = process.argv.slice(2).filter((arg) => arg !== "macos" && arg !== "windows");
const wanted = (part) => only.length === 0 || only.includes(part);
const problems = [];

async function shared(platform, lang, theme, more = "", engine = browser) {
  const page = await engine.newPage({ viewport: { width: 1280, height: 860 }, reducedMotion: "reduce" });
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
/** What is wrong with a card whose message has tables, measured in the page: nothing of the message past the card's
 * edges, a table's own words reached by scrolling that table alone, each column at least as wide as its longest word.
 * Also each table's size and whether it scrolls. */
const tableProblems = (card) => {
  const wrong = [];
  const box = card.getBoundingClientRect();
  const tables = [...card.querySelectorAll(".el-message table")];
  const inside = (r, of) => r.left >= of.left - 0.5 && r.right <= of.right + 0.5;
  const insideCard = () => {
    for (const el of card.querySelectorAll("*")) {
      if (tables.some((table) => el !== table && table.contains(el))) continue;
      const r = el.getBoundingClientRect();
      if (r.width && !inside(r, box)) wrong.push(`${el.tagName}.${el.className} sticks out of the card: ${r.left}-${r.right} in ${box.left}-${box.right}`);
    }
    if (card.scrollWidth > card.clientWidth) wrong.push(`the card scrolls sideways: ${card.scrollWidth} in ${card.clientWidth}`);
  };
  insideCard();
  const sizes = tables.map((table) => {
    if (table.scrollHeight > table.clientHeight + 1) wrong.push(`a table scrolls up and down: ${table.scrollHeight} in ${table.clientHeight}`);
    for (const cell of table.querySelectorAll("th, td")) {
      const style = getComputedStyle(cell);
      const room = cell.getBoundingClientRect().width - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
      const texts = document.createTreeWalker(cell, NodeFilter.SHOW_TEXT);
      while (texts.nextNode()) {
        for (const word of texts.currentNode.data.matchAll(/\S+/g)) {
          const range = document.createRange();
          range.setStart(texts.currentNode, word.index);
          range.setEnd(texts.currentNode, word.index + word[0].length);
          const lines = new Set([...range.getClientRects()].filter((r) => r.width).map((r) => Math.round(r.top)));
          const { width } = range.getBoundingClientRect();
          if (lines.size !== 1 || width > room + 0.5) wrong.push(`"${word[0]}" (${width}) is broken or wider than its cell (${room})`);
        }
      }
    }
    // Scrolled to its end, the last column is whole inside the table, and the card is as it was.
    const { direction } = getComputedStyle(table);
    table.scrollLeft = (direction === "rtl" ? -1 : 1) * table.scrollWidth;
    const last = table.querySelector("tr").lastElementChild.getBoundingClientRect();
    if (!inside(last, table.getBoundingClientRect())) wrong.push(`the last column can't be reached: ${last.left}-${last.right}`);
    insideCard();
    table.scrollLeft = 0;
    const columns = table.querySelector("tr").children.length;
    return { columns, scrolls: table.scrollWidth > table.clientWidth, said: `${columns} columns ${direction}, ${table.scrollWidth} in ${table.clientWidth}` };
  });
  return { wrong, sizes, card: box.width };
};

try {
  for (const platform of platforms) {
    for (const lang of ["en", "ur"]) {
      for (const theme of ["light", "dark"]) {
        const name = `${platform}-${lang}-${theme}`;
        let page;
        if (wanted("long")) {
          page = await shared(platform, lang, theme, "&longmessage=1");
          await page.getByRole("tab", { name: /Submissions|موصول پیغامات/ }).click();
          const long = page.locator(".el-submission").first();
          const more = long.getByRole("button", { name: words("Show more", "مزید دکھائیں") });
          await more.scrollIntoViewIfNeeded();
          await shot(page, `${name}-long-cut`);
          await more.click();
          await more.waitFor({ state: "detached" });
          await shot(page, `${name}-long-whole`);
          await page.close();
        }
        if (wanted("table")) {
          page = await shared(platform, lang, theme, "&widetable=1", platform === "macos" ? (mac ??= await webkit.launch()) : browser);
          await page.getByRole("tab", { name: /Submissions|موصول پیغامات/ }).click();
          const card = page.locator(".el-submission").first();
          for (const [size, viewport] of [["table", { width: 1280, height: 860 }], ["table-narrow", { width: 720, height: 560 }]]) {
            await page.setViewportSize(viewport);
            await page.waitForTimeout(400);
            const { wrong, sizes, card: width } = await card.evaluate(tableProblems);
            if (size === "table-narrow" && !sizes[1].scrolls) wrong.push("the months fit here, so nothing shows that a table scrolls");
            console.log(`${name}-${size}: card ${width}; ${sizes.map((table) => table.said).join("; ")}; ${wrong.length ? `WRONG\n  ${wrong.join("\n  ")}` : "nothing wrong"}`);
            problems.push(...wrong);
            await card.locator(".el-message table").first().scrollIntoViewIfNeeded();
            await shot(page, `${name}-${size}`);
            if (size !== "table-narrow") continue;
            await card.locator(".el-message > p").last().scrollIntoViewIfNeeded();
            await shot(page, `${name}-table-narrow-wide`);
          }
          await page.close();
        }
        if (only.length) continue;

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
  await mac?.close();
  await server.close();
}
console.log(`${count} pictures in ${out}`);
if (problems.length) {
  console.error(`${problems.length} problems with the tables`);
  process.exitCode = 1;
}
