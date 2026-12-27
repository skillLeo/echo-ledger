// The proof of madadEveryScreen.mjs: a made-up window (madad-every-screen/mistakes.html) with one mistake at a time. Each one is found, in the
// right words, and the same window without a mistake gives nothing, in three languages and with bigger letters.
//   EL_HEAVY_SHORT=1 sh ~/EchoLedgerTeam/team-kit/heavy.sh node --test scripts/madadEveryScreen.test.mjs
import assert from "node:assert/strict";
import { createServer } from "node:http";
import { mkdtemp, readFile, rm } from "node:fs/promises";
import { tmpdir } from "node:os";
import { dirname, extname, join, normalize } from "node:path";
import { after, before, describe, it } from "node:test";
import { fileURLToPath } from "node:url";
import { chromium, webkit } from "playwright";
import { fit, measureColours, measureKeys, measureLooks, measurePlaces, measureRules, prepare, settle } from "./madad-every-screen/measure.mjs";
import { PAGES, standIns, zoomsOf } from "./madad-every-screen/looks.mjs";
import { book, Findings, ownerOf } from "./madad-every-screen/report.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const TYPES = { ".html": "text/html; charset=utf-8", ".js": "text/javascript", ".ttf": "font/ttf", ".woff2": "font/woff2" };
let server;
let base;
const browsers = {};

before(async () => {
  server = createServer(async (asked, answer) => {
    const file = normalize(join(desktop, new URL(asked.url, "http://x").pathname));
    const body = file.startsWith(desktop) && TYPES[extname(file)] ? await readFile(file).catch(() => null) : null;
    answer.writeHead(body ? 200 : 404, { "content-type": TYPES[extname(file)] ?? "text/plain" }).end(body ?? "");
  });
  await new Promise((done) => server.listen(0, "127.0.0.1", done));
  base = `http://127.0.0.1:${server.address().port}/scripts/madad-every-screen/mistakes.html`;
  [browsers.chromium, browsers.webkit] = await Promise.all([chromium.launch(), webkit.launch()]);
});
after(async () => {
  await Promise.all(Object.values(browsers).map((browser) => browser.close()));
  server.closeAllConnections();
  await new Promise((done) => server.close(done));
});

/** These are pages that go on below the window, as a board of many parts does. */
const LONG = ["lies-on-below-the-window", "words-at-the-windows-edge"];

/** Everything that is found on the page: { places, looks, colours, rules, keys }. */
async function everything(lang, mistake = "", { engine = "chromium", zoom = 1, keys = false, whole = !LONG.includes(mistake) } = {}) {
  const page = await browsers[engine].newPage({ viewport: { width: Math.round(900 / zoom), height: Math.round(900 / zoom) }, reducedMotion: "reduce" });
  try {
    await page.goto(`${base}?lang=${lang}&mistake=${mistake}`);
    await prepare(page);
    await fit(page, { ...page.viewportSize(), whole });
    const only = (all) => all.map(({ what }) => what);
    const found = [...only((await measurePlaces(page, { whole })).found), ...only(await measureLooks(page, { lang, engine }))];
    if (engine === "chromium") found.push(...only((await measureColours(page)).found), ...only(await measureRules(page, { whole })));
    // Something in the middle was pressed before, as in a look that opens a fold: the walk still reaches what stands above it.
    if (keys) { if (mistake !== "closes-when-left") await page.locator("#line").click(); found.push(...only(await measureKeys(page))); }
    return found;
  } finally {
    await page.close();
  }
}

describe("a page without a mistake", { concurrency: 3 }, () => {
  for (const lang of ["en", "ar", "ur"]) it(`gives nothing in ${lang}, also with letters at 150% and in the Mac engine`, async () => {
    assert.deepEqual(await everything(lang, "", { keys: true }), []);
    assert.deepEqual(await everything(lang, "", { zoom: 1.5 }), []);
    assert.deepEqual(await everything(lang, "", { engine: "webkit" }), []);
  });

  const HARMLESS = ["window-turns-itself", "cut-by-the-page-around", "hidden-field-below-a-window-that-never-scrolls", "said-to-everybody", "proof-is-a-date", "words-of-its-own", "closes-when-left", "card-shows-it", "words-at-the-windows-edge", "two-people-side-by-side", "two-full-names", "price-in-arabic-digits", "wave-under-a-word", "teal-card", "field-with-words", "opened-over-a-button", "a-name-of-three-words", "a-ring-of-shadow", "busy", "arrows-go-on", "arrows-in-two-columns", "note-under-an-urdu-line", "said-or-own"];
  for (const harmless of HARMLESS) it(`gives nothing for "${harmless}", which only looks like a mistake`, async () => {
    for (const lang of ["en", "ur"]) assert.deepEqual(await everything(lang, harmless, { keys: ["closes-when-left", "card-shows-it", "a-ring-of-shadow", "arrows-go-on", "arrows-in-two-columns"].includes(harmless) }), []);
  });

  it("has every harmless one of the page in this list", async () => {
    const page = await browsers.chromium.newPage();
    await page.goto(base);
    assert.deepEqual(await page.evaluate(() => window.harmless), HARMLESS);
    await page.close();
  });
});

/** The mistake, the language in which it is one, and how it must be named. */
const MISTAKES = [
  ["play-turned", "ar", /the sign "play" in "اسمعه مرة أخرى" is turned round/],
  ["arrow-not-turned", "ur", /the arrow "side" in "واپس" does not turn/],
  ["dots-cut", "en", /“چالیس فیصد، جی ہاں۔”" is cut at the (top|bottom)/],
  ["contrast-text", "en", /the text "So it is five thousand.*has 3\.\d\d to 1, it needs 4\.5/],
  ["contrast-sign", "en", /the sign "play" has 2\.\d\d to 1, it needs 3/],
  ["price-two-lines", "en", /"5,000 SAR" is in two pieces/],
  ["price-turned", "ar", /"5,000 SAR" is turned round/],
  ["number-split", "en", /stands inside the number "5,000"/],
  ["number-turned", "en", /number "5,000" is out of order/],
  ["number-parts-turned", "ur", /the number "5,000" is out of order: its parts stand turned round/],
  ["price-parts-turned", "ur", /"5,000SAR" is turned round: the unit stands before the number/],
  ["price-with-something-inside", "en", /"!" stands inside "5,000 SAR"/],
  ["unit-written-first", "ur", /"SAR 5,000" is turned round: the unit stands before the number/],
  ["sign-behind-number", "ur", /"\$5,000" is turned round: the sign stands behind the number/],
  ["times-turned", "ar", /"5:20–6:00" is turned round/],
  ["name-turned", "ur", /name "James Miller" is out of order/],
  ["name-parts-turned", "ar", /the name "James Miller" is turned round: its last part stands first/],
  ["sentence-turned", "ar", /the "\?" at the end stands at the wrong side/],
  ["page-not-turned", "ur", /the page reads ltr, not rtl/],
  ["urdu-in-arabic-face", "en", /Urdu that is said, not in Nastaliq: "“چالیس/],
  ["line-in-menu-face", "ur", /Urdu that is said, not in Nastaliq: "ٹھیک/],
  ["note-in-line-face", "ur", /the window's own Urdu in Nastaliq: "صاف/],
  ["menu-in-line-face", "ur", /the window's own Urdu in Nastaliq: "اب تک/],
  ["urdu-in-two-faces", "en", /Urdu in two faces: "ٹھیک/],
  ["system-letters", "en", /letters from the system's font Courier/],
  ["sideways", "en", /the page scrolls sideways by/],
  ["too-high", "en", /the page is higher than the window by/],
  ["half-a-row-in-a-list", "en", /"Hear it again" is cut at the bottom by \d+/],
  ["cut-without-dots", "en", /"The deal so far" is cut at the side by \d+, without "…"/],
  ["lies-on", "en", /lies on/],
  ["lies-on-below-the-window", "en", /lies on/],
  ["button-half-under-a-panel", "en", /a part of "Back" lies under "mdx-cover"/],
  ["button-on-button", "en", /"More" lies on "Back"/],
  ["picture-on-words", "en", /the picture "mdx-round" lies on "So it is five thousand/],
  ["sign-cut", "en", /the sign of "Back" is cut/],
  ["sign-out-of-the-window", "en", /the sign of "Back" leaves the window/],
  ["contrast-on-a-gradient", "en", /the text "So it is five thousand.*has 3\.\d\d to 1/],
  ["contrast-at-one-end", "en", /the text "So it is five thousand.*it needs 4\.5/],
  ["contrast-on-a-ground-before-it", "en", /the text "So it is five thousand.*it needs 4\.5/],
  ["contrast-empty-field", "en", /the text "Hear it again" in an empty field has 1\.\d\d to 1/],
  ["newest-cut", "en", /the newest line is not whole/],
  ["moves", "en", /"slide" moves \(transform\)/],
  ["told-too-early", "en", /"هذا صحيح" is read out though it is not settled/],
  ["no-name", "en", /button-name/],
  ["only-a-sign", "en", /a screen reader says only the sign "▷" of a button/],
  ["name-in-english", "ar", /English in the Arabic window: "Hear it"/],
  ["arabic-in-urdu", "ur", /Arabic in the Urdu window: "استمع"/],
  ["wrong-voice", "en", /"Is that right, 50% first\?" is read in the Urdu voice/],
  ["name-is-another", "en", /label-content-name-mismatch/],
  ["tab-misses", "en", /the keyboard does not reach "Back"/, true],
  ["arrows-miss-one", "en", /the keyboard does not reach "Hear it again 2"/, true],
  ["focus-not-seen", "en", /nothing shows that the keyboard is on "Back"/, true],
  ["focus-in-the-colour-of-the-page", "en", /nothing shows that the keyboard is on "Back"/, true],
  ["focus-is-a-shadow-that-was-there", "en", /nothing shows that the keyboard is on "Back"/, true],
  ["focus-hardly-seen", "en", /one hardly sees that the keyboard is on "Back": 2\.\d\d to 1/, true],
  ["esc", "en", /Esc does not close what "More" opened/, true],
];

describe("one mistake at a time", { concurrency: 4 }, () => {
  for (const [mistake, lang, named, keys = false] of MISTAKES) it(`finds "${mistake}"`, async () => {
    const found = await everything(lang, mistake, { keys });
    assert.ok(found.some((what) => named.test(what)), `not named; found: ${JSON.stringify(found, null, 1)}`);
  });

  it("finds the ones about places in the Mac engine too", async () => {
    for (const [mistake, lang, named] of MISTAKES.filter(([name]) => ["dots-cut", "price-two-lines", "price-turned", "sentence-turned", "play-turned", "lies-on"].includes(name))) {
      const found = await everything(lang, mistake, { engine: "webkit" });
      assert.ok(found.some((what) => named.test(what)), `${mistake} not named; found: ${JSON.stringify(found, null, 1)}`);
    }
  });

  it("has every mistake of the page in this list", async () => {
    const page = await browsers.chromium.newPage();
    await page.goto(base);
    assert.deepEqual((await page.evaluate(() => window.mistakes)).sort(), MISTAKES.map(([name]) => name).sort());
    await page.close();
  });
});

describe("the list", () => {
  it("leaves out what only the page around our parts says", async () => {
    const names = await standIns("madadWeb");
    assert.deepEqual([names.has("mdt-button"), names.has("mdc-small"), names.has("mdf-top")], [true, false, false]);
  });
  it("measures bigger letters only where the look can be in such a window", () => {
    assert.deepEqual(zoomsOf({}), [1, 1.5, 2]);
    assert.deepEqual([zoomsOf({}, { engine: "webkit" }), zoomsOf({}, { engine: "webkit", middle: false }), zoomsOf({}, { quick: true })], [[1, 2], [1], [1]]);
    assert.deepEqual([zoomsOf({ zooms: [1] }), zoomsOf({ zooms: [1] }, { engine: "webkit" })], [[1], [1]]);
    const only = (name) => PAGES[name].looks.filter((look) => look.zooms || look.free).map((look) => look.name);
    assert.deepEqual([only("madadWeb"), only("madadAgreed"), only("madadFrame")], [["cards in the strip", "cards in a column"], ["picture for a chat"], ["small bar"]]);
  });
  it("puts the pictures of one look side by side, in the order of the languages", async () => {
    const out = await mkdtemp(join(tmpdir(), "madad-book-"));
    const one = (look, size, lang) => ({ page: "madadFrame", look, size, theme: "dark", lang, file: `${look}_${size}_${lang}.png`.replace(/ /g, "-") });
    await book(out, [one("read back", "1440", "ur"), one("call", "418", "ar"), one("call", "1440", "ar"), one("call", "1440", "en")], ["en", "ar", "ur"], ["madadFrame"]);
    const page = await readFile(join(out, "index.html"), "utf8");
    await rm(out, { recursive: true });
    assert.deepEqual([...page.matchAll(/src="([^"]+)"/g)].map(([, file]) => file), ["call_1440_en.png", "call_1440_ar.png", "call_418_ar.png", "read-back_1440_ur.png"]);
    assert.equal(page.match(/<h2>/g).length, 3);
  });
  it("says a mistake once, with every look it was seen in, and gives it to whose folder it is", () => {
    const list = new Findings();
    assert.ok(list.add("madadFrame", "call", { what: "cut by 12", who: "mdf-top", at: [0, 0, 1, 1] }, "en 1440 dark"));
    assert.equal(list.add("madadFrame", "agreed", { what: "cut by 9", who: "mdf-top", at: [0, 0, 1, 1] }, "ur 418 dark"), null);
    assert.equal(list.all.length, 1);
    assert.deepEqual([...list.all[0].looks.keys()], ["call", "agreed"]);
    assert.deepEqual([ownerOf("madadFrame", "mdf-top"), ownerOf("madadAgreed", "mdww-card"), ownerOf("madadPeople", "")], [["frame/", "design enhancement 1"], ["web/", "EL-UX"], ["people/", "extra worker 1"]]);
  });
});
