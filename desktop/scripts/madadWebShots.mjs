// Pictures and measures of the cards of a call and of the web page that follows one (MC-13a): scripts/screens/madadWeb.html
// in the Mac engine (WebKit) and the Windows engine (Chromium, as WebView2). For every picture: page errors, sideways
// scrolling, and in each card what is cut off without "…". With --axe, axe-core runs on each page too.
//   node scripts/madadWebShots.mjs <outdir> [--only=name,name*] [--engines=chromium,webkit] [--langs=en,ar,ur] [--themes=dark,light] [--axe] [--jobs=4]
//   node scripts/madadWebShots.mjs <outdir> --check [--engines=…] [--only=long,ends,press]
//     no pictures: the page on whole calls. What it knows at the end, also when it came late or its line was cut for 10
//     seconds; everything on it pressed; a call of two hours; no word of the call in the title, the address, the console
//     or the browser's storage.
import { build, preview } from "vite";
import { chromium, webkit } from "playwright";
import { mkdir, mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { setTimeout as sleep } from "node:timers/promises";
import { fileURLToPath } from "node:url";
import { isDeepStrictEqual } from "node:util";
import { serve } from "../../tools/madad-pretend-call/play.mjs";
import { answer, readCall, Reader } from "../../tools/madad-pretend-call/state.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2];
if (!out || out.startsWith("--")) throw new Error("give an output folder");
const arg = (name, dflt) => (process.argv.find((a) => a.startsWith(`--${name}=`))?.split("=")[1] ?? dflt).split(",").filter(Boolean);
const only = arg("only", "");
const wanted = (name) => only.length === 0 || only.some((o) => (o.endsWith("*") ? name.startsWith(o.slice(0, -1)) : o === name));
const axe = process.argv.includes("--axe");
const checks = process.argv.includes("--check");
/** The three story calls of the pretend call. */
const calls = join(desktop, "../tools/madad-pretend-call/calls");
await mkdir(out, { recursive: true });

/** name, query, the window's size, what is pressed before the picture. */
const SHOTS = [
  // The strip's width is the window's without the side panel.
  ["cards-1440", "board=cards&buttons=1", 1116, 900],
  ["cards-1024", "board=cards&buttons=1", 1024, 700],
  ["cards-web", "board=cards&digits=local", 1116, 900],
  ["cards-row", "board=cards&place=row", 1024, 700],
  ["cards-side", "board=cards&place=side&buttons=1", 418, 860],
  // The same window with letters at 150% and at 200%: less room, and half as much.
  ["cards-side-150", "board=cards&place=side&buttons=1", 279, 573],
  ["cards-side-200", "board=cards&place=side&buttons=1", 209, 430],
  // The page at the moment of picture 32, in the story of each language.
  ["page-1440", "board=page", 1440, 900],
  ["page-1024", "board=page", 1024, 700],
  ["page-390", "board=page", 390, 844],
  ["page-low", "board=page", 1024, 560],
  // The same call when it is over: what both said yes to stays.
  ["end-1440", "board=page&end=1", 1440, 900],
  ["end-1024", "board=page&end=1", 1024, 700],
  ["end-390", "board=page&end=1", 390, 844],
  ["end-low", "board=page&end=1", 1024, 560],
  ["end-six", "board=page&end=1&points=6", 1440, 900],
  ["end-six-390", "board=page&end=1&points=6", 390, 844],
  // The side panel's page with the deal, while the call goes on.
  ["page-agreed", "board=page", 1440, 900, ".mdf-tabs button >> nth=1"],
];
/** The message at which picture 32 stands. */
const MOMENT = 147;

/** Runs in the page. */
function measure() {
  const problems = [];
  const root = document.scrollingElement;
  if (root.scrollWidth > root.clientWidth) problems.push(`page wider than the window by ${root.scrollWidth - root.clientWidth}`);
  const shortened = [];
  /** The name of a source that has no room: it stands under its line, which shows one row only. */
  const gone = (el) => { const lead = el.closest(".mdc-source-lead"); return lead !== null && lead.getBoundingClientRect().top >= lead.parentElement.getBoundingClientRect().bottom - 0.5; };
  for (const card of document.querySelectorAll(".mdc")) {
    const name = `${card.closest("[data-shot]")?.dataset.shot} ${card.className}`;
    const box = card.getBoundingClientRect();
    for (const el of card.querySelectorAll("*")) {
      const b = el.getBoundingClientRect();
      if (b.width < 1 || b.height < 1 || el.closest("svg") !== null && el.tagName !== "svg" || gone(el)) continue;
      if (b.bottom > box.bottom + 0.5 || b.top < box.top - 0.5 || b.left < box.left - 0.5 || b.right > box.right + 0.5) {
        // What a line hides behind its "…" is longer than the line, and that is said below. Above and below nothing may leave.
        let line = el.parentElement;
        while (line !== null && line !== card && getComputedStyle(line).textOverflow !== "ellipsis") line = line.parentElement;
        const hidden = line !== null && line !== card && b.bottom <= box.bottom + 0.5 && b.top >= box.top - 0.5;
        if (!hidden) problems.push(`${name}: ${el.className || el.tagName} leaves the card (${Math.round(b.bottom - box.bottom)} below)`);
      }
      if (el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).display !== "inline") {
        if (getComputedStyle(el).textOverflow === "ellipsis") shortened.push(`${name}: ${el.textContent.slice(0, 40)}`);
        else problems.push(`${name}: ${el.className || el.tagName} is wider than its place`);
      }
    }
    // A title breaks between its words, never inside of one.
    for (const title of card.querySelectorAll(".mdc-title")) {
      const text = document.createTreeWalker(title, NodeFilter.SHOW_TEXT);
      while (text.nextNode()) for (const word of text.currentNode.data.matchAll(/\S+/g)) {
        const letters = document.createRange();
        letters.setStart(text.currentNode, word.index);
        letters.setEnd(text.currentNode, word.index + word[0].length);
        const lines = new Set([...letters.getClientRects()].filter((r) => r.width > 0).map((r) => Math.round(r.top)));
        if (lines.size > 1) { problems.push(`${name}: "${word[0]}" in the title is broken into ${lines.size} lines`); break; }
      }
    }
    // A name of which one or two letters are left says nothing: it stands with three or not at all.
    for (const name_ of card.querySelectorAll(".mdc-source-from")) if (!gone(name_) && name_.scrollWidth > name_.clientWidth + 1 && name_.clientWidth < 2.5 * parseFloat(getComputedStyle(name_).fontSize)) problems.push(`${name}: of "${name_.textContent}" only ${name_.clientWidth} px are left`);
    // A word that is never cut and has no room at the beginning of a line leaves "…" alone there.
    for (const word of card.querySelectorAll(".mdc-whole")) {
      const line = word.closest(".mdc-source-from, .mdc-source-place, .mdc-proof-text > *, .mdc-under, .mdc-line");
      if (line === null || gone(line) || getComputedStyle(line).textOverflow !== "ellipsis" || line.scrollWidth <= line.clientWidth + 1) continue;
      const before = document.createRange();
      before.setStart(line, 0);
      before.setEndBefore(word);
      if (before.toString().trim().length < 3 && word.getBoundingClientRect().width > line.clientWidth - parseFloat(getComputedStyle(line).fontSize)) problems.push(`${name}: of "${line.textContent}" only "…" is left`);
    }
    // "Say this" stands in one line.
    for (const title of card.querySelectorAll(".mdc--say:not([data-row]) .mdc-title")) if (title.getBoundingClientRect().height > 1.6 * parseFloat(getComputedStyle(title).lineHeight)) problems.push(`${name}: "${title.textContent}" stands in two lines`);
    // "page 2" and a minute stand whole: not cut, and not under the button beside them.
    for (const place of card.querySelectorAll(".mdc-source-place")) {
      const b = place.getBoundingClientRect();
      const line = place.closest(".mdc-proof-text").getBoundingClientRect();
      if (b.width >= 1 && (b.right > line.right + 0.5 || b.left < line.left - 0.5)) problems.push(`${name}: "${place.textContent.trim()}" is cut`);
    }
    const parts = [...card.querySelectorAll(".mdc-main > *, .mdc-proofs > *")].map((el) => [el, el.getBoundingClientRect()]);
    for (const [a, r] of parts) for (const [b, q] of parts) if (a !== b && a.parentElement === b.parentElement && r.top < q.top && r.bottom > q.top + 0.5) problems.push(`${name}: ${a.className} lies on ${b.className}`);
  }
  // The deal as rows: every value begins at one edge, also "50%", which has no letter that says where it begins.
  for (const deal of document.querySelectorAll(".mdww-tiles")) {
    const values = [...deal.querySelectorAll(".mds-tile-value")].filter((el) => getComputedStyle(el.parentElement).display === "contents");
    const starts = values.map((el) => { const words = document.createRange(); words.selectNodeContents(el); const r = words.getBoundingClientRect(); return getComputedStyle(deal).direction === "rtl" ? r.right : r.left; });
    if (Math.max(...starts) - Math.min(...starts) > 1) problems.push(`the deal: its values begin at ${[...new Set(starts.map(Math.round))].join(", ")}`);
  }
  return { problems: [...new Set(problems)], shortened };
}

/** A pretend call on an address of its own, as `cli.mjs serve` gives it; `cut` takes the line away and gives it back. */
async function pretend(name, { now = 1, speed = 1 } = {}) {
  const messages = readCall(await readFile(join(calls, `story-${name}.jsonl`)));
  const messagesFor = (asked) => answer(messages, { now, ...asked });
  let server = await serve({ messagesFor, speed });
  const { port } = server.address();
  const end = async () => { server.closeAllConnections(); await new Promise((done) => server.close(done)); };
  return { messages, address: `http://127.0.0.1:${port}/`, end, async cut(ms) { await end(); await sleep(ms); server = await serve({ messagesFor, speed, port }); } };
}

// Built once, for development: only then a word without its place and React's own warnings are errors.
process.env.NODE_ENV = "development";
const built = await mkdtemp(join(tmpdir(), "madad-web-"));
await build({ root: desktop, base: "./", mode: "development", logLevel: "error", build: { outDir: built, emptyOutDir: true, minify: false, target: "es2022", reportCompressedSize: false, rollupOptions: { input: join(desktop, "scripts/screens/madadWeb.html") } } });
const server = await preview({ root: desktop, base: "/", logLevel: "error", build: { outDir: built }, preview: { port: 5246, strictPort: false } });
const base = server.resolvedUrls.local[0];
const report = [];

async function shoot(browser, engine, theme, lang, [name, query, width, height, press]) {
  const page = await browser.newPage({ viewport: { width, height }, deviceScaleFactor: engine === "webkit" ? 2 : 1.5, colorScheme: theme, reducedMotion: "reduce" });
  const errors = [];
  page.on("pageerror", (e) => errors.push(e.message));
  page.on("console", (m) => m.type() === "error" && errors.push(m.text()));
  const call = query.includes("board=page") ? await pretend(lang, query.includes("end=1") ? { speed: Infinity } : { now: MOMENT }) : null;
  try {
    await page.goto(`${base}scripts/screens/madadWeb.html?${query}&lang=${lang}&theme=${theme}${call ? `&source=${encodeURIComponent(call.address)}` : ""}`);
    // A board that breaks never draws: say why, not only that it is late.
    await page.waitForSelector(call ? ".mdw-line" : ".mdc", { timeout: 30000 }).catch((e) => { throw new Error(`${name} ${lang} ${theme} ${engine}: ${errors.join(" | ") || e.message.split("\n")[0]}`); });
    if (query.includes("end=1")) await page.waitForSelector('.mdf[data-moment="after"]', { timeout: 30000 });
    if (press) await page.locator(press).click();
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(120);
    const picture = `${name}-${lang}-${theme}-${engine}.png`;
    await page.screenshot({ path: join(out, picture), fullPage: true });
    const row = { picture, errors, ...(await page.evaluate(measure)) };
    if (axe && engine === "chromium") {
      await page.addScriptTag({ path: join(desktop, "node_modules/axe-core/axe.min.js") });
      row.axe = await page.evaluate(async () => (await window.axe.run(document, { runOnly: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"] })).violations.map((v) => `${v.impact} ${v.id}: ${v.nodes.slice(0, 3).map((n) => n.target.join(" ")).join(" | ")}`));
    }
    report.push(row);
  } finally {
    await page.close();
    await call?.end();
  }
}

/** Every picture of one engine, a few pages at a time. */
async function run(engine) {
  const browser = await (engine === "webkit" ? webkit : chromium).launch();
  const waiting = arg("themes", "dark,light").flatMap((theme) => arg("langs", "en,ar,ur").flatMap((lang) => SHOTS.filter(([name]) => wanted(name)).map((shot) => [theme, lang, shot])));
  const worker = async () => { for (let next = waiting.shift(); next; next = waiting.shift()) await shoot(browser, engine, ...next); };
  try {
    await Promise.all(Array.from({ length: Number(arg("jobs", "4")[0]) }, worker));
  } finally {
    await browser.close();
  }
}

const results = [];
const found = (engine, what, good, more = "") => results.push({ engine, what, good: Boolean(good), more });

/** What the page knows at the end is what every reader knows (`cli.mjs state`). */
async function sameEnd(browser, engine, name, how, options, during) {
  const call = await pretend(name, options);
  const page = await browser.newPage();
  try {
    await page.goto(`${base}scripts/screens/madadWeb.html?board=state&source=${encodeURIComponent(call.address)}`);
    await page.waitForFunction(() => window.madadState?.().seq > 0, undefined, { timeout: 30000 });
    await during?.(call);
    await page.waitForFunction(() => window.madadState().status === "over", undefined, { timeout: 60000 });
    const mine = await page.evaluate(() => window.madadState());
    const reader = new Reader();
    for (const { text } of call.messages) reader.take(JSON.parse(text));
    const want = JSON.parse(String(reader));
    const other = Object.keys(want).filter((key) => !isDeepStrictEqual(mine[key], want[key]));
    found(engine, `story-${name}, ${how}: knows at the end what every reader knows`, other.length === 0, other.length ? `not the same: ${other.join(", ")}` : `${want.lines.length} lines, message ${want.seq}`);
  } catch (e) {
    found(engine, `story-${name}, ${how}: knows at the end what every reader knows`, false, e.message.split("\n")[0]);
  } finally {
    await page.close();
    await call.end();
  }
}

/** Runs before the page's own code: whatever could send or record says so. */
function watchDoors() {
  window.doors = [];
  const door = (on, name) => { const was = on?.[name]; if (typeof was === "function") on[name] = function (...given) { window.doors.push(name); return was.apply(this, given); }; };
  ["fetch", "WebSocket", "RTCPeerConnection", "MediaRecorder", "AudioContext", "Worker", "SharedWorker", "BroadcastChannel"].forEach((name) => door(window, name));
  door(Navigator.prototype, "sendBeacon");
  door(XMLHttpRequest.prototype, "send");
  if (window.MediaDevices) ["getUserMedia", "getDisplayMedia", "enumerateDevices"].forEach((name) => door(MediaDevices.prototype, name));
}

/** The words of the window itself, in every language. */
const OURS = new Set(Object.values(JSON.parse(await readFile(join(desktop, "../tokens/words/call.json"), "utf8")).words).flatMap(({ en, ar, ur }) => `${en} ${ar} ${ur}`.toLowerCase().split(/[^\p{L}\p{N}]+/u)));

/** Everything on the page pressed, in each width: the one stream stays the only request, and nothing of the call gets out. */
async function pressAll(browser, engine, width, height) {
  const call = await pretend("en", { now: MOMENT });
  const page = await browser.newPage({ viewport: { width, height } });
  const [asked, said] = [[], []];
  page.on("console", (m) => said.push(m.text()));
  page.on("pageerror", (e) => said.push(e.message));
  await page.addInitScript(watchDoors);
  try {
    await page.goto(`${base}scripts/screens/madadWeb.html?board=page&source=${encodeURIComponent(call.address)}&lang=en&theme=dark`);
    await page.waitForSelector(".mdw-line");
    await page.waitForLoadState("load");
    page.on("request", (r) => asked.push(`${r.method()} ${r.url()}`));
    const pressed = new Set();
    const all = "button:visible, input:visible, select:visible, [role=button]:visible, [role=tab]:visible";
    /** What can be pressed now, the newest part of the page last: what a press has opened comes first. */
    const there = async () => (await page.locator(all).evaluateAll((found) => found.map((e, at) => ({ at, name: `${e.tagName} ${e.type ?? ""} ${e.getAttribute("aria-label") ?? e.textContent}`.trim(), opens: e.getAttribute("aria-expanded") === "false" })))).reverse();
    const press = ({ at }) => page.locator(all).nth(at).click({ timeout: 2000 }).catch(() => page.keyboard.press("Escape"));
    const tried = new Set();
    for (let step = 0; step < 200; step++) {
      const now = await there();
      // Something new, or else a part that is closed again and may hold more than was pressed while it was open.
      const next = now.find(({ name }) => !pressed.has(name)) ?? now.find(({ name, opens }) => opens && !tried.has(`${name} ${pressed.size}`));
      if (!next) break;
      if (pressed.has(next.name)) tried.add(`${next.name} ${pressed.size}`);
      pressed.add(next.name);
      await press(next);
    }
    const fonts = asked.filter((a) => !/\.woff2?$/.test(a));
    found(engine, `${width} wide: ${pressed.size} things pressed, no request but the stream`, pressed.size > 12 && fonts.length === 0, fonts.join(", ") || [...pressed].map((name) => name.replace(/^[A-Z]+ \w* ?/, "")).join(" · "));
    const doors = await page.evaluate(() => window.doors);
    found(engine, `${width} wide: nothing sent, no microphone, no recording`, doors.length === 0, doors.join(", "));
    const links = await page.locator("a").evaluateAll((all) => all.map((a) => [a.getAttribute("href"), a.target, a.rel].join(" ")));
    found(engine, `${width} wide: links open beside the page`, links.every((l) => l.endsWith(" _blank noopener noreferrer")), links.join(", "));
    // Every word of four letters and more that was said, and the names, but not those that our own page says too ("this").
    const words = new Set(call.messages.flatMap(({ text }) => { const { data } = JSON.parse(text); return [data.line?.heard?.text, data.line?.shown?.text, data.line?.translation?.text, data.sides?.them?.name].filter(Boolean).flatMap((t) => t.split(/[^\p{L}\p{N}]+/u)); }).filter((w) => w.length > 3 && !OURS.has(w.toLowerCase())));
    const kept = await page.evaluate(async () => [document.title, location.href.replace(/source=[^&]*/, ""), JSON.stringify(localStorage), JSON.stringify(sessionStorage), document.cookie, ...((await indexedDB.databases?.()) ?? []).map((d) => d.name)].join("\n"));
    const out = [...words].filter((w) => `${kept}\n${said.join("\n")}`.split(/[^\p{L}\p{N}]+/u).includes(w));
    found(engine, `${width} wide: no word of the call in the title, the address, the console or the storage`, words.size > 50 && out.length === 0, out.length ? out.join(", ") : `${words.size} words looked for`);
    await page.evaluate(() => window.madadHand("refused"));
    await page.waitForSelector(".mdww-only");
    const left = await page.evaluate(() => document.body.innerText);
    found(engine, `${width} wide: no right any more, and everything of the call is gone`, ![...words].some((w) => left.split(/[^\p{L}\p{N}]+/u).includes(w)) && !left.includes("Harbor"), left.replace(/\s+/g, " "));
  } catch (e) {
    found(engine, `${width} wide: everything pressed`, false, e.message.split("\n")[0]);
  } finally {
    await page.close();
    await call.end();
  }
}

/** Two hours of call, about 1,500 lines, opened in the middle: from the first byte to the newest line on the screen. */
async function longCall(browser, engine) {
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  try {
    await page.goto(`${base}scripts/screens/madadWeb.html?board=page&source=long&lang=en&theme=dark`);
    await page.waitForSelector(".mdw-line", { timeout: 60000 });
    const ms = await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => setTimeout(() => done(Math.round(performance.now() - performance.getEntriesByName("sent")[0].startTime))))));
    found(engine, "two hours of call: the newest lines within 1 s", ms < 1000, `at most ${ms} ms`);
    // To the very first line of the other side: what a drag of the scroll bar to the top does, once the letters are there. A turn of
    // the wheel first: only a person's own scrolling leaves the newest line, never a script's.
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(300);
    await page.hover('[data-list="them"] .mdb-box');
    await page.mouse.wheel(0, -600);
    await page.waitForTimeout(100);
    const up = await page.evaluate(async () => {
      const box = document.querySelector('[data-list="them"] .mdb-box');
      const frame = () => new Promise((done) => requestAnimationFrame(() => setTimeout(done)));
      const lines = () => [...box.querySelectorAll(".mdw-line")].filter((l) => { const [a, b] = [l.getBoundingClientRect(), box.getBoundingClientRect()]; return a.bottom > b.top && a.top < b.bottom; });
      const [from, newest] = [performance.now(), lines().at(-1)?.textContent];
      box.scrollTop = 0;
      do await frame(); while (performance.now() - from < 5000 && (lines().length === 0 || box.scrollTop > 0));
      return { ms: Math.round(performance.now() - from), top: box.scrollTop, moved: lines()[0]?.textContent !== newest, rows: box.querySelectorAll(".mdw-line").length };
    });
    found(engine, "two hours of call: from the newest line to the first one within 1 s", up.ms < 1000 && up.top === 0 && up.moved && up.rows <= 60, `${up.ms} ms, ${up.rows} lines in the page${up.top ? `, stands at ${Math.round(up.top)} px` : ""}`);
  } catch (e) {
    found(engine, "two hours of call: the newest lines within 1 s", false, e.message.split("\n")[0]);
  } finally {
    await page.close();
  }
}

async function check(engine) {
  const browser = await (engine === "webkit" ? webkit : chromium).launch();
  try {
    if (wanted("long")) await longCall(browser, engine); // measured alone
    if (wanted("ends")) await Promise.all(["en", "ar", "ur"].flatMap((name) => [
      sameEnd(browser, engine, name, "from the start", { speed: Infinity }),
      sameEnd(browser, engine, name, `come at message ${MOMENT}`, { now: MOMENT, speed: Infinity }),
      sameEnd(browser, engine, name, "its line cut for 10 seconds", { speed: 60 }, async (call) => { await sleep(3000); await call.cut(10_000); }),
    ]));
    if (wanted("press")) for (const [width, height] of [[1440, 900], [1024, 700], [390, 844]]) await pressAll(browser, engine, width, height);
  } finally {
    await browser.close();
  }
}

try {
  await Promise.all(arg("engines", "chromium,webkit").map(checks ? check : run));
} finally {
  await server.close();
  await rm(built, { recursive: true, force: true });
}
if (checks) {
  await writeFile(join(out, "checks.json"), JSON.stringify(results, null, 2));
  for (const { engine, what, good, more } of results) console.log(`${good ? "ok   " : "WRONG"} ${engine}: ${what}${more ? ` (${more})` : ""}`);
  const wrong = results.filter(({ good }) => !good).length;
  console.log(`${results.length} checks, ${wrong} wrong`);
  process.exit(wrong ? 1 : 0);
}
report.sort((a, b) => a.picture.localeCompare(b.picture));
await writeFile(join(out, "measures.json"), JSON.stringify(report, null, 2));
let bad = 0;
for (const r of report) {
  const wrong = [...r.errors, ...r.problems, ...(r.axe ?? [])];
  if (wrong.length > 0) bad++;
  console.log(`${wrong.length ? "WRONG" : "ok   "} ${r.picture}${r.shortened.length ? `, ends in "…": ${r.shortened.length}` : ""}${wrong.length ? `\n      ${wrong.join("\n      ")}` : ""}`);
}
console.log(`${report.length} pictures, ${bad} with something wrong`);
process.exitCode = bad > 0 ? 1 : 0;
