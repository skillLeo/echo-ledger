// One whole call with the keyboard alone, from its first line to the page after it: no mouse, and no press by a script. Everything a person
// does in a call is done with the keys they have, and after each step the keyboard has to stand where they look for it. That every button
// is reached, and how the ring around it looks, the pictures measure (madadFrameShots.mjs --keys).
//   node scripts/madad-every-screen/wholeCall.mjs <outdir> --calls=<folder with story-en.jsonl, story-ar.jsonl, story-ur.jsonl>
//        [--langs=en,ar,ur] [--sizes=1440x900,1024x700,418x860,512x350] [--built=<folder>]
// 512x350 is a 1024 x 700 window at 200% text. Chromium only: in the Mac's engine the system decides whether Tab stops at buttons.
import { build, preview } from "vite";
import { chromium } from "playwright";
import { existsSync } from "node:fs";
import { mkdir, mkdtemp, readFile, rm } from "node:fs/promises";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "../..");
const out = process.argv[2];
if (!out || out.startsWith("--")) throw new Error("give an output folder");
const arg = (name, dflt) => process.argv.find((a) => a.startsWith(`--${name}=`))?.slice(name.length + 3) ?? dflt;
const calls = arg("calls", "");
if (!calls) throw new Error("give the folder of the saved calls: --calls=<folder>");
const langs = arg("langs", "en,ar,ur").split(",");
const sizes = arg("sizes", "1440x900,1024x700,418x860,512x350").split(",");
const { words } = JSON.parse(await readFile(join(desktop, "../tokens/words/call.json"), "utf8"));
await mkdir(out, { recursive: true });

/** Tab is pressed so often at most before a button counts as out of reach: more than twice round the fullest window. */
const FAR = 160;
/** Nobody presses more often than this from the newest warning's coming to its first button. */
const TOO_FAR = 45;

process.env.NODE_ENV = "development";
const kept = arg("built", "");
const built = kept || (await mkdtemp(join(tmpdir(), "madad-keys-")));
if (!existsSync(join(built, "scripts/screens/madadFrame.html"))) await build({ root: desktop, base: "./", mode: "development", logLevel: "error", build: { outDir: built, emptyOutDir: true, minify: false, reportCompressedSize: false, rollupOptions: { input: join(desktop, "scripts/screens/madadFrame.html") } } });
const server = await preview({ root: desktop, base: "/", logLevel: "error", build: { outDir: built }, preview: { port: 5246, strictPort: false } });

/** In the page: where the keyboard is. Null: nowhere, and the next Tab starts from the top. */
const standing = () => {
  const el = document.activeElement;
  if (!el || el === document.body) return null;
  return { name: el.getAttribute("aria-label") || el.textContent.trim().slice(0, 50) || el.className, value: el.dataset.value ?? null, inStrip: Boolean(el.closest(".mdf-strip")), inAdjust: Boolean(el.closest(".mdf-adjust-panel")), inProof: Boolean(el.closest(".mdf-proof")), inPicker: Boolean(el.closest(".mdf-picker")) };
};
const isAt = ([css, name]) => { const el = document.activeElement; return Boolean(el?.matches(css)) && (!name || (el.getAttribute("aria-label") || el.textContent.trim()).startsWith(name)); };

async function walk(browser, lang, size) {
  const [width, height] = size.split("x").map(Number);
  const say = (key) => words[key][lang];
  const row = height < 480;
  const story = (await readFile(join(calls, `story-${lang}.jsonl`), "utf8")).split("\n").filter(Boolean).map((text) => JSON.parse(text)).filter(({ type }) => type !== undefined);
  const when = (type, test, from = 0) => story.find((one) => one.type === type && one.at_ms >= from && test(one.data))?.at_ms;
  const card = (check) => when("check.card", (data) => (data.card ?? data).check === check);
  const gone = (from) => when("check.gone", () => true, from);

  const wrong = [];
  const steps = [];
  const page = await browser.newPage({ viewport: { width, height }, reducedMotion: "reduce" });
  page.on("pageerror", (error) => wrong.push(`the page breaks: ${error.message}`));
  await page.addInitScript((given) => { window.__story = given; }, story);
  const open = async (query) => {
    await page.goto(`${server.resolvedUrls.local[0]}scripts/screens/madadFrame.html?lang=${lang}&theme=dark&platform=windows&core=1&${query}`);
    await page.waitForSelector(".mdf");
    await page.evaluate(() => document.fonts.ready);
  };
  const drawn = () => page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
  const to = async (ms) => { await page.evaluate((at) => window.madadTo(at), ms); await drawn(); };
  const at = () => page.evaluate(standing);
  const did = () => page.evaluate(() => (window.madadDid ?? []).splice(0));
  const key = async (name) => { await page.keyboard.press(name); await drawn(); };
  const check = async (right, sentence) => {
    if (right) return;
    wrong.push(sentence);
    await page.screenshot({ path: join(out, `${lang}-${size}-${wrong.length}.png`) });
  };
  /** Tab until it stands there. Says how often it was pressed; 0 when it never came. */
  const reach = async (css, name) => {
    for (let n = 1; n <= FAR; n++) {
      await page.keyboard.press("Tab");
      if (await page.evaluate(isAt, [css, name])) return n;
    }
    await check(false, `the keyboard never reaches ${name ? `"${name}"` : css}`);
    return 0;
  };
  /** Goes there and presses it. Gives what the window was asked for. */
  const press = async (css, name, by = "Enter") => { await did(); if (!(await reach(css, name))) return []; await key(by); return did(); };
  const step = async (what, run) => { const before = wrong.length; await run(); steps.push({ what, right: wrong.length === before }); };
  /** In a low window a card is one line, and the whole of it opens over the captions. */
  const openCard = async () => { if (row) { await reach(".mds-row:first-of-type > button", ""); await key("Enter"); } };
  const inCard = row ? ".mds-over " : "";

  try {
    await open("moment=live&story=60000");
    await step("Adjust: open, choose with the arrows, close with Esc", async () => {
      if (row) { await reach("button", say("window.more")); await key("Enter"); }
      await reach("button", say("L.adjust"));
      await key("Enter");
      await check((await at())?.inAdjust, "Adjust is open, but the keyboard is not in it");
      await reach(".mdf-adjust-panel [role=radio]", "");
      const { value } = (await at()) ?? {};
      await key("ArrowDown");
      await check(((await at())?.value ?? value) !== value, "the arrow keys choose nothing in Adjust");
      await key("Escape");
      const back = await at();
      await check(back && !back.inAdjust && [say("L.adjust"), say("window.more")].includes(back.name), `after Esc the keyboard is at ${back ? `"${back.name}"` : "nothing"}, not at the button of Adjust`);
    });
    const price = card(1);
    let presses = 0;
    await step("a warning comes and takes the keyboard from nobody", async () => {
      const before = await at();
      await to(price + 1500);
      const after = await at();
      await check(before?.name === after?.name, `the warning moved the keyboard from "${before?.name}" to "${after?.name}"`);
    });
    await step("its proof: open, close with Esc, and back at the same button", async () => {
      await openCard();
      presses = await reach(`${inCard}.mdc-proof button`, "");
      await check(presses <= TOO_FAR, `from the button of Adjust to the warning are ${presses} presses`);
      const from = await at();
      await key("Enter");
      await check((await at())?.inProof, "the proof is open, but the keyboard is not in it");
      await key("Escape");
      const back = await at();
      await check(back && (back.name === from?.name || (row && back.inStrip)), `after Esc the keyboard is at ${back ? `"${back.name}"` : "nothing"}, not at "${from?.name}"`);
    });
    await step("Not important, and the card goes", async () => {
      // The proof was opened from the end of the card. "Not important" stands at its start, so the card is opened again.
      if (row) { if (await page.locator(".mds-over").count()) await key("Escape"); await openCard(); }
      const asked = await press(`${inCard}button`, say("L.notImp"));
      await check(asked[0]?.[0] === "onNotImportant", `"${say("L.notImp")}" asks for ${JSON.stringify(asked[0]?.[0])}`);
      await to(gone(price) + 200);
      await check(await at(), "the card went, and the keyboard is nowhere");
    });
    const unclear = card(7);
    await step("15 or 50: the answer with the space key, and the card goes", async () => {
      await to(unclear + 1000);
      await openCard();
      const asked = await press(`${inCard}.mds-answers button`, "", "Space");
      await check(asked[0]?.[0] === "onPick", `the first answer asks for ${JSON.stringify(asked[0]?.[0])}`);
      await to(gone(unclear) + 50);
      await check(await at(), "the question went, and the keyboard is nowhere");
    });
    await step("a sentence is copied", async () => {
      const friday = card(4);
      await to(when("say.text", () => true, friday) + 200);
      if (row) { await reach(".mds-row:last-of-type > button", ""); await key("Enter"); }
      const asked = await press(`${inCard}button`, say("strip.copy"));
      await check(asked[0]?.[0] === "onCopy" && asked[0][1]?.length > 0, `"${say("strip.copy")}" asks for ${JSON.stringify(asked[0]?.[0])}`);
      if (row) await key("Escape");
    });
    await step("a wish is written and sent with Enter", async () => {
      await to(gone(card(8)) + 1000);
      if (row) { await reach(".mds-row:last-of-type > button", ""); await key("Enter"); }
      await reach(`${inCard}.mds-ask-row > input`, "");
      await did();
      await page.keyboard.type("Can we start on Monday?");
      await key("Enter");
      const asked = await did();
      await check(asked[0]?.[0] === "onAsk" && asked[0][1] === "Can we start on Monday?", `Enter in the field asks for ${JSON.stringify(asked[0])}`);
      await check((await at())?.inStrip, "after Enter the keyboard is not in the field any more");
      if (row) await key("Escape");
    });
    await step("Read back, Pause and Stop in the bar", async () => {
      await to(when("say.text", ({ purpose }) => purpose === "read_back") + 200);
      for (const [name, action] of [["bar.7", "read_back"], ["bar.8", "pause"], ["bar.9", "stop"]]) {
        if (row && action === "read_back") { await reach("button", say("window.more")); await key("Enter"); }
        const asked = await press("button", say(name));
        await check(asked.some(([what, action_]) => what === "onAction" && action_ === action), `"${say(name)}" asks for ${JSON.stringify(asked[0])}`);
      }
    });
    await step("another person is chosen with the arrow keys", async () => {
      await press(".mdf-file", "");
      await check((await at())?.inPicker, "the choice of a person is open, but the keyboard is not in it");
      await key("ArrowDown");
      await key("Enter");
      const back = await at();
      await check(back && !back.inPicker, `after the choice the keyboard is ${back ? "still in the closed choice" : "nowhere"}`);
    });
    await step("the window is closed", async () => {
      const asked = await press("button", say("window.close"));
      await check(asked.some(([what, action]) => what === "onAction" && action === "close"), `"${say("window.close")}" asks for ${JSON.stringify(asked[0])}`);
    });
    await step("the call ends while the keyboard is on Stop, whose button goes", async () => {
      await reach("button", say("bar.9"));
      await to(when("call.state", ({ state }) => state === "after") + 200);
      await check(await page.evaluate(() => document.querySelector(".mdf").dataset.moment === "after"), "the call did not end");
      await check(await at(), "after the end of the call the keyboard is nowhere");
    });
    await step("after the call: Right, WhatsApp, Done", async () => {
      await open("moment=after&page=agreed");
      await press(".mdp-learned .mdp-act--tint", "");
      await check(await at(), "after Right the keyboard is nowhere");
      const sent = await press("button", say("L.wa"));
      await check(sent[0]?.[0] === "onWhatsApp", `"${say("L.wa")}" asks for ${JSON.stringify(sent[0])}`);
      const done = await press("button", say("bar.13"));
      await check(done.some(([what, action]) => what === "onAction" && action === "done"), `"${say("bar.13")}" asks for ${JSON.stringify(done[0])}`);
    });
    return { lang, size, steps, presses, wrong };
  } finally {
    await page.close();
  }
}

const report = [];
const browser = await chromium.launch();
try {
  for (const size of sizes) report.push(...(await Promise.all(langs.map((lang) => walk(browser, lang, size)))));
} finally {
  await browser.close();
  await server.close();
  if (!kept) await rm(built, { recursive: true, force: true });
}
for (const { lang, size, steps, presses, wrong } of report) {
  console.log(`${lang} ${size}: ${steps.filter(({ right }) => right).length} of ${steps.length} steps, ${presses} presses to the warning`);
  for (const sentence of wrong) console.log(`   ${sentence}`);
}
process.exitCode = report.some(({ wrong }) => wrong.length > 0) ? 1 : 0;
