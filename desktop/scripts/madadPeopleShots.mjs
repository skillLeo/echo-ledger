// Pictures of People & projects (MC-10): scripts/screens/madadPeople.html in the Mac engine (WebKit) and the Windows
// engine (Chromium), and what a look can miss: text or a button past its box, and a page wider than the window.
//   node scripts/madadPeopleShots.mjs <outdir> [--engines=webkit,chromium] [--only=<part of a name>]
import { createServer } from "vite";
import { chromium, webkit } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2];
if (!out || out.startsWith("--")) throw new Error("give an output folder");
const arg = (name, dflt) => process.argv.find((a) => a.startsWith(`--${name}=`))?.split("=")[1] ?? dflt;
const only = arg("only", "");
await mkdir(out, { recursive: true });

// [name, query, width, height, what to do first]: the design's size is 1440 x 900.
const SHOTS = [];
const wordsFor = {
  en: { other: "Another place", place: "City or country", uni: "uni", city: "chi", rule: "Write a rule in your own words", silent: "Never call before nine." },
  ar: { rule: "اكتب تعليمة بكلماتك", silent: "لا تتصل أبدًا قبل التاسعة." },
  ur: { other: "کوئی اور جگہ", place: "شہر یا ملک", uni: "متح", city: "شکا", rule: "اپنے الفاظ میں ہدایت لکھیں", silent: "نو بجے سے پہلے کبھی کال نہ کریں۔" },
};
const PAGES = [["22-list", "page=list"], ["23-person", "page=person"], ["24-teach", "page=teach"], ["25-first", "page=first"]];
for (const [name, query] of PAGES) {
  for (const lang of ["en", "ar", "ur"]) SHOTS.push([`${name}-${lang}-dark`, `${query}&lang=${lang}&theme=dark`, 1440, 900]);
  SHOTS.push([`${name}-en-light`, `${query}&theme=light`, 1440, 900]);
  SHOTS.push([`${name}-en-dark-900`, `${query}`, 900, 700], [`${name}-ur-light-1100`, `${query}&lang=ur&theme=light`, 1100, 800]);
}
for (const tab of ["calls", "documents", "rules"]) SHOTS.push([`23-${tab}-en-dark`, `page=person&tab=${tab}`, 1440, 900], [`23-${tab}-ar-dark`, `page=person&tab=${tab}&lang=ar`, 1440, 900]);
SHOTS.push(["24-new-en-dark", "page=teach&id=sara", 1440, 900], ["23-new-en-dark", "page=person&id=sara", 1440, 900]);
// Where the person is: the question (on picture 23 itself), an answered one, and the small window.
for (const lang of ["en", "ur"]) {
  const words = wordsFor[lang];
  SHOTS.push([`23-where-known-${lang}-dark`, `page=person&id=ahmed&lang=${lang}`, 1440, 900]);
  SHOTS.push([`23-where-ask-${lang}-dark`, `page=person&lang=${lang}`, 1440, 900, [["press", words.other], ["type", words.place, words.uni]]]);
  SHOTS.push([`23-where-clock-${lang}-light`, `page=person&lang=${lang}&theme=light`, 1440, 900, [["press", words.other], ["type", words.place, words.city], ["key", "Enter"]]]);
}
// Whether the person is a man or a woman: not said yet, with the choice open, and an answered one.
const FORM = { en: /man or a woman/, ar: /رجل أم امرأة/, ur: /مرد یا خاتون/ };
for (const lang of ["en", "ar", "ur"]) for (const theme of ["dark", "light"]) {
  SHOTS.push([`23-form-asks-${lang}-${theme}`, `page=person&lang=${lang}&theme=${theme}`, 1440, 900, [["press", FORM[lang]]]]);
  SHOTS.push([`23-form-said-${lang}-${theme}`, `page=person&id=ahmed&lang=${lang}&theme=${theme}`, 1440, 900]);
}
// A rule whose words do not say everything is asked about; then what is shown when only the calls are there, and Teach as it is in the app.
for (const lang of ["en", "ar", "ur"]) {
  const { rule, silent } = wordsFor[lang];
  SHOTS.push([`23-rule-asks-${lang}-dark`, `page=person&tab=rules&lang=${lang}`, 1440, 900, [["write", rule, silent], ["key", "Enter"]]]);
  SHOTS.push([`22-calls-only-${lang}-dark`, `page=list&only=calls&lang=${lang}`, 1440, 900], [`24-server-${lang}-dark`, `page=teach&only=server&lang=${lang}`, 1440, 900]);
}
// A sentence that was tried, with the cards of a call: a price, a rule behind its press and open, a day off, nothing, and nobody could look;
// a price whose card is only tried by the people of our trial, and one whose kind of card is off.
const TRIED = [["price", "4,000 SAR?"], ["trial", "4,001 SAR?"], ["off", "4,002 SAR?"], ["rule", "4,200 SAR?"], ["day", "1/1?"], ["quiet", "OK."], ["later", "OK, later."]];
for (const lang of ["en", "ar", "ur"]) for (const [what, said] of TRIED) {
  const steps = [["fill", "#el-people-could-say", said], ["key", "Enter"]];
  SHOTS.push([`24-try-${what}-${lang}-dark`, `page=teach&only=try&lang=${lang}`, 1440, 900, steps]);
  if (what === "rule") SHOTS.push([`24-try-shown-${lang}-light`, `page=teach&only=try&lang=${lang}&theme=light`, 1100, 800, [...steps, ["press", { en: "Show", ar: "إظهار", ur: "دکھائیں" }[lang]]]]);
}
// "Was this right?" after a tried sentence (MM-15d): what is right in one's own words, and what is said after both answers.
const RATE = { en: ["Good answer", "Correct it"], ar: ["إجابة جيدة", "صحّحه"], ur: ["اچھا جواب", "اسے ٹھیک کریں"] };
for (const lang of ["en", "ar", "ur"]) {
  const [good, correct] = RATE[lang];
  const tried = [["fill", "#el-people-could-say", "4,000 SAR?"], ["key", "Enter"]];
  SHOTS.push([`24-rate-correct-${lang}-dark`, `page=teach&only=try&lang=${lang}`, 1440, 900, [...tried, ["press", correct]]]);
  SHOTS.push([`24-rate-good-${lang}-light`, `page=teach&only=try&lang=${lang}&theme=light`, 1100, 800, [...tried, ["press", good]]]);
}
// Earlier calls (MM-15c): the offer beside "Which one is you?", a price that rose, credits for some or none, half read, held up, stopped, and what was not read.
const OLD_WORDS = { en: [/^Read .* for /, "Stop"], ar: [/^اقرأ/, "إيقاف"], ur: [/پڑھیں$/, "روکیں"] };
for (const lang of ["en", "ar", "ur"]) {
  const [read, stop] = OLD_WORDS[lang];
  const at = (old, theme) => `page=teach&old=${old}&lang=${lang}&theme=${theme}`;
  SHOTS.push([`24-old-price-${lang}-dark`, at("price", "dark"), 1440, 900], [`24-old-part-${lang}-light`, at("part", "light"), 1100, 800], [`24-old-price-${lang}-dark-900`, at("price", "dark"), 900, 700]);
  SHOTS.push([`24-old-dearer-${lang}-dark`, at("dearer", "dark"), 1440, 900, [["press", read]]], [`24-old-going-${lang}-light`, at("going", "light"), 1440, 900]);
  SHOTS.push([`24-old-stopped-${lang}-dark`, at("going", "dark"), 1440, 900, [["press", stop]]], [`24-old-failed-${lang}-dark`, at("failed", "dark"), 1440, 900]);
  SHOTS.push([`24-old-little-${lang}-dark`, at("little", "dark"), 1440, 900], [`24-old-held-${lang}-light`, at("held", "light"), 1440, 900]);
  SHOTS.push([`24-old-again-${lang}-dark`, at("again", "dark"), 1440, 900], [`24-old-again-${lang}-light-900`, at("again", "light"), 900, 700]);
}
// What two engines heard differently: both readings beside the row of their thing, and the page after one of them was taken.
const FIRST = { en: /21 December/, ar: /21 ديسمبر/, ur: /21 دسمبر/ };
for (const lang of ["en", "ar", "ur"]) {
  const at = `page=person&two=dates&lang=${lang}&theme=light`;
  SHOTS.push([`23-two-asks-${lang}-light`, at, 1440, 900], [`23-two-taken-${lang}-light`, at, 1440, 900, [["press", FIRST[lang]]]]);
  SHOTS.push([`23-two-asks-${lang}-dark-900`, `page=person&two=prices&lang=${lang}`, 900, 700]);
}
// "Open" beside a paper: its page, and the way to the files when there is none.
const OPEN = { en: "Open: Mobile app", ar: /^افتح: .*التطبيق/, ur: /^کھولیں: .*موبائل ایپ/ };
for (const [lang, theme, paper] of [["en", "dark", "page"], ["ar", "light", "page"], ["ur", "dark", "failed"], ["en", "light", "offline"]]) {
  SHOTS.push([`23-paper-${paper}-${lang}-${theme}`, `page=person&paper=${paper}&lang=${lang}&theme=${theme}`, 1440, 900, [["press", OPEN[lang]]]]);
}
for (const state of ["loading", "failed", "offline"]) SHOTS.push([`22-${state}-en-dark`, `page=list&state=${state}`, 1440, 900]);

/** Every element whose own text or controls stand past its box, or past the page. */
const measure = () => {
  const root = document.querySelector(".el-people");
  const found = [];
  if (document.documentElement.scrollWidth > innerWidth) found.push(`page ${document.documentElement.scrollWidth} > ${innerWidth}`);
  const main = root.closest("main");
  if (main.scrollWidth > main.clientWidth) found.push(`main ${main.scrollWidth} > ${main.clientWidth}`);
  for (const el of root.querySelectorAll("*")) {
    if (!(el instanceof HTMLElement) || el.closest(".el-visually-hidden") || el.hidden) continue;
    const style = getComputedStyle(el);
    if (el.scrollWidth > el.clientWidth + 1 && el.clientWidth > 0 && style.display !== "inline") {
      const cut = style.textOverflow === "ellipsis" ? "cut" : "wide";
      found.push(`${cut} ${el.className || el.tagName} "${(el.textContent ?? "").slice(0, 24)}" ${el.scrollWidth} > ${el.clientWidth}`);
    }
  }
  // The band of the calls in no file has room above it: it is not one more row of cards.
  const [band, cards] = [root.querySelector(".el-people-loose"), root.querySelector(".el-people-grid")];
  if (band && cards) {
    const room = Math.round(band.getBoundingClientRect().top - cards.getBoundingClientRect().bottom);
    if (room < 32) found.push(`only ${room} px between the cards and the calls in no file`);
  }
  return found;
};

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5240, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
let bad = 0;
try {
  for (const engine of arg("engines", "webkit").split(",")) {
    const browser = await (engine === "webkit" ? webkit : chromium).launch();
    const queue = SHOTS.filter(([name]) => name.includes(only));
    const work = async () => {
      for (let shot = queue.shift(); shot; shot = queue.shift()) {
        const [name, query, width, height, steps = []] = shot;
        const page = await browser.newPage({ viewport: { width, height }, deviceScaleFactor: 2, reducedMotion: "reduce" });
        const errors = [];
        page.on("pageerror", (e) => errors.push(e.message));
        page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
        await page.goto(`${base}scripts/screens/madadPeople.html?${query}&platform=${engine === "webkit" ? "macos" : "windows"}`);
        await page.waitForSelector(query.includes("state=loading") ? ".el-people-grid" : ".el-people h1, .el-people .el-empty-state, .el-people [class*=empty]", { timeout: 30000 });
        await page.evaluate(() => document.fonts.ready);
        await page.waitForTimeout(400);
        // The whole page: the inside scrolls, so the window grows to its height.
        const full = await page.evaluate(() => { const m = document.querySelector("main"); return Math.ceil(m.scrollHeight); });
        if (full > height) await page.setViewportSize({ width, height: full });
        for (const [what, on, text] of steps) {
          if (what === "press") await page.getByRole("button", { name: on, exact: true }).click();
          else if (what === "write") await page.getByRole("textbox", { name: on, exact: true }).fill(text);
          else if (what === "fill") await page.fill(on, text);
          else if (what === "type") await page.getByRole("combobox", { name: on }).first().fill(text);
          else await page.keyboard.press(on);
        }
        if (steps.length) await page.waitForTimeout(400);
        const notes = await page.evaluate(measure);
        await page.screenshot({ path: join(out, `${name}-${engine}.png`) });
        if (errors.length || notes.length) bad++;
        console.log(`${name}-${engine}: ${full} high${errors.length ? `, errors: ${errors.join(" | ").slice(0, 300)}` : ""}${notes.map((n) => `\n    ${n}`).join("")}`);
        await page.close();
      }
    };
    await Promise.all([work(), work(), work()]);
    await browser.close();
  }
} finally {
  await server.close();
}
console.log(`${bad} pictures with notes`);
