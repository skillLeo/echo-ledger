// The looks of each page of desktop/scripts/screens/madad*.html. A page is found by itself; here stands what it can show. A page that is not
// here is measured in its first look, and the run says that its looks are missing.
import { readdir, readFile } from "node:fs/promises";
import { join } from "node:path";
import { fileURLToPath } from "node:url";

const desktop = join(fileURLToPath(import.meta.url), "../../..");
const calls = join(desktop, "../tools/madad-pretend-call");

/** The windows: how wide and high, and how much bigger the letters are. A window of 1024 at 200% has 512 to use. */
export const SIZES = [
  { name: "1440", width: 1440, height: 900 },
  { name: "1024", width: 1024, height: 700 },
  { name: "418", width: 418, height: 860 },
];
export const ZOOMS = [1, 1.5, 2];
/**
 * How much bigger the letters of a look get. The Mac engine: only the middle window, and only twice as big. A look says `zooms` itself when it
 * is never in a smaller window: a picture that is sent, or a place that the frame gives up there (frame/size.ts).
 */
export const zoomsOf = (look, { quick = false, engine = "chromium", middle = true } = {}) => (quick ? [1] : engine === "webkit" ? (middle ? [1, 2] : [1]) : ZOOMS).filter((zoom) => look.zooms?.includes(zoom) ?? true);
/** The side view is never narrower than this: with bigger letters its window is wider. */
export const NARROWEST = 256;

/** Every message of the saved call in this language. */
const messages = async (lang) => (await readFile(join(calls, `calls/story-${lang}.jsonl`), "utf8")).split("\n").filter(Boolean).map((text) => JSON.parse(text)).filter(({ type }) => type !== undefined);

/** The last message of what a card brings: it, and the sentence to say when one follows within a second and a half. */
function withSay(all, title) {
  const card = all.findIndex(({ type, data }) => type === "check.card" && data.card.title_key === title);
  const say = all.findIndex(({ type, at_ms }, n) => n > card && type === "say.text" && at_ms <= all[card].at_ms + 1500);
  return say < 0 ? card : say;
}

/** Moments of a call, found by what happens and not by a time: the story of each language has its own. */
const MOMENTS = {
  /** The first card that asks for attention, a moment later, when it stands there. */
  card: (all) => all.findIndex(({ type }) => type === "check.card") + 3,
  readBack: (all) => all.findIndex(({ type, data }) => type === "agreed.changed" && data.state === "reading_back") + 3,
  agreed: (all) => all.findIndex(({ type, data }) => type === "agreed.changed" && data.state === "agreed") + 3,
  /** The moments of a doubt (MC-05): heard for a second time, a question to ask, not heard. */
  listening: (all) => all.findIndex(({ type }) => type === "fact.checking"),
  ask: (all) => all.findIndex(({ type }) => type === "fact.ask"),
  unsure: (all) => all.findIndex(({ type }) => type === "fact.unsure"),
  /** The other cards of the call, each with the sentence that goes with it. */
  notSure: (all) => withSay(all, "check.not_sure"),
  dayOff: (all) => withSay(all, "check.day_off"),
  clock: (all) => withSay(all, "check.other_words"),
  changedHere: (all) => withSay(all, "check.changed_in_call"),
  fromTheWeb: (all) => all.findIndex(({ type, data }) => type === "say.text" && data.sources?.some(({ kind }) => kind === "web")),
};
const at = async (lang, moment) => { const all = await messages(lang); return { all, here: all.slice(0, MOMENTS[moment](all) + 1) }; };

/** The frame's page gets the whole call and the time at which it stands. */
const story = (moment) => async (lang) => { const { all, here } = await at(lang, moment); return { query: `story=${here[here.length - 1].at_ms}`, given: { __story: all } }; };
const saved = (moment) => async (lang) => { const { all, here } = await at(lang, moment); return { given: { __whole: all, __saved: { at_ms: here[here.length - 1].at_ms, events: here } } }; };

/** The other person speaks another language, so what they are asked stands there in both. */
const theirs = (lang) => ({ query: `their=${lang === "en" ? "ur" : "en"}` });

/** The web page follows a call at an address of its own. One for each language, for the whole run. */
const served = new Map();
const MOMENT_32 = 147;
async function source(lang) {
  if (!served.has(lang)) served.set(lang, (async () => {
    const { serve } = await import(join(calls, "play.mjs"));
    const { answer, readCall } = await import(join(calls, "state.mjs"));
    const all = readCall(await readFile(join(calls, `calls/story-${lang}.jsonl`)));
    return serve({ messagesFor: (asked) => answer(all, { now: MOMENT_32, ...asked }), speed: 1 });
  })());
  return { query: `source=${encodeURIComponent(`http://127.0.0.1:${(await served.get(lang)).address().port}/`)}` };
}
export async function endServed() {
  for (const one of served.values()) { const server = await one; server.closeAllConnections(); await new Promise((done) => server.close(done)); }
  served.clear();
}

/** A tool of the bottom bar: the first one that opens something is Languages, the second Look at screen (the narrow window has none). */
const tool = (n) => [`.mdf-bottom button[aria-expanded] >> nth=${n}`];
const PANEL = ".mdf-top .mdf-icon-button[aria-expanded=false]";

/** whole: it is a window, so it never scrolls as a page. ready: what must stand there first. Of each look: name, query, `open` (what to press
 *  first; one with a "?" before it may be missing), `with` (what the page is given), `sizes` when not all three. */
export const PAGES = {
  madadFrame: {
    whole: true,
    ready: ".mdf, .mdf-small",
    looks: [
      { name: "call", query: "moment=live&core=1", with: story("card") },
      { name: "read back", query: "moment=live&core=1", with: story("readBack") },
      { name: "agreed", query: "moment=live&core=1", with: story("agreed") },
      { name: "one column", query: "moment=live&layout=column", with: story("card"), sizes: ["1440", "1024"] },
      { name: "focus", query: "moment=live&layout=focus", with: story("card"), sizes: ["1440", "1024"] },
      { name: "a doubt, heard again", query: "moment=live&core=1&again=1", with: story("listening"), sizes: ["1440", "1024"] },
      { name: "a doubt, what to ask", query: "moment=live&core=1&again=1", with: story("ask") },
      { name: "a doubt, not heard", query: "moment=live&core=1&again=1", with: story("unsure"), sizes: ["1440", "1024"] },
      { name: "not sure", query: "moment=live&core=1", with: story("notSure"), sizes: ["1440"] },
      { name: "a day off", query: "moment=live&core=1", with: story("dayOff"), sizes: ["1440"] },
      { name: "the clock there", query: "moment=live&core=1", with: story("clock"), sizes: ["1440"] },
      { name: "changed in this call", query: "moment=live&core=1", with: story("changedHere"), sizes: ["1440"] },
      { name: "an answer from a website", query: "moment=live&core=1", with: story("fromTheWeb"), sizes: ["1440"] },
      { name: "every line", query: "moment=live&core=1&level=every_line", with: story("card"), sizes: ["1440"] },
      { name: "captions only", query: "moment=live&core=1&level=captions", with: story("card"), sizes: ["1440"] },
      { name: "paused", query: "moment=paused&privacy=may_show" },
      { name: "adjust", query: "moment=live&core=1", with: story("card"), open: [".mdf-adjust, .mdf-more-place button, .mdf-bottom button[aria-expanded]", ".mdf-adjust-panel, .mdf-more button >> nth=-1"] },
      { name: "languages", query: "moment=live&core=1&tools=1", with: story("card"), open: tool(0) },
      ...["changing", "failed", "unsaid"].map((langs) => ({ name: `languages, ${langs}`, query: `moment=live&core=1&tools=1&langs=${langs}`, with: story("card"), open: tool(0), sizes: ["1440"] })),
      { name: "look at screen", query: "moment=live&core=1&tools=1", with: story("card"), open: tool(1), sizes: ["1440", "1024"] },
      ...["pick", "off", "secret"].map((look) => ({ name: `look at screen, ${look}`, query: `moment=live&core=1&tools=1&look=${look}`, with: story("card"), open: tool(1), sizes: ["1440"] })),
      { name: "look at screen, others see it", query: "moment=live&core=1&tools=1&privacy=visible", with: story("card"), open: tool(1), sizes: ["1440"] },
      { name: "look at screen, the answer", query: "moment=live&core=1&tools=1&look=answer", with: story("card"), sizes: ["1440", "1024"] },
      { name: "choose the person", query: "moment=live", open: [".mdf-file"], sizes: ["1440", "1024"] },
      { name: "who sees it", query: "moment=live&privacy=visible", open: [".mdf-sign"], sizes: ["1440", "1024"] },
      // At 1024 the panel opens over the page, so its button is pressed first; at 1440 it stands there already.
      { name: "the file", query: "moment=live&core=1", with: story("card"), open: [PANEL], sizes: ["1024"] },
      { name: "ask", query: "moment=live&core=1", with: story("card"), open: [`?${PANEL}`, ".mdf-tab >> nth=2"], sizes: ["1440", "1024"] },
      { name: "ask, nothing asked yet", query: "moment=live&core=1&asked=0", with: story("card"), open: [`?${PANEL}`, ".mdf-tab >> nth=2"], sizes: ["1440"] },
      ...["this_call", "call", "voice_note", "document", "calendar", "web", "user"].map((kind) => ({ name: `proof: ${kind.replace("_", " ")}`, query: `moment=live&core=1&open=${kind}`, with: story("card"), ...(kind === "call" ? {} : { sizes: ["1440"] }) })),
      ...["headphones", "computer", "no_sound", "coming", "ask"].map((why) => ({ name: `proof: a call that cannot be heard, ${why.replace("_", " ")}`, query: `moment=live&core=1&open=call&cannot=${why}`, with: story("card"), sizes: ["1440"] })),
      { name: "proof: a rule, and others see it", query: "moment=live&core=1&open=rule&privacy=visible", with: story("card"), sizes: ["1440"] },
      { name: "before", query: "moment=before&page=ready" },
      { name: "before, reading", query: "moment=before&page=reading" },
      { name: "before, nobody", query: "moment=before&page=nobody&file=none" },
      { name: "before, no sound", query: "moment=before&page=no-sound" },
      { name: "before, where they are", query: "moment=before&page=where" },
      { name: "before, where they are, no guess", query: "moment=before&page=where-none", sizes: ["1440"] },
      { name: "before, two prices", query: "moment=before&page=which" },
      { name: "before, is this right", query: "moment=before&page=confirm" },
      { name: "before, a question comes first", query: "moment=before&page=ready&asks=1" },
      { name: "after", query: "moment=after&page=agreed" },
      { name: "after, only said", query: "moment=after&page=said" },
      { name: "after, reading", query: "moment=after&page=reading" },
      { name: "after, nothing", query: "moment=after&page=nothing" },
      { name: "after, nothing was kept", query: "moment=after&page=kept-nothing" },
      // The bar has a window of its own size, never one of 512.
      { name: "small bar", query: "board=small", sizes: ["1024"], whole: false, parts: true, zooms: [1, 1.5] },
    ],
  },
  madadYes: {
    whole: true,
    ready: ".mdf",
    looks: [["before", "ask"], ["one said no", "refused"], ["two questions", "two"], ["read only", "read-only"], ["during the call", "live"]].map(([name, show]) => ({ name, query: `show=${show}`, with: theirs })),
  },
  madadReadOnly: {
    whole: true,
    ready: ".mdf",
    looks: [
      { name: "choose, keep nothing", query: "show=choose&keep=nothing", with: theirs },
      { name: "choose, record", query: "show=choose&keep=recording", with: theirs },
      { name: "during the call", query: "show=live&keep=nothing", with: theirs },
      { name: "asks whether to go on", query: "show=live&keep=nothing&asks=1", with: theirs },
      { name: "paused", query: "show=paused&keep=nothing", with: theirs, sizes: ["1440"] },
      ...["opening", "over"].map((says) => ({ name: `it says: ${says}`, query: `show=choose&keep=nothing&says=${says}`, with: theirs, sizes: ["1440"] })),
    ],
  },
  madadStates: { ready: ".mdw", parts: true, looks: [{ name: "every caption line", query: "board=looks", sizes: ["1440"] }] },
  madadWeb: {
    ready: ".mdwl, .mdc",
    looks: [
      { name: "page", query: "board=page", with: source, widths: { 418: 390 } },
      { name: "cards in the strip", query: "board=cards&buttons=1", sizes: ["1440", "1024"], zooms: [1] },
      { name: "cards in a column", query: "board=cards&place=side&buttons=1", sizes: ["418"], free: '.mdt[data-place="side"]' },
      { name: "cards in one line", query: "board=cards&place=row", sizes: ["1024"] },
    ],
  },
  madadAgreed: {
    ready: ".mdg, .mdc, .mdf, [data-ready] img",
    looks: [
      { name: "every state", query: "board=panel", with: saved("agreed"), sizes: ["1440"] },
      // Its captions stand here as in a wide window; the narrow one is measured in the frame ("agreed").
      { name: "window, agreed", query: "board=window", with: saved("agreed"), whole: true, sizes: ["1440", "1024"] },
      { name: "window, read back", query: "board=window", with: saved("readBack"), whole: true, sizes: ["1440"] },
      { name: "picture for a chat", query: "board=picture", with: saved("agreed"), sizes: ["1440"], zooms: [1] },
    ],
  },
  madadPeople: {
    whole: true,
    // It stands in the app's own window, with the app's letters.
    app: true,
    ready: ".el-people h1, .el-people-grid, .el-people [class*=empty]",
    looks: [
      { name: "list", query: "page=list" },
      { name: "list, add a person", query: "page=list&open=add" },
      ...["loading", "failed", "offline"].map((state) => ({ name: `list, ${state}`, query: `page=list&state=${state}`, sizes: ["1440"] })),
      { name: "nobody yet", query: "page=first" },
      { name: "nobody yet, but calls", query: "page=list&only=calls" },
      { name: "person, as in the app today", query: "page=person&only=server", sizes: ["1440"] },
      { name: "teach Madad, as in the app today", query: "page=teach&only=try" },
      { name: "person", query: "page=person" },
      { name: "person, whose place is known", query: "page=person&id=ahmed", sizes: ["1440"] },
      ...["calls", "documents", "rules"].map((tab) => ({ name: `person, ${tab}`, query: `page=person&tab=${tab}`, sizes: ["1440"] })),
      { name: "teach Madad", query: "page=teach" },
    ].map((look) => ({ sizes: ["1440", "1024"], ...look })),
  },
  madadLive: { skip: "it is the frame with a call that goes on, which madadLive.mjs follows; every look of it is measured in the frame" },
  // The box alone gets its call from its own script (madadBox.mjs). In the frame it stands with the same lines.
  madadBox: { skip: "the caption box is measured inside the frame" },
};

/** The names that only the page itself gives (scripts/screens/<name>.css): labels and stand-ins around our parts. Nobody ever sees them. */
export async function standIns(name) {
  const read = async (folder, files) => (await Promise.all((await readdir(join(desktop, folder), { recursive: true })).filter(files).map((file) => readFile(join(desktop, folder, file), "utf8")))).join("\n");
  const names = (text) => new Set(text.match(/\bmd[a-z]+(?:-[\w-]+)?/g));
  const ours = names(await read("src/madad", (file) => /\.(css|tsx?)$/.test(file) && !file.includes(".test.")));
  return new Set([...names(await read("scripts/screens", (file) => file === `${name}.css`))].filter((one) => !ours.has(one)));
}

/** Whose folder it is, by the class a finding stands in. The first two or three letters say the folder (desktop/src/madad/). */
export const OWNERS = [
  [/^mdg/, "agreed/", "design enhancement 2"],
  [/^mdc/, "cards/", "EL-UX"],
  [/^mdw(w|l)/, "web/", "EL-UX"],
  [/^mda/, "adjust/", "design enhancement 1"],
  [/^mdf/, "frame/", "design enhancement 1"],
  [/^mdp/, "pages/", "design enhancement 1"],
  [/^mds/, "strip/", "design enhancement 1"],
  [/^mdx/, "side/", "design enhancement 1"],
  [/^mdy/, "yes/", "bugs tester 1"],
  [/^mdk/, "readonly/", "security tester 2"],
  [/^mdb/, "captions/", "EL-Captions"],
  [/^mdw/, "captions.css, CaptionLine", "EL-Captions"],
];
/** A page of one owner: what stands in no class of a folder is theirs. */
export const PAGE_OWNERS = { madadPeople: ["people/", "extra worker 1"], madadSide: ["side view", "EL-Fix"], madadAgreed: ["agreed/", "design enhancement 2"], madadWeb: ["web/", "EL-UX"] };
