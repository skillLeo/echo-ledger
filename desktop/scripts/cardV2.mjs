// CA-A2: the Call Assistant's card v2 (wireframe 7.3) in its own window (560 x 440): mid-call, with earlier answers
// folded, and with ⋯ open; English and Urdu (right to left), light and dark, into the folder given (default
// docs/design/screens/desktop/assist/<name>.png: the Call Assistant's card, card v2 with the launch's flags). The run fails when the row is not Shorter · More detail · Go deeper
// · Help me now, a bracket or "…" shows, a key word is bold, or ⋯ does not fit the window whole (smallest card up).
//   node scripts/cardV2.mjs [out-dir]
// CA_FLAGS_ON=1: with every Call Assistant flag on, into docs/design/screens/desktop/ca-flags-on/card.
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { readFileSync } from "node:fs";
import { CA_FLAGS, FLAGS, caFlags, caFlagsFolder } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2] ? resolve(process.argv[2]) : join(desktop, "..", "docs", "design", "screens", "desktop", caFlagsFolder("card") ?? "assist");
const UR = JSON.parse(readFileSync(join(desktop, "src", "i18n", "ur.json"), "utf8"));
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5265, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      for (const view of ["answer", "older", "menu"]) {
        const name = `card-${lang}-${theme}-${view}`;
        const page = await browser.newPage({ viewport: { width: 560, height: 440 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
        await page.goto(`${base}scripts/screens/index.html?screen=controls-assist-v2&theme=${theme}&uiflags=${FLAGS},${caFlags("ca_card_v2")}${urdu}${view === "older" ? "&older=1" : ""}`);
        const card = page.locator("[data-testid=assist-card]").first();
        await card.waitFor({ timeout: 60_000 });
        await page.locator("mark.el-assist__key").first().waitFor({ timeout: 10_000 });
        await page.evaluate(() => document.fonts.ready);
        if (view === "older") await page.locator(".el-assist__disclosure").click();
        if (view === "menu") await page.locator(".el-assist__bar button").first().click();
        await page.waitForTimeout(400);
        const want = lang === "ur" ? [UR["Shorter"], UR["More detail"], UR["Go deeper"], UR["Help me now"]] : ["Shorter", "More detail", "Go deeper", "Help me now"];
        const row = await page.locator(".el-assist__chips button").allTextContents();
        if (JSON.stringify(row) !== JSON.stringify(want)) problems.push(`${name}: the row is ${JSON.stringify(row)}`);
        const text = (await card.innerText()) ?? "";
        if (/[⟦⟧]/.test(text) || /…$/m.test(text.replace(/Listening…|Connecting to Live Assist…/g, ""))) problems.push(`${name}: a bracket or a cut line shows`);
        const bold = await page.locator("mark.el-assist__key").first().evaluate((el) => Number(getComputedStyle(el).fontWeight));
        if (bold >= 600) problems.push(`${name}: key words are bold (${bold})`);
        // The tint shows on the card, and its words read at 4.5:1 or more.
        const tint = await page.locator("mark.el-assist__key").first().evaluate((el) => {
          // rgb(…) in 0–255, or color(srgb …) in 0–1 (a color-mix's).
          const parse = (c) => (c.match(/[\d.]+/g) ?? []).slice(0, 3).map(Number).map((v) => (c.startsWith("color(") ? v * 255 : v));
          const lum = (c) => { const [r, g, b] = c.map((v) => { const x = v / 255; return x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4; }); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
          const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
          const card = el.closest(".el-assist");
          const bg = parse(getComputedStyle(el).backgroundColor), text = parse(getComputedStyle(el).color), under = parse(getComputedStyle(card).backgroundColor);
          return { text: ratio(text, bg), shows: ratio(bg, under) };
        });
        if (tint.text < 4.5 || tint.shows < 1.2) problems.push(`${name}: key word tint ${JSON.stringify(tint)}`);
        await page.screenshot({ path: join(out, `${name}.png`) });
        console.log(`${name}: ${row.join(" · ")}`);
        await page.close();
      }
    }
  }
  // ⋯ fits the card's window whole, with every item it can have (screen help on, Reset position) and the model and
  // minutes lines: from the smallest card (320 x 344, its picture card-<lang>-light-menu-smallest) to the one in the
  // pictures, in English and Urdu. Never a scroll.
  for (const lang of ["en", "ur"]) {
    for (const [width, height] of [[320, 344], [360, 400], [420, 360], [560, 440]]) {
      const name = `menu-fit-${lang}-${width}x${height}`;
      const page = await browser.newPage({ viewport: { width, height }, reducedMotion: "reduce", deviceScaleFactor: 2 });
      const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
      await page.goto(`${base}scripts/screens/index.html?screen=controls-assist-v2&theme=light&uiflags=${FLAGS},${CA_FLAGS}${urdu}`);
      await page.locator("[data-testid=assist-card]").first().waitFor({ timeout: 60_000 });
      await page.evaluate(() => document.fonts.ready);
      await page.locator(".el-assist__bar button").first().click();
      await page.waitForTimeout(200);
      const fit = await page.locator(".el-assist__menu--v2").evaluate((menu) => {
        const box = menu.getBoundingClientRect();
        return {
          items: menu.querySelectorAll("[role^=menuitem]").length, info: menu.querySelectorAll(".el-assist__info").length,
          scrolls: menu.scrollHeight - menu.clientHeight, top: Math.round(box.top), bottom: Math.round(box.bottom), left: Math.round(box.left), right: Math.round(box.right),
          cut: [...menu.querySelectorAll(".el-assist__info, [role^=menuitem]")].some((el) => el.scrollWidth > el.clientWidth + 1),
        };
      });
      if (fit.items < 9 || fit.info < 1) problems.push(`${name}: not every item shows (${fit.items} items, ${fit.info} information lines)`);
      if (fit.scrolls > 0 || fit.bottom > height || fit.top < 0 || fit.left < 0 || fit.right > width || fit.cut)
        problems.push(`${name}: ⋯ does not fit its window ${JSON.stringify(fit)}`);
      if (width === 320) await page.screenshot({ path: join(out, `card-${lang}-light-menu-smallest.png`) });
      console.log(`${name}: ${JSON.stringify(fit)}`);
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
