// Every moment of every doubt of a saved call in the whole call window (MC-05a): nothing may move but the words themselves.
//   node scripts/madadMoments.mjs <outdir> [--calls=story-en,story-ar,story-ur | --calls=<file>] [--engines=chromium,webkit] [--themes=dark,light]
//     [--sizes=1440,1024] [--built=<folder>] [--no-frames] [--page=live]
// --page=live: the real page of the window (scripts/screens/madadLive.html), as the core opens it; without its pictures of the frame.
// The call goes on in one window (scripts/screens/madadFrame.html, window.madadTo). At each message about a doubt the places of all
// lines, of their rows and of the strip are read just before it and just after it; the same with the lines scrolled up, and when the
// button that asks for a line again comes and goes; in Chromium axe-core reads the list while the button is seen. The window speaks the language in the call's name. One table: moment, picture, what moved.
// The pictures of the same moments with every other check are made by madadFrameShots.mjs, which this script starts at the end
// (--no-frames: not now; the pictures of the button are made always).
import { build, preview } from "vite";
import { chromium, webkit } from "playwright";
import { spawn } from "node:child_process";
import { existsSync } from "node:fs";
import { mkdir, mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { basename, dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { momentsOf } from "./madadMomentsOf.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2];
if (!out || out.startsWith("--")) throw new Error("give an output folder");
const arg = (name, dflt) => (process.argv.find((a) => a.startsWith(`--${name}=`))?.slice(name.length + 3) ?? dflt).split(",").filter(Boolean);
const engines = arg("engines", "chromium,webkit");
const themes = arg("themes", "dark,light");
const sizes = arg("sizes", "1440,1024").map((width) => [Number(width), Number(width) > 1200 ? 900 : 700]);
const [kept] = arg("built", "");
const live = arg("page", "")[0] === "live";
const frames = !live && !process.argv.includes("--no-frames");
const NOTE_GOES_MS = 1700;
const PAGE = `scripts/screens/${live ? "madadLive" : "madadFrame"}.html`;
await mkdir(out, { recursive: true });

const calls = [];
for (const name of arg("calls", "story-en,story-ar,story-ur")) {
  const file = existsSync(name) ? name : join(desktop, "../tools/madad-pretend-call/calls", `${name}.jsonl`);
  const messages = (await readFile(file, "utf8")).split("\n").filter(Boolean).map((text) => JSON.parse(text)).filter(({ type }) => type !== undefined);
  calls.push({ name: basename(file, ".jsonl"), file, messages, lang: /-(ar|ur)\.jsonl$/.exec(file)?.[1] ?? "en", moments: momentsOf(messages) });
}

/** Runs in the page: where everything stands. A line is known by its place in its column; the button is the one thing that may come. */
const places = () => {
  const at = (el) => { const b = el.getBoundingClientRect(); return [b.x, b.y, b.width, b.height].map((n) => Math.round(n * 10) / 10); };
  const all = {};
  for (const [name, el] of Object.entries({ strip: ".mdf-strip", "strip head": ".mdf-strip-head", "strip cards": ".mdf-strip-cards", middle: ".mdf-middle", bottom: ".mdf-bottom" })) { const one = document.querySelector(el); if (one) all[name] = at(one); }
  for (const column of document.querySelectorAll(".mdb-column")) [...column.querySelectorAll(".mdw-line")].forEach((line, n) => {
    all[`${column.dataset.list} ${n}`] = at(line);
    for (const row of line.querySelectorAll(".mdw-big, .mdw-small")) all[`${column.dataset.list} ${n} ${row.className}`] = at(row);
  });
  return all;
};
/** What stands elsewhere now. Another number of lines is a new sentence: then only the frame is compared. */
function moved(before, after) {
  const lines = (all) => Object.keys(all).filter((name) => /\d/.test(name)).length;
  const same = lines(before) === lines(after);
  const names = Object.keys(before).filter((name) => same || !/\d/.test(name));
  return names.flatMap((name) => {
    const by = Math.max(...before[name].map((n, i) => Math.abs(n - (after[name]?.[i] ?? Infinity))));
    return by > 0.1 ? [`${name} by ${by.toFixed(1)}`] : [];
  });
}

process.env.NODE_ENV = "development";
const built = kept ?? (await mkdtemp(join(tmpdir(), "madad-moments-")));
if (!existsSync(join(built, PAGE))) await build({ root: desktop, base: "./", mode: "development", logLevel: "error", build: { outDir: built, emptyOutDir: true, minify: false, target: "es2022", reportCompressedSize: false, rollupOptions: { input: join(desktop, PAGE) } } });
const server = await preview({ root: desktop, base: "/", logLevel: "error", build: { outDir: built }, preview: { port: 5246, strictPort: false } });
const table = [];
let hidden = 0;

/** One call in one window, from its first doubt to its last. `up`: the reader has scrolled up before each doubt. */
async function watch(browser, engine, theme, [width, height], call, up) {
  const page = await browser.newPage({ viewport: { width, height }, deviceScaleFactor: 1.5, colorScheme: theme, reducedMotion: "reduce" });
  const errors = [];
  page.on("pageerror", (e) => errors.push(e.message));
  page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
  const where = `${call.name}-${width}-${theme}-${engine}${up ? "-up" : ""}`;
  const say = (moment, what, picture = "") => table.push({ where, moment, picture, wrong: [...what, ...errors.splice(0)] });
  try {
    await page.addInitScript((given) => { window.__story = given; }, call.messages);
    const which = live ? "core=hand" : `moment=live&again=1&story=${call.moments[0].ms}&theme=${theme}`;
    await page.goto(`${server.resolvedUrls.local[0]}${PAGE}?${which}&lang=${call.lang}&platform=${engine === "webkit" ? "macos" : "windows"}`);
    const to = async (ms) => {
      await page.evaluate((at) => window.madadTo(at), ms);
      // The real page draws a message when it has the time for it.
      if (live) await page.waitForTimeout(250);
      await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
    };
    if (live) {
      // It follows the call once its page stands; what is said before that waits.
      await page.waitForFunction(() => window.madadLive !== undefined, undefined, { timeout: 30_000 });
      await page.waitForFunction((at) => { window.madadTo(at); return document.querySelector(".mdw-line") !== null; }, call.moments[0].ms, { timeout: 30_000, polling: 250 });
    }
    await page.waitForSelector(".mdw-line", { timeout: 30_000 });
    await page.evaluate(() => document.fonts.ready);
    for (const { name, side, ms, what, is } of call.moments) {
      if (is === "message") await to(ms - 1);
      const before = await page.evaluate(places);
      await to(ms);
      // Nothing is said between "just before" and "just after" one message, so every place has to be the same. Between other moments the talk goes on.
      say(`${name} ${what}`, is === "message" ? moved(before, await page.evaluate(places)) : []);
      // "Clear" stands under its line for a second and a half of the page's own time (MOMENT_MS), and the call goes by faster here. It goes, the button may
      // come in its place, and nothing moves.
      if (live && what.startsWith("2 s after")) {
        const noted = await page.evaluate(places);
        await page.waitForTimeout(NOTE_GOES_MS);
        say(`${name} its note has gone, ${what}`, moved(noted, await page.evaluate(places)));
      }
      // With the wheel: only a person's own scrolling leaves the newest line, never a script's.
      if (up && what === "just before") {
        await page.hover(`.mdb-column[data-list=${side}] .mdb-box`);
        await page.mouse.wheel(0, -160);
        await page.waitForTimeout(100);
      }
      if (!up && what.startsWith("2 s after")) await button(page, `${where}-${name}-${what.split(" ").pop()}`, `${name} the button, ${what}`, say, side);
    }
  } finally {
    await page.close();
  }
}

/** axe-core on one list while its button is seen: its name, its colours, what it stands in. One engine is enough for that. */
async function axe(page, side) {
  if (page.context().browser().browserType() !== chromium) return [];
  if (!(await page.evaluate(() => "axe" in window))) await page.addScriptTag({ path: join(desktop, "node_modules/axe-core/axe.min.js") });
  return page.evaluate(async (list) => {
    const rules = ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa", "best-practice"];
    return (await window.axe.run(document.querySelector(`.mdb-column[data-list=${list}]`), { runOnly: rules })).violations.map((v) => `${v.impact} ${v.id}: ${v.nodes.slice(0, 3).map((n) => n.target.join(" ")).join(" | ")}`);
  }, side);
}

/** The button on the newest line that has one: seen when one points at the line, reached with the keyboard, and nothing moves. */
async function button(page, name, moment, say, side) {
  const lines = page.locator(`.mdb-column[data-list=${side}] .mdw-line:has(.mdg-again:not(.mdg-right))`);
  if ((await lines.count()) === 0) return say(moment, ["no line has it here"]);
  const line = lines.last();
  const before = await page.evaluate(places);
  // A long line in a narrow list stands partly behind the list's head: a person points at what they see of it.
  const at = await line.locator(".mdw-big").evaluate((el) => {
    const range = document.createRange();
    range.selectNodeContents(el);
    for (const r of [...range.getClientRects()].reverse()) {
      const [x, y] = [r.left + r.width / 2, r.top + r.height / 2];
      if (r.width > 4 && el.contains(document.elementFromPoint(x, y))) return { x, y };
    }
    return null;
  });
  if (!at) { hidden++; return say(`${moment} (the line is out of sight)`, []); }
  await page.mouse.move(at.x, at.y);
  const seen = await line.locator(".mdg-again:not(.mdg-right)").evaluate((el) => {
    const problems = [];
    if (getComputedStyle(el).opacity !== "1") problems.push("not seen when the line is pointed at");
    const b = el.getBoundingClientRect();
    if (b.width < 24 || b.height < 18) problems.push(`only ${Math.round(b.width)} x ${Math.round(b.height)}`);
    const own = el.closest(".mdw-line");
    for (const row of document.querySelectorAll(".mdw-big, .mdw-small")) {
      if (own.contains(row)) continue;
      const range = document.createRange();
      range.selectNodeContents(row);
      for (const r of range.getClientRects()) if (Math.min(r.right, b.right) - Math.max(r.left, b.left) > 1 && Math.min(r.bottom, b.bottom) - Math.max(r.top, b.top) > 4) { problems.push(`lies on "${row.textContent.slice(0, 30)}"`); break; }
    }
    if (el.scrollWidth > el.clientWidth + 1) problems.push("its words are cut");
    return problems;
  });
  const picture = `${name}-button.png`;
  await page.screenshot({ path: join(out, picture) });
  seen.push(...(await axe(page, side)));
  await page.mouse.move(2, 2);
  // The same line may have been asked a moment ago (the call goes by faster here): then it waits, as a person would have to.
  await line.locator(".mdg-again:not(.mdg-right, [aria-busy])").waitFor({ state: "attached", timeout: 10_000 });
  await line.locator(".mdg-again:not(.mdg-right)").focus();
  const marked = await line.locator(".mdg-again:not(.mdg-right)").evaluate((el) => { const own = getComputedStyle(el); return own.opacity === "1" && own.outlineStyle !== "none"; });
  const wrong = [...seen, ...(marked ? [] : ["the keyboard is on it and nothing shows it"]), ...moved(before, await page.evaluate(places))];
  await page.keyboard.press("Enter");
  const asked = await page.evaluate(() => window.madadAsked?.splice(0) ?? []);
  if (asked.length !== 1) wrong.push(`Enter asked ${asked.length} times`);
  await page.evaluate(() => document.activeElement?.blur());
  say(moment, wrong, picture);
}

const run = async (engine) => {
  const browser = await { chromium, webkit }[engine].launch();
  try {
    for (const call of calls) for (const theme of themes) for (const size of sizes) await Promise.all([false, true].map((up) => watch(browser, engine, theme, size, call, up)));
  } finally {
    await browser.close();
  }
};
let shots = 0;
try {
  await Promise.all(engines.map(run));
  if (frames) for (const call of calls) {
    const at = [...new Map(call.moments.map(({ ms }) => [Math.floor(ms / 1000), ms])).values()];
    const frame = [join(desktop, "scripts/madadFrameShots.mjs"), join(out, call.name), `--story=${call.file}`, `--at=${at}`, `--built=${built}`, `--langs=${call.lang}`, `--engines=${engines}`, `--themes=${themes}`, "--axe"];
    shots += await new Promise((done) => spawn(process.execPath, frame, { stdio: "inherit" }).on("close", done));
  }
} finally {
  await server.close();
  if (!kept) await rm(built, { recursive: true, force: true });
}
await writeFile(join(out, "moments.json"), JSON.stringify(table, null, 2));
for (const { where, moment, picture, wrong } of table) console.log(`${wrong.length ? "WRONG" : "ok   "} ${where} | ${moment} | ${picture || "-"} | ${wrong.length ? wrong.slice(0, 4).join(" · ") : "0 px"}`);
const bad = table.filter(({ wrong }) => wrong.length > 0).length;
console.log(`${table.length} moments, ${bad} with something wrong${hidden ? `, ${hidden} times the button's line was out of sight` : ""}`);
process.exitCode = bad > 0 || shots > 0 ? 1 : 0;
