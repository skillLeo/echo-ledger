// Pictures of People & projects in the app's own window (MC-10b): the real window (scripts/screens/index.html) with md_people,
// answered as the server answers, walked through by its own buttons. madadPeopleShots.mjs has every state of the pages alone;
// this one shows that they stand right in the app, and that today's pages stay in reach.
//   node scripts/madadPeopleAppShots.mjs <outdir> [--engines=webkit,chromium] [--only=<part of a name>]
import { createServer } from "vite";
import { chromium, webkit } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2];
if (!out || out.startsWith("--")) throw new Error("give an output folder");
const arg = (name, dflt) => process.argv.find((a) => a.startsWith(`--${name}=`))?.split("=")[1] ?? dflt;
await mkdir(out, { recursive: true });

const WORDS = {
  en: { james: "James · Northwind", teach: /^Teach /, more: "More", all: "Everything in this project", shared: "Archived and shared", mark: /^Not checked yet/, right: "Right", calls: /^Calls/, documents: /^Documents/, rules: /rules/i },
  ur: { james: "James · Northwind", teach: /کو سکھائیں$/, more: "مزید", all: "اس پروجیکٹ میں سب کچھ", shared: "آرکائیو اور شیئر شدہ", mark: /^ابھی چیک نہیں ہوا/, right: "درست", calls: /^کالز/, documents: /^دستاویزات/, rules: /ہدایات/ },
};
const [button, tab, item] = ["button", "tab", "menuitem"];
/** [name, further query, what to press]. */
const walks = (w) => {
  const person = [[button, w.james]];
  return [
    ["1-list", "", []],
    ["2-person", "", person],
    ["3-calls", "", [...person, [tab, w.calls]]],
    ["4-documents", "", [...person, [tab, w.documents]]],
    ["5-teach", "", [...person, [button, w.teach]]],
    ["6-everything", "", [...person, [button, w.more], [item, w.all]]],
    ["7-shared", "", [[button, w.more], [item, w.shared]]],
    ["8-failed", "&people=failed", []],
    ["9-first", "&people=none", []],
    // What nobody has looked at: marked in the list and on the page; the mark of the list opens its own answers there.
    ["10-unchecked-list", "&people=unchecked", []],
    ["11-unchecked-person", "&people=unchecked", person],
    ["12-unchecked-asked", "&people=unchecked", [[button, w.mark]]],
    ["13-unchecked-right", "&people=unchecked", [[button, w.mark], [item, w.right]]],
    ["14-unchecked-teach", "&people=unchecked", [...person, [button, w.teach]]],
  ];
};
const SHOTS = [];
for (const lang of ["en", "ur"]) for (const [theme, width, height] of [["dark", 1440, 900], ["light", 1100, 760]]) for (const [name, more, steps] of walks(WORDS[lang])) {
  const flags = `${FLAGS},${LAUNCH_FLAGS},projects_v2,md_people,md_check${lang === "ur" ? ",v21_urdu" : ""}`;
  SHOTS.push({ name: `${name}-${lang}-${theme}-${width}`, query: `screen=projects&uiflags=${flags}&theme=${theme}${lang === "ur" ? "&lang=ur&applang=ur" : ""}${more}`, width, height, steps });
}

/** What stands past its box in the new pages, or past the window. */
const measure = () => {
  const found = [];
  if (document.documentElement.scrollWidth > innerWidth) found.push(`page ${document.documentElement.scrollWidth} > ${innerWidth}`);
  for (const el of document.querySelectorAll(".el-people *")) {
    if (!(el instanceof HTMLElement) || el.closest(".el-visually-hidden") || el.hidden) continue;
    const style = getComputedStyle(el);
    if (el.clientWidth > 0 && el.scrollWidth > el.clientWidth + 1 && style.display !== "inline" && style.textOverflow !== "ellipsis") found.push(`wide ${el.className || el.tagName} "${(el.textContent ?? "").slice(0, 24)}"`);
  }
  return found;
};

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5250, strictPort: false } });
await server.listen();
let bad = 0;
try {
  for (const engine of arg("engines", "webkit").split(",")) {
    const browser = await (engine === "webkit" ? webkit : chromium).launch();
    for (const { name, query, width, height, steps } of SHOTS.filter((shot) => shot.name.includes(arg("only", "")))) {
      const page = await browser.newPage({ viewport: { width, height }, deviceScaleFactor: 1.5, reducedMotion: "reduce" });
      const notes = [];
      page.on("pageerror", (e) => notes.push(`error ${e.message}`));
      try {
        await page.goto(`${server.resolvedUrls.local[0]}scripts/screens/index.html?${query}&platform=${engine === "webkit" ? "macos" : "windows"}`);
        await page.waitForSelector(".el-people", { timeout: 30_000 });
        for (const [role, words] of steps) await page.locator("main").getByRole(role, { name: words }).or(page.getByRole(role === "menuitem" ? role : "none", { name: words })).first().click({ timeout: 10_000 });
        await page.evaluate(() => document.fonts.ready);
        await page.waitForTimeout(500);
        notes.push(...await page.evaluate(measure));
      } catch (e) {
        notes.push(`stopped: ${e.message.split("\n")[0]}`);
      }
      await page.screenshot({ path: join(out, `${name}-${engine}.png`) });
      if (notes.length) bad++;
      console.log(`${name}-${engine}${notes.map((n) => `\n    ${n}`).join("")}`);
      await page.close();
    }
    await browser.close();
  }
} finally {
  await server.close();
}
console.log(`${bad} pictures with notes`);
