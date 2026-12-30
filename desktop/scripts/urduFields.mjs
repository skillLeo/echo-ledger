// Desktop Urdu: the text fields never cut Nastaliq, focused or not, and keep their height when focused: the shared ones
// (v2 TextField, SearchField and TextArea, the menus' search field), the Assistant's Composer and a sent item being
// edited, a transcript line being edited, the title row's search and the command palette. A field draws its line inside
// a box of its own that clips at the line's edges, whatever its padding, and Nastaliq reaches far past an ordinary line:
// up to about 35 px above its baseline at 16 px where a word starts with ک or گ ("کیجیے"), almost 10 px below for a ے
// or a final م, and about 6 px past where the words start for a starting ک's stroke.
// The other controls (buttons, a split button, a select, chips, badges, tabs, choices, a menu's rows, list rows of one and
// two lines) are measured for the room they leave over and under their words, seven words each: "محفوظ کریں" fills a
// button nearly to its edges, "مدد" leaves room over it, so the seven together stand in the middle or they don't. Then
// the same with seven words in Latin letters and digits ("Pro", "3", "1:35"), and a key and a count beside an Urdu word:
// those have a line of their own, 4 px higher than Nastaliq's (v2.css, "EL Urdu Line").
// Scenes: the controls' own page (the same page, "&part=controls"); the fields' own page (scripts/screens/urduFields.html: every shared field, Urdu words with those strokes); in
// the screens fixture (every v2 flag; in Urdu v21_urdu on and the account's language Urdu, "&applang=ur") Settings'
// search, a recording's Rename dialog, Ask's question, a row's Labels list with its search field, the Assistant's
// Composer and a sent item's words being edited, a transcript line being edited (an Urdu recording's in Urdu, an English
// one's in English), the title row's search (its words, focused with its scope, a search typed) and the command
// palette. Each is pictured at rest and focused, light and dark, on a Mac in WebKit (the engine of the Mac app's web
// view) and on Windows in Chromium (WebView2's engine). Each visible field, and each of the title row's words that clip
// (its search button's words and its scope), is measured in both states: its height, and its words' ink against the
// same words drawn unclipped in its font, size and line height. "--words=ur" types Urdu in an English window (what a
// person writing Urdu with the app in English sees). Saves <out>/<platform>-<scene>-<state>-<theme>.png (out:
// docs/design/screens/desktop/urdu-fields/<lang> unless --out says) and fails when a field loses more than half a pixel
// of ink or its height changes with focus (with Urdu typed in an English window a field grows for its words, as it
// should, so its empty and typed heights aren't compared), and when an Urdu window's control has its words further off
// the middle than LIMIT says.
//   node scripts/urduFields.mjs [--lang=ur|en] [--words=ur|en] [--out=<folder>] [--only=macos,windows] [--themes=light,dark] [--scenes=controls,fields,settings]
import { createServer } from "vite";
import { chromium, webkit } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const arg = (name) => process.argv.find((a) => a.startsWith(`--${name}=`))?.slice(name.length + 3);
const lang = arg("lang") === "en" ? "en" : "ur";
/** The words typed: the window's language unless --words says (Urdu typed in an English window). */
const words = arg("words") === "en" || arg("words") === "ur" ? arg("words") : lang;
/** An empty field and the same field typed in hold words of one language (its placeholder's is the window's). */
const oneLanguage = words === lang;
const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = resolve(arg("out") ?? join(desktop, "..", "docs", "design", "screens", "desktop", "urdu-fields", lang));
const platforms = (arg("only") ?? "macos,windows").split(",");
const themes = (arg("themes") ?? "light,dark").split(",");
const wanted = arg("scenes")?.split(",");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

/** What each scene types: Urdu with the tallest strokes up front (a starting ک or گ) and deep ones (ے), or English. */
const WORDS = words === "ur"
  ? { settings: "کیسے ریکارڈ کریں", rename: "گفتگو: کمپنی کے ساتھ ہفتے کی میٹنگ", labels: "گھر",
    ask: "کیسے طے ہوا کہ کمپنی ادائیگی مارچ میں کرے گی؟\nگفتگو کا خلاصہ بھی بتائیں۔",
    composer: "کیجیے: کمپنی میں دو سال، React اور ٹیم کی قیادت", bubble: "کیجیے: React میں دو سال کا تجربہ۔\nگفتگو کے لیے تیار رہیں۔",
    line: "کیجیے: invoice کی رقم اور ادائیگی کی تاریخ دوبارہ دیکھیں۔", titlerow: "کیسٹرل", palette: "گفتگو کی ریکارڈنگ" }
  : { settings: "How to record", rename: "Talk: weekly meeting with the company", labels: "Home",
    ask: "How was it agreed that the company pays in March?\nAlso give a summary of the talk.",
    composer: "Two years at the company, React and leading the team", bubble: "Two years of React.\nBe ready to talk it through.",
    line: "Please check the invoice amount and the payment date again.", titlerow: "Kestrel", palette: "Talk recording" };

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5291, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
await mkdir(out, { recursive: true });
const problems = [];

/**
 * The most, in px, that the room over a control's words may differ from the room under them, for every control the same.
 * The middle word of seven is read, so one with a tall first stroke or a tail doesn't decide. Half of it, a border's px
 * and the rounding to half pixels make by themselves, and nobody sees a word that stands 1 px off the middle.
 */
const LIMIT = 2;
/** The controls that are further off, each with its own most and the reason. */
const KNOWN = {
  // 1 px lower than its middle for "پروجیکٹس" (Projects), which would cross the upper edge.
  "macos chip": 3.5,
  // The same words as in a plain button, half a pixel higher in WebKit.
  "macos split button": 2.5,
  // One word, the tallest there is; 2 px lower already.
  "windows recording's Export": 4,
  "windows payment window's button": 3.5,
};

/** What is measured: text inputs and text areas, and the title row's words that clip for an ellipsis. */
const HOLDERS = "input, textarea, .el-titlerow__placeholder, .el-titlerow__scope > span";

/** The holders on the page now that are drawn and say something (a value, a placeholder or their text). */
const markFields = (page) => page.evaluate((holders) => {
  const read = (el) => (el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement ? el.value || el.placeholder : el.textContent ?? "");
  const fields = [...document.querySelectorAll(holders)].filter((el) => {
    if (el instanceof HTMLInputElement && !["text", "search", "email", "url", "tel", "password", ""].includes(el.type)) return false;
    const r = el.getBoundingClientRect();
    const s = getComputedStyle(el);
    return r.width > 8 && r.height > 8 && s.visibility === "visible" && Number(s.opacity) > 0.05 && read(el).trim() !== "";
  });
  document.querySelectorAll("[data-ink-field]").forEach((el) => el.removeAttribute("data-ink-field"));
  return fields.map((el, i) => {
    el.setAttribute("data-ink-field", String(i));
    const own = el.matches(".el-titlerow__placeholder") ? "title row's search button" : el.matches(".el-titlerow__scope > span") ? "title row's scope" : null;
    return { index: i, name: own || el.getAttribute("aria-label") || el.labels?.[0]?.textContent?.trim() || el.placeholder || el.tagName.toLowerCase() };
  });
}, HOLDERS);

const INK_STYLE = `[data-ink], [data-ink] *, [data-ink]::placeholder { color: #ff00ff !important; -webkit-text-fill-color: #ff00ff !important; caret-color: transparent !important; opacity: 1 !important; }
[data-ink-hide], [data-ink-hide]::placeholder { color: transparent !important; -webkit-text-fill-color: transparent !important; caret-color: transparent !important; }`;

/** The rows a magenta ink covers in each part (CSS px) of a picture `width` wide; null for a part without any. */
const inkIn = (page, png, width, parts) => page.evaluate(async ({ png, width, parts }) => {
  const img = new Image();
  img.src = `data:image/png;base64,${png}`;
  await img.decode();
  const canvas = document.createElement("canvas");
  canvas.width = img.width;
  canvas.height = img.height;
  const ctx = canvas.getContext("2d");
  ctx.drawImage(img, 0, 0);
  const scale = img.width / width;
  return parts.map((part) => {
    const [x, y, w, h] = [part.x, part.y, part.width, part.height].map((n) => Math.round(n * scale));
    const d = ctx.getImageData(x, y, w, h).data;
    let top = null;
    let bottom = null;
    for (let row = 0; row < h; row++) {
      for (let col = 0; col < w; col++) {
        const i = (row * w + col) * 4;
        if (d[i] > 150 && d[i + 2] > 150 && d[i + 1] < 110 && d[i] - d[i + 1] > 80) { top ??= row; bottom = row; break; }
      }
    }
    return top === null ? null : { top: part.y + top / scale, bottom: part.y + (bottom + 1) / scale };
  });
}, { png, width, parts });

/** The rows a magenta ink covers in a part of the window (CSS px), read back from a picture of it. */
async function inkRows(page, clip) {
  const png = (await page.screenshot({ clip })).toString("base64");
  const [rows] = await inkIn(page, png, clip.width, [{ x: 0, y: 0, width: clip.width, height: clip.height }]);
  return rows && { top: clip.y + rows.top, bottom: clip.y + rows.bottom };
}

/**
 * One field's height and the ink it loses: its words drawn in magenta as the field draws them, then hidden and drawn
 * again over it in a plain box that clips nothing (its font, size, line height, direction and width), the two inks'
 * heights compared. The box is the field's own, or the bordered box it sits in (.el-input). Words cut short with an
 * ellipsis are compared up to the box's end only (the rest isn't drawn there, by design), and a holder under something
 * else (a dialog's scrim) isn't measured: null, with the reason.
 */
async function measure(page, index) {
  const sel = `[data-ink-field="${index}"]`;
  const box = await page.evaluate((sel) => {
    const el = document.querySelector(sel);
    const frame = el.closest(".el-input") ?? el;
    // A field under the fold (a long page) is scrolled to first: its ink and its copy's are read from the window.
    const before = frame.getBoundingClientRect();
    if (before.top < 80 || before.bottom > innerHeight - 80) frame.scrollIntoView({ block: "center" });
    const r = frame.getBoundingClientRect();
    const own = el.getBoundingClientRect();
    const hit = document.elementFromPoint(own.left + own.width / 2, own.top + own.height / 2);
    const covered = !hit || (hit !== el && !el.contains(hit) && !hit.contains(el));
    const s = getComputedStyle(el);
    const shortened = s.textOverflow === "ellipsis" && el.scrollWidth > el.clientWidth + 1;
    return { x: r.left, y: r.top, width: r.width, height: r.height, viewWidth: innerWidth, viewHeight: innerHeight, covered, shortened, rtl: s.direction === "rtl" };
  }, sel);
  if (box.covered) return { skipped: "under something else" };
  /** A part of the window around the field, kept inside the window. */
  const inside = (x, y, width, height) => {
    const left = Math.max(0, x);
    const top = Math.max(0, y);
    return { x: left, y: top, width: Math.min(box.viewWidth - left, width - (left - x)), height: Math.min(box.viewHeight - top, height - (top - y)) };
  };
  // Room for a starting stroke past the words' start; cut short, nothing past the box's end (where the ellipsis is).
  const left = box.shortened && !box.rtl ? box.x - 24 : box.shortened ? box.x : box.x - 24;
  const right = box.shortened && box.rtl ? box.x + box.width + 24 : box.shortened ? box.x + box.width : box.x + box.width + 24;
  const clip = inside(left, box.y - 40, right - left, box.height + 80);
  if (clip.width < 1 || clip.height < 1 || box.y + box.height <= 0 || box.y >= box.viewHeight) return { skipped: "can't be brought into the window" };
  await page.evaluate((sel) => document.querySelector(sel).setAttribute("data-ink", ""), sel);
  await page.waitForTimeout(60);
  const drawn = await inkRows(page, clip);
  await page.evaluate((sel) => {
    const el = document.querySelector(sel);
    el.removeAttribute("data-ink");
    el.setAttribute("data-ink-hide", "");
    const s = getComputedStyle(el);
    const r = el.getBoundingClientRect();
    // Words cut short draw an ellipsis where their last letters were: the copy cuts them short the same way, with
    // room above and below its line, so it still clips nothing up or down.
    const shortened = s.textOverflow === "ellipsis" && el.scrollWidth > el.clientWidth + 1;
    const room = shortened ? 80 : 0;
    const copy = document.createElement("div");
    copy.id = "ink-copy";
    Object.assign(copy.style, {
      position: "fixed", zIndex: "2147483647", pointerEvents: "none", overflow: shortened ? "hidden" : "visible", color: "#ff00ff",
      left: `${r.left + el.clientLeft + parseFloat(s.paddingLeft)}px`, top: `${r.top + el.clientTop + parseFloat(s.paddingTop) - room}px`,
      width: `${el.clientWidth - parseFloat(s.paddingLeft) - parseFloat(s.paddingRight)}px`,
      paddingTop: `${room}px`, paddingBottom: `${room}px`, textOverflow: shortened ? "ellipsis" : "clip",
      font: `${s.fontStyle} ${s.fontWeight} ${s.fontSize} / ${s.lineHeight} ${s.fontFamily}`,
      whiteSpace: el.tagName === "TEXTAREA" ? "pre-wrap" : "pre", direction: s.direction, textAlign: s.textAlign,
    });
    copy.textContent = el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement ? el.value || el.placeholder : el.textContent;
    document.body.append(copy);
  }, sel);
  await page.waitForTimeout(60);
  const whole = await inkRows(page, inside(left, box.y - 80, right - left, box.height + 160));
  await page.evaluate((sel) => {
    document.querySelector(sel).removeAttribute("data-ink-hide");
    document.getElementById("ink-copy")?.remove();
  }, sel);
  const lost = drawn && whole ? Math.max(0, (whole.bottom - whole.top) - (drawn.bottom - drawn.top)) : drawn ? 0 : Infinity;
  return { height: box.height, lost: Math.round(lost * 10) / 10 };
}

/** Every field on the page now, measured; `only` limits it to the focused one (its state is what changed). */
async function measureAll(page, label, onlyFocused = false) {
  const fields = await markFields(page);
  const focused = await page.evaluate(() => document.activeElement?.getAttribute("data-ink-field") ?? null);
  const results = new Map();
  for (const field of fields) {
    if (onlyFocused && String(field.index) !== focused) continue;
    const m = await measure(page, field.index);
    if (m.skipped) {
      console.log(`  ${label}: “${field.name}” ${m.skipped} (not measured)`);
      continue;
    }
    results.set(field.name, m);
    const note = `${label}: “${field.name}” ${m.height} px, ink lost ${m.lost} px`;
    console.log(`  ${note}`);
    if (m.lost > 0.5) problems.push(`${note} (cut)`);
  }
  // Measuring moved focus nowhere, but a blur or a click could have: put it back.
  if (focused !== null) await page.locator(`[data-ink-field="${focused}"]`).focus();
  return results;
}

/**
 * The room over and under the words of every control on the controls' page: their words in magenta as the control draws
 * them, then once more with nothing clipped (what is missing in the first picture was cut). Neighbours take turns, so
 * the strokes of one menu row are never read as the next one's.
 */
async function controlRooms(page) {
  await page.addStyleTag({ content: "[data-ink] svg { visibility: hidden !important; } [data-ink-free] [data-control] * { overflow: visible !important; }" });
  const { width } = page.viewportSize();
  const read = async (turn, free) => {
    const boxes = await page.evaluate(([turn, free]) => {
      document.documentElement.toggleAttribute("data-ink-free", free);
      return [...document.querySelectorAll("[data-control]")].flatMap((line) => [...line.querySelectorAll(line.dataset.box)].flatMap((el, i) => {
        const part = line.dataset.part ? el.querySelector(line.dataset.part) : el;
        part.toggleAttribute("data-ink", i % 2 === turn);
        const r = el.getBoundingClientRect();
        // A line along one edge (a chosen tab's) is no room for words.
        const { borderTopWidth: head, borderBottomWidth: foot } = getComputedStyle(el), edges = parseFloat(head) - parseFloat(foot);
        return i % 2 === turn ? [{ control: line.dataset.control, words: part.innerText.trim().split("\n")[0] || part.dataset.keys, x: r.left, y: r.top, width: r.width, height: r.height, edges }] : [];
      }));
    }, [turn, free]);
    await page.waitForTimeout(100);
    const png = (await page.screenshot()).toString("base64");
    const ink = await inkIn(page, png, width, boxes.map((b) => ({ ...b, y: b.y - 14, height: b.height + 28 })));
    return boxes.map((b, i) => ({ ...b, ink: ink[i] }));
  };
  const rooms = [];
  for (const turn of [0, 1]) {
    const drawn = await read(turn, false);
    const whole = await read(turn, true);
    drawn.forEach((b, i) => {
      if (!b.ink || !whole[i].ink) return problems.push(`${b.control}: “${b.words}” isn't drawn`);
      const tall = (ink) => ink.bottom - ink.top;
      rooms.push({ ...b, over: b.ink.top - b.y, under: b.y + b.height - b.ink.bottom, lost: Math.max(0, tall(whole[i].ink) - tall(b.ink)) });
    });
  }
  await page.evaluate(() => {
    document.documentElement.removeAttribute("data-ink-free");
    document.querySelectorAll("[data-ink]").forEach((el) => el.removeAttribute("data-ink"));
  });
  return rooms;
}

/** Heights at rest and focused must be the same (nothing jumps when a field takes focus). */
function sameHeights(label, rest, focused) {
  for (const [name, m] of focused) {
    const before = rest.get(name);
    if (before && Math.abs(before.height - m.height) > 0.5) problems.push(`${label}: “${name}” is ${before.height} px at rest and ${m.height} px focused`);
  }
}

const shot = async (page, platform, scene, state, theme) => {
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(300);
  await page.screenshot({ path: join(out, `${platform}-${scene}-${state}-${theme}.png`) });
  const at = await page.evaluate(() => `${document.documentElement.lang || "-"}/${document.documentElement.dir || "-"}`);
  const expected = lang === "ur" ? "ur/rtl" : "en/ltr";
  if (at !== expected && !(lang === "en" && at.endsWith("/-"))) problems.push(`${platform}-${scene}-${state}-${theme}: <html> is ${at}, not ${expected}`);
};

const blur = (page) => page.evaluate(() => (document.activeElement instanceof HTMLElement ? document.activeElement.blur() : undefined));

/** The screens fixture on `screen` (and `extra`, "&assistant=1"), in this run's language, as on `platform`. */
async function fixture(browser, platform, theme, screen, extra = "") {
  const page = await browser.newPage({ viewport: { width: 1280, height: 800 }, deviceScaleFactor: 2, reducedMotion: "reduce", colorScheme: theme });
  page.setDefaultTimeout(120_000);
  await page.addInitScript((mac) => Object.defineProperty(navigator, "platform", { value: mac ? "MacIntel" : "Win32", configurable: true }), platform === "macos");
  const where = platform === "windows" ? "&platform=windows" : "&platform=macos&computer=macos&lights=1";
  const urdu = lang === "ur" ? ",v21_urdu&applang=ur" : "";
  await page.goto(`${base}scripts/screens/index.html?screen=${screen}${extra}&plan=pro&theme=${theme}${where}&uiflags=${FLAGS},${LAUNCH_FLAGS},row_menu_v2,labels_v2${urdu}`);
  await page.locator('nav[data-nav="main"]').waitFor();
  if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(1000);
  await page.mouse.move(0, 0);
  await page.addStyleTag({ content: INK_STYLE });
  return page;
}

/** The Assistant's interview prep in the screens fixture (the Frontend developer interview: its boxes and sent items). */
async function prep(browser, platform, theme) {
  const page = await fixture(browser, platform, theme, "library", "&assistant=1");
  await page.locator('.el-rail__item[data-place="coach"]').first().click();
  await page.locator('[data-v2="assistant"]').waitFor();
  await page.locator(".el-row", { hasText: "Frontend developer" }).first().click();
  await page.locator('[data-v2="assistant-prep"]').waitFor();
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(500);
  return page;
}

const SCENES = {
  /** Every other control on its own page: the room over and under its words, and that it draws them whole. */
  async controls(browser, platform, theme, label) {
    const page = await browser.newPage({ viewport: { width: 1600, height: 2300 }, deviceScaleFactor: 2, reducedMotion: "reduce", colorScheme: theme });
    await page.goto(`${base}scripts/screens/urduFields.html?part=controls&platform=${platform}&theme=${theme}&lang=${lang}`);
    await page.locator('[data-ready="true"]').waitFor();
    await page.evaluate(() => document.fonts.ready);
    await page.addStyleTag({ content: INK_STYLE });
    // The whole page in one picture: the words are read from it.
    await page.setViewportSize({ width: 1600, height: await page.evaluate(() => document.documentElement.scrollHeight) });
    await shot(page, platform, "controls", "rest", theme);
    const byControl = Map.groupBy(await controlRooms(page), (r) => r.control);
    for (const [control, rooms] of byControl) {
      const px = (n) => Math.round(n * 10) / 10;
      const middle = (key) => px(rooms.map((r) => r[key]).sort((a, b) => a - b)[rooms.length >> 1]);
      const least = (key) => px(Math.min(...rooms.map((r) => r[key])));
      const off = px(Math.abs(middle("over") - middle("under") - rooms[0].edges)), allowed = KNOWN[`${platform} ${control}`] ?? LIMIT;
      const note = `${label} ${control}, ${px(rooms[0].height)} px: ${middle("over")} over its words and ${middle("under")} under them (least ${least("over")} and ${least("under")})`;
      console.log(`  ${note}${off > LIMIT ? `, off the middle by ${off}` : ""}`);
      if (lang === "ur" && off > allowed) problems.push(`${note}: ${off} px apart, ${allowed} at most`);
      for (const r of rooms) if (r.lost > 0.5) problems.push(`${label} ${control}: “${r.words}” ink lost ${px(r.lost)} px (cut)`);
    }
    await page.close();
  },
  /** Every shared field on its own page, at rest; then each one focused in turn (the picture: the title's). */
  async fields(browser, platform, theme, label) {
    const page = await browser.newPage({ viewport: { width: 1024, height: 900 }, deviceScaleFactor: 2, reducedMotion: "reduce", colorScheme: theme });
    await page.goto(`${base}scripts/screens/urduFields.html?platform=${platform}&theme=${theme}&lang=${lang}&values=${words}`);
    await page.locator('[data-ready="true"]').waitFor();
    await page.evaluate(() => document.fonts.ready);
    await page.addStyleTag({ content: INK_STYLE });
    await shot(page, platform, "fields", "rest", theme);
    const rest = await measureAll(page, `${label} fields at rest`);
    const focused = new Map();
    for (const probe of ["search-empty", "search-query", "rename", "form-name", "form-company", "form-brief", "menu-search"]) {
      await page.locator(`[data-probe="${probe}"]`).click();
      for (const [name, m] of await measureAll(page, `${label} fields, ${probe} focused`, true)) focused.set(name, m);
    }
    sameHeights(`${label} fields`, rest, focused);
    await page.locator('[data-probe="rename"]').click();
    await shot(page, platform, "fields", "focused", theme);
    await page.close();
  },
  /** Settings' search in its panel: its placeholder at rest, then a search typed in it. */
  async settings(browser, platform, theme, label) {
    const page = await fixture(browser, platform, theme, "settings");
    const search = page.locator(".el-panel__search input").first();
    await search.waitFor();
    await shot(page, platform, "settings", "rest", theme);
    const rest = await measureAll(page, `${label} settings at rest`);
    await search.fill(WORDS.settings);
    await shot(page, platform, "settings", "focused", theme);
    const focused = await measureAll(page, `${label} settings, typed and focused`, true);
    await blur(page);
    const typed = await measureAll(page, `${label} settings, typed, at rest`);
    sameHeights(`${label} settings`, typed, focused);
    if (oneLanguage) sameHeights(`${label} settings (empty)`, rest, focused);
    await page.close();
  },
  /** A recording's Rename dialog (a press on its title) with a new title typed: focused, then not. */
  async rename(browser, platform, theme, label) {
    const page = await fixture(browser, platform, theme, "library");
    await page.locator(".el-recording__title").first().click();
    const field = page.getByRole("dialog").locator("input").first();
    await field.waitFor();
    await field.fill(WORDS.rename);
    await page.waitForTimeout(300);
    await shot(page, platform, "rename", "focused", theme);
    const focused = await measureAll(page, `${label} rename, focused`, true);
    await blur(page);
    await shot(page, platform, "rename", "rest", theme);
    const rest = await measureAll(page, `${label} rename at rest`);
    sameHeights(`${label} rename`, rest, focused);
    await page.close();
  },
  /** Ask's question (a TextArea): its placeholder at rest, then a question on two lines typed in it. */
  async ask(browser, platform, theme, label) {
    const page = await fixture(browser, platform, theme, "library");
    await page.locator('.el-rail__item[data-place="ask"]').first().click();
    const question = page.locator('[data-v2="ask"] textarea').first();
    await question.waitFor();
    await blur(page);
    await page.waitForTimeout(300);
    await shot(page, platform, "ask", "rest", theme);
    const rest = await measureAll(page, `${label} ask at rest`);
    await question.fill(WORDS.ask);
    await shot(page, platform, "ask", "focused", theme);
    const focused = await measureAll(page, `${label} ask, typed and focused`, true);
    if (oneLanguage) sameHeights(`${label} ask`, rest, focused);
    await page.close();
  },
  /** A row's Labels list (the row's chevron, then Labels) with a label's name typed in its search field. */
  async labels(browser, platform, theme, label) {
    const page = await fixture(browser, platform, theme, "library");
    await page.locator(".el-page__back").first().click();
    const row = page.locator(".el-lib-list li.el-rec--menu-v2").first();
    await row.waitFor();
    await row.hover();
    await row.locator(".el-rec__chevron").click();
    // A hover opens it (a click after the hover would close it again).
    await page.locator(".el-menu--row").first().getByRole("menuitem", { name: lang === "ur" ? "لیبلز" : "Labels" }).hover();
    const field = page.locator(".el-menu__search-field").first();
    await field.waitFor();
    await field.fill(WORDS.labels);
    await page.waitForTimeout(300);
    await shot(page, platform, "labels", "focused", theme);
    await measureAll(page, `${label} labels, typed and focused`, true);
    await page.close();
  },
  /** The Assistant's interview prep: a box's Composer field, its placeholder at rest, then words typed (focused, then not). */
  async composer(browser, platform, theme, label) {
    const page = await prep(browser, platform, theme);
    const field = page.locator(".el-box__field").first();
    await field.waitFor();
    await blur(page);
    await shot(page, platform, "composer", "rest", theme);
    await measureAll(page, `${label} composer at rest`);
    await field.fill(WORDS.composer);
    await shot(page, platform, "composer", "focused", theme);
    const focused = await measureAll(page, `${label} composer, typed and focused`, true);
    await blur(page);
    const typed = await measureAll(page, `${label} composer, typed, at rest`);
    sameHeights(`${label} composer`, typed, focused);
    await page.close();
  },
  /** A sent item's words being edited (its menu, then Edit), with new words typed: focused, then not. */
  async bubble(browser, platform, theme, label) {
    const page = await prep(browser, platform, theme);
    const item = page.locator(".el-bubble").first();
    await item.waitFor();
    await item.locator("button").last().click();
    await page.getByRole("menuitem", { name: lang === "ur" ? "ترمیم کریں" : "Edit" }).first().click();
    const field = page.locator(".el-bubble__field").first();
    await field.waitFor();
    await field.fill(WORDS.bubble);
    await page.waitForTimeout(300);
    await shot(page, platform, "bubble", "focused", theme);
    const focused = await measureAll(page, `${label} bubble, typed and focused`, true);
    await blur(page);
    await shot(page, platform, "bubble", "rest", theme);
    const rest = await measureAll(page, `${label} bubble at rest`);
    sameHeights(`${label} bubble`, rest, focused);
    await page.close();
  },
  /**
   * A transcript line being edited (Edit text, then the line): in Urdu an Urdu recording's line ("Invoice questions"),
   * in English an English one's ("Kick-off: Contoso website"); the words typed over it: focused, then not.
   */
  async line(browser, platform, theme, label) {
    const page = await fixture(browser, platform, theme, "library");
    await page.locator(".el-page__back").first().click();
    await page.locator(".el-lib-list li", { hasText: lang === "ur" ? "Invoice questions" : "Kick-off: Contoso website" }).first().click();
    await page.getByRole("button", { name: lang === "ur" ? "متن میں ترمیم" : "Edit text" }).first().click();
    await page.locator(".el-line-edit").first().click();
    const field = page.locator(".el-line-editor").first();
    await field.waitFor();
    await field.fill(WORDS.line);
    await page.waitForTimeout(300);
    await shot(page, platform, "line", "focused", theme);
    const focused = await measureAll(page, `${label} line, typed and focused`, true);
    // Leaving the line saves it: its height is measured while it is still the editor (focus moved by the script).
    await page.close();
    if (!focused.size) problems.push(`${label} line: the line editor wasn't measured`);
  },
  /** The title row's search over the Library's list: its placeholder at rest, focused with its scope, a search typed. */
  async titlerow(browser, platform, theme, label) {
    const page = await fixture(browser, platform, theme, "library");
    await page.locator(".el-page__back").first().click();
    const field = page.locator(".el-titlerow__field").first();
    await field.waitFor();
    await page.waitForTimeout(300);
    await shot(page, platform, "titlerow", "rest", theme);
    const rest = await measureAll(page, `${label} title row at rest`);
    await field.click();
    await page.waitForTimeout(300);
    const scoped = await measureAll(page, `${label} title row, focused`);
    await field.fill(WORDS.titlerow);
    await page.waitForTimeout(300);
    await shot(page, platform, "titlerow", "focused", theme);
    const focused = await measureAll(page, `${label} title row, typed and focused`);
    sameHeights(`${label} title row`, rest, scoped);
    if (oneLanguage) sameHeights(`${label} title row (typed)`, rest, focused);
    await page.close();
  },
  /** The command palette (⌘K or Ctrl+K, from the title row as v2 has it): its placeholder, then a search typed. */
  async palette(browser, platform, theme, label) {
    const page = await fixture(browser, platform, theme, "library");
    await page.locator(".el-page__back").first().click();
    await page.locator(".el-titlerow__field").first().waitFor();
    await page.keyboard.press(platform === "macos" ? "Meta+k" : "Control+k");
    const field = page.locator(".palette-input").first();
    await field.waitFor();
    await page.waitForTimeout(300);
    await shot(page, platform, "palette", "rest", theme);
    const rest = await measureAll(page, `${label} palette, empty`, true);
    await field.fill(WORDS.palette);
    await page.waitForTimeout(300);
    await shot(page, platform, "palette", "focused", theme);
    const focused = await measureAll(page, `${label} palette, typed`, true);
    if (oneLanguage) sameHeights(`${label} palette`, rest, focused);
    await page.close();
  },
};

try {
  for (const platform of platforms) {
    // The Mac app draws in WebKit (WKWebView), Windows in Chromium (WebView2): each platform's pictures in its engine.
    const browser = await (platform === "macos" ? webkit : chromium).launch();
    try {
      for (const theme of themes) {
        for (const [scene, run] of Object.entries(SCENES)) {
          if (wanted && !wanted.includes(scene)) continue;
          const label = `${platform} ${theme} ${lang}`;
          console.log(`${label}: ${scene}`);
          try {
            await run(browser, platform, theme, label);
          } catch (error) {
            problems.push(`${label} ${scene}: ${error.message.split("\n")[0]}`);
          }
        }
      }
    } finally {
      await browser.close();
    }
  }
} finally {
  await server.close();
}
if (problems.length) {
  console.error(`\n${problems.join("\n")}`);
  process.exit(1);
}
console.log(`\nNo field cut its words or changed height${lang === "ur" ? ", and every control has its words in the middle" : ""}; pictures in ${out}`);
