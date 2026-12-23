// CA-A2: the Call Assistant's card v2 (wireframe 7.3) in its own window (560 x 440): mid-call, with earlier answers
// folded, and with ⋯ open; English and Urdu (right to left), light and dark, into the folder given (default
// docs/design/screens/desktop/assist/<name>.png: the Call Assistant's card, card v2 with the launch's flags); "waiting": a
// new question asked while I speak under its bar with Show. The window follows the card (overlay/follow.rs), at most 440
// tall. The run fails when the row is not Shorter · More detail · Go deeper · Help me now, a bracket or "…" shows, a key
// word is bold, the waiting view has no bar, its bar moves the answer being read (it comes under it), or ⋯ is not whole
// in the window or scrolls inside. "answer-help"
// and "older-help": the same with screen help's panel under the chips, looking at the editor.
// V23-21: "plan" is Free's card after Go deeper (the plan's line just above the chips), "plan-panel" the same with
// screen help's panel open (the line under the chips); the run fails when the chips move as the line comes.
//   VIEWS=answer,older,menu,waiting,answer-help,older-help,plan,plan-panel node scripts/cardV2.mjs [out-dir] [view…]
// CA_FLAGS_ON=1: with every Call Assistant flag on, into docs/design/screens/desktop/ca-flags-on/card.
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { readFileSync } from "node:fs";
import { FLAGS, LAUNCH_FLAGS, caFlags, caFlagsFolder } from "../src/v2/gallery/cases.mjs";
import { followCard, menuWhole } from "./followCard.mjs";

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
// Where the answer being read starts, per language and theme (the waiting view's bar must not move it).
const saidTop = {};
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      const only = process.argv.slice(3);
      for (const view of (process.env.VIEWS ?? "answer,older,menu,waiting,answer-help,older-help,plan,plan-panel").split(",").filter((v) => !only.length || only.includes(v))) {
        const name = `card-${lang}-${theme}-${view}`;
        const page = await browser.newPage({ viewport: { width: 560, height: 440 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
        const older = view.startsWith("older");
        const help = view.endsWith("-help") ? ",ca_screen_help,ca_project_folder" : view === "plan-panel" ? ",ca_screen_help" : "";
        const editor = view.endsWith("-help") ? "&window=editor" : "";
        const plan = view.startsWith("plan") ? `&free=1&plan=free${view === "plan-panel" ? "&panel=1" : ""}` : "";
        await page.goto(`${base}scripts/screens/index.html?screen=controls-assist-v2&theme=${theme}&uiflags=${FLAGS},${caFlags(LAUNCH_FLAGS)}${help}${urdu}${older ? "&older=1" : ""}${view === "waiting" ? "&waiting=1" : ""}${editor}${plan}`);
        const card = page.locator("[data-testid=assist-card]").first();
        await card.waitFor({ timeout: 60_000 });
        await page.locator("mark.el-assist__key").first().waitFor({ timeout: 10_000 });
        await page.evaluate(() => document.fonts.ready);
        if (older) await page.locator(".el-assist__disclosure").click();
        if (view === "menu") await page.locator(".el-assist__bar button").first().click();
        await followCard(page, 560, 440);
        const said = (await page.locator(".el-assist__said").first().boundingBox())?.y;
        if (view === "answer") saidTop[`${lang}-${theme}`] = said;
        if (view === "waiting" && said !== saidTop[`${lang}-${theme}`]) problems.push(`${name}: the answer moved from ${saidTop[`${lang}-${theme}`]} to ${said}`);
        if (view === "waiting") {
          const words = lang === "ur" ? UR["New question: :question"].split(":question")[0] : "New question: ";
          const bar = page.locator("[data-testid=assist-new-question]");
          await bar.waitFor({ timeout: 10_000 });
          if (!(await bar.innerText()).includes(words.trim())) problems.push(`${name}: the bar says ${JSON.stringify(await bar.innerText())}`);
        }
        await page.waitForTimeout(400);
        // ⋯ whole in the window, nothing scrolled inside it: with every flag on, its longest.
        if (view === "menu") {
          const cut = await menuWhole(page);
          if (cut) problems.push(`${name}: ${cut}`);
        }
        if (view.startsWith("plan")) {
          // Go deeper on Free: the relay's line comes; the chips (and the panel's first row) stay where they were.
          if (view === "plan-panel") await page.locator(".el-sh").waitFor({ timeout: 10_000 });
          const chips = page.locator(".el-assist__chips");
          const before = await chips.boundingBox();
          await page.evaluate(() => window.__planHint());
          await page.locator("[data-testid=assist-plan-line]").waitFor({ timeout: 10_000 });
          await page.waitForTimeout(300);
          const after = await chips.boundingBox();
          if (!before || !after || Math.abs(before.y - after.y) > 0.5) problems.push(`${name}: the chips moved from ${before?.y} to ${after?.y}`);
          const order = await page.evaluate(() => {
            const line = document.querySelector("[data-testid=assist-plan-line]").getBoundingClientRect();
            const row = document.querySelector(".el-assist__chips").getBoundingClientRect();
            return line.top < row.top ? "above" : "under";
          });
          if (order !== (view === "plan" ? "above" : "under")) problems.push(`${name}: the line is ${order} the chips`);
          // The window follows the card as the line comes (overlay/follow.rs).
          await followCard(page, 560, 440);
          const card = await page.locator("[data-testid=assist-card]").boundingBox();
          const line = await page.locator("[data-testid=assist-plan-line]").boundingBox();
          if (!card || !line || line.y + line.height > card.y + card.height) problems.push(`${name}: the line is outside the card`);
          console.log(`${name}: chips at ${before?.y} → ${after?.y}, line ${order}`);
        }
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
} finally {
  await browser.close();
  await server.close();
}
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
