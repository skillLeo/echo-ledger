// The real page of the call window (src/main.tsx with the label "call"), with a core that plays a saved call. The call itself
// lives outside of the page, on the script's own address, as the core does: the page can die and come back.
//   madadLive.html?core=<address of a pretend call | hand | silent | off>[&lang=en|ur|ar&platform=macos|windows][&shown=0]
//     hand: the call of window.__story goes on to where window.madadTo(ms) says; window.madadAsked: the lines that were asked for again
//     silent: a core that never answers · off: the switch is off, so the core refuses to be followed
//     read=offered,before,refused,opening,live,paused,asks,over: how "Read only" stands (left out: it is not offered)
//     look=1: Look at screen is offered, with made-up windows and a made-up answer · line=visible: what the privacy sign says
//     page=transcribe|asked|closing|audio: "What now?" is on, and how the old question about the recording stands
//     side=1: the narrow window beside the call · around=picked,shared: what is known before and after the call (madadAround.ts)
//   window.madadLive: show(on) as the core opens and closes the window · follow(address, from) the next call on the same channel, or the
//     same one from this message on · told: the commands of its buttons · does: what it asked of the window · state() what the page
//     knows · painted: how often something on it changed, by the second
import type { Channel } from "@tauri-apps/api/core";
import { emit } from "@tauri-apps/api/event";
import { mockIPC, mockWindows } from "@tauri-apps/api/mocks";
import type { CallCommand, CallMessage, ReadOnlyDoes, ReadOnlyFacts, SavedCard } from "../../src/lib/ipc";
import { KEPT_LANGUAGE_KEY } from "../../src/i18n/language";
import { around } from "./madadAround";

const params = new URLSearchParams(location.search);
const core = params.get("core") ?? "silent";
const lang = params.get("lang") === "ur" ? "ur" : "en";
/** The app itself does not speak Arabic yet, but its call window has every word of it: said by hand, and again whenever the window goes back to its own. */
const arabic = params.get("lang") === "ar";
const platform = params.get("platform") ?? "macos";
document.documentElement.dataset.platform = platform;
localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: lang === "ur", account: lang }));

/** Commands nobody answers here. The script says when there is one. */
const asked: string[] = [];
/** What the window told the core. */
const told: CallCommand[] = [];
/** What it asked of the window itself. */
const does: string[] = [];
let channel: Channel<CallMessage> | undefined;
let line: EventSource | undefined;

/** The core gives every reader what it has, then the call as it goes on. */
function play(address: string, from?: number, lines?: number) {
  line?.close();
  const url = new URL(address);
  if (from !== undefined) url.searchParams.set("from", String(from));
  if (lines !== undefined) url.searchParams.set("lines", String(lines));
  const mine = (line = new EventSource(url));
  mine.onmessage = ({ data }) => channel?.onmessage(JSON.parse(data as string) as CallMessage);
  // The call is over, or its line is cut: a browser would ask again by itself, a core does not.
  mine.onerror = () => mine.close();
}

/** The call in the script's hand. */
const hand = window as Window & { __story?: CallMessage[]; madadTo?: (ms: number) => void; madadAsked?: unknown[] };
let given = 0;
if (core === "hand") hand.madadTo = (ms) => {
  const all = hand.__story ?? [];
  while (channel && given < all.length && all[given].at_ms <= ms) channel.onmessage(all[given++]);
};

const nobody = new Promise<never>(() => undefined);
/** "What do you want from this call?", as the core keeps it. */
let goal = "";
/** The saved agreement of the call and its client's page, as the server has them. */
let card: SavedCard | null = null;
/** The voices that are switched off. The core keeps them with the recording. */
const voicesOff = { me: false, them: false };
const facts = { side: params.get("side") === "1", onTop: false, shown: false, line: params.get("line") ?? "private", lineWords: "", staysPrivate: true };
/** The languages of the call, as they were picked. */
let languages = { me: lang, them: "en", choices: ["ar", "ur", "en"] };
/** Look at screen, as the core has it. No window here is anybody's. */
const windows = [
  { id: 11, app: "Zoom", title: "Zoom Meeting", meeting: true }, { id: 42, app: "Excel", title: "Offer for Omar.xlsx", meeting: false },
  { id: 40, app: "Excel", title: "Salaries 2026.xlsx", meeting: false }, { id: 57, app: "Mail", title: "Re: your open invoice", meeting: false },
];
let help = {
  session_id: "as-1", on: true, supported: true, window: { kind: "window", app: "Excel", title: "Offer for Omar.xlsx" }, busy: false, system_picker: false, secret_pending: false, unread: false, looks_left: null,
  notice: null, permission: true,
};
const looks = () => {
  help = { ...help, busy: true };
  const answers = [
    { type: "say_delta", suggestion_id: "s-1", text: "The second price is for the site alone.", n: 1 },
    { type: "screen_answer", suggestion_id: "s-1", say: "The second price is for the site alone. The app is on the next page.", where: "Row 14, under Total", code: [], looked_at: help.window },
  ];
  answers.forEach((answer, n) => setTimeout(() => { help = { ...help, busy: n === 0 }; void emit("assist:message", answer); }, 400 * (n + 1)));
  return help;
};
/** "Read only" as its core has it. */
const READ: Record<string, Partial<ReadOnlyFacts>> = {
  offered: {}, over: { says: "over" }, before: { moment: "before" }, refused: { moment: "before", refused: true }, opening: { moment: "before", says: "opening" },
  live: { moment: "live" }, paused: { moment: "paused" }, asks: { moment: "live", asks: true },
};
const NOT_READ: ReadOnlyFacts = { moment: "off", run: 1, says: null, asks: false, back: false, refused: false, yesAt: null, elapsedMs: 0, offered: params.has("read") };
let read: ReadOnlyFacts = { ...NOT_READ, elapsedMs: 256_000, yesAt: new Date(2026, 11, 28, 16, 20).getTime(), ...READ[params.get("read") ?? ""] };
const READ_DOES: Partial<Record<ReadOnlyDoes, () => Partial<ReadOnlyFacts>>> = {
  choose: () => ({ ...NOT_READ, ...READ.before }), yes: () => ({ says: "opening" }), no: () => ({ refused: true }), ask_again: () => ({ refused: false }),
  pause: () => ({ moment: "paused" }), go_on: () => ({ moment: "live" }), keep_reading: () => ({ asks: false }),
  end: () => ({ ...NOT_READ, says: read.moment === "before" ? null : "over" }), stop_and_record: () => ({ ...NOT_READ, says: "over" }),
};
const commands: Record<string, (args: Record<string, unknown>) => unknown> = {
  call_yes: () => ({ step: null, given: null }),
  read_only: ({ does: what }) => (read = { ...read, ...READ_DOES[what as ReadOnlyDoes]?.() }),
  // Who the running call is with is the core's to say: the page hears it with the call's state.
  ...around((params.get("around") ?? "").split(","), (params.get("spoken") ?? "en") as "en", (file_id) => hands.give("call.state", { ...theCall().store().call().state, file_id })),
  call_window: ({ does: what }) => {
    does.push(String(what));
    if (what === "ready" && params.get("shown") !== "0") void emit("call:show", true);
  },
  call_facts: () => facts,
  privacy_concealed: () => false,
  window_appearance: () => ({ platform, material: "none" }),
  ui_flags: () => ({ ui_flags: { ca_screen_help: params.get("look") === "1", md_page: params.has("page") } }),
  madad_what_now: () => params.get("page"),
  // "refused": the browser did not open.
  madad_page_open: () => { does.push("madad_page_open"); if (params.has("refused")) throw new Error("no_browser"); return "browser"; },
  // Everybody was asked before.
  call_yes: () => ({ step: null, given: null }),
  madad_languages: () => languages,
  madad_languages_set: ({ me, them }) => new Promise<void>((done) => setTimeout(() => { languages = { ...languages, me: me as "en", them: them as string }; done(); }, 400)),
  screen_help_state: () => help,
  screen_help_windows: () => windows,
  screen_help_pick: ({ id }) => (help = { ...help, window: windows.filter((one) => one.id === id).map(({ app, title, meeting }) => ({ kind: meeting ? "meeting" : "window", app, title }))[0] }),
  screen_help_set: ({ on }) => (help = { ...help, on: on as boolean }),
  screen_help_look: looks,
  call_goal: () => goal,
  call_goal_set: ({ text }) => void (goal = text as string),
  // The recording is not played here: the script reads what was asked for, and says itself how the call goes on.
  ...Object.fromEntries(["start_recording", "pause_recording", "resume_recording", "stop_recording", "mark_moment", "madad_captions"].map((name) => [name, () => void does.push(name)])),
  madad_voice: ({ voice, off }) => ({ ...(voice ? Object.assign(voicesOff, { [voice as string]: off }) : voicesOff) }),
  madad_open_file: () => void does.push("madad_open_file"),
  madad_hear_ready: () => ({ cannot: "off", levels: [] }),
  madad_card: () => card,
  madad_card_link: () => { card = card && { ...card, page: { ...card.page, state: "open", sent: { version: card.version, at: "2026-12-22T08:12:00+00:00" } } }; return "https://agreed.example/a/7F3K"; },
  madad_card_share: () => ({ kind: "paste", keys: platform === "macos" ? "⌘V" : "Ctrl+V" }),
  madad_card_take_back: () => { card = card && { ...card, page: { ...card.page, state: "taken_back" } }; },
  madad_command: ({ command }) => {
    told.push(command as CallCommand);
    if ((command as CallCommand).command === "line.listen_again") (hand.madadAsked ??= []).push((command as CallCommand).data);
  },
  madad_follow: ({ from, lines, channel: mine }) => {
    if (core === "silent") return nobody;
    if (core === "off") throw new Error("The call window is off.");
    channel = mine as Channel<CallMessage>;
    if (core === "hand") return;
    play(core, from as number | undefined, lines as number | undefined);
  },
};
mockWindows("call");
mockIPC((cmd, args) => {
  if (!(cmd in commands)) asked.push(cmd);
  return commands[cmd]?.((args ?? {}) as Record<string, unknown>) ?? null;
}, { shouldMockEvents: true });

const painted: number[] = [];
let changed = false;
new MutationObserver(() => (changed = true)).observe(document.getElementById("root")!, { subtree: true, childList: true, characterData: true, attributes: true });
const look = () => {
  if (changed) painted[Math.floor(performance.now() / 1000)] = (painted[Math.floor(performance.now() / 1000)] ?? 0) + 1;
  changed = false;
  requestAnimationFrame(look);
};
requestAnimationFrame(look);

await import("../../src/main");
if (arabic) {
  const { applyLanguage, announceLanguage, language, subscribeLanguage } = await import("../../src/i18n");
  const speak = () => {
    if ((language() as string) === "ar") return;
    applyLanguage("ar" as never, {});
    Object.assign(document.documentElement, { lang: "ar", dir: "rtl" });
    announceLanguage();
  };
  subscribeLanguage(speak);
  speak();
}
const { theCall } = await import("../../src/madad/live/LiveCall");
const hands = {
  show: (on: boolean) => emit("call:show", on),
  follow: (address: string, from?: number) => play(address, from),
  /** One more message of this call, as if the core had it now: an answer to what the page asked. */
  give(type: string, data: unknown) {
    line?.close();
    const store = theCall().store();
    channel?.onmessage({ v: 1, seq: store.last() + 1, type, call: store.callId(), at_ms: theCall().now().time.ms, data } as CallMessage);
  },
  goal: () => goal,
  /** The server has this agreement now. */
  saved(now: Partial<SavedCard["page"]> = {}) {
    const { agreed_at = null } = theCall().store().call().agreed ?? {};
    card = { agreement: "01J00000000000000000000000", version: 1, langs: ["en", "ar"], agreed_at, taken_back: false, page: { state: null, sent: null, first_yes: null, answers: [], ...now } };
    window.dispatchEvent(new Event("focus"));
  },
  asked,
  told,
  does,
  painted,
  state() {
    const store = theCall().store();
    const { state, agreed, card, say } = store.call();
    return { seq: store.last(), whole: store.askFrom() !== undefined, call: state ?? null, agreed, card: card ?? null, say: say ?? null, lines: store.lists.all.ids().map((id) => store.line(id)!.record) };
  },
};
export type LiveHands = typeof hands;
(window as Window & { madadLive?: LiveHands }).madadLive = hands;
