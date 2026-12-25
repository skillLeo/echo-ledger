// Desktop Urdu: the shared text fields (v2 TextField, SearchField and TextArea, the menus' search field) never cut
// Nastaliq, focused or not, and keep their height when focused. A field draws its line inside a box of its own that clips
// at the line's edges, whatever its padding, and Nastaliq reaches far past an ordinary line: up to about 35 px above its
// baseline at 16 px where a word starts with ک or گ ("کیجیے"), almost 10 px below for a ے or a final م, and about 6 px
// past where the words start for a starting ک's stroke.
// Scenes: the fields' own page (scripts/screens/urduFields.html: every shared field, Urdu words with those strokes); in
// the screens fixture (every v2 flag; in Urdu v21_urdu on and the account's language Urdu, "&applang=ur") Settings'
// search, a recording's Rename dialog, Ask's question and a row's Labels list with its search field. Each is pictured at
// rest and focused, light and dark, on a Mac in WebKit (the engine of the Mac app's web view) and on Windows in Chromium
// (WebView2's engine). Each visible field is measured in both states: its height, and its words' ink against the same
// words drawn unclipped in its font, size and line height. Saves <out>/<platform>-<scene>-<state>-<theme>.png (out:
// docs/design/screens/desktop/urdu-fields/<lang> unless --out says) and fails when a field loses more than half a pixel
// of ink or its height changes with focus.
//   node scripts/urduFields.mjs [--lang=ur|en] [--out=<folder>] [--only=macos,windows] [--themes=light,dark] [--scenes=fields,settings]
import { createServer } from "vite";
import { chromium, webkit } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const arg = (name) => process.argv.find((a) => a.startsWith(`--${name}=`))?.slice(name.length + 3);
const lang = arg("lang") === "en" ? "en" : "ur";
const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = resolve(arg("out") ?? join(desktop, "..", "docs", "design", "screens", "desktop", "urdu-fields", lang));
const platforms = (arg("only") ?? "macos,windows").split(",");
const themes = (arg("themes") ?? "light,dark").split(",");
const wanted = arg("scenes")?.split(",");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

/** What each scene types: Urdu with the tallest strokes up front (a starting ک or گ) and deep ones (ے), or English. */
const WORDS = lang === "ur"
  ? { settings: "کیسے ریکارڈ کریں", rename: "گفتگو: کمپنی کے ساتھ ہفتے کی میٹنگ", labels: "گھر",
    ask: "کیسے طے ہوا کہ کمپنی ادائیگی مارچ میں کرے گی؟\nگفتگو کا خلاصہ بھی بتائیں۔" }
  : { settings: "How to record", rename: "Talk: weekly meeting with the company", labels: "Home",
    ask: "How was it agreed that the company pays in March?\nAlso give a summary of the talk." };

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5291, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
await mkdir(out, { recursive: true });
const problems = [];

/** The fields on the page now: text inputs and text areas that are drawn and say something (a value or a placeholder). */
const markFields = (page) => page.evaluate(() => {
  const fields = [...document.querySelectorAll("input, textarea")].filter((el) => {
    if (el instanceof HTMLInputElement && !["text", "search", "email", "url", "tel", "password", ""].includes(el.type)) return false;
    const r = el.getBoundingClientRect();
    const s = getComputedStyle(el);
    return r.width > 8 && r.height > 8 && s.visibility === "visible" && Number(s.opacity) > 0.05 && (el.value || el.placeholder).trim() !== "";
  });
  document.querySelectorAll("[data-ink-field]").forEach((el) => el.removeAttribute("data-ink-field"));
  return fields.map((el, i) => {
    el.setAttribute("data-ink-field", String(i));
    return { index: i, name: el.getAttribute("aria-label") || el.labels?.[0]?.textContent?.trim() || el.placeholder || el.tagName.toLowerCase() };
  });
});

const INK_STYLE = `[data-ink], [data-ink]::placeholder { color: #ff00ff !important; -webkit-text-fill-color: #ff00ff !important; caret-color: transparent !important; opacity: 1 !important; }
[data-ink-hide], [data-ink-hide]::placeholder { color: transparent !important; -webkit-text-fill-color: transparent !important; caret-color: transparent !important; }`;

/** The rows a magenta ink covers in a part of the window (CSS px), read back from a picture of it. */
async function inkRows(page, clip) {
  const png = (await page.screenshot({ clip })).toString("base64");
  return page.evaluate(async ({ png, clip }) => {
    const img = new Image();
    img.src = `data:image/png;base64,${png}`;
    await img.decode();
    const canvas = document.createElement("canvas");
    canvas.width = img.width;
    canvas.height = img.height;
    const ctx = canvas.getContext("2d");
    ctx.drawImage(img, 0, 0);
    const d = ctx.getImageData(0, 0, canvas.width, canvas.height).data;
    const scale = img.width / clip.width;
    let top = null;
    let bottom = null;
    for (let y = 0; y < canvas.height; y++) {
      for (let x = 0; x < canvas.width; x++) {
        const i = (y * canvas.width + x) * 4;
        if (d[i] > 150 && d[i + 2] > 150 && d[i + 1] < 110 && d[i] - d[i + 1] > 80) { top ??= y; bottom = y; break; }
      }
    }
    return top === null ? null : { top: clip.y + top / scale, bottom: clip.y + (bottom + 1) / scale };
  }, { png, clip });
}

/**
 * One field's height and the ink it loses: its words drawn in magenta as the field draws them, then hidden and drawn
 * again over it in a plain box that clips nothing (its font, size, line height, direction and width), the two inks'
 * heights compared. The box is the field's own, or the bordered box it sits in (.el-input).
 */
async function measure(page, index) {
  const sel = `[data-ink-field="${index}"]`;
  const box = await page.evaluate((sel) => {
    const el = document.querySelector(sel);
    const frame = el.closest(".el-input") ?? el;
    const r = frame.getBoundingClientRect();
    return { x: r.left, y: r.top, width: r.width, height: r.height };
  }, sel);
  const clip = { x: Math.max(0, box.x - 24), y: Math.max(0, box.y - 40), width: box.width + 48, height: box.height + 80 };
  await page.evaluate((sel) => document.querySelector(sel).setAttribute("data-ink", ""), sel);
  await page.waitForTimeout(60);
  const drawn = await inkRows(page, clip);
  await page.evaluate((sel) => {
    const el = document.querySelector(sel);
    el.removeAttribute("data-ink");
    el.setAttribute("data-ink-hide", "");
    const s = getComputedStyle(el);
    const r = el.getBoundingClientRect();
    const copy = document.createElement("div");
    copy.id = "ink-copy";
    Object.assign(copy.style, {
      position: "fixed", zIndex: "2147483647", pointerEvents: "none", overflow: "visible", color: "#ff00ff",
      left: `${r.left + el.clientLeft + parseFloat(s.paddingLeft)}px`, top: `${r.top + el.clientTop + parseFloat(s.paddingTop)}px`,
      width: `${el.clientWidth - parseFloat(s.paddingLeft) - parseFloat(s.paddingRight)}px`,
      font: `${s.fontStyle} ${s.fontWeight} ${s.fontSize} / ${s.lineHeight} ${s.fontFamily}`,
      whiteSpace: el.tagName === "TEXTAREA" ? "pre-wrap" : "pre", direction: s.direction, textAlign: s.textAlign,
    });
    copy.textContent = el.value || el.placeholder;
    document.body.append(copy);
  }, sel);
  await page.waitForTimeout(60);
  const whole = await inkRows(page, { ...clip, y: Math.max(0, clip.y - 40), height: clip.height + 80 });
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
    results.set(field.name, m);
    const note = `${label}: “${field.name}” ${m.height} px, ink lost ${m.lost} px`;
    console.log(`  ${note}`);
    if (m.lost > 0.5) problems.push(`${note} (cut)`);
  }
  // Measuring moved focus nowhere, but a blur or a click could have: put it back.
  if (focused !== null) await page.locator(`[data-ink-field="${focused}"]`).focus();
  return results;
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

/** The screens fixture on `screen`, in this run's language, as on `platform`. */
async function fixture(browser, platform, theme, screen) {
  const page = await browser.newPage({ viewport: { width: 1280, height: 800 }, deviceScaleFactor: 2, reducedMotion: "reduce", colorScheme: theme });
  page.setDefaultTimeout(120_000);
  await page.addInitScript((mac) => Object.defineProperty(navigator, "platform", { value: mac ? "MacIntel" : "Win32", configurable: true }), platform === "macos");
  const where = platform === "windows" ? "&platform=windows" : "&platform=macos&computer=macos&lights=1";
  const urdu = lang === "ur" ? ",v21_urdu&applang=ur" : "";
  await page.goto(`${base}scripts/screens/index.html?screen=${screen}&plan=pro&theme=${theme}${where}&uiflags=${FLAGS},${LAUNCH_FLAGS},row_menu_v2,labels_v2${urdu}`);
  await page.locator('nav[data-nav="main"]').waitFor();
  if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(1000);
  await page.mouse.move(0, 0);
  await page.addStyleTag({ content: INK_STYLE });
  return page;
}

const SCENES = {
  /** Every shared field on its own page, at rest; then each one focused in turn (the picture: the title's). */
  async fields(browser, platform, theme, label) {
    const page = await browser.newPage({ viewport: { width: 1024, height: 900 }, deviceScaleFactor: 2, reducedMotion: "reduce", colorScheme: theme });
    await page.goto(`${base}scripts/screens/urduFields.html?platform=${platform}&theme=${theme}&lang=${lang}`);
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
    sameHeights(`${label} settings (empty)`, rest, focused);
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
    sameHeights(`${label} ask`, rest, focused);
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
console.log(`\nNo field cut its words or changed height; pictures in ${out}`);
