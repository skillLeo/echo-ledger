// The frame of the call window (flag md_window), for the pictures of MC-03.
//   madadFrame.html?board=window|small|signs|looks&lang=en|ar|ur&theme=dark|light&platform=macos|windows
//     window: (window.madadTo(ms) lets the saved call go on) &moment=before|live|paused|after&privacy=<kind>&layout=split|column|focus&full=1 (strip and panel filled)
//             &letters=22…44 &core=1 (the core's three choices work) &panel=0 (put away)
//             &page=ready|reading|nobody|no-sound|where|where-none|which|confirm|writing|no-sentences (before) or agreed|reading|said|nothing|kept-nothing|language (after): the pages of MC-08; &asks=1: a question comes before the call
//             &story=<ms>: a saved pretend call at that moment, lines and strip; the picture script gives the call (--story)
//             &level=<level> &say=0 &check=0 (the strip's choices) &actions=0 (its buttons cannot work yet)
//             &missed=said (the answer of "What did I miss?") or 0 (without its button) &again=1 (the button that asks for a line again)
//             &names=1|offline|nobody, with again=1 (a word can be added as a name; it cannot now; nobody was picked)
//             &open=<kind of proof> (it stands open in the side panel) &cannot=headphones|computer|no_sound|coming|ask, with a story
//             &asked=0|rule (the tab Ask: nothing yet, or an answer that leans on a rule)
//             &tools=1 (Languages and Look at screen open over their buttons) &langs=changing|failed|unsaid &look=pick|off|secret|answer
//     small:  the small bar in its three states
//     signs:  the privacy sign in its seven states
//     looks:  the seven signs in one amber, beside the choice with a grey and a red one
// With a saved call the middle is the caption box; without one it is a plain box with the newest line of each side, in the
// design's words.
import React, { useState } from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import type { ShareLineKind } from "../../src/lib/ipc";
import { CaptionLine, type PaintedLine } from "../../src/madad/CaptionLine";
import { AdjustPanel, DragLine, NORMAL, StripChoices, type CallChoices, type Level } from "../../src/madad/adjust";
import { asChoices, changed, splitWithin } from "../../src/madad/adjust/choices";
import { FrameView, SideHead, SmallBarView, type FrameViewProps, type Layout, type Moment, type PrivacyKind } from "../../src/madad/frame";
import { LanguagesPopUp } from "../../src/madad/frame/Languages";
import { LookAnswer, LookPopUp } from "../../src/madad/frame/LookAtScreen";
import type { LookAtScreen, LookedAt } from "../../src/madad/frame/screenLook";
import type { LanguagesOfCall } from "../../src/madad/live/languages";
import { After, AfterStrip, AfterStripHead, Before, BeforeStrip, FilePicker, type AfterData, type LearnedAnswer } from "../../src/madad/pages";
import { FrameIcon } from "../../src/madad/frame/icons";
import { menuProps } from "../../src/madad/frame/menuText";
import { PRIVACY } from "../../src/madad/frame/privacy";
import { word, type WindowLang } from "../../src/madad/words";
import * as sample from "./madadPagesData";
import { DOUBTS } from "../../src/madad/store/doubt";
import { CallStrip, NO_ACTIONS, stripOpen, usedUpWords, whyNoAskWords, type StripActions } from "../../src/madad/strip";
import { AgainProvider } from "../../src/madad/again";
import { CaptionBox } from "../../src/madad/captions/CaptionBox";
import { AskPanel, FilePanel, proofId, ProofPanel, proofTitle, useAround, useOpenProof, type Cannot, type ProofPanelProps } from "../../src/madad/side";
import * as side from "./madadSideData";
import type { CallEvent, CallState, Proof, Say } from "../../src/madad/store/events";
import missedSample from "../../../docs/madad-samples/say.text-missed.json";
import { LineStoreProvider, useTalking } from "../../src/madad/store/hooks";
import { readStory, type Story } from "./madadStory";
import "./madadFrame.css";

const params = new URLSearchParams(location.search);
/** The sample's points, from lines of the call that is shown, so that each has its minute. */
const missed = (story: Story): Say => {
  const of = (side: "me" | "them", back: number) => story.store.lists[side].ids().filter((id) => story.store.line(id)).at(-back);
  const lines = [of("them", 2), of("me", 1), of("them", 1)];
  return { ...missedSample.data, points: missedSample.data.points.map((point, n) => ({ ...point, line_id: lines[n] ?? point.line_id })) } as Say;
};
const pick = <T extends string>(name: string, all: readonly T[]): T => all.find((v) => v === params.get(name)) ?? all[0];
const lang = pick<WindowLang>("lang", ["en", "ar", "ur"]);
const theme = pick("theme", ["dark", "light"] as const);
const platform = pick("platform", ["windows", "macos"] as const);
const KINDS: readonly ShareLineKind[] = ["private", "not_checked", "may_show", "black_box", "remote_desktop", "could_not_hide", "visible"];
document.documentElement.dataset.theme = theme;
document.documentElement.style.colorScheme = theme;
document.documentElement.dataset.platform = platform;

const FILE = {
  en: { them: "James", line: { lang: "ar", segments: [{ text: "أستطيع دفع 50% أولًا، والباقي عند التسليم." }] } },
  ar: { them: "جيمس", line: { lang: "ar", segments: [{ text: "أستطيع دفع 50% أولًا، والباقي عند التسليم." }] } },
  ur: { them: "جیمز", line: { lang: "ur", segments: [{ text: "میں پہلے 50% دے سکتا ہوں، باقی کام ملنے پر۔" }] } },
} satisfies Record<WindowLang, { them: string; line: PaintedLine["big"] }>;

const MINE = {
  en: { lang: "ar", segments: [{ text: "خمسون بالمئة أولًا مناسب." }] }, ar: { lang: "ar", segments: [{ text: "خمسون بالمئة أولًا مناسب." }] }, ur: { lang: "ur", segments: [{ text: "پہلے پچاس فیصد ٹھیک ہے۔" }] },
} satisfies Record<WindowLang, PaintedLine["big"]>;

const firstStory = params.has("story") ? readStory((window as unknown as { __story: CallEvent[] }).__story, Number(params.get("story"))) : null;
const nothing = () => {};
const hand: Window & { madadTo?: (ms: number) => void; madadAsked?: unknown[]; madadDid?: unknown[][] } = window;
/** window.madadDid: what was pressed, in its order, for the way through a call with the keyboard alone. */
const did = (what: string) => (...given: unknown[]) => void (hand.madadDid ??= []).push([what, ...given]);
const MOMENTS = { before: "before", live: "live", paused: "paused", after: "after", ended: "after" } as const;
/** Only our user's microphone is recorded: "yet", the other side may still come; "no", it is not allowed. */
const ONLY_YOU = ({ yet: "voice.onlyYouYet", no: "voice.onlyYou" } as const)[params.get("only") ?? ""] ?? null;
const ACTIONS: StripActions = params.get("actions") === "0" ? NO_ACTIONS : { onNotImportant: did("onNotImportant"), onWrong: did("onWrong"), onPick: did("onPick"), onDay: did("onDay"), onHearAgain: did("onHearAgain"), onHear: did("onHear"), onOpen: did("onOpen"), onAnother: did("onAnother"), onCopy: did("onCopy"), onAsk: did("onAsk"), onMissed: did("onMissed") };
/** The other side as the call names it. */
const other = firstStory?.state.sides.them.name ?? FILE[lang].them;

const theirs: PaintedLine = { side: "them", uiLang: lang, small: { lang: "en", segments: [{ text: "I can pay 50% first, the rest on delivery." }] }, big: FILE[lang].line };
const mine: PaintedLine = { side: "me", uiLang: lang, big: MINE[lang], small: { lang: "en", segments: [{ text: "Fifty percent first is fine." }] } };

interface MiddleProps {
  choices: CallChoices;
  onSplit: (split: number) => void;
}

/** A saved call: the caption box itself, with the frame's heads and the line between the sides. */
function StoryMiddle({ story: { state: { sides }, me }, stacked, choices: { layout, letters, digits, original, translation, split }, onSplit }: MiddleProps & { story: Story; stacked: boolean }) {
  const heads = {
    me: <SideHead lang={lang} side="me" name={me} speaks={sides.me.lang} talking={useTalking("me")} />,
    them: <SideHead lang={lang} side="them" name={other} speaks={sides.them.lang} talking={useTalking("them")} />,
  };
  return (
    <div className="story-middle" data-testid="middle">
      <CaptionBox layout={stacked && layout === "split" ? "column" : layout} uiLang={lang} myName={me} letters={letters} digits={digits} original={original} translation={translation} split={split}
        divider={<DragLine label={word("adjust.line", lang)} split={split} onMove={onSplit} onLetGo={onSplit} />} heads={heads} />
    </div>
  );
}

/** "Languages" and "Look at screen" over their buttons, with what the core would say. `look=ready` (or nothing): a window is picked; `pick`: the
 *  windows to choose from, two of one app among them; `off`, `secret`; `answer`: what came back, on the right side. */
const LOOKED_AT: LookedAt = { kind: "window", app: "Google Chrome", title: "Quotation v2 – Harbor Foods" };
function lookAt(step: string): LookAtScreen {
  const isOff = step === "off";
  return {
    isOffered: true, why: null, isBusy: false, nth: null, step: isOff ? "off" : step === "secret" ? "secret" : step === "pick" ? "pick" : "ready",
    state: { session_id: "call", on: !isOff, supported: true, window: step === "pick" ? null : LOOKED_AT, busy: false, system_picker: false, secret_pending: step === "secret", unread: false, looks_left: 3, notice: null, permission: true },
    windows: step === "pick" ? [
      { id: 7, app: "Google Chrome", title: LOOKED_AT.title, meeting: false }, { id: 9, app: "Google Chrome", title: "Inbox", meeting: false }, { id: 4, app: "Zoom", title: "Harbor Foods weekly", meeting: true },
    ] : null,
    seen: step === "answer" ? { stands: "answered", window: LOOKED_AT, say: "The quotation on page 2 says 5,000 SAR for the website. The app has its own price.", where: null, code: [], goesOn: true, isCut: false, why: null } : null,
    turn: did("turn"), allow: did("allow"), choose: did("choose"), pick: did("pick"), look: async () => false, dontSend: did("dontSend"), watch: () => () => {},
  };
}
const useToolsHere = (privacy: PrivacyKind): Pick<FrameViewProps, "popUps" | "proof"> => {
  const [isShown, setShown] = useState(true);
  const close = () => setShown(false);
  const look = lookAt(params.get("look") ?? "ready");
  const ended = params.get("langs");
  const languages: LanguagesOfCall = { now: { me: lang, them: ended === "unsaid" ? null : lang === "en" ? "ar" : "en", choices: ["ar", "en", "ur"] }, isChanging: ended === "changing", ended: ended === "failed" ? "failed" : null, heard: null, pick: did("pick") };
  return {
    popUps: {
      languages: ({ onClose }) => <LanguagesPopUp lang={lang} them={other} languages={languages} onClose={onClose} />,
      look_at_screen: ({ onClose }) => <LookPopUp lang={lang} assistant="Madad" look={look} privacy={privacy} sign={privacy} onHide={did("onHide")} onClose={onClose} onSent={() => {}} onShow={null} />,
    },
    proof: isShown && look.seen && { id: "look_at_screen", label: word("bar.5", lang), onClose: close, body: <LookAnswer lang={lang} assistant="Madad" seen={look.seen} privacy={privacy} onCopy={did("onCopy")} onClose={close} /> },
  };
};

/** The proof that the address opens: one of each kind, or the newest finished line of the other side. */
function openedAtFirst(): Proof | null {
  const kind = params.get("open");
  if (!firstStory || !kind) return null;
  if (kind !== "this_call") return side.PROOFS[kind as keyof typeof side.PROOFS];
  const ids = firstStory.store.lists.them.ids().filter((id) => firstStory.store.line(id)?.record.state !== "moving");
  const { id: line_id, start_ms, shown, lang: quote_lang = "en", ...record } = firstStory.store.line(ids[Math.max(0, ids.length - 2)])!.record;
  return { kind: "this_call", line_id, start_ms, end_ms: "end_ms" in record ? record.end_ms : start_ms, said_by: "them", quote: shown.text, quote_lang };
}

function OpenedProof(props: Omit<ProofPanelProps, "around" | "sound">) {
  const here = useAround(props.proof);
  const [playing, setPlaying] = useState<number | null>(null);
  const asks = params.get("cannot") === "ask";
  return <ProofPanel {...props} around={here ?? (props.proof.kind === "call" ? side.around : undefined)} sound={{ onPlay: () => setPlaying(2000), onStop: () => setPlaying(null), playing, cannot: asks ? "headphones" : params.get("cannot") as Cannot | null, ask: asks ? { device: "External Headphones", onAnswer: () => {} } : null, levels: side.levels }} now={Date.UTC(2026, 11, 25, 9)} />;
}

/** The caption box's place without a call, with one line of each side where it stands, so its room can be measured. */
function PlainMiddle({ choices, onSplit }: MiddleProps) {
  const box = React.useRef<HTMLDivElement>(null);
  const [width, setWidth] = useState(0);
  React.useLayoutEffect(() => {
    const read = () => setWidth(box.current?.getBoundingClientRect().width ?? 0);
    read();
    const watch = new ResizeObserver(read);
    watch.observe(box.current!);
    return () => watch.disconnect();
  }, []);
  const talks = new URLSearchParams(location.search).get("moment") !== "paused";
  const two = choices.layout === "split" && width >= 560;
  const sideHead = (side: "me" | "them") => side === "me"
    ? <SideHead lang={lang} side="me" name={sample.before(lang, "ready").me.initial} speaks={MINE[lang].lang} talking={false} />
    : <SideHead lang={lang} side="them" name={other} speaks="en" talking={talks} />;
  const lines = (side: "me" | "them") => {
    const here = [mine, theirs].filter((l) => l.side === side);
    return <div className="plain-lines"><div className={`mdw-lines${side === "me" ? " mdw-lines--me" : ""}`}>{here.map((line, n) => <CaptionLine key={n} line={line} />)}</div></div>;
  };
  const size = choices.letters === null ? undefined : { "--mdw-size": `${choices.letters}px` } as React.CSSProperties;
  return (
    <div ref={box} className="plain-middle" data-testid="middle" data-two={two || undefined} style={size}>
      {two && <div className="plain-side" style={{ flex: `0 0 ${splitWithin(choices.split, width) * 100}%` }}>{sideHead("me")}{lines("me")}</div>}
      <div className="plain-side">
        {two && <DragLine label={word("adjust.line", lang)} split={choices.split} onMove={onSplit} onLetGo={onSplit} />}
        {two && sideHead("them")}{lines("them")}
      </div>
    </div>
  );
}

/** window.madadTo(ms): the saved call goes on to that moment, in the same window. window.madadAsked: what was asked for again. */
let newest = firstStory;
const ADDS = params.has("names") ? { to: params.get("names") === "nobody" ? null : "p_1", name: (name: string) => (params.get("names") === "offline" ? Promise.reject({ code: "offline" }) : Promise.resolve(name)) } : undefined;
const AGAIN = { ask: (...wish: unknown[]) => void (hand.madadAsked ??= []).push(wish), right: () => {}, now: () => newest?.at_ms ?? 0, add: ADDS };

/** The longest thing the core says when a call cannot start. */
const REFUSED = {
  en: "Calls can't be recorded yet: allow system audio in System Settings, then try again.",
  ar: "لا يمكن تسجيل المكالمات بعد: اسمح بصوت النظام في إعدادات النظام ثم حاول مرة أخرى.",
  ur: "کالز ابھی ریکارڈ نہیں ہو سکتیں: سسٹم سیٹنگز میں سسٹم آڈیو کی اجازت دیں، پھر دوبارہ کوشش کریں۔",
};

function WindowBoard() {
  const [story, setStory] = useState(firstStory);
  React.useEffect(() => void (hand.madadTo = (ms) => setStory(newest = newest && newest.to(ms))), []);
  const moment = story ? MOMENTS[story.state.state] : pick<Moment>("moment", ["live", "before", "paused", "after"]);
  const [choices, setChoices] = useState(() => asChoices({ ...NORMAL, layout: pick<Layout>("layout", ["split", "column", "focus"]), letters: Number(params.get("letters")) || null, panel: params.get("panel") !== "0", check: params.get("check") !== "0", say: params.get("say") !== "0" }));
  const [level, setLevel] = useState<Level>(() => (params.has("level") ? pick<Level>("level", ["needed", "captions", "every_line"]) : story?.state.level ?? "needed"));
  const [core, setCore] = useState({ hidden: true, onTop: false });
  const change = (next: Partial<CallChoices>) => setChoices((now) => changed(now, next));
  const full = params.get("full") === "1";
  const works = params.get("core") === "1";
  const inCall = moment === "live" || moment === "paused";
  /** `off=me,them,captions`: what the person switched off. */
  const isOff = (what: string) => (params.get("off") ?? "").split(",").includes(what);
  const pages = params.has("page") && !inCall;
  const privacy = pick("privacy", KINDS);
  const toolsHere = useToolsHere(privacy);
  const tools = params.get("tools") === "1" ? toolsHere : null;
  const opened = useOpenProof(privacy, story?.state.file_id, { first: openedAtFirst });
  const [ask, setAsk] = useState("");
  const known = side.file(lang);
  // The suggested answers of the call are used up: no field and no button asks for one, as stripActions has it. Or its checks are, or both.
  // Or there are none for the language of the call yet.
  const usedUp = params.get("used");
  const used = {
    ...((usedUp === "1" || usedUp === "both") && { sentences: "off", sentences_why: "used_up" } as const),
    ...((usedUp === "checks" || usedUp === "both") && { checks: "paused", checks_why: "used_up" } as const),
    ...((usedUp === "language" || usedUp === "language_unknown") && { checks: "paused", checks_why: usedUp } as const),
  };
  // What the checks do not have now, with no card open: the strip says it where "Nothing to fix" would stand.
  const missing = params.has("missing") ? { nobody: { file_id: undefined, pack: undefined }, reading: { pack: { state: "reading" } }, looks: { looks: "off" } }[pick("missing", ["nobody", "reading", "looks"] as const)] as Partial<CallState> : null;
  // Every check runs and no card is open, but something in a line still is.
  const doubt = params.has("doubt") && pick("doubt", DOUBTS);
  const call = story && {
    ...story.call,
    ...(doubt && { card: undefined, doubt }),
    ...("sentences" in used && params.get("say") !== "1" && { say: undefined }),
    ...(params.get("missed") === "said" && { say: missed(story) }),
    ...(missing && { card: undefined }),
    state: { ...story.state, level, ...used, ...missing },
  };
  const [goal, setGoal] = useState(sample.goal(lang));
  const [data, setData] = useState<AfterData>(() => sample.after(lang, pick("page", ["agreed", "reading", "said", "nothing", "kept-nothing", "language"] as const)));
  const [person, setPerson] = useState<string | null>("p0");
  const answer = (id: string, a: LearnedAnswer) => setData({ ...data, learned: data.learned.map((l) => (l.id === id ? { ...l, answer: a.answer === "fix" ? "fixed" : a.answer, text: a.answer === "fix" ? a.text : l.text } : l)) });
  const pageOf = (strip: string) => moment === "before"
    ? <Before lang={lang} assistant="Madad" data={sample.before(lang, pick("page", ["ready", "reading", "nobody", "no-sound", "where", "where-none", "which", "confirm", "writing", "no-sentences"] as const))} goal={goal} onGoal={setGoal} onCheck={() => {}} onPick={() => {}} onHear={params.get("voice") === "0" ? null : () => {}} onWhich={() => {}} onConfirm={() => {}} onWhere={() => {}} findPlaces={(typed) => sample.places(lang).filter((place) => place.name.toLowerCase().includes(typed.toLowerCase()))} />
    : <After lang={lang} assistant="Madad" data={data} goal={goal} onStep={(id, done) => setData({ ...data, steps: data.steps.map((x) => (x.id === id ? { ...x, done } : x)) })} onRemind={did("onRemind")} onWhatsApp={did("onWhatsApp")} onCopy={did("onCopy")} onEdit={null} learned={strip === "row" ? { onAnswer: answer } : null} />;
  return (
    <FrameView lang={lang} moment={moment} time={{ ms: story?.at_ms ?? (moment === "after" ? 592_000 : 256_000), running: false }} assistant="Madad" file={!story && moment === "before" && params.get("file") === "none" ? null : known} them={other}
      app={story?.state.app ?? "Google Meet"} noRecording={moment === "after" && params.get("page") === "kept-nothing"} privacy={privacy} layout={choices.layout} onLayout={(layout) => change({ layout })} onAction={did("onAction")} captionsOn={!isOff("captions")} voicesOff={{ me: isOff("me"), them: isOff("them") }} onlyYou={ONLY_YOU} said={params.has("said") ? params.get("said") === "marked" ? { text: word("bar.marked", lang) } : { text: REFUSED[lang], bad: true } : null} talking="them" ownButtons={platform === "windows"} catchingUp={params.get("catching") === "1"}
      picker={(close) => <FilePicker lang={lang} assistant="Madad" people={sample.people(lang)} picked={person} onPick={(id) => { setPerson(id); close(); }} onAdd={() => {}} />}
      stripHead={pages && moment === "after" ? <AfterStripHead lang={lang} assistant="Madad" data={data} /> : moment === "after" ? undefined : <StripChoices lang={lang} level={level} onLevel={setLevel} choices={choices} onChange={change} />}
      stripOpen={!call || stripOpen(call, choices)}
      strip={call ? (as, low) => <CallStrip lang={lang} as={as} low={low} call={call} fact={story.fact} lineStart={(id) => story.store.line(id)?.record.start_ms} choices={choices} privacy={privacy} actions={ACTIONS === NO_ACTIONS ? ACTIONS : { ...ACTIONS, onHear: opened.open, onOpen: opened.open, ...("sentences" in used && { onAnother: null, onAsk: null, onMissed: null }) }} missed={params.get("missed") !== "0"} /> : pages ? (as) => (moment === "before" ? <BeforeStrip lang={lang} as={as} onPractice={() => {}} asks={params.get("asks") === "1"} /> : <AfterStrip lang={lang} assistant="Madad" as={as} data={data} onAnswer={answer} />) : full ? (as) => <><div className="plain-card" data-as={as} /><div className="plain-card" data-as={as} /></> : undefined}
      popUps={tools?.popUps}
      proof={tools?.proof || (opened.proof && { id: proofId(opened.proof), label: proofTitle(opened.proof, lang, other), onClose: opened.close, body: <LineStoreProvider value={story!.store}><OpenedProof proof={opened.proof} lang={lang} digits={choices.digits} name={other} privacy={privacy} onClose={opened.close} /></LineStoreProvider> })}
      panel={(tab) => tab === "file" && (call || (moment === "before" && params.get("file") !== "none")) ? <FilePanel lang={lang} digits={choices.digits} assistant="Madad" name={other} live={moment === "live" || moment === "paused"} paused={moment === "paused"} waits={moment === "before"} pack={call?.state.pack} counts={known.counts} items={call?.agreed?.items} facts={known.facts} privacy={privacy} onOpenFile={nothing} />
        : call && tab === "ask" ? <AskPanel lang={lang} digits={choices.digits} assistant="Madad" privacy={privacy} questions={params.get("asked") === "0" ? [] : params.get("asked") === "rule" ? side.leaning(lang) : side.questions(lang)} text={ask} onText={setAsk} onAsk={"sentences" in used ? null : (text) => { did("onAsk")(text); return true; }} why={"sentences" in used ? usedUpWords(call.state, lang) : whyNoAskWords(call.state, lang)} onHear={opened.open} onOpen={opened.open} /> : full ? <>{Array.from({ length: 14 }, (_, n) => <div key={n} className="plain-row" />)}</> : null} panelShown={choices.panel}
      adjust={(as) => (
        <AdjustPanel {...as} lang={lang} captionLang={story?.state.sides.me.lang ?? lang} choices={choices} onChange={change} onSideView={works ? () => {} : null}
          hidden={works ? { on: core.hidden, set: (hidden) => setCore({ ...core, hidden }) } : null} onTop={works ? { on: core.onTop, set: (onTop) => setCore({ ...core, onTop }) } : null}
          inCall={inCall ? [["me", word("bar.0", lang)], ["them", word("bar.1", lang, { name: other })], ["captions", word("adjust.captions", lang)]].map(([what, label]) => ({ label, on: !isOff(what), turn: did("turn") })) : []} />
      )}>
      {inCall || story ? (size) => (story ? <LineStoreProvider value={story.store}><AgainProvider value={params.get("again") === "1" ? AGAIN : null}><StoryMiddle story={story} stacked={size.stacked} choices={choices} onSplit={(split) => change({ split })} /></AgainProvider></LineStoreProvider> : <PlainMiddle choices={choices} onSplit={(split) => change({ split })} />) : pages ? (size) => pageOf(size.strip) : <div className="plain-middle" data-testid="middle" />}
    </FrameView>
  );
}

const SmallBoard = () => (
  <div className="bars">
    {ONLY_YOU && <div className="bar-window"><SmallBarView lang={lang} state="recording" privacy="visible" onlyYou={ONLY_YOU} onOpen={() => {}} /></div>}
    {(["recording", "paused", "crashed"] as const).map((state) => <div key={state} className="bar-window"><SmallBarView lang={lang} state={state} privacy="private" onOpen={() => {}} /></div>)}
  </div>
);

/** `split`: the colours that were the other choice, a grey sign for "not checked" and a red one for "could not hide". */
function Sign({ kind, split = false }: { kind: ShareLineKind; split?: boolean }) {
  const { tone, sign } = PRIVACY[kind];
  const other = split && kind === "not_checked" ? "grey" : split && kind === "could_not_hide" ? "red" : undefined;
  return <span className="mdf-sign" data-tone={tone} data-other={other}><FrameIcon name={tone === "private" ? "lock" : "eye"} /><span>{word(sign, lang)}</span></span>;
}

const SignsBoard = ({ looks }: { looks: boolean }) => (
  <div className="mdw mdf-small board" {...menuProps(lang)}>
    {looks && <div className="signs signs--two board-note" lang="en" dir="ltr"><b>One amber (chosen)</b><b>Grey and red as well</b></div>}
    {KINDS.map((kind) => looks
      ? <div key={kind} className="signs signs--two"><Sign kind={kind} /><Sign kind={kind} split /></div>
      : <div key={kind} className="signs"><Sign kind={kind} /><span className="sign-about">{word(PRIVACY[kind].about, lang)}</span></div>)}
  </div>
);

const board = pick("board", ["window", "small", "signs", "looks"] as const);
ReactDOM.createRoot(document.getElementById("root")!).render(
  <React.StrictMode>{board === "window" ? <WindowBoard /> : board === "small" ? <SmallBoard /> : <SignsBoard looks={board === "looks"} />}</React.StrictMode>,
);
