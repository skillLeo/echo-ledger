// Pictures of the call window's caption looks (MC-01): the states page (scripts/screens/madadStates.html) in the
// Mac engine (WebKit) and the Windows engine (Chromium, as WebView2), dark and light, at the design pictures' size
// (1440 x 900 at 1.5). Board "moments" is design picture 04; board "looks" is every state in each language. Each
// picture also has its measures (measures.json): every caption row's words are drawn alone in magenta and read back
// from a picture, so the ink's real top and bottom (Nastaliq's tall strokes and deep tails) are numbers, not a look:
// ink that reaches into the row above or below, or past the line's own box, is reported. The method is
// scripts/urduFields.mjs's. Board "wave" is the red wave under the deepest letters of each language at every caption
// size: the free space between the wave and the letters above and below it is measured in each theme, and a wave that
// touches one ends the run with an error.
//   node scripts/madadShots.mjs <outdir> [--engines=webkit,chromium] [--themes=dark,light] [--boards=moments,looks-ar,wave-ar]
import { createServer } from "vite";
import { chromium, webkit } from "playwright";
import { mkdir, writeFile } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2];
if (!out || out.startsWith("--")) throw new Error("give an output folder");
const arg = (name, dflt) => (process.argv.find((a) => a.startsWith(`--${name}=`))?.split("=")[1] ?? dflt).split(",");
const engines = arg("engines", "webkit,chromium");
const themes = arg("themes", "dark,light");
const boards = arg("boards", "moments,looks-en,looks-ar,looks-ur,wave-en,wave-ar,wave-ur");
await mkdir(out, { recursive: true });

const PAGES = [
  ["moments", "board=moments"],
  ["looks-en", "board=looks&lang=en"],
  ["looks-ar", "board=looks&lang=ar"],
  ["looks-ur", "board=looks&lang=ur"],
  ["wave-en", "board=wave&lang=en"],
  ["wave-ar", "board=wave&lang=ar"],
  ["wave-ur", "board=wave&lang=ur"],
].filter(([name]) => boards.includes(name));

/** The least free space between the red wave and a letter, in CSS px. */
const FREE = 0.5;

const INK_STYLE = `.mdw-ink-mode *, .mdw-ink-mode *::before, .mdw-ink-mode *::after { color: transparent !important; -webkit-text-fill-color: transparent !important; text-decoration-color: transparent !important; background: transparent !important; box-shadow: none !important; border-color: transparent !important; stroke: transparent !important; }
.mdw-ink-mode [data-ink], .mdw-ink-mode [data-ink] * { color: #ff00ff !important; -webkit-text-fill-color: #ff00ff !important; opacity: 1 !important; }
.mdw-ink-mode .mdw-dots i { background: transparent !important; }`;

/** The rows a magenta ink covers in a part of the page (CSS px), read back from a picture of it. */
async function inkRows(page, clip) {
  const png = (await page.screenshot({ clip, fullPage: true })).toString("base64");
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

/** Each caption row's ink against its own box and its neighbours in the line: how far it reaches into the row above
 *  (or the line above) and below. Positive numbers are a collision. */
async function inkReport(page) {
  await page.addStyleTag({ content: INK_STYLE });
  const rows = await page.evaluate(() => {
    document.documentElement.classList.add("mdw-ink-mode");
    const els = [...document.querySelectorAll(".mdw-line .mdw-big, .mdw-line .mdw-small, .mdw-line .mdw-note")];
    return els.map((el, i) => {
      el.setAttribute("data-ink-row", String(i));
      const box = el.getBoundingClientRect();
      const prev = el.previousElementSibling?.getBoundingClientRect() ?? el.closest(".mdw-line")?.previousElementSibling?.getBoundingClientRect();
      const next = el.nextElementSibling?.getBoundingClientRect() ?? el.closest(".mdw-line")?.nextElementSibling?.getBoundingClientRect();
      return { i, kind: el.className.split(" ")[0], lang: el.getAttribute("lang"), text: el.textContent.slice(0, 24), top: box.top + scrollY, bottom: box.bottom + scrollY, left: box.left, width: box.width,
        prevBottom: prev ? prev.bottom + scrollY : null, nextTop: next ? next.top + scrollY : null };
    });
  });
  const out = [];
  for (const r of rows) {
    await page.evaluate((i) => document.querySelectorAll("[data-ink-row]").forEach((el) => el.toggleAttribute("data-ink", el.getAttribute("data-ink-row") === String(i))), r.i);
    const clip = { x: Math.max(0, r.left - 8), y: Math.max(0, r.top - 48), width: r.width + 16, height: r.bottom - r.top + 96 };
    const ink = await inkRows(page, clip);
    if (!ink) continue;
    out.push({ ...r, inkTop: +ink.top.toFixed(1), inkBottom: +ink.bottom.toFixed(1),
      intoAbove: r.prevBottom === null ? null : +(r.prevBottom - ink.top).toFixed(1),
      intoBelow: r.nextTop === null ? null : +(ink.bottom - r.nextTop).toFixed(1),
      pastTop: +(r.top - ink.top).toFixed(1), pastBottom: +(ink.bottom - r.bottom).toFixed(1) });
  }
  return out;
}

const WAVE_STYLE = `[data-see] *, [data-see] *::before, [data-see] *::after { color: transparent !important; -webkit-text-fill-color: transparent !important; text-decoration-color: transparent !important; box-shadow: none !important; border-color: transparent !important; stroke: transparent !important; transition: none !important; animation: none !important; }
[data-see] .mdw-line :not(.mdw-w), [data-see]:not([data-see="wave"]) .mdw-w { background: none !important; }
[data-see="worn"] .mdw-w, [data-see="worn"] .mdw-w * { -webkit-text-fill-color: #ff00ff !important; opacity: 1 !important; }
[data-see="rest"] .mdw-line, [data-see="rest"] .mdw-line * { -webkit-text-fill-color: #ff00ff !important; opacity: 1 !important; }
[data-see="rest"] :is(.mdw-w, .mdw-note), [data-see="rest"] :is(.mdw-w, .mdw-note) * { -webkit-text-fill-color: transparent !important; }
[data-see="note"] .mdw-note, [data-see="note"] .mdw-note * { -webkit-text-fill-color: #ff00ff !important; opacity: 1 !important; }`;

/** The red wave of every word in doubt against the letters: the free space (CSS px) over it, to the letters of the
 *  words it stands under, and under it, to the note and to the words that come next (the second row, the small row).
 *  Zero or less is a touch. Five pictures of the page: nothing, only the waves, only the words in doubt, only the notes,
 *  only the other words; what differs from the first one is ink. */
async function waveReport(page) {
  await page.addStyleTag({ content: WAVE_STYLE });
  const shots = {};
  for (const see of ["nothing", "wave", "worn", "note", "rest"]) {
    await page.evaluate((v) => document.documentElement.setAttribute("data-see", v), see);
    shots[see] = (await page.screenshot({ fullPage: true })).toString("base64");
  }
  return page.evaluate(async (shots) => {
    const pixels = {};
    let width = 0;
    let scale = 1;
    for (const [see, png] of Object.entries(shots)) {
      const img = new Image();
      img.src = `data:image/png;base64,${png}`;
      await img.decode();
      const canvas = Object.assign(document.createElement("canvas"), { width: img.width, height: img.height });
      const ctx = canvas.getContext("2d");
      ctx.drawImage(img, 0, 0);
      pixels[see] = ctx.getImageData(0, 0, img.width, img.height).data;
      width = img.width;
      scale = img.width / document.documentElement.clientWidth;
    }
    const inked = (see, x, y) => {
      const i = (y * width + x) * 4;
      return [0, 1, 2].some((c) => Math.abs(pixels[see][i + c] - pixels.nothing[i + c]) > 60);
    };
    const words = [];
    for (const el of document.querySelectorAll('.mdw-w:is([data-look="checking"], [data-look="ask"], [data-look="unsure"])')) {
      for (const box of el.getClientRects()) {
        const left = Math.ceil(box.left * scale);
        const right = Math.floor(box.right * scale);
        const top = Math.floor((box.top + scrollY) * scale);
        const bottom = Math.ceil((box.bottom + scrollY) * scale);
        let over = Infinity;
        const under = { note: Infinity, rest: Infinity };
        let seen = 0;
        for (let x = left; x < right; x++) {
          let a = null;
          let b = null;
          for (let y = top; y <= bottom; y++) if (inked("wave", x, y)) { a ??= y; b = y; }
          if (a === null) continue;
          seen++;
          for (let y = b; y > top; y--) if (inked("worn", x, y)) { over = Math.min(over, a - y - 1); break; }
          for (const what of ["note", "rest"]) for (let y = a; y < b + 40 * scale; y++) if (inked(what, x, y)) { under[what] = Math.min(under[what], y - b - 1); break; }
        }
        const px = (n) => (n === Infinity ? null : +(n / scale).toFixed(1));
        words.push({ row: el.closest("[data-wave]")?.dataset.wave, text: el.textContent, face: el.closest("[data-face]")?.dataset.face, drawn: seen > 0, over: px(over), note: px(under.note), under: px(under.rest) });
      }
    }
    return words;
  }, shots);
}

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5232, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const report = [];
/** One board in one engine and theme: its picture and its measures. */
async function take(browser, engine, theme, name, query) {
  const platform = engine === "webkit" ? "macos" : "windows";
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1.5, colorScheme: theme, reducedMotion: "reduce" });
  const errors = [];
  page.on("pageerror", (e) => errors.push(e.message));
  page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
  await page.goto(`${base}scripts/screens/madadStates.html?${query}&theme=${theme}&platform=${platform}`);
  await page.waitForSelector(".mdw-line", { timeout: 20000 });
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(400);
  const picture = `${name}-${theme}-${engine}.png`;
  await page.screenshot({ path: join(out, picture), fullPage: true });
  const fonts = await page.evaluate(() => ({
    faces: [...new Set([...document.querySelectorAll(".mdw-big, .mdw-small")].map((el) => `${el.getAttribute("lang")}: ${getComputedStyle(el).fontFamily.split(",").slice(0, 2).join(",")}`))],
    loaded: [...document.fonts].filter((f) => f.status === "loaded").map((f) => `${f.family} ${f.weight}`),
  }));
  const isWave = name.startsWith("wave-");
  const waves = isWave ? await waveReport(page) : [];
  // The rows' own ink is the same in both themes and needs a picture for each row, so it is read once.
  const ink = !isWave && theme === themes[0] ? await inkReport(page) : [];
  const collisions = ink.filter((r) => (r.intoAbove ?? -1) > 0 || (r.intoBelow ?? -1) > 0);
  await page.close();
  return { picture, errors, rows: ink.length, collisions, ink, waves, ...fonts };
}

try {
  // The first page alone: it makes the server build the page's files once. Then both engines and themes side by side.
  const browsers = await Promise.all(engines.map((engine) => (engine === "webkit" ? webkit : chromium).launch()));
  try {
    const warm = await browsers[0].newPage();
    await warm.goto(`${base}scripts/screens/madadStates.html?board=looks`);
    await warm.waitForSelector(".mdw-line", { timeout: 60000 });
    await warm.close();
    const lanes = engines.flatMap((engine, i) => themes.map((theme) => async () => {
      const taken = [];
      for (const [name, query] of PAGES) taken.push(await take(browsers[i], engine, theme, name, query));
      return taken;
    }));
    report.push(...(await Promise.all(lanes.map((lane) => lane()))).flat());
  } finally {
    await Promise.all(browsers.map((browser) => browser.close()));
  }
} finally {
  await server.close();
}
await writeFile(join(out, "measures.json"), JSON.stringify(report, null, 2));
for (const r of report.filter((r) => !r.waves.length)) console.log(`${r.picture}: ${r.rows || (r.picture.includes(themes[0]) ? "NO" : "the same")} rows measured, ${r.collisions.length} reach a neighbour${r.collisions.length ? ` (${r.collisions.map((c) => `${c.lang} ${c.kind} ${Math.max(c.intoAbove ?? 0, c.intoBelow ?? 0)} px`).join(", ")})` : ""}, ${r.errors.length} errors${r.errors.length ? ` (${r.errors[0]})` : ""}`);

// The wave stands free of the letters over it and of the note under it: a part of a pixel is a touch too, and a word in
// doubt without a wave is a mistake. In a row that goes on in a second one the letters of both rows reach into the same
// place: where a ي stands right over an ا there is no room for a wave. Those are counted, not hidden, and are no mistake.
const waves = report.flatMap((r) => r.waves.map((w) => ({ picture: r.picture, ...w })));
const close = (free) => free !== null && free < FREE;
const touching = waves.filter((w) => !w.drawn || w.over === null || close(w.over) || close(w.note));
for (const w of touching) console.log(`TOUCHES ${w.picture} · ${w.row} · ${w.text}: ${w.drawn ? `${w.over} px free over the wave, ${w.note ?? "nothing"} to the note under it` : "no wave drawn"}`);
if (PAGES.some(([name]) => name.startsWith("wave-"))) {
  console.log(`The red wave: ${waves.length} words in doubt measured, ${touching.length} touch a letter over them or the note, ${waves.filter((w) => close(w.under)).length} come onto the tops of the words below`);
  if (!waves.length || touching.length || report.some((r) => r.waves.length && r.errors.length)) process.exitCode = 1;
}
