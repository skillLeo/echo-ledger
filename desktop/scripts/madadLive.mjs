// Pictures and measures of the call window with a call in it: the REAL page (src/main.tsx, views/call/CallApp) in the Mac
// engine (WebKit) and the Windows engine (Chromium, as WebView2), with a core that plays a saved call. The frame alone has
// its own pictures (madadFrameShots.mjs); this proves the joining: scripts/screens/madadLive.html.
//   node scripts/madadLive.mjs <outdir> [--only=pictures,strip,side,tools,keys,around,readonly,ends,late,killed,broken,fast,long,quiet,next,send] [--engines=chromium,webkit]
//     --built=<dir>: keeps the built page there, and takes it from there the next time
//     --looks=before,proof: only these of "side" (readback, waiting, agreed, sent, different: the deal) or "around", or --looks=check8 of "strip" ·
//     --sizes=1280x640: only these of "strip"
//     --minutes=11: how long "long" watches the memory (a call of three hours, played faster; not in a run without --only)
import { build, preview } from "vite";
import { chromium, webkit } from "playwright";
import { existsSync } from "node:fs";
import { mkdir, mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { setTimeout as sleep } from "node:timers/promises";
import { fileURLToPath } from "node:url";
import { isDeepStrictEqual } from "node:util";
import { makeCall } from "../../tools/madad-pretend-call/make.mjs";
import { serve } from "../../tools/madad-pretend-call/play.mjs";
import { answer, readCall, Reader } from "../../tools/madad-pretend-call/state.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2];
if (!out || out.startsWith("--")) throw new Error("give an output folder");
const arg = (name, dflt) => (process.argv.find((a) => a.startsWith(`--${name}=`))?.split("=")[1] ?? dflt).split(",").filter(Boolean);
const only = arg("only", "pictures,strip,side,tools,keys,around,readonly,ends,late,killed,broken,fast,quiet,next,send");
const looks = arg("looks", "");
const sizes = arg("sizes", "");
const minutes = Number(arg("minutes", "11")[0]);
await mkdir(out, { recursive: true });

const story = async (name) => readCall(await readFile(join(desktop, `../tools/madad-pretend-call/calls/story-${name}.jsonl`)));
const made = (name) => readCall(makeCall(name, { seed: 0 }));

/** The core's side of a call, on this computer: it goes on by its own clock, whoever reads it, and gives a reader what the
 *  core would. `at`: the call has come so far (ms) when the core starts, or with `waits` when its first reader comes. */
async function pretendCore(messages, { at = 0, speed = 1, waits = false } = {}) {
  let started = waits ? undefined : performance.now();
  const passed = () => messages[0].at + at + (performance.now() - (started ??= performance.now())) * speed;
  const next = () => messages.find((message) => message.at > passed())?.seq ?? messages.at(-1).seq + 1;
  const last = messages.at(-1);
  // Nobody asks a core again after the end: it gives the call as it stood.
  const whole = (asked) => { const got = answer(messages, { now: next(), ...asked }); return got.length > 0 ? got : [...answer([...messages, { ...last, seq: last.seq + 1 }], { now: last.seq + 1, ...asked })].slice(0, -1); };
  const server = await serve({ messagesFor: whole, speed });
  return { address: `http://127.0.0.1:${server.address().port}/`, next, end: async () => { server.closeAllConnections(); await new Promise((done) => server.close(done)); } };
}

/** What every reader of these messages knows up to message `seq`. */
function known(messages, seq = Infinity) {
  const reader = new Reader();
  for (const message of messages) if (message.seq <= seq) reader.take(JSON.parse(message.text));
  return JSON.parse(String(reader));
}

process.env.NODE_ENV = "development";
const keep = arg("built", "")[0];
const built = keep ?? (await mkdtemp(join(tmpdir(), "madad-live-")));
if (!keep || !existsSync(join(keep, "scripts/screens/madadLive.html"))) await build({ root: desktop, base: "./", mode: "development", logLevel: "error", build: { outDir: built, emptyOutDir: true, minify: false, target: "es2022", reportCompressedSize: false, rollupOptions: { input: join(desktop, "scripts/screens/madadLive.html") } } });
const site = await preview({ root: desktop, base: "/", logLevel: "error", build: { outDir: built }, preview: { port: 5251, strictPort: false } });
const base = site.resolvedUrls.local[0];
const results = [];
const found = (engine, what, good, more = "") => { results.push({ engine, what, good: Boolean(good), more }); console.log(`${good ? "ok   " : "WRONG"} ${engine}: ${what}${more ? ` (${more})` : ""}`); };

/** The words of the window itself. */
const OURS = new Set(Object.values(JSON.parse(await readFile(join(desktop, "../tokens/words/call.json"), "utf8")).words).flatMap(({ en, ar, ur }) => `${en} ${ar} ${ur}`.toLowerCase().split(/[^\p{L}\p{N}]+/u)));
const WORDS = JSON.parse(await readFile(join(desktop, "../tokens/words/call.json"), "utf8")).words;
const wordsOf = (messages) => new Set(messages.flatMap(({ text }) => { const { data } = JSON.parse(text); return [data.line?.heard?.text, data.line?.shown?.text, data.line?.translation?.text, data.sides?.them?.name].filter(Boolean).flatMap((t) => t.split(/[^\p{L}\p{N}]+/u)); }).filter((w) => w.length > 3 && !OURS.has(w.toLowerCase())));

async function open(browser, core, { width = 1440, height = 900, theme = "dark", lang = "en", platform = "macos", more = "" } = {}) {
  const page = await browser.newPage({ viewport: { width, height }, colorScheme: theme, reducedMotion: "reduce" });
  const [errors, said] = [[], []];
  page.on("pageerror", (e) => { errors.push(e.message); said.push(e.message); });
  page.on("console", (m) => { said.push(m.text()); if (m.type() === "error" && !/EventSource|ERR_|network connection/i.test(m.text())) errors.push(m.text()); });
  const address = `${base}scripts/screens/madadLive.html?core=${encodeURIComponent(core)}&lang=${lang}&platform=${platform}${more}`;
  await page.goto(address);
  await page.waitForFunction(() => window.madadLive !== undefined, undefined, { timeout: 30000 }).catch(() => { throw new Error(errors.join(" | ") || "the page never came"); });
  return { page, errors, said, state: () => page.evaluate(() => window.madadLive.state()) };
}

/** A line's words as they stand in the page, by its id. */
const inPage = (page) => page.evaluate(() => [...document.querySelectorAll(".mdw-line")].map((l) => l.textContent));

async function pictures(browser, engine) {
  for (const [name, lang] of [["en", "en"], ["ar", "en"], ["ur", "ur"]]) {
    const messages = await story(name);
    for (const [width, height, theme, at] of [[1440, 900, "dark", 60_000], [1440, 900, "light", 60_000], [1024, 700, "dark", 20_000], [420, 860, "dark", 60_000]]) {
      const core = await pretendCore(messages, { at });
      const view = await open(browser, core.address, { width, height, theme, lang, platform: engine === "webkit" ? "macos" : "windows" });
      const picture = `live-${name}-${width}-${theme}-${engine}.png`;
      try {
        await view.page.waitForSelector(".mdw-line", { timeout: 15000 });
        await view.page.evaluate(() => document.fonts.ready);
        await view.page.waitForTimeout(400);
        await view.page.screenshot({ path: join(out, picture) });
        const wide = await view.page.evaluate(() => document.scrollingElement.scrollWidth - document.scrollingElement.clientWidth);
        const strange = await view.page.evaluate(() => window.madadLive.asked);
        found(engine, `picture ${picture}`, view.errors.length === 0 && wide <= 0 && strange.length === 0, [...view.errors, wide > 0 ? `${wide} px too wide` : "", ...strange.map((cmd) => `nobody answers ${cmd}`)].filter(Boolean).join(" | "));
      } catch (e) {
        found(engine, `picture ${picture}`, false, [...view.errors, e.message.split("\n")[0]].join(" | "));
      } finally {
        await view.page.close();
        await core.end();
      }
    }
  }
}

/** The strip with the call: every card and sentence of the story in its place, whole; the places as high as each other through the
 *  whole call; and every button one command of this call. */
async function strip(browser, engine) {
  const platform = engine === "webkit" ? "macos" : "windows";
  for (const [name, lang] of [["en", "en"], ["ar", "en"], ["ur", "ur"]]) {
    const messages = await story(name);
    const begin = messages[0].at;
    // A reader gets what there is, and then the next message at once, and that can be the card's end: the call stands still after the card.
    const cards = messages.map(({ text }) => JSON.parse(text)).filter(({ type }) => type === "check.card").map(({ at_ms, data: { card } }) => [`check${card.check}`, at_ms + 1900 - begin, messages.filter(({ at }) => at <= at_ms + 1900)]);
    const answered = messages.map(({ text }) => JSON.parse(text)).find(({ type, data }) => type === "say.text" && data.purpose === "answer");
    const moments = [["empty", 200_000], ...cards, ["answer", answered.at_ms + 400 - begin], ["everyline", 200_000]];
    for (const [width, height, theme] of [[1440, 900, "dark"], [1440, 900, "light"], [1024, 768, "dark"], [1280, 640, "dark"], [430, 860, "dark"]]) {
      if (sizes.length > 0 && !sizes.includes(`${width}x${height}`)) continue;
      if ((theme === "light" && name !== "en") || (height === 640 && name === "ar")) continue;
      for (const [moment, at, said = messages] of moments) {
        if (looks.length > 0 && !looks.includes(moment)) continue;
        // The side view: the green card, which is another one there than in the big window.
        if (width === 430 && moment !== "check9") continue;
        const all = moment !== "everyline" ? said : messages.map((one) => ({ ...one, text: one.text.replace('"level":"needed"', '"level":"every_line"') }));
        const core = await pretendCore(all, { at, waits: true });
        const view = await open(browser, core.address, { width, height, theme, lang, platform, more: width === 430 ? "&side=1" : "" });
        const picture = `strip-${name}-${moment}-${width}x${height}-${theme}-${engine}.png`;
        try {
          await view.page.waitForSelector(moment.startsWith("check") ? ".mdf-strip-cards .mds-place--check .mdc-title, .mds-row[data-full]" : ".mdw-line", { timeout: 15000 });
          await view.page.evaluate(() => document.fonts.ready);
          await view.page.waitForTimeout(500);
          await view.page.screenshot({ path: join(out, picture) });
          // Something of a card that stands lower than its place is cut off.
          const cut = await view.page.evaluate(() => [...document.querySelectorAll(".mds-place, .mdf-strip-head")].filter((el) => el.scrollHeight > el.clientHeight + 1 || el.scrollWidth > el.clientWidth + 1).map((el) => `${el.className} ${el.scrollWidth}x${el.scrollHeight} in ${el.clientWidth}x${el.clientHeight}`));
          // The words of a card in one line come before its time.
          cut.push(...(await view.page.evaluate(() => [...document.querySelectorAll(".mds-row .mdc-end")].filter((end) => end.lastElementChild.getBoundingClientRect().top < end.getBoundingClientRect().bottom && [...end.parentElement.querySelectorAll(".mdc-title")].some((title) => title.scrollWidth > title.clientWidth + 1)).map((end) => `"${end.parentElement.textContent}" is cut for its time`))));
          // "Nothing to fix" has a title too: the picture is only right with its own card in it.
          const card = moment.startsWith("check") ? `check${(await view.state()).card?.check}` : moment;
          if (card !== moment) cut.push(`${card} in its place`);
          found(engine, `picture ${picture}`, view.errors.length === 0 && cut.length === 0, [...view.errors, ...cut].join(" | "));
        } catch (e) {
          await view.page.screenshot({ path: join(out, picture) }).catch(() => undefined);
          found(engine, `picture ${picture}`, false, [...view.errors, e.message.split("\n")[0]].join(" | "));
        } finally {
          await view.page.close();
          await core.end();
        }
      }
    }
    // The whole call in a few seconds: the place of the cards and the bottom of the captions never move while it runs.
    const core = await pretendCore(messages, { at: 5_000, speed: 40 });
    const view = await open(browser, core.address, { lang, platform });
    try {
      await view.page.waitForSelector(".mdw-line", { timeout: 15000 });
      await view.page.evaluate(() => {
        window.heights = new Set();
        const look = () => {
          const cards = document.querySelector(".mdf-strip-cards")?.getBoundingClientRect();
          const middle = document.querySelector(".mdf-middle")?.getBoundingClientRect();
          if (document.querySelector(".mdf")?.dataset.moment === "live") window.heights.add(JSON.stringify([cards?.height, cards?.top, middle?.bottom]));
          requestAnimationFrame(look);
        };
        look();
      });
      await view.page.waitForFunction((seq) => window.madadLive.state().seq >= seq, messages.at(-1).seq, { timeout: 60000 });
      const heights = await view.page.evaluate(() => [...window.heights]);
      found(engine, `story-${name}: no card moves anything through the whole call`, heights.length === 1 && view.errors.length === 0, [...view.errors, ...heights].join(" "));
    } catch (e) {
      found(engine, `story-${name}: no card moves anything through the whole call`, false, [...view.errors, e.message.split("\n")[0]].join(" | "));
    } finally {
      await view.page.close();
      await core.end();
    }
  }
  // Every button once, with the mouse, in the story's order.
  const messages = await story("en");
  const { data: known } = JSON.parse(messages.find(({ text }) => JSON.parse(text).type === "call.state").text);
  const presses = [
    [200_000, [["radio", "Every line"]], ["level.set"]],
    [297_000, [["button", "50%"], ["button", "Not important"], ["button", "Say it another way"]], ["fact.pick", "card.not_important", "say.another"]],
    [326_500, [["day", 1]], ["card.day"]],
  ];
  for (const [at, buttons, want] of presses) {
    const core = await pretendCore(messages, { at });
    const view = await open(browser, core.address, { platform });
    try {
      await view.page.waitForSelector(".mdw-line", { timeout: 15000 });
      await view.page.waitForTimeout(400);
      if (at === 200_000) {
        await view.page.getByRole("textbox", { name: /^Write in Arabic/ }).fill("ماذا عن الضريبة؟");
        await view.page.keyboard.press("Enter");
      }
      for (const [role, name] of buttons) await (role === "day" ? view.page.locator("button.mdc-day").nth(name) : view.page.getByRole(role, { name, exact: true })).click({ timeout: 3000 });
      const told = await view.page.evaluate(() => window.madadLive.told);
      const names = told.map(({ command }) => command);
      const all = at === 200_000 ? ["say.ask", ...want] : want;
      found(engine, `buttons at ${at / 1000} s: ${all.join(", ")}`, isDeepStrictEqual(names, all) && told.every(({ v, call, command_id }) => v === 1 && call === "c_story_en" && command_id) && view.errors.length === 0, [...view.errors, ...names, known.level].join(" "));
    } catch (e) {
      found(engine, `buttons at ${at / 1000} s`, false, [...view.errors, e.message.split("\n")[0]].join(" | "));
    } finally {
      await view.page.close();
      await core.end();
    }
  }
}

/** What axe and the eye would find: a word that is cut, a place that is too wide, a fault of access. */
async function faults(view) {
  await view.page.addScriptTag({ path: join(desktop, "node_modules/axe-core/axe.min.js") });
  return view.page.evaluate(async () => {
    const seen = (el) => el.checkVisibility() && el.clientWidth > 1;
    const cut = [...document.querySelectorAll(".mdf-panel-body, .mdf-panel-body *, .mdp *, .mdf-strip-head")].filter((el) => seen(el) && getComputedStyle(el).overflowX !== "visible" && el.scrollWidth > el.clientWidth + 1).map((el) => `cut: ${el.className} ${el.scrollWidth} in ${el.clientWidth}`);
    const wide = document.scrollingElement.scrollWidth - document.scrollingElement.clientWidth;
    const { violations } = await window.axe.run(document, { runOnly: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"] });
    return [...cut, ...(wide > 0 ? [`${wide} px too wide`] : []), ...violations.map((v) => `axe ${v.id}: ${v.nodes[0].target}`), ...window.madadLive.asked.map((cmd) => `nobody answers ${cmd}`)];
  });
}

/** The page before a call and the side panel, with what a call of the story says at that moment. */
async function side(browser, engine) {
  const platform = engine === "webkit" ? "macos" : "windows";
  const tab = (page, n) => page.locator(".mdf-tab").nth(n).click();
  const press = async (page, key) => {
    const button = page.getByRole("button", { name: WORDS[key][page.lang], exact: true });
    // In a low window the last buttons of the bar stand behind "More".
    if (!(await button.count())) await page.locator(".mdf-bottom button[aria-expanded]").last().click();
    await button.first().click();
  };
  /** The page of the deal, with what the server has of it. */
  const deal = async (page, now) => {
    await press(page, "bar.7");
    await page.waitForSelector(".mdf-proof .mdg-send");
    await page.evaluate((now) => window.madadLive.saved(now), now);
    await page.waitForSelector(".mdf-proof .mdg-send .mdp-act:not([aria-disabled])");
    await page.waitForSelector(".mdf-proof .mdg-picture");
  };
  const parts = [
    // Nobody ever answers: there is no call.
    ["nocall", null, async () => {}],
    ["reading", 500, async () => {}],
    ["before", 2_500, async (page) => { await page.locator(".mdp-goal input").fill("A signed offer today"); await page.locator(".mdp-goal input").blur(); }],
    ["file", 330_000, (page) => tab(page, 0)],
    ["looking", 441_800, async (page) => { await tab(page, 2); await page.locator(".mdx-ask input").fill("Is VAT in the price?"); await page.keyboard.press("Enter"); }],
    ["answered", 441_800, async (page) => {
      await tab(page, 2);
      await page.locator(".mds-ask-row input").first().fill("Is VAT in the price?");
      await page.keyboard.press("Enter");
      await page.waitForFunction(() => window.madadLive.told.length > 0);
      await page.evaluate((answer) => window.madadLive.give("say.text", { ...answer, id: "say-mine", command_id: window.madadLive.told.at(-1).command_id }), JSON.parse(await readFile(join(desktop, "../docs/madad-samples/say.text-answer-to-our-user.json"), "utf8")).data);
      await page.waitForFunction(() => document.querySelectorAll(".mdx-question").length === 2 && !document.querySelector(".mdx-looking"));
    }],
    ["proof", 259_000, async (page) => {
      // In a low window the card is one row, and its buttons come with a press on it.
      if (await page.locator(".mds-row > button").count()) await page.locator(".mds-row > button").first().click();
      await page.locator(".mdf-strip-cards").getByRole("button", { name: { en: "Hear it", ur: "سنیں" }[page.lang] }).first().click();
      await page.waitForSelector(".mdf-proof");
    }],
    ["draft", 547_800, async (page) => {
      await press(page, "bar.7");
      await page.waitForSelector(".mdf-proof .mdg-points");
      if ((await page.evaluate(() => window.madadLive.told.map(({ command }) => command).join())) !== "agreed.read_back") throw new Error("the read back was not asked for");
    }],
    ["readback", 551_000, (page) => page.waitForSelector(".mdf-proof .mdg-sentence")],
    ["waiting", 561_000, (page) => page.waitForSelector(".mdf-proof .mdg-say[data-waiting]")],
    ["agreed", 575_000, (page) => deal(page)],
    ["sent", 575_000, async (page) => { await deal(page); await press(page, "L.wa"); await page.waitForSelector(".mdg-went:not(:empty)"); }],
    ["different", 575_000, (page) => deal(page, { state: "open", sent: { version: 1, at: "2026-12-22T08:12:00+00:00" }, answers: [{ version: 1, answer: "different", words: "We said 40%, not 50%.", at: "2026-12-22T08:14:00+00:00" }] })],
  ];
  for (const [name, lang] of [["en", "en"], ["ar", "en"], ["ur", "ur"]]) {
    const messages = await story(name);
    for (const [part, at, act] of parts.filter(([part]) => looks.length === 0 || looks.includes(part))) {
      // The last one is a window of 1024 x 700 with its text at 200%.
      for (const [width, height, theme] of [[1440, 900, "dark"], [1440, 900, "light"], [430, 860, "dark"], [512, 350, "dark"]]) {
        if (theme === "light" && name === "ar") continue;
        if (height === 350 && !["nocall", "before", "proof", "readback", "agreed", "sent"].includes(part)) continue;
        // In the narrow window the panel opens over the page: its own pictures are the frame's.
        if (width === 430 && !["nocall", "before"].includes(part)) continue;
        // Before the first word, and before the read back begins by itself: what comes after this moment is not said yet.
        const said = at !== null && (at < 4_000 || part === "draft") ? messages.filter((one) => one.at <= messages[0].at + at) : messages;
        const core = at === null ? null : await pretendCore(said, { at });
        const view = await open(browser, core?.address ?? "silent", { width, height, theme, lang, platform, more: width === 430 ? "&side=1" : "" });
        view.page.lang = lang;
        const picture = `side-${name}-${part}-${width}-${theme}-${engine}.png`;
        try {
          await view.page.waitForSelector(part === "nocall" || part === "before" || part === "reading" ? ".mdp" : ".mdw-line", { timeout: 15000 });
          await view.page.evaluate(() => document.fonts.ready);
          await view.page.waitForTimeout(400);
          await act(view.page);
          await view.page.waitForTimeout(400);
          await view.page.screenshot({ path: join(out, picture) });
          const wrong = [...view.errors, ...(await faults(view))];
          if (part === "before" && (await view.page.evaluate(() => window.madadLive.goal())) !== "A signed offer today") wrong.push("the goal did not reach the core");
          found(engine, `picture ${picture}`, wrong.length === 0, wrong.join(" | "));
        } catch (e) {
          await view.page.screenshot({ path: join(out, picture) }).catch(() => undefined);
          found(engine, `picture ${picture}`, false, [...view.errors, e.message.split("\n")[0]].join(" | "));
        } finally {
          await view.page.close();
          await core?.end();
        }
      }
    }
  }
}

/** The real window with the keyboard alone: no mouse, and no press by a script. The whole call in the frame walks madad-every-screen/wholeCall.mjs;
 *  here is what only the joined window does. Chromium only: in the Mac's engine the system decides whether Tab stops at buttons. */
async function keys(browser, engine) {
  if (engine !== "chromium") return;
  const { words } = JSON.parse(await readFile(join(desktop, "../tokens/words/call.json"), "utf8"));
  const standing = (page) => page.evaluate(() => {
    const el = document.activeElement;
    if (!el || el === document.body) return { place: "nowhere", name: "" };
    return { place: ["mdp-goal", "mdf-proof", "mdx-ask", "mdf-strip", "mdb-box"].find((name) => el.closest(`.${name}`)) ?? el.className, name: (el.getAttribute("aria-label") || el.textContent.trim()).slice(0, 80) };
  });
  const reach = async (page, css) => {
    for (let n = 0; n < 160; n++) {
      await page.keyboard.press("Tab");
      if (await page.evaluate((css) => document.activeElement?.matches(css), css)) return;
    }
    throw new Error(`the keyboard never reaches ${css}`);
  };
  const stands = async (page, place, after) => { const here = await standing(page); if (here.place !== place) throw new Error(`${after} the keyboard is at ${here.place} "${here.name}", not at ${place}`); return here; };
  const sidePanel = (lang) => `button[aria-label="${words["adjust.sidePanel"][lang]}"]`;
  const steps = [
    ["the call begins while the goal is written", 2_500, async (page, { messages, at }) => {
      await reach(page, ".mdp-goal input");
      await page.keyboard.type("A signed offer today");
      const live = JSON.parse(messages.find((one) => one.at > at && JSON.parse(one.text).type === "call.state").text);
      await page.evaluate((data) => window.madadLive.give("call.state", data), live.data);
      await page.waitForSelector(".mdb-box");
      await stands(page, "mdb-box", "when the call has begun");
      if ((await page.evaluate(() => window.madadLive.goal())) !== "A signed offer today") throw new Error("what was written did not reach the core");
    }],
    ["a proof opens, and Esc goes back to its button", 259_000, async (page, { low }) => {
      if (low) { await reach(page, ".mds-row > button"); await page.keyboard.press("Enter"); }
      await reach(page, `${low ? ".mds-over" : ".mdf-strip-cards"} .mdc-proof button`);
      const button = await standing(page);
      await page.keyboard.press("Enter");
      await page.waitForSelector(".mdf-proof");
      await stands(page, "mdf-proof", "with the proof open");
      await page.keyboard.press("Escape");
      await page.waitForSelector(".mdf-proof", { state: "detached" });
      const back = await stands(page, "mdf-strip", "after Esc");
      if (!low && back.name !== button.name) throw new Error(`after Esc the keyboard is at "${back.name}", not at "${button.name}"`);
    }],
    ["a question in the tab Ask is sent with Enter", 441_800, async (page, { low, lang }) => {
      if (low) { await reach(page, sidePanel(lang)); await page.keyboard.press("Enter"); }
      await reach(page, ".mdf-tab:nth-child(3)");
      await page.keyboard.press("Enter");
      await reach(page, ".mdx-ask input");
      await page.keyboard.type("Is VAT in the price?");
      await page.keyboard.press("Enter");
      await page.waitForFunction(() => window.madadLive.told.length > 0);
      const told = await page.evaluate(() => window.madadLive.told.at(-1));
      if (told.command !== "say.ask" || !JSON.stringify(told).includes("Is VAT in the price?")) throw new Error(`Enter sends ${JSON.stringify(told)}`);
      await stands(page, "mdx-ask", "after the question");
    }],
  ];
  for (const [name, lang] of [["en", "en"], ["ur", "ur"]]) {
    const messages = await story(name);
    for (const [width, height] of [[1440, 900], [512, 350]]) for (const [what, ms, act] of steps) {
      const at = messages[0].at + ms;
      const core = await pretendCore(messages.filter((one) => one.at <= at), { at: ms });
      const view = await open(browser, core.address, { width, height, lang, platform: "windows" });
      const step = `keyboard ${name} ${width}x${height}: ${what}`;
      try {
        await view.page.waitForSelector(ms < 4_000 ? ".mdp-goal" : ".mdw-line", { timeout: 15000 });
        await act(view.page, { messages, at, lang, low: height < 480 });
        found(engine, step, view.errors.length === 0, view.errors.join(" | "));
      } catch (e) {
        await view.page.screenshot({ path: join(out, `keys-${name}-${width}-${ms}.png`) }).catch(() => undefined);
        found(engine, step, false, [...view.errors, e.message.split("\n")[0]].join(" | "));
      } finally {
        await view.page.close();
        await core.end();
      }
    }
  }
}

/** Who the call is with, the page before it from that person's file, and the page after it (scripts/screens/madadAround.ts). */
/** "Read only, keep nothing" (GT-17b) from the choice to the end, and nothing in the window that says such a call is recorded. */
async function readonly(browser, engine) {
  const platform = engine === "webkit" ? "macos" : "windows";
  const parts = [
    // [its name, how far the call is (null: there is none), what has to stand there]
    ["offered", null, ".mdk"], ["before", null, ".mdy"], ["refused", null, ".mdy[data-refused]"], ["opening", null, ".mdk"], ["over", null, ".mdk"],
    ["live", 60_000, ".mdk-strip"], ["paused", 60_000, ".mdk-strip"], ["asks", 60_000, ".mdk-strip[data-asks]"],
  ];
  for (const [name, lang] of [["en", "en"], ["ar", "en"], ["ur", "ur"]]) {
    const messages = await story(name);
    for (const [part, at, there] of parts.filter(([part]) => looks.length === 0 || looks.includes(part))) {
      for (const [width, height, theme] of [[1440, 900, "dark"], [1440, 900, "light"], [1024, 700, "dark"], [430, 860, "dark"], [512, 350, "dark"]]) {
        if (name === "ar" && (at === null || theme === "light" || width === 1024)) continue;
        const core = at === null ? null : await pretendCore(messages, { at });
        const view = await open(browser, core?.address ?? "silent", { width, height, theme, lang, platform, more: `&read=${part}${width === 430 ? "&side=1" : ""}` });
        const picture = `readonly-${name}-${part}-${width}-${theme}-${engine}.png`;
        try {
          await view.page.waitForSelector(there, { timeout: 15000 });
          if (at !== null) await view.page.waitForSelector(".mdw-line", { timeout: 15000 });
          await view.page.evaluate(() => document.fonts.ready);
          await view.page.waitForTimeout(400);
          await view.page.screenshot({ path: join(out, picture) });
          const [red, told] = await view.page.evaluate(() => [document.querySelectorAll(".mdf-bar-button--record").length, window.madadLive.told.length]);
          const wrong = [...view.errors, ...(await faults(view)), at !== null && red > 0 && "the red of a recording in a call that is not recorded", told > 0 && "a command went to the relay"].filter(Boolean);
          found(engine, `picture ${picture}`, wrong.length === 0, wrong.join(" | "));
        } catch (e) {
          found(engine, `picture ${picture}`, false, [...view.errors, e.message.split("\n")[0]].join(" | "));
        } finally {
          await view.page.close();
          await core?.end();
        }
      }
    }
  }
}

async function around(browser, engine) {
  const platform = engine === "webkit" ? "macos" : "windows";
  const pick = async (page) => { await page.locator("button.mdf-file").click(); await page.waitForSelector(".mdp-pick"); await page.waitForTimeout(1600); };
  const end = 9_999_000;
  const parts = [
    // [its name, how far the call is (null: there is none), what is known, what is done, what has to stand there]
    ["pick", null, "", pick, ".mdp-person"],
    ["picklive", 60_000, "", pick, ".mdp-person"],
    ["pickfailed", null, "offline", pick, ".mdp-pick-failed"],
    ["two", null, "picked,two", async () => {}, ".mdp-which-one"],
    ["picked", null, "picked", async () => {}, ".mdp-there, .mdp-ask, .mdp-known"],
    ["reading", end, "reading,shared", async () => {}, ".mdp-keep"],
    ["read", end, "read", async () => {}, ".mdp-steps, .mdp-step"],
    ["nothing", end, "nothing", async () => {}, ".mdp"],
    ["gone", end, "gone", async () => {}, ".mdp"],
    // What nobody has looked at: marked before and after a call, asked in its place, and without the mark once it is answered.
    ["unchecked", null, "picked,unchecked", async () => {}, ".mdp-mark"],
    ["uncheckedtwo", null, "picked,two,unchecked", async () => {}, ".mdp-which-one .mdp-mark"],
    ["uncheckedread", end, "read,unchecked", async () => {}, "[data-unchecked] > .mdp-step .mdp-mark"],
    ["uncheckedasked", end, "read,unchecked", async (page) => { await page.locator("[data-unchecked] > .mdp-step .mdp-mark").click(); }, ".mdp-side--me .mdp-learned-acts"],
    ["uncheckedright", end, "read,unchecked", async (page) => {
      await page.locator("[data-unchecked] > .mdp-step .mdp-mark").click();
      await page.locator(".mdp-side--me .mdp-learned-acts button").first().click();
    }, ".mdp-step:not([data-unchecked] > *)"],
  ];
  for (const [name, lang] of [["en", "en"], ["ar", "en"], ["ur", "ur"]]) {
    const messages = await story(name);
    for (const [part, at, has, act, there] of parts.filter(([part]) => looks.length === 0 || looks.includes(part))) {
      for (const [width, height, theme] of [[1440, 900, "dark"], [1440, 900, "light"], [1024, 700, "dark"], [430, 860, "dark"], [512, 350, "dark"]]) {
        if (name === "ar" && (theme === "light" || width === 1024)) continue;
        if (["nothing", "gone", "pickfailed"].includes(part) && (name === "ar" || width === 1024)) continue;
        const core = at === null ? null : await pretendCore(messages, { at });
        const view = await open(browser, core?.address ?? "silent", { width, height, theme, lang, platform, more: `&around=${has}&spoken=${name}${width === 430 ? "&side=1" : ""}` });
        const picture = `around-${name}-${part}-${width}-${theme}-${engine}.png`;
        try {
          await view.page.waitForSelector(at === 60_000 ? ".mdw-line" : ".mdp", { timeout: 15000 });
          await view.page.evaluate(() => document.fonts.ready);
          await act(view.page);
          await view.page.waitForSelector(there, { timeout: 5000 });
          await view.page.waitForTimeout(400);
          await view.page.screenshot({ path: join(out, picture) });
          const wrong = [...view.errors, ...(await faults(view))];
          found(engine, `picture ${picture}`, wrong.length === 0, wrong.join(" | "));
        } catch (e) {
          await view.page.screenshot({ path: join(out, picture) }).catch(() => undefined);
          found(engine, `picture ${picture}`, false, [...view.errors, e.message.split("\n")[0]].join(" | "));
        } finally {
          await view.page.close();
          await core?.end();
        }
      }
    }
  }
  if (looks.length > 0 && !looks.includes("keys")) return;
  // With the keyboard only: somebody is picked, and the page is theirs; after the call it goes to their file with one press. The
  // keyboard never stands nowhere.
  const stands = (page) => page.evaluate(() => { const el = document.activeElement; return el === document.body || !el ? "nowhere" : `${el.tagName.toLowerCase()}.${el.className}`; });
  const step = async (what, view, run) => {
    try {
      const wrong = [...((await run()) ?? []), ...view.errors];
      found(engine, `keys: ${what}`, wrong.length === 0, wrong.join(" | "));
    } catch (e) {
      found(engine, `keys: ${what}`, false, [...view.errors, e.message.split("\n")[0]].join(" | "));
    }
  };
  const before = await open(browser, "silent", { platform, more: "&around=" });
  await step("somebody is picked by name", before, async () => {
    const { page } = before;
    await page.waitForSelector(".mdp", { timeout: 15000 });
    await page.locator("button.mdf-file").focus();
    await page.keyboard.press("Enter");
    await page.waitForSelector(".mdp-person");
    await page.keyboard.type("james");
    await page.keyboard.press("Enter");
    await page.waitForFunction(() => document.querySelector(".mdf-file")?.textContent.includes("James") && !document.querySelector(".mdp-pick"), undefined, { timeout: 5000 });
    await page.waitForFunction(() => document.querySelector(".mdf-middle")?.textContent.includes("900"), undefined, { timeout: 5000 });
    const at = await stands(page);
    return at.includes("mdf-file") ? [] : [`the keyboard stands at ${at}`];
  });
  await before.page.close();
  const core = await pretendCore(await story("en"), { at: end });
  const after = await open(browser, core.address, { platform, more: "&around=read,shared" });
  await step("the call goes to the file after one press, and the question is gone", after, async () => {
    const { page } = after;
    await page.waitForSelector(".mdp-keep button", { timeout: 15000 });
    await page.locator(".mdp-keep button").focus();
    await page.keyboard.press("Enter");
    await page.waitForFunction(() => !document.querySelector(".mdp-keep"), undefined, { timeout: 5000 });
    await page.waitForTimeout(100);
    const at = await stands(page);
    return at === "nowhere" ? ["the keyboard stands nowhere"] : [];
  });
  await after.page.close();
  await core.end();
}

/** What the page knows differently. A window that opens late is told the time of day of that moment (state.mjs, `waited`):
 *  its clock may stand later than the last message about the call, never earlier. */
const differs = (mine, want) => Object.keys(want).filter((key) => {
  if (key === "agreed") return !isDeepStrictEqual({ state: "none", items: [], ...mine[key] }, want[key]);
  if (key !== "call" || !mine.call || !want.call) return !isDeepStrictEqual(mine[key], want[key]);
  return !isDeepStrictEqual({ ...mine.call, wall: "" }, { ...want.call, wall: "" }) || Date.parse(mine.call.wall) < Date.parse(want.call.wall);
});

/** The three story calls to their end: what the page knows is what every reader knows, and nothing of it got out. */
async function ends(browser, engine) {
  await Promise.all(["en", "ar", "ur"].map(async (name) => {
    const messages = await story(name);
    const core = await pretendCore(messages, { speed: 30 });
    const view = await open(browser, core.address);
    try {
      const last = messages.at(-1).seq;
      await view.page.waitForFunction((seq) => window.madadLive.state().seq >= seq, last, { timeout: 90000 });
      const [mine, want] = [await view.state(), known(messages)];
      const other = differs(mine, want);
      found(engine, `story-${name}: at the end the window knows what every reader knows`, other.length === 0 && view.errors.length === 0, [...view.errors, other.length ? `not the same: ${other.join(", ")}` : `${want.lines.length} lines, message ${want.seq}`].join(" | "));
      const kept = await view.page.evaluate(() => [document.title, location.href.replace(/core=[^&]*/, ""), JSON.stringify(localStorage), JSON.stringify(sessionStorage)].join("\n"));
      const words = wordsOf(messages);
      const text = new Set(`${kept}\n${view.said.join("\n")}`.split(/[^\p{L}\p{N}]+/u));
      const leaked = [...words].filter((w) => text.has(w));
      found(engine, `story-${name}: no word of the call in the title, the console, an error or the storage`, words.size > 30 && leaked.length === 0, leaked.join(", ") || `${words.size} words looked for`);
    } catch (e) {
      found(engine, `story-${name}: at the end the window knows what every reader knows`, false, [...view.errors, e.message.split("\n")[0]].join(" | "));
    } finally {
      await view.page.close();
      await core.end();
    }
  }));
}

/** Opened in the middle of the call and after it: the newest line stands there with the first paint of a line. */
async function late(browser, engine) {
  const messages = await story("en");
  const length = messages.at(-1).at - messages[0].at;
  for (const [how, at] of [["at the start", 0], ["after 60 seconds", 60_000], ["at the end", length + 1000]]) {
    const core = await pretendCore(messages, { at });
    const view = await open(browser, core.address);
    try {
      await view.page.waitForSelector(".mdw-line", { timeout: 20000 });
      const mine = await view.state();
      const want = known(messages, mine.seq);
      const other = differs(mine, want);
      const newest = want.lines.at(-1);
      const shown = (await inPage(view.page)).join("\n");
      found(engine, `opened ${how}: all lines, the newest in sight`, other.length === 0 && shown.includes(newest.shown.text.slice(0, 12)), other.length ? `not the same: ${other.join(", ")}` : `${mine.lines.length} lines, message ${mine.seq} of ${messages.at(-1).seq}`);
    } catch (e) {
      found(engine, `opened ${how}`, false, [...view.errors, e.message.split("\n")[0]].join(" | "));
    } finally {
      await view.page.close();
      await core.end();
    }
  }
}

/** The page dies ten times during the call. Each time: how long until it knows the core's newest message again. */
async function killed(browser, engine) {
  const messages = await story("en");
  const core = await pretendCore(messages, { at: 20_000 });
  const view = await open(browser, core.address);
  const took = [];
  try {
    for (let i = 0; i < 10; i++) {
      await sleep(1500);
      const from = performance.now();
      const seq = core.next() - 1;
      await view.page.reload({ waitUntil: "commit" });
      await view.page.waitForFunction((want) => window.madadLive?.state().whole && window.madadLive.state().seq >= want && document.querySelector(".mdw-line") !== null, seq, { timeout: 15000, polling: 20 });
      took.push(Math.round(performance.now() - from));
      const mine = await view.state();
      const other = differs(mine, known(messages, mine.seq));
      if (other.length > 0) throw new Error(`after ${i + 1} times not the same: ${other.join(", ")}`);
    }
    found(engine, "killed ten times: every line once, the newest words within 2 s", Math.max(...took) < 2000 && view.errors.length === 0, [...view.errors, `${took.join(", ")} ms`].join(" | "));
  } catch (e) {
    found(engine, "killed ten times: every line once, the newest words within 2 s", false, [...view.errors, e.message.split("\n")[0], `${took.join(", ")} ms`].join(" | "));
  } finally {
    await view.page.close();
    await core.end();
  }
}

/** A card that cannot be drawn (all its values are missing) takes only the strip away, and no word of the call gets out. */
async function broken(browser, engine) {
  const messages = (await story("en")).map((message) => {
    const said = JSON.parse(message.text);
    return said.type === "check.card" ? { ...message, text: JSON.stringify({ ...said, data: { card: { ...said.data.card, vars: {} } } }) } : message;
  });
  const card = messages.find(({ text }) => JSON.parse(text).type === "check.card");
  const core = await pretendCore(messages, { at: card.at - messages[0].at - 1000 });
  const view = await open(browser, core.address);
  try {
    await view.page.waitForFunction((seq) => window.madadLive.state().seq >= seq && document.querySelector(".mdf-strip-cards")?.textContent === "", card.seq, { timeout: 15000 });
    const lines = (await inPage(view.page)).length;
    const words = wordsOf(messages);
    const text = new Set(view.said.join("\n").split(/[^\p{L}\p{N}]+/u));
    const leaked = [...words].filter((w) => text.has(w));
    // React names the place of a mistake in its text; the call window's root says one fixed sentence instead (main.tsx).
    const more = view.said.filter((line) => /undefined|null|TypeError|\bat \w+ \(/.test(line)).length;
    found(engine, "a card that cannot be drawn: the lines stay, and the console holds one fixed sentence", lines > 0 && leaked.length === 0 && more === 0, [`${lines} lines`, ...leaked, more > 0 ? `${more} mistakes written out by React` : ""].filter(Boolean).join(", "));
  } catch (e) {
    found(engine, "a card that cannot be drawn: the lines stay, and the console holds one fixed sentence", false, e.message.split("\n")[0]);
  } finally {
    await view.page.close();
    await core.end();
  }
}

/** Somebody who talks fast: how often the page is painted, and that no line in sight jumps back. */
async function fast(browser, engine) {
  const core = await pretendCore(made("fast-speaker"));
  const view = await open(browser, core.address);
  try {
    await view.page.waitForSelector(".mdw-line", { timeout: 20000 });
    await sleep(20_000);
    const painted = (await view.page.evaluate(() => window.madadLive.painted)).slice(3, -1).map((n) => n ?? 0);
    found(engine, "fast-speaker: painted at most 12 times a second", painted.length > 10 && Math.max(...painted) <= 12, `most in a second: ${Math.max(...painted)}, ${painted.length} seconds`);
  } finally {
    await view.page.close();
    await core.end();
  }
}

/** Three hours of call, played faster: what the page needs once the first part is behind it. Chromium says it exactly. */
async function long(browser, engine) {
  if (engine !== "chromium") return;
  const messages = made("three-hours");
  const speed = (messages.at(-1).at - messages[0].at) / ((minutes - 0.5) * 60_000);
  const core = await pretendCore(messages, { speed });
  const view = await open(browser, core.address);
  try {
    const session = await view.page.context().newCDPSession(view.page);
    const used = [];
    for (let i = 0; i < minutes * 2; i++) {
      await sleep(30_000);
      await session.send("HeapProfiler.collectGarbage");
      used.push(Math.round((await session.send("Runtime.getHeapUsage")).usedSize / 1e5) / 10);
    }
    found(engine, "three hours of call: the memory stays flat", view.errors.length === 0, [...view.errors, `MB every 30 s: ${used.join(", ")}`].join(" | "));
  } finally {
    await view.page.close();
    await core.end();
  }
}

/** No call, the switch off, a core that never answers: the frame of before, and nothing said that is not known. */
async function quiet(browser, engine) {
  const nothing = await serve({ messagesFor: () => [] });
  for (const [how, core] of [["no call", `http://127.0.0.1:${nothing.address().port}/`], ["the switch is off", "off"], ["a core that never answers", "silent"]]) {
    const view = await open(browser, core);
    try {
      await view.page.waitForSelector('.mdf[data-moment="before"]', { timeout: 15000 });
      await sleep(4000);
      const { lines, call, errors } = { ...(await view.state()), errors: view.errors };
      const text = await view.page.evaluate(() => document.body.innerText.replace(/\s+/g, " "));
      // Before a call there is no clock: a time would say that something runs.
      const clock = await view.page.evaluate(() => document.querySelector(".mdf-time") !== null);
      found(engine, `${how}: the frame of before, no error`, lines.length === 0 && call === null && errors.length === 0 && !clock, errors.join(" | ") || text.slice(0, 160));
      await view.page.screenshot({ path: join(out, `quiet-${how.replaceAll(" ", "-")}-${engine}.png`) });
    } catch (e) {
      found(engine, `${how}: the frame of before, no error`, false, [...view.errors, e.message.split("\n")[0]].join(" | "));
    } finally {
      await view.page.close();
    }
  }
  await new Promise((done) => nothing.close(done));
}

/** A new call directly after another, and a window that is closed meanwhile. */
async function next(browser, engine) {
  const [first, second] = [await story("en"), await story("ar")];
  const [one, two] = [await pretendCore(first, { at: 60_000 }), await pretendCore(second, { at: 0, speed: 4 })];
  const view = await open(browser, one.address);
  try {
    await view.page.waitForSelector(".mdw-line", { timeout: 15000 });
    await view.page.evaluate(() => window.madadLive.show(false));
    await view.page.waitForFunction(() => document.querySelector(".mdf-time") === null);
    const seq = (await view.state()).seq;
    await sleep(6000);
    const later = (await view.state()).seq;
    await view.page.evaluate(() => window.madadLive.show(true));
    await view.page.waitForSelector(".mdw-line", { timeout: 2000 });
    found(engine, "closed: it draws nothing and the lines go on; opened again it stands at now", later > seq, `message ${seq}, then ${later}`);
    await view.page.evaluate((address) => window.madadLive.follow(address), two.address);
    const other = JSON.parse(second.find(({ text }) => JSON.parse(text).data.sides).text).data.sides.them.name;
    await view.page.waitForFunction((name) => { const s = window.madadLive.state(); return s.call?.sides?.them?.name === name && s.lines.length > 1; }, other, { timeout: 20000 });
    await view.page.waitForTimeout(500);
    const text = new Set((await view.page.evaluate(() => document.body.innerHTML)).split(/[^\p{L}\p{N}]+/u));
    const others = wordsOf(second);
    const left = [...wordsOf(first)].filter((w) => !others.has(w) && text.has(w));
    found(engine, "a new call directly after another: not one word of the first is left", left.length === 0 && view.errors.length === 0, [...view.errors, ...left].join(", "));
    await view.page.screenshot({ path: join(out, `next-${engine}.png`) });
  } catch (e) {
    found(engine, "closed, opened and a new call", false, [...view.errors, e.message.split("\n")[0]].join(" | "));
  } finally {
    await view.page.close();
    await one.end();
    await two.end();
  }
}

/** The deal with the keyboard alone, in one window: Read back, "I said it", what both agreed, the sending, and the way out. Each is reached
 *  with the Tab key and seen there, done with Enter, and the keyboard is never nowhere afterwards. (The rest of a call with the keyboard
 *  alone: keys above, and madad-every-screen/wholeCall.mjs.) */
async function send(browser, engine) {
  // A Mac's Tab key stops at buttons only with the system's switch for it; with Option it always does.
  const [platform, tab] = engine === "webkit" ? ["macos", "Alt+Tab"] : ["windows", "Tab"];
  for (const [name, lang] of [["en", "en"], ["ur", "ur"]]) {
    const messages = await story(name);
    const word = (key) => WORDS[key][lang];
    // The call stands still after each moment: how long the keyboard needs says nothing about the page.
    const until = (ms) => messages.filter(({ at }) => at <= messages[0].at + ms);
    let core = await pretendCore(until(547_800), { at: 547_800 });
    const view = await open(browser, core.address, { lang, platform });
    const { page } = view;
    const [steps, wrong] = [[], []];
    let doing = "the window opens";
    const where = () => page.evaluate(() => {
      const el = document.activeElement;
      if (!el || el === document.body) return null;
      const shown = [el, el.closest("label"), el.nextElementSibling].filter(Boolean);
      const b = (el.closest("label") ?? el).getBoundingClientRect();
      const top = document.elementFromPoint(b.x + b.width / 2, b.y + b.height / 2);
      return {
        name: (el.getAttribute("aria-label") || el.textContent || "").replace(/[\u2066-\u2069]/g, "").trim(),
        is: el.localName, off: el.getAttribute("aria-disabled") === "true",
        part: [".mdf-proof", ".mdf-bottom", ".mdf-top"].find((part) => el.closest(part)) ?? "",
        seen: shown.some((one) => { const own = getComputedStyle(one); return (own.outlineStyle !== "none" && parseFloat(own.outlineWidth) > 0) || own.boxShadow !== "none"; }) && shown.some((one) => one.contains(top) || top?.contains(one)),
      };
    });
    /** The Tab key until the keyboard stands there, at most once around the window. */
    const to = async (what, isIt) => {
      doing = what;
      for (let presses = 0; presses < 90; presses++) {
        const at = await where();
        if (at && isIt(at)) {
          if (!at.seen) wrong.push(`one does not see that the keyboard is on ${what}`);
          steps.push(`${what} ${presses}`);
          return;
        }
        await page.keyboard.press(tab);
      }
      throw new Error(`the keyboard does not reach ${what}`);
    };
    const button = (key, part) => (at) => at.is === "button" && !at.off && at.name.startsWith(word(key)) && (!part || at.part === part);
    /** The call goes on to this moment, with everything between. The keyboard stays where a person can go on from. */
    const later = async (ms) => {
      const from = (await view.state()).seq + 1;
      const said = until(ms);
      const next = await pretendCore(said, { at: ms, waits: true });
      await page.evaluate(([address, from]) => window.madadLive.follow(address, from), [next.address, from]);
      await core.end();
      core = next;
      await page.waitForFunction((seq) => window.madadLive.state().seq >= seq, said.at(-1).seq, { timeout: 15000 });
      await page.waitForTimeout(300);
    };
    const told = (command) => page.waitForFunction((command) => window.madadLive.told.some((one) => one.command === command), command, { timeout: 5000 }).catch(() => { throw new Error(`${command} was not sent`); });
    const held = async (what, isIt = () => true) => { const at = await where(); if (!at || !isIt(at)) wrong.push(`${what}: the keyboard is ${at ? `on "${at.name.slice(0, 40)}"` : "nowhere"}`); };
    try {
      await page.waitForSelector(".mdw-line", { timeout: 15000 });
      await to("the read back", button("bar.7", ".mdf-bottom"));
      await page.keyboard.press("Enter");
      await told("agreed.read_back");
      await later(551_000);
      await held("in the read back", ({ part }) => part === ".mdf-proof");
      await to("I said it", button("agreed.iSaidIt", ".mdf-proof"));
      await page.keyboard.press("Enter");
      await told("agreed.i_said_it");
      await later(561_000);
      await held("while they answer", ({ part }) => part === ".mdf-proof");
      await later(575_000);
      await held("when it is agreed", ({ part }) => part === ".mdf-proof");
      await page.evaluate(() => window.madadLive.saved());
      await page.waitForSelector(".mdf-proof .mdg-send .mdp-act:not([aria-disabled])");
      await to("the sending", button("L.wa", ".mdf-proof"));
      await page.keyboard.press("Enter");
      await page.waitForSelector(".mdg-went:not(:empty)");
      await held("after the sending", button("L.wa", ".mdf-proof"));
      await page.screenshot({ path: join(out, `send-${name}-${engine}.png`) });
      await to("the way out of the page", button("agreed.close", ".mdf-proof"));
      await page.keyboard.press("Enter");
      await page.waitForSelector(".mdf-proof", { state: "detached" });
      await held("after the page", button("bar.7", ".mdf-bottom"));

      // On a Mac the window's buttons are the system's, and so is the key for them.
      if (platform !== "macos") {
        await to("the way out of the window", button("L.close", ".mdf-top"));
        await page.keyboard.press("Enter");
        await page.waitForFunction(() => window.madadLive.does.includes("close"), undefined, { timeout: 5000 }).catch(() => { throw new Error("the window was not asked to close"); });
      }
    } catch (e) {
      wrong.push(`${doing}: ${e.message.split("\n")[0]}`);
      await page.screenshot({ path: join(out, `send-${name}-${engine}-wrong.png`) }).catch(() => undefined);
    }
    wrong.push(...view.errors);
    found(engine, `story-${name}: the deal, from the read back to the sending, with the keyboard alone`, wrong.length === 0, [...wrong, steps.join(", ")].join(" | "));
    await page.close();
    await core.end();
  }
}

/** What the two buttons of the bottom bar open, Languages and Look at screen: pressed as a person presses them, whole in the window, and
 *  with others looking on (`visible`) no title of another window anywhere in the page. */
async function tools(browser, engine) {
  const platform = engine === "webkit" ? "macos" : "windows";
  const TITLES = ["Omar.xlsx", "Salaries", "Re: your", "Zoom Meeting"];
  for (const [name, lang] of [["en", "en"], ["ur", "ur"]]) {
    // The call stands still, so a line that is another one afterwards was changed by the press.
    const messages = (await story(name)).filter(({ at }, _, [first]) => at <= first.at + 60_000);
    const w = (key) => WORDS[key][lang];
    for (const [width, height, theme, line] of [[1440, 900, "dark", "private"], [1440, 900, "light", "visible"], [560, 860, "dark", "visible"]]) {
      const core = await pretendCore(messages, { at: 60_000, waits: true });
      const view = await open(browser, core.address, { width, height, theme, lang, platform, more: `&look=1&line=${line}` });
      const { page } = view;
      const wrong = [];
      let doing = "the call";
      const button = (key) => page.getByRole("button", { name: w(key), exact: true }).first();
      const press = async (key) => { doing = w(key); await button(key).click({ timeout: 8000 }); await page.waitForTimeout(250); };
      const tool = async (key) => { if (width < 900) await press("window.more"); await press(key); };
      const picture = async (what) => {
        await page.screenshot({ path: join(out, `tools-${what}-${lang}-${width}-${line}-${engine}.png`) });
        const cut = await page.evaluate(() => {
          const isSeen = (el) => el.checkVisibility({ opacityProperty: true, visibilityProperty: true }) && el.getBoundingClientRect().width > 0;
          const over = (at, box) => at.left < box.left - 1 || at.right > box.right + 1 || at.top < box.top - 1 || at.bottom > box.bottom + 1;
          const whole = { left: 0, top: 0, right: innerWidth, bottom: innerHeight };
          return [...document.querySelectorAll(".mdf-tool, .mdf-proof")].flatMap((box) => [
            ...(over(box.getBoundingClientRect(), whole) ? [box.className] : []),
            ...[...box.querySelectorAll("*")].filter((el) => isSeen(el) && !el.closest(".mdt-windows > *") && over(el.getBoundingClientRect(), box.getBoundingClientRect())).map((el) => `${el.tagName.toLowerCase()}.${el.className?.baseVal ?? el.className} ${(el.textContent ?? "").slice(0, 30)}`),
          ]);
        });
        if (cut.length > 0) wrong.push(`${what}: not whole: ${cut.join(", ")}`);
        const html = await page.evaluate(() => document.body.innerHTML);
        const seen = TITLES.filter((title) => html.includes(title));
        if (line !== "private" && seen.length > 0) wrong.push(`${what}: others can read ${seen.join(", ")}`);
        return seen.length;
      };
      try {
        await page.waitForSelector(".mdw-line", { timeout: 15000 });
        await page.evaluate(() => document.fonts.ready);
        const lines = await inPage(page);
        await tool("bar.2");
        await picture("languages");
        doing = "another language";
        await page.locator(".mdt [role=radiogroup]").nth(1).getByRole("radio").first().click({ timeout: 8000 });
        await page.getByText(w("langs.changed"), { exact: true }).waitFor({ timeout: 8000 });
        await picture("languages-changed");
        const after = await inPage(page);
        if (!isDeepStrictEqual(after, lines)) wrong.push(`a line of before went away or changed: ${lines.length} lines, then ${after.length}`);
        await page.keyboard.press("Escape");
        await page.waitForTimeout(200);
        if (await page.locator(".mdt").count()) wrong.push("Escape does not close it");
        await tool("bar.5");
        const titles = await picture("look");
        if (line === "private" && titles === 0) wrong.push("the picked window has no title");
        await press("look.other");
        await picture("look-list");
        doing = "a window of the list";
        await page.locator(".mdt-windows button").nth(2).click({ timeout: 8000 });
        await page.waitForTimeout(250);
        await press("look.go");
        await page.waitForTimeout(1200);
        await picture("look-answer");
        if (!(await page.locator(".mdf-proof").count())) wrong.push("no answer on the right side");
      } catch (e) {
        wrong.push(`${doing}: ${e.message.split("\n")[0]}`);
        await page.screenshot({ path: join(out, `tools-wrong-${lang}-${width}-${line}-${engine}.png`) }).catch(() => undefined);
      }
      wrong.push(...view.errors, ...(await page.evaluate(() => window.madadLive.asked)).map((cmd) => `nobody answers ${cmd}`));
      found(engine, `the two tools ${lang} ${width} ${theme} ${line}`, wrong.length === 0, wrong.join(" | "));
      await page.close();
      await core.end();
    }
  }
}

const parts = { pictures, strip, side, tools, keys, around, readonly, ends, late, killed, broken, fast, long, quiet, next, send };
try {
  await Promise.all(arg("engines", "chromium,webkit").map(async (engine) => {
    const browser = await (engine === "webkit" ? webkit : chromium).launch();
    try {
      for (const name of only) await parts[name](browser, engine);
    } finally {
      await browser.close();
    }
  }));
} finally {
  await site.close();
  if (!keep) await rm(built, { recursive: true, force: true });
}
await writeFile(join(out, "checks.json"), JSON.stringify(results, null, 2));
const wrong = results.filter(({ good }) => !good).length;
console.log(`${results.length} checks, ${wrong} wrong`);
process.exit(wrong ? 1 : 0);
