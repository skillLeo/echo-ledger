// The window tests that need no person, with one command, and their table: test, computer, result, number, picture.
//   node scripts/madad-window-tests/run.mjs [--out=<folder>] [--only=8,6,…] [--engines=chromium,webkit] [--speed=10] [--fast]
//     The page's tests (tests.mjs): pretend calls played through the call window's parts in a browser. Chromium is the engine
//     of the window on Windows, WebKit on a Mac. --speed: how many times faster test 10 plays its three hours; 1 is real.
//     --fast: test 12 plays one minute, test 10 eighty.
//     The core's tests (crates.mjs): where the window goes when its screen is gone, and the clock in what the core writes.
//   … --part=page|core   only one of the two.
//   … --mistakes   instead: every test once as it is and once with a mistake built in (mistakes.mjs, crates.mjs). It has to
//     pass the first time and to find the mistake the second time.
// The table is written to <folder>/table.md and table.json, the pictures beside it. Exit code 1: something was not as it should be.
import { build as buildPage, preview } from "vite";
import { chromium, webkit } from "playwright";
import { appendFile, mkdir, mkdtemp, rm, writeFile } from "node:fs/promises";
import { readFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, relative } from "node:path";
import { fileURLToPath } from "node:url";
import { parseArgs } from "node:util";
import { makeCall, MADE } from "../../../tools/madad-pretend-call/make.mjs";
import { startCall } from "./callServer.mjs";
import { computer, processMb, webkitPages } from "./computer.mjs";
import { CRATES, runCrate } from "./crates.mjs";
import { build as buildMistake, MISTAKES } from "./mistakes.mjs";
import { Finding, TESTS } from "./tests.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const desktop = join(here, "../..");
const { values: options } = parseArgs({
  options: {
    out: { type: "string" }, only: { type: "string" }, engines: { type: "string", default: "chromium,webkit" },
    speed: { type: "string", default: "10" }, fast: { type: "boolean", default: false }, part: { type: "string" }, mistakes: { type: "boolean", default: false },
  },
});
const list = (text) => text?.split(",").map((part) => part.trim()).filter(Boolean);
const only = list(options.only)?.map(Number);
const engines = list(options.engines);
const speed = Number(options.speed);
if (!(speed > 0)) throw new Error("--speed is a number above 0");
for (const engine of engines) if (!["chromium", "webkit"].includes(engine)) throw new Error(`no engine ${engine}`);
if (options.part && !["page", "core"].includes(options.part)) throw new Error("--part is page or core");
for (const number of only ?? []) if (![...TESTS, ...CRATES].some((test) => test.number === number)) throw new Error(`test ${number} is not one a machine does here`);
const out = options.out ?? (await mkdtemp(join(tmpdir(), "window-tests-")));
await mkdir(out, { recursive: true });

/** The bytes of a pretend call, made once. */
const calls = new Map();
function make(name, more = {}) {
  const key = JSON.stringify([name, more]);
  if (!calls.has(key)) calls.set(key, Object.hasOwn(MADE, name) ? makeCall(name, more) : readFileSync(join(desktop, `../tools/madad-pretend-call/calls/${name}.jsonl`)));
  return calls.get(key);
}

/** The test page as it is, or with one mistake in it. */
async function withPage(mistake, run) {
  const folder = await mkdtemp(join(tmpdir(), "window-page-"));
  const wrong = mistake && buildMistake(mistake);
  try {
    await buildPage({ root: desktop, logLevel: "error", plugins: wrong ? [wrong.plugin] : [], build: { outDir: folder, emptyOutDir: true, rollupOptions: { input: join(here, "page.html") } } });
    if (wrong && !wrong.done()) throw new Error(`the mistake "${mistake.what}" did not get into the page: ${mistake.file} is not in it`);
    const server = await preview({ root: desktop, logLevel: "error", build: { outDir: folder }, preview: { port: 0, host: "127.0.0.1" } });
    try {
      return await run(new URL("scripts/madad-window-tests/page.html", server.resolvedUrls.local[0]).href);
    } finally {
      await server.close();
    }
  } finally {
    await rm(folder, { recursive: true, force: true });
  }
}

/** The page's `Date` can be moved. Its steady clock (performance.now) goes on, as it does when the computer's clock is set. */
function movableClock() {
  const Real = Date;
  let by = 0;
  window.moveClock = (ms) => { by += ms; };
  window.Date = class extends Real {
    constructor(...parts) { super(...(parts.length ? parts : [Real.now() + by])); }
    static now() { return Real.now() + by; }
  };
}

async function runTest(test, engine, address, named = "") {
  const browser = await { chromium, webkit }[engine].launch(engine === "chromium" ? { args: ["--enable-precise-memory-info"] } : {});
  const errors = [];
  const looks = [];
  const opened = [];
  const clients = new Map();
  /** The processes that came with the first page. Another program may open a page of WebKit too, and end it again. */
  let own;
  let readerName = "";
  try {
    const open = async ({ call: bytes, on, lang = "en", size: [width, height] = [1440, 900], zoom = 1, letters, layout = "split", still = false, slower, clock, again }) => {
      const call = on ?? (await startCall(bytes));
      if (!on) opened.push(call);
      const context = await browser.newContext({ viewport: { width: Math.round(width / zoom), height: Math.round(height / zoom) }, deviceScaleFactor: zoom, colorScheme: "dark", reducedMotion: still ? "reduce" : "no-preference" });
      const others = own ? [] : webkitPages();
      const page = await context.newPage();
      own ??= webkitPages().filter((pid) => !others.includes(pid));
      page.on("pageerror", (error) => errors.push(error.message));
      if (clock) await page.addInitScript(movableClock);
      const query = new URLSearchParams({ source: call.url, lang, layout, platform: engine === "webkit" ? "macos" : "windows", ...(letters && { letters }), ...(again && { again: 1 }) });
      await page.goto(`${address}?${query}`);
      await page.waitForFunction(() => window.madad);
      await page.evaluate(() => document.fonts.ready);
      readerName = await page.evaluate(() => window.madad.reader);
      if (engine === "chromium") {
        const client = await context.newCDPSession(page);
        clients.set(page, client);
        if (slower) await client.send("Emulation.setCPUThrottlingRate", { rate: slower });
      }
      return { page, call };
    };
    const picture = async (page, name) => {
      // What just came goes to its place in a quarter of a second. A picture in which something is cut off or hidden is a finding.
      await page.waitForTimeout(500);
      looks.push(...(await page.evaluate(() => window.madad.wrong())).map((problem) => `in the picture ${name}: ${problem}`));
      const file = join(out, `${String(test.number).padStart(2, "0")}-${engine}-${name}${named}.png`);
      await page.screenshot({ path: file });
      return relative(out, file);
    };
    /**
     * MB a page still needs after a clean-up. An engine cleans up when it likes: without asking for it, one measures how long ago
     * it last did. In Chromium it is the page's own memory, with every element and listener that is still held anywhere;
     * WebKit only has its process, so there the lowest of a few looks counts, and `before` says what it was without the clean-up.
     */
    const memoryOf = async (page) => {
      const client = clients.get(page);
      if (client) {
        await client.send("HeapProfiler.collectGarbage");
        const { nodes, jsEventListeners: listeners } = await client.send("Memory.getDOMCounters");
        return { mb: (await page.evaluate(() => performance.memory.usedJSHeapSize)) / 1_048_576, nodes, listeners };
      }
      if (process.platform === "darwin" && own.length !== 1) throw new Error(`${own.length} pages of WebKit opened at the same moment: nobody knows which one is measured`);
      const before = processMb(own);
      let mb = before;
      for (let i = 0; i < 4; i++) {
        await page.requestGC();
        await page.waitForTimeout(1_000);
        mb = Math.min(mb, processMb(own));
      }
      return { mb, before };
    };
    const { problems, number, pictures = [], samples } = await test.run({ open, picture, make, engine, speed, fast: options.fast, memoryOf });
    problems.push(...looks);
    if (errors.length) problems.push(...new Set(errors.map((error) => `an error in the page: ${error}`)));
    return { result: problems.length ? "FAILED" : "passed", problems, number, pictures, samples, reader: readerName };
  } catch (error) {
    return { result: error instanceof Finding ? "FAILED" : "BROKEN", problems: [error.message.split("\n")[0], ...errors], number: "", pictures: [], reader: readerName };
  } finally {
    await browser.close();
    await Promise.all(opened.map((call) => call.close().catch(() => {})));
  }
}

const machine = await computer();
const rows = [];
const say = (row) => {
  rows.push(row);
  console.log(`${row.result.padEnd(10)} ${row.test} ${row.engine}: ${row.number}`);
  for (const problem of row.problems.slice(0, 12)) console.log(`   ${problem}`);
  if (row.problems.length > 12) console.log(`   and ${row.problems.length - 12} more`);
};

const broken = (error) => ({ engine: "the test page", result: "BROKEN", number: "", problems: [String(error?.message ?? error).split("\n").slice(0, 3).join(" ")] });
const chosen = (tests, part) => (options.part && options.part !== part ? [] : tests.filter(({ number }) => !only || only.includes(number)));
const wanted = chosen(TESTS, "page");
/** What is wrong, without which window, line or number it was. */
const kind = (problem) => problem.replace(/^(in the picture )?(ar|ur)\b[^:]*: /, "").replace(/"[^"]*"|\([^)]*\)|\S*\d\S*/g, "").replace(/\s+/g, " ").trim();
/**
 * With a mistake inside a test has to fail, and without it, on the same computer and as fast, it has to pass. One that is red
 * anyway has found the mistake only if something else is wrong now. One that broke down finds nothing.
 */
const verdict = (sound, { result, problems }) => {
  if (sound.result === "not tested") return { result: "not tested", number: sound.number };
  if (!["passed", "FAILED"].includes(sound.result)) return { result: "MISSED IT", number: `without the mistake it is ${sound.result} too: ${sound.problems[0]}` };
  const known = new Set(sound.problems.map(kind));
  const found = problems.find((problem) => !known.has(kind(problem)));
  const also = sound.result === "FAILED" ? `; red without the mistake too: ${sound.problems[0]}` : "";
  return result === "FAILED" && found ? { result: "found it", number: `${found}${also}` } : { result: "MISSED IT", number: `${problems[0] ?? "nothing was wrong"}${also}` };
};
for (const test of chosen(CRATES, "core")) {
  const about = { test: `${test.number}`, name: test.name, engine: "the core's rule", problems: [], pictures: [] };
  const run = (mistake) => runCrate(test, mistake).catch((error) => ({ ...broken(error), engine: about.engine }));
  const sound = await run();
  if (!options.mistakes) say({ ...about, ...sound });
  else for (const mistake of test.mistakes) say({ ...about, name: `${test.name}. Mistake: ${mistake.what}`, ...verdict(sound, await run(mistake)) });
}
if (options.mistakes) {
  const sound = new Map();
  await withPage(null, async (address) => {
    for (const test of wanted) for (const engine of engines) if (!test.not?.[engine]) sound.set(`${test.number} ${engine}`, await runTest(test, engine, address, "-sound"));
  }).catch((error) => say({ test: "all", name: "the page without a mistake", pictures: [], ...broken(error) }));
  for (const [i, mistake] of MISTAKES.entries()) {
    const test = wanted.find(({ number }) => number === mistake.test);
    if (!test) continue;
    const about = { test: `${test.number}`, name: `${test.name}. Mistake: ${mistake.what}`, problems: [], pictures: [] };
    await withPage(mistake, async (address) => {
      for (const engine of engines) {
        if (test.not?.[engine] || (mistake.engine && mistake.engine !== engine)) continue;
        const good = sound.get(`${test.number} ${engine}`) ?? { result: "BROKEN", problems: ["it did not run"] };
        const found = await runTest(test, engine, address, `-mistake-${i + 1}`);
        say({ ...about, engine, ...verdict(good, found), pictures: found.pictures });
      }
    }).catch((error) => say({ ...about, ...broken(error) }));
  }
} else if (wanted.length) {
  await withPage(null, async (address) => {
    for (const test of wanted) for (const engine of engines) {
      const about = { test: `${test.number}`, name: test.name, engine };
      if (test.not?.[engine]) say({ ...about, result: "not tested", number: test.not[engine], problems: [], pictures: [] });
      else {
        const { reader, ...found } = await runTest(test, engine, address);
        say({ ...about, ...found, name: `${test.name} (through ${reader})` });
      }
    }
  }).catch((error) => {
    // Not even the page is there: every test that has no row yet says so.
    for (const test of wanted) if (!rows.some((row) => row.name.startsWith(test.name))) say({ test: `${test.number}`, name: test.name, pictures: [], ...broken(error) });
  });
}

const cell = (text) => String(text).replaceAll("|", "\\|").replaceAll("\n", " ");
const table = [
  `**${machine.name}**${machine.note ? ` (${machine.note})` : ""}`,
  "",
  "| Test | Computer and engine | Result | Number | Picture |",
  "|---|---|---|---|---|",
  ...rows.map(({ test, name, engine, result, number, problems, pictures }) => `| ${test}. ${cell(name)} | ${machine.short}, ${engine} | ${result} | ${cell([number, ...problems.slice(0, 3)].filter(Boolean).join("<br>"))} | ${pictures.join("<br>")} |`),
  "",
].join("\n");
await writeFile(join(out, "table.md"), table);
await writeFile(join(out, "table.json"), JSON.stringify({ computer: machine, mistakes: options.mistakes, rows }, null, 1));
if (process.env.GITHUB_STEP_SUMMARY) await appendFile(process.env.GITHUB_STEP_SUMMARY, `${table}\n`);
console.log(`\nThe table and the pictures: ${out}`);
process.exit(rows.some(({ result }) => ["FAILED", "BROKEN", "MISSED IT"].includes(result)) ? 1 : 0);
