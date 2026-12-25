// The caption box of the call window (flag md_window): pictures of it, and the measures that nothing in it jumps.
//   node scripts/madadBox.mjs shots <outdir> --call=<saved call> --at=<ms>[,…] [--langs=en,ar,ur] [--layouts=split,column,focus]
//   node scripts/madadBox.mjs calm  [--call=<saved call>[,…]] [--from=150000] [--seconds=30] [--speed=1] [--reading]
//   node scripts/madadBox.mjs long  [--seconds=60]: three hours of made-up talk in that time, with the memory it takes and
//     how many lines that left the page are still held by somebody
// All: [--engines=webkit,chromium] [--themes=dark,light] [--size=1440x534] [--css=<styles to try>] [--name=<end of the
// file names>]. A saved call is a .jsonl of the pretend call (its first line says what it is); without one the made-up
// call of the store's tests is played. calm opens the window in the middle of the call, with more lines than the page
// holds, plays on from there, and ends with 1 when a row came down or jumped, a word moved, the box left the newest words
// by itself, or the only line of "focus" was not seen from its name to its newest word. calm --one: one page after the other, for the times. calm --reading: the reader has scrolled up, so
// nothing at all may move.
import { execFileSync } from "node:child_process";
import { createServer } from "vite";
import { chromium, webkit } from "playwright";
import { mkdir, readFile } from "node:fs/promises";
import { basename, dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const [what, folder] = process.argv.slice(2);
const arg = (name, dflt) => (process.argv.find((a) => a.startsWith(`--${name}=`))?.slice(name.length + 3) ?? dflt).split(",").filter(Boolean);
if (!["calm", "long"].includes(what) && (what !== "shots" || !folder || folder.startsWith("--"))) throw new Error("shots <outdir>, calm, or long");
const engines = arg("engines", "webkit,chromium");
const themes = arg("themes", what === "shots" ? "dark,light" : "dark");
const layouts = arg("layouts", what === "shots" ? "split,column,focus" : "split,column");
const [width, height] = arg("size", "1440x534")[0].split("x").map(Number);
const more = arg("more", "").join(",").replaceAll(";", "&");
const css = arg("css", "").join(",");
const suffix = arg("name", "").map((name) => `-${name}`).join("");
const oneByOne = process.argv.includes("--one");
const isReading = process.argv.includes("--reading");
/** All at once, or one after the other. */
async function each(items, run) {
  if (!oneByOne) return void (await Promise.all(items.map(run)));
  for (const item of items) await run(item);
}

const readCall = async (file) => (await readFile(file, "utf8")).trim().split("\n").map((line) => JSON.parse(line)).filter((message) => message.type);
const calls = await Promise.all(arg("call", "").map(async (file) => ({ name: basename(file, ".jsonl"), messages: await readCall(file) })));
/** The language of our user in the call is the window's, unless it is said. */
const langsOf = ({ messages }) => arg("langs", messages.find((message) => message.type === "call.state")?.data.sides.me.lang.split("-")[0] ?? "en");

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5242, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const errors = [];
let failed = false;

async function open(browser, engine, query, options) {
  const page = await browser.newPage({ viewport: { width, height }, deviceScaleFactor: 1.5, ...options });
  page.on("pageerror", (e) => errors.push(e.message));
  page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
  await page.goto(`${base}scripts/screens/madadBox.html?${query}&platform=${engine === "webkit" ? "macos" : "windows"}${more ? `&${more}` : ""}`);
  await page.waitForFunction(() => window.box, undefined, { timeout: 60_000 });
  await page.evaluate(() => document.fonts.ready);
  if (css) await page.addStyleTag({ content: css });
  return page;
}

async function shots(engine, browser) {
  await mkdir(folder, { recursive: true });
  const moments = arg("at", "0").map(Number);
  for (const call of calls) for (const lang of langsOf(call)) for (const theme of themes) for (const layout of layouts) for (const at of moments) {
    const page = await open(browser, engine, `lang=${lang}&theme=${theme}&layout=${layout}`, { reducedMotion: "reduce", colorScheme: theme });
    await page.evaluate((messages) => window.box.push(messages), call.messages.filter((message) => message.at_ms <= at));
    await page.waitForTimeout(700);
    const file = join(folder, `${call.name}-${lang}-${layout}-${theme}-${engine}${suffix}${moments.length > 1 ? `-${at}` : ""}.png`);
    await page.screenshot({ path: file });
    console.log(file);
    await page.close();
  }
}

const part = (sorted, share) => sorted[Math.min(sorted.length - 1, Math.floor(sorted.length * share))]?.toFixed(1);
async function calm(engine, browser) {
  const seconds = Number(arg("seconds", "30")[0]);
  const speed = Number(arg("speed", "1")[0]);
  const from = Number(arg("from", "150000")[0]);
  const all = calls.length ? calls : [{ name: "made", messages: null }];
  await each(all.flatMap((call) => layouts.map((layout) => ({ call, layout }))), async ({ call, layout }) => {
    const lang = call.messages ? langsOf(call)[0] : "en";
    const page = await open(browser, engine, `lang=${lang}&theme=dark&layout=${layout}`, {});
    await page.evaluate(async ({ messages, from, seconds, speed, isReading }) => {
      const { box } = window;
      box.list = messages ?? box.made({ minutes: Math.ceil((from / 1000 + seconds * speed) / 60) + 1, facts: true });
      if (!isReading) box.watch();
      box.join(box.list.filter((message) => message.at_ms <= from));
      await new Promise((done) => setTimeout(done, 500));
    }, { messages: call.messages, from, seconds, speed, isReading });
    if (isReading) for (const column of await page.locator(".mdb-box").all()) {
      await column.hover();
      await page.mouse.wheel(0, -700);
      await page.waitForTimeout(400);
    }
    const seen = await page.evaluate(async ({ from, seconds, speed, isReading }) => {
      const { box } = window;
      const { list } = box;
      box.busy.length = 0;
      if (isReading) box.watch();
      await box.play(list, from, from + seconds * 1000 * speed, speed);
      await new Promise((done) => setTimeout(done, 400));
      box.stop();
      return { ...box.seen, busy: [...box.busy], skipped: box.store.skipped(), count: box.store.lists.all.ids().length };
    }, { from, seconds, speed, isReading });
    if (isReading) seen.off.length = 0;
    failed ||= seen.down.length + seen.jumps.length + seen.words.length + seen.off.length + seen.hidden.length > 0;
    const busy = seen.busy.sort((a, b) => a - b);
    const frames = seen.frames.sort((a, b) => a - b);
    console.log(`${engine} ${call.name} ${layout}, ${seen.count} lines: down ${seen.down.length}, jumps ${seen.jumps.length}, off the end ${seen.off.length}, ${layout === "focus" ? `not seen ${seen.hidden.length}, smaller letters ${seen.sizes}, first rows gone ${seen.cuts}, ` : ""}words moved ${seen.words.length} (and ${seen.across} that run the other way), moving frames ${seen.moves} of ${frames.length}; paint ms median ${part(busy, 0.5)} p95 ${part(busy, 0.95)} longest ${part(busy, 1)} (${busy.length}); frame ms median ${part(frames, 0.5)} p99 ${part(frames, 0.99)} longest ${part(frames, 1)}; lines in the page ${seen.lines}; skipped ${seen.skipped}`);
    for (const [name, list] of [["down", seen.down], ["jump", seen.jumps], ["off", seen.off], ["not seen", seen.hidden], ["word", seen.words]]) for (const one of list.slice(0, 6)) console.log(`   ${name}: ${one}`);
    await page.close();
  });
}

/** The page processes of Playwright's own WebKit on this computer, with the MB each takes. */
const webkitPages = () => new Map(execFileSync("ps", ["-axo", "pid=,rss=,command="], { encoding: "utf8", maxBuffer: 1 << 26 }).split("\n")
  .filter((row) => /ms-playwright.*(WebContent|WebProcess)/.test(row)).map((row) => row.trim().split(/\s+/)).map(([pid, kb]) => [pid, Number(kb) / 1024]));

/** Chromium says how much memory a page takes, WebKit only how much its process does. */
async function long(engine, browser) {
  const seconds = Number(arg("seconds", "60")[0]);
  const HOURS = 3;
  const others = webkitPages();
  const page = await open(browser, engine, "lang=en&theme=dark&layout=split", {});
  const [own, ...more] = [...webkitPages().keys()].filter((pid) => !others.has(pid));
  if (engine === "webkit" && more.length) console.log("Another program has opened WebKit in the same moment: the MB may be its own.");
  await page.evaluate((HOURS) => {
    const { box } = window;
    box.list = box.made({ minutes: HOURS * 60, facts: true });
    box.push(box.list.filter((message) => message.at_ms <= 0));
    // Every line that ever stood in the page, held by nothing here.
    window.stood = [];
    new MutationObserver((changes) => {
      for (const { addedNodes } of changes) for (const node of addedNodes) if (node.nodeType === 1 && node.querySelector?.(".mdw-line, .mdw-big")) window.stood.push(new WeakRef(node));
    }).observe(document.body, { childList: true, subtree: true });
  }, HOURS);
  for (let part = 0; part < HOURS * 6; part++) {
    const said = await page.evaluate(async ({ part, speed }) => {
      const { box } = window;
      box.busy.length = 0;
      await box.play(box.list, part * 600_000, (part + 1) * 600_000, speed);
      const busy = [...box.busy].sort((a, b) => a - b);
      return `${(part + 1) * 10} min: ${box.store.lists.all.ids().length} lines, ${document.querySelectorAll("*").length} elements, paint ms median ${busy[busy.length >> 1]?.toFixed(1)} longest ${busy[busy.length - 1]?.toFixed(1)}`;
    }, { part, speed: (HOURS * 3600) / seconds });
    if (part > 1 && part % 3 !== 2) continue;
    let mb = Infinity;
    for (let look = 0; look < 3; look++) {
      await page.requestGC();
      await page.waitForTimeout(700);
      mb = Math.min(mb, (await page.evaluate(() => performance.memory?.usedJSHeapSize / 1048576)) || webkitPages().get(own));
    }
    const held = await page.evaluate(() => {
      const there = window.stood.map((ref) => ref.deref()).filter(Boolean);
      return `${there.filter((node) => !node.isConnected).length} of ${window.stood.length} lines that stood in the page are gone from it and still held`;
    });
    console.log(`${engine} ${said}, ${mb.toFixed(1)} MB, ${held}`);
  }
  await page.close();
}

try {
  await each(engines, async (engine) => {
    const browser = await (engine === "webkit" ? webkit : chromium).launch(engine === "chromium" ? { args: ["--enable-precise-memory-info", "--js-flags=--expose-gc"] } : {});
    try {
      await { shots, calm, long }[what](engine, browser);
    } finally {
      await browser.close();
    }
  });
} finally {
  await server.close();
}
for (const error of [...new Set(errors)].slice(0, 5)) console.log(`error: ${error}`);
process.exitCode = errors.length || failed ? 1 : 0;
