// Pictures of the call window's caption looks (MC-01): the states page (scripts/screens/madadStates.html) in the
// Mac engine (WebKit) and the Windows engine (Chromium, as WebView2), dark and light, at the design pictures' size
// (1440 x 900 at 1.5). Board "moments" is design picture 04; board "looks" is every state in each language. Each
// picture also has its measures (measures.json): every caption row's words are drawn alone in magenta and read back
// from a picture, so the ink's real top and bottom (Nastaliq's tall strokes and deep tails) are numbers, not a look:
// ink that reaches into the row above or below, or past the line's own box, is reported. The method is
// scripts/urduFields.mjs's.
//   node scripts/madadShots.mjs <outdir> [--engines=webkit,chromium] [--themes=dark,light]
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
await mkdir(out, { recursive: true });

const PAGES = [
  ["moments", "board=moments"],
  ["looks-en", "board=looks&lang=en"],
  ["looks-ar", "board=looks&lang=ar"],
  ["looks-ur", "board=looks&lang=ur"],
];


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

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5232, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const report = [];
try {
  for (const engine of engines) {
    const browser = await (engine === "webkit" ? webkit : chromium).launch();
    try {
      for (const theme of themes) {
        for (const [name, query] of PAGES) {
          const platform = engine === "webkit" ? "macos" : "windows";
          const page = await browser.newPage({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1.5, colorScheme: theme, reducedMotion: "reduce" });
          const errors = [];
          page.on("pageerror", (e) => errors.push(e.message));
          page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
          await page.goto(`${base}scripts/screens/madadStates.html?${query}&theme=${theme}&platform=${platform}`);
          await page.waitForSelector(".mdw-line", { timeout: 20000 });
          await page.evaluate(() => document.fonts.ready);
          await page.waitForTimeout(400);
          const file = join(out, `${name}-${theme}-${engine}.png`);
          await page.screenshot({ path: file, fullPage: true });
          const fonts = await page.evaluate(() => ({
            faces: [...new Set([...document.querySelectorAll(".mdw-big, .mdw-small")].map((el) => `${el.getAttribute("lang")}: ${getComputedStyle(el).fontFamily.split(",").slice(0, 2).join(",")}`))],
            loaded: [...document.fonts].filter((f) => f.status === "loaded").map((f) => `${f.family} ${f.weight}`),
          }));
          const ink = theme === themes[0] ? await inkReport(page) : [];
          const collisions = ink.filter((r) => (r.intoAbove ?? -1) > 0 || (r.intoBelow ?? -1) > 0);
          const measures = { rows: ink.length, collisions, ink, ...fonts };
          report.push({ picture: `${name}-${theme}-${engine}.png`, errors, ...measures });
          await page.close();
        }
      }
    } finally {
      await browser.close();
    }
  }
} finally {
  await server.close();
}
await writeFile(join(out, "measures.json"), JSON.stringify(report, null, 2));
for (const r of report) console.log(`${r.picture}: ${r.rows || (r.picture.includes(themes[0]) ? "NO" : "the same")} rows measured, ${r.collisions.length} reach a neighbour${r.collisions.length ? ` (${r.collisions.map((c) => `${c.lang} ${c.kind} ${Math.max(c.intoAbove ?? 0, c.intoBelow ?? 0)} px`).join(", ")})` : ""}, ${r.errors.length} errors${r.errors.length ? ` (${r.errors[0]})` : ""}`);
