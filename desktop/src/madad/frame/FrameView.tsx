// The frame of the call window (flag md_window): top bar, the middle, the strip, the side panel and the bottom bar, in fixed
// places through all moments of a call. It shows and reports; it decides nothing. Closing it never ends a recording: the X
// only reports "close", and only Stop stops.
//
// The middle is the caption box's, the strip and the side panel are filled from outside. Empty, they keep their size.
import { useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type MouseEvent, type ReactNode, type RefObject } from "react";
import { word, type WindowLang, type WordKey } from "../words";
import { BarButton, IconButton } from "./BarButton";
import { CheckPlace } from "./CheckPlace";
import { Bars } from "./Bars";
import { CallClock, type CallTime } from "./clock";
import { AssistantMark, FrameIcon, type FrameIconName } from "./icons";
import { menuProps } from "./menuText";
import { PopUp } from "./PopUp";
import { PRIVACY, type PrivacyKind } from "./privacy";
import { frameSize, sameSize, type FrameSize } from "./size";
import type { OnlyYou } from "./onlyYou";
import { Halves } from "./Halves";
import { SwitchedOff, type VoicesOff } from "./SwitchedOff";

/** The core's call.state, with "after" and "ended" shown alike. */
export type Moment = "before" | "live" | "paused" | "after";
export type Layout = "split" | "column" | "focus";
export type PanelTab = "file" | "agreed" | "ask";

/** The tools that open something over their button. */
export type Tool = "languages" | "look_at_screen";
const TOOLS: readonly string[] = ["languages", "look_at_screen"] satisfies Tool[];

/** What a press reports. The page connects them. */
export type FrameAction =
  | "file" | "adjust" | "small_bar" | "bigger" | "whole_window" | "close"
  | "your_voice" | "their_voice" | "languages" | "captions" | "look_at_screen" | "mark" | "read_back"
  | "start" | "pause" | "resume" | "stop" | "open_recording" | "done";

/** What came of a press in the bottom bar, in a line over it. */
export interface Said {
  text: string;
  /** It did not work. */
  bad?: boolean;
}

export interface FrameViewProps {
  lang: WindowLang;
  moment: Moment;
  time: CallTime;
  assistant: string;
  /** The person or project of this call, and one line about it. */
  file: { name: string; about?: string } | null;
  /** The other side's name, for words that say it. */
  them: string;
  app?: string;
  privacy: PrivacyKind;
  layout: Layout;
  onLayout: (layout: Layout) => void;
  onAction: (action: FrameAction) => void;
  /** The presses that do something so far. The others stay in their place, grey, and say that they do not work yet. Left out: all do. */
  works?: readonly FrameAction[];
  /** Why a press that works cannot do anything now, said by whoever does its work. */
  whyNot?: Partial<Record<FrameAction, string | null>>;
  /** What opens over a tool's button. `onClose` is given where it covers the page. */
  popUps?: Partial<Record<Tool, (as: { close: () => void; onClose: (() => void) | null }) => ReactNode>>;
  /** The press that nothing has answered yet. */
  busy?: FrameAction | null;
  said?: Said | null;
  /** Why the call cannot start yet, when that is up to the people in it. Null or left out: nothing stands in its way. */
  startReason?: string | null;
  /** The call is read only: nothing of it is saved. Then nothing here says that it is recorded, and what needs a saved call is off. */
  keepsNothing?: boolean;
  /** Only our user's microphone is recorded, and why. */
  onlyYou?: OnlyYou;
  /** After a call: it has no recording that could be opened, so there is no button for one. */
  noRecording?: boolean;
  /** After a call: its agreement has not gone out yet, so "Done" is not as strong as the button that sends it. */
  toSend?: boolean;
  captionsOn: boolean;
  /** Null or left out: not known, or nobody can switch a voice here. */
  voicesOff?: VoicesOff | null;
  /** Who speaks now, for the bars beside the voices. */
  talking?: "me" | "them" | null;
  /** Back after a crash, before the lines are here again. */
  catchingUp?: boolean;
  /** Windows: the page draws small bar, bigger and close. On a Mac the system's own three buttons stand above the page. */
  ownButtons: boolean;
  /** The caption box, or the before and after pages. */
  /** `openPicker`: the choice of the person or project, for a page that asks for it. */
  children: ReactNode | ((size: FrameSize, openPicker: () => void) => ReactNode);
  stripHead?: ReactNode;
  strip?: (as: FrameSize["strip"], low?: boolean) => ReactNode;
  /** False when the user wants no help at all: the captions get the room. Never because nothing came, so no card moves a caption. */
  stripOpen?: boolean;
  /** The page in the middle asks something of its own: no strip stands under it, not even its head. */
  noStrip?: boolean;
  /** Null: nothing there yet, and the panel says what will stand here. */
  panel: (tab: PanelTab) => ReactNode;
  /** The panel's pages, when not all three: a page that only follows a call has nothing to ask with. */
  tabs?: readonly PanelTab[];
  /** An opened proof. It takes the place of the panel's page, over the window where no panel stands, until it is closed. */
  proof?: { id: string; label: string; body: ReactNode; onClose: () => void } | null;
  /** What a tool has to say of itself, for a moment. A press on it opens the languages. */
  news?: ((open: () => void) => ReactNode) | null;
  /** Beside the privacy sign. */
  signs?: ReactNode;
  /** In place of the bottom bar, for a page that only follows a call and has nothing to press for it. */
  foot?: ReactNode;
  /** The person or project cannot be changed here: its name is text, not a button. */
  fileFixed?: boolean;
  /** The person put the side panel away: it then opens over the page, as in a narrow window. */
  panelShown?: boolean;
  /** The narrow window next to the call, as the core says it. Null: not said yet, so the width decides. */
  sideView?: boolean | null;
  /** The choice of the person or project, in a pop-up under its name. */
  picker?: (close: () => void) => ReactNode;
  /** The Adjust panel. It gets a way to close when it covers the page, where nothing beside it is left to press. */
  adjust?: (as: { onClose: (() => void) | null; side: boolean }) => ReactNode;
}

const LAYOUTS: { layout: Layout; icon: FrameIconName; name: WordKey }[] = [
  { layout: "split", icon: "split", name: "layout.0" },
  { layout: "column", icon: "column", name: "layout.1" },
  { layout: "focus", icon: "focus", name: "layout.2" },
];
const TABS: { tab: PanelTab; name: WordKey; empty: WordKey }[] = [
  { tab: "file", name: "tab.0", empty: "window.emptyFile" },
  { tab: "agreed", name: "tab.1", empty: "window.emptyAgreed" },
  { tab: "ask", name: "tab.2", empty: "window.emptyAsk" },
];
const STATE: Record<Moment, WordKey> = { before: "L.none", live: "L.rec", paused: "L.paused", after: "L.ended" };
const stateWord = (moment: Moment, keepsNothing?: boolean): WordKey => (keepsNothing && moment === "live" ? "readOnly.name" : STATE[moment]);
/** What needs a call that is saved. */
const NEEDS_SAVED: readonly FrameAction[] = ["languages", "look_at_screen", "mark", "read_back"];
/** Why a call that is read only has no use for this press: it is off in it, or without the captions there is nothing to read. */
const offHere = (action: FrameAction, { lang, keepsNothing }: Pick<FrameViewProps, "lang" | "keepsNothing">) =>
  !keepsNothing ? null : NEEDS_SAVED.includes(action) ? word("readOnly.offHere", lang) : action === "captions" ? word("readOnly.captions", lang) : null;
/** Why a press cannot do anything now, or null. */
const notYet = (action: FrameAction, { works, lang, keepsNothing, whyNot }: Pick<FrameViewProps, "works" | "lang" | "keepsNothing" | "whyNot">) =>
  offHere(action, { lang, keepsNothing }) ?? (!works || works.includes(action) ? whyNot?.[action] ?? null : word("after.notYet", lang));
const CLOSE: Record<Moment, WordKey> = { before: "window.close", live: "L.close", paused: "window.closeWhilePaused", after: "window.close" };
/** The words of a call that is read only live in this window alone, so with the window the listening ends. */
const endsWithWindow = (moment: Moment, keepsNothing?: boolean) => !!keepsNothing && (moment === "live" || moment === "paused");
const closeWord = (moment: Moment, { keepsNothing, onlyYou }: Pick<FrameViewProps, "keepsNothing" | "onlyYou">): WordKey =>
  endsWithWindow(moment, keepsNothing) ? "readOnly.close" : onlyYou === "voice.nothing" && moment === "live" ? "window.close" : CLOSE[moment];

function useFrameSize(sideView: boolean | null, isAfter: boolean) {
  const box = useRef<HTMLDivElement>(null);
  const [size, setSize] = useState<FrameSize>(() => frameSize(window.innerWidth, window.innerHeight, sideView, isAfter));
  useLayoutEffect(() => {
    const el = box.current;
    if (!el) return;
    const read = (w: number, h: number) => setSize((old) => { const now = frameSize(w, h, sideView, isAfter); return sameSize(old, now) ? old : now; });
    const first = el.getBoundingClientRect();
    // A window that is not drawn yet has no size of its own; what the core says about it counts all the same.
    if (first.width > 0) read(first.width, first.height);
    else read(window.innerWidth, window.innerHeight);
    if (typeof ResizeObserver === "undefined") return;
    const watch = new ResizeObserver(([entry]) => read(entry.contentRect.width, entry.contentRect.height));
    watch.observe(el);
    return () => watch.disconnect();
  }, [sideView, isAfter]);
  return [box, size] as const;
}

/** Esc hides the tip that shows, until the pointer or the focus moves on. The key goes on: it closes nothing else here. */
function useQuietTips(box: RefObject<HTMLDivElement | null>) {
  useEffect(() => {
    const el = box.current;
    if (!el) return;
    const key = (e: KeyboardEvent) => { if (e.key === "Escape") el.dataset.tips = "off"; };
    const back = () => { delete el.dataset.tips; };
    document.addEventListener("keydown", key, true);
    el.addEventListener("pointerover", back);
    el.addEventListener("focusin", back);
    return () => {
      document.removeEventListener("keydown", key, true);
      el.removeEventListener("pointerover", back);
      el.removeEventListener("focusin", back);
    };
  }, [box]);
}

export function FrameView(props: FrameViewProps) {
  const { lang, moment, children, strip, stripHead, panel, assistant, adjust, picker } = props;
  const [box, size] = useFrameSize(props.sideView ?? null, moment === "after");
  const [panelOpen, setPanelOpen] = useState(false);
  const [tab, setTab] = useState<PanelTab>("file");
  /** One at a time. */
  const [open, setOpen] = useState<Opened>(null);
  const panelButton = useRef<HTMLSpanElement>(null);
  /** Where Adjust was opened from: the top bar, More, or the side view's own button. */
  const adjustFrom = useRef<HTMLSpanElement>(null);
  const fileFrom = useRef<HTMLSpanElement>(null);
  const toolsFrom = { languages: useRef<HTMLSpanElement>(null), look_at_screen: useRef<HTMLSpanElement>(null) };
  const panelId = useId();
  const popId = useId();
  useQuietTips(box);
  const keyboardStays = useKeyboardStays(box, moment);
  const w = (key: WordKey, fill?: Record<string, string>) => word(key, lang, fill);
  const tabs = TABS.filter((t) => props.tabs?.includes(t.tab) ?? true);
  const shows = tabs.find((t) => t.tab === tab) ?? tabs[0];
  const wide = size.panel === "beside";
  const proof = props.proof ?? null;
  const [proofFrom, notePress, onProofLeft] = useWayBack(proof?.id);
  // After the call the page has the whole width: what the file says stands in its cards.
  const hasPanel = moment !== "after" && !size.side;
  // Focus is only the newest line: the panel then opens over the page.
  const focus = props.layout === "focus" && moment !== "before";
  const beside = hasPanel && wide && !focus && props.panelShown !== false;
  const stacked = size.stacked && !size.side;
  const stripOpen = props.stripOpen !== false;
  /** Beside the call and in a low window the room is small: before it, the page needs what empty places would take. */
  const waits = moment === "before" && (Boolean(size.side) || size.strip === "row") && !strip;
  const onAction = (action: FrameAction) => {
    if ((action === "adjust" && adjust) || (action === "file" && picker) || (isTool(action) && props.popUps?.[action])) setOpen(open === action ? null : action);
    props.onAction(action);
  };
  const close = () => setOpen(null);
  const tool = open !== null && isTool(open) ? open : null;
  // Its button has gone, or cannot be pressed any more: so has what it opened.
  if (tool && (moment === "after" || !props.popUps?.[tool] || notYet(tool, props))) setOpen(null);
  const shared = { ...props, onAction, opened: open, adjustFrom, fileFrom, toolsFrom };
  const overOpen = hasPanel && panelOpen;
  const news = props.news && moment === "live" && tool !== "languages" ? <span className="mdf-strip-note" role="status">{props.news(() => onAction("languages"))}</span> : null;
  const body = (
    <>
      {(beside || overOpen) && (
        <>
          <div className="mdf-tabs" role="group" aria-label={w("adjust.sidePanel")}>
            {tabs.map((t) => <button key={t.tab} type="button" className="mdf-tab" aria-pressed={!proof && t === shows} onClick={() => { setTab(t.tab); proof?.onClose(); }}>{w(t.name)}</button>)}
          </div>
          {/* It stays while a proof lies over it: the proof may have been opened from here. */}
          <div className="mdf-panel-body" hidden={proof !== null}>{props.keepsNothing && shows.tab !== "file" ? <p className="mdf-hold-about">{w(`readOnly.tab.${shows.tab}`)}</p> : panel(shows.tab) ?? <p className="mdf-hold-about">{w(shows.empty, { assistant })}</p>}</div>
        </>
      )}
      {proof && <OpenedProof key={proof.id} label={proof.label} onClose={proof.onClose} onLeft={onProofLeft}>{proof.body}</OpenedProof>}
    </>
  );
  return (
    <div ref={box} className="mdw mdf" onClickCapture={notePress} {...menuProps(lang)} data-moment={moment} data-keeps={props.keepsNothing ? "nothing" : undefined} data-edge={PRIVACY[props.privacy].tone} data-stacked={stacked || undefined} data-side={size.side ?? undefined} data-one-sign={size.oneSign} data-strip={size.strip} data-tight={size.tight} data-bars={size.bars} data-panel={size.panel}>
      {keyboardStays}
      {size.side ? <SideTopBar {...shared} words={size.side === "words"} oneSign={size.oneSign} /> : (
        <TopBar {...shared} stacked={stacked} tight={size.tight} short={size.bars !== undefined} wide={wide} panelButton={beside || !hasPanel ? null : (
          <span ref={panelButton}>
            <IconButton icon="panel" turns label={w("adjust.sidePanel")} expanded={panelOpen} controls={panelOpen ? panelId : undefined} onPress={() => setPanelOpen(!panelOpen)} />
          </span>
        )} />
      )}
      <div className="mdf-page">
        <div className="mdf-main">
          <main className="mdf-middle" tabIndex={-1}>
            {typeof children === "function" ? children(size, () => setOpen("file")) : children}
            {props.catchingUp && props.onlyYou !== "voice.nothing" && <p className="mdf-notice" role="status">{w(props.keepsNothing ? "readOnly.back" : "window.crashed")}</p>}
          </main>
          {(moment === "live" || moment === "paused") && props.foot === undefined && (
            <SwitchedOff lang={lang} paused={size.side && moment === "paused" ? w(props.keepsNothing ? "readOnly.paused" : "window.pausedStrip") : null} them={props.them || w("before.they")} voicesOff={props.voicesOff ?? null} captionsOff={moment === "live" && !props.captionsOn && !notYet("captions", props)} recorded={moment === "live" && !props.keepsNothing} onlyYou={props.onlyYou} onTurnOn={onAction} />
          )}
          {(stripOpen || !size.side) && !waits && !props.noStrip && (
            <section className="mdf-strip" aria-label={assistant}>
              {!size.side && (
                <div className="mdf-strip-head">
                  <span className="mdf-assistant"><AssistantMark /><bdi>{assistant}</bdi></span>
                  {moment === "paused" ? <span className="mdf-strip-note" role="status">{w(props.keepsNothing ? "readOnly.paused" : "window.pausedStrip")}</span> : news}
                  {stripHead}
                </div>
              )}
              {/* In the side view it can scroll, so the keyboard has to reach it also when no button stands in it. */}
              {stripOpen && <div className="mdf-strip-cards" {...(size.side ? { tabIndex: 0, role: "group", "aria-label": assistant } : {})}>{size.side && news}{strip?.(size.strip, size.low) ?? <EmptyStrip lang={lang} as={size.strip} />}</div>}
            </section>
          )}
        </div>
        {beside && <aside className="mdf-panel" aria-label={w("adjust.sidePanel")}>{body}</aside>}
        {!beside && overOpen && <PopUp id={panelId} label={w("adjust.sidePanel")} from={panelButton} onClose={() => (proof ? proof.onClose() : setPanelOpen(false))} onLeave={() => { proof?.onClose(); setPanelOpen(false); }} className="mdf-panel mdf-panel--over">{body}</PopUp>}
        {!beside && !overOpen && proof && <PopUp id={panelId} label={proof.label} from={proofFrom} onClose={proof.onClose} className="mdf-panel mdf-panel--over">{body}</PopUp>}
      </div>
      {props.foot === undefined ? <BottomBar {...shared} stacked={stacked} side={size.side !== null} /> : <footer className="mdf-bottom">{props.foot}</footer>}
      {open === "adjust" && adjust && (
        <PopUp id={popId} label={w("L.adjT")} from={adjustFrom} onClose={close} className="mdf-over mdf-adjust-panel">{adjust({ onClose: size.stacked ? close : null, side: size.side !== null })}</PopUp>
      )}
      {open === "file" && picker && <PopUp id={popId} label={w("L.pickT")} from={fileFrom} onClose={close} className="mdf-over mdf-picker">{picker(close)}</PopUp>}
      {tool && props.popUps?.[tool] && (
        <PopUp key={tool} id={popId} label={w(tool === "languages" ? "bar.2" : "bar.5")} from={stacked ? adjustFrom : toolsFrom[tool]} onClose={close} className={`mdf-over mdf-tool${tool === "look_at_screen" ? " mdf-tool--wide" : ""}`}>{props.popUps[tool]({ close, onClose: size.stacked ? close : null })}</PopUp>
      )}
      <span className="mdf-edge" aria-hidden="true" />
    </div>
  );
}

/** Before a call, in it and after it stand other pages and other buttons, and the pressed button goes with its page. Whoever had the
 *  keyboard in the window then stands at the lines of the other side, or at the page itself, and not nowhere. */
function useKeyboardStays(box: RefObject<HTMLElement | null>, moment: Moment) {
  const page = moment === "before" || moment === "after" ? moment : "call";
  const left = useRef(false);
  const onLeft = useCallback(() => { left.current = box.current?.contains(document.activeElement) ?? false; }, [box]);
  useLayoutEffect(() => {
    if (!left.current) return;
    left.current = false;
    if (document.activeElement !== document.body) return;
    const middle = box.current!.querySelector<HTMLElement>(".mdf-middle")!;
    const lines = [...middle.querySelectorAll<HTMLElement>('[role="region"][tabindex="0"]')];
    (lines[lines.length - 1] ?? middle).focus({ preventScroll: true });
  }, [box, page]);
  // The first child of the window: it goes before anything else of the old page does.
  return <Leaves key={page} onLeft={onLeft} />;
}

function Leaves({ onLeft }: { onLeft: () => void }) {
  useLayoutEffect(() => onLeft, [onLeft]);
  return null;
}

/** The button that a proof was opened from, and the keyboard's way back to it when the proof closes. When the button has left with its
 *  card, the keyboard goes to the card's place. */
function useWayBack(id: string | undefined) {
  const pressed = useRef<HTMLElement | null>(null);
  const from = useRef<HTMLElement | null>(null);
  const back = useRef(false);
  useLayoutEffect(() => {
    if (id !== undefined) { from.current = pressed.current; back.current = false; return; }
    if (!back.current) return;
    back.current = false;
    const button = from.current?.isConnected ? from.current.querySelector("button") : null;
    (button ?? document.querySelector<HTMLElement>(".mdf-strip-cards [tabindex], .mdf-strip-cards button"))?.focus();
  }, [id]);
  const notePress = (e: MouseEvent) => { pressed.current = (e.target as Element).closest("button")?.parentElement ?? null; };
  const onLeft = useCallback(() => { back.current = true; }, []);
  return [from, notePress, onLeft] as const;
}

function OpenedProof({ label, onClose, onLeft, children }: { label: string; onClose: () => void; /** It closed while the keyboard was in it. */ onLeft: () => void; children: ReactNode }) {
  const box = useRef<HTMLElement>(null);
  useLayoutEffect(() => {
    const own = box.current!;
    own.focus({ preventScroll: true });
    return () => { if (own.contains(document.activeElement)) onLeft(); };
  }, [onLeft]);
  return <section ref={box} className="mdf-panel-body mdf-proof" aria-label={label} tabIndex={-1} onKeyDown={(e) => { if (e.key === "Escape") { e.preventDefault(); onClose(); } }}>{children}</section>;
}

/** The strip before anything came: where the checks and the answers will stand. */
export function EmptyStrip({ lang, as }: { lang: WindowLang; as: FrameSize["strip"] }) {
  const holds: { icon: FrameIconName; title: WordKey; about: WordKey }[] = [
    { icon: "warn", title: "switch.check", about: "strip.emptyCheck" },
    { icon: "say", title: "switch.say", about: "strip.emptySay" },
  ];
  return (as === "row" ? holds.slice(0, 1) : holds).map((h) => <Hold key={h.title} icon={h.icon} name={word(h.title, lang)} about={word(h.about, lang)} />);
}

/** A place that waits, and what will stand in it. */
export const Hold = ({ icon, name, about }: { icon: FrameIconName; name: string; about: string }) => (
  <div className="mdf-hold">
    <span className="mdf-hold-title"><FrameIcon name={icon} />{name}</span>
    <span className="mdf-hold-about">{about}</span>
  </div>
);

type Opened = "adjust" | "file" | Tool | null;
const isTool = (action: string): action is Tool => TOOLS.includes(action);

/** What the bars get beside the frame's own props: which pop-up is open, and where each one opens from. */
interface Opens {
  opened: Opened;
  adjustFrom: RefObject<HTMLSpanElement | null>;
  fileFrom: RefObject<HTMLSpanElement | null>;
  toolsFrom: Record<Tool, RefObject<HTMLSpanElement | null>>;
}

/** "James · Harbor Foods": each part in its own direction, so a long one ends in "…" at its own end, also when Urdu and English
 *  stand in one name. */
function FileName({ name }: { name: string }) {
  return <span className="mdf-file-name">{name.split(" · ").map((part, n) => <span key={n} className="mdf-file-part">{n > 0 && <span className="mdf-file-dot">{" · "}</span>}<bdi>{part}</bdi></span>)}</span>;
}

/** Who the call is with: the button that opens the choice, or only the words where it cannot be changed. */
function FilePlace({ fixed, from, open, reason, onPress, children }: { fixed?: boolean; from: RefObject<HTMLSpanElement | null>; open: boolean; reason: string | null; onPress: () => void; children: ReactNode }) {
  const why = useId();
  if (fixed) return <span ref={from} className="mdf-file-place"><span className="mdf-file">{children}</span></span>;
  return (
    <span ref={from} className="mdf-file-place mdf-holder">
      <button type="button" className="mdf-file" aria-expanded={reason ? undefined : open} aria-disabled={reason ? true : undefined} aria-describedby={reason ? why : undefined} onClick={() => { if (!reason) onPress(); }}>{children}</button>
      {reason && <span className="mdf-tip mdf-tip--below" role="tooltip" id={why}>{reason}</span>}
    </span>
  );
}

/** In a narrow window: one word while all is well. A warning keeps its own words there too: from an eye alone nobody knows what is wrong. */
const shortSign = (privacy: PrivacyKind, lang: WindowLang) => word(privacy === "private" ? "side.private" : PRIVACY[privacy].sign, lang);

/** The privacy sign. A press explains it. `short` is what fits beside it; null: nothing. */
function PrivacySign({ lang, privacy, short }: { lang: WindowLang; privacy: PrivacyKind; short: string | null }) {
  const [open, setOpen] = useState(false);
  const place = useRef<HTMLSpanElement>(null);
  const about = useId();
  const { tone, sign, about: explains } = PRIVACY[privacy];
  const says = word(sign, lang);
  return (
    <span ref={place} className="mdf-sign-place">
      <button type="button" className="mdf-sign" data-tone={tone} aria-expanded={open} aria-controls={open ? about : undefined} aria-label={short === says ? undefined : short ? `${short}. ${says}` : says} onClick={() => setOpen(!open)}>
        <FrameIcon name={tone === "private" ? "lock" : "eye"} />{short && <span><Halves>{short}</Halves></span>}
      </button>
      {open && (
        <PopUp id={about} label={says} from={place} onClose={() => setOpen(false)} className="mdf-about">
          <strong>{says}</strong>
          <span>{word(explains, lang)}</span>
          <CheckPlace lang={lang} sign={privacy} />
        </PopUp>
      )}
    </span>
  );
}

/** The side view: who, how the call stands, and the way back to the big window. */
function SideTopBar({ lang, moment, keepsNothing, onlyYou, time, file, privacy, onAction, works, ownButtons, signs, foot, fileFixed, adjust, words, oneSign, opened, adjustFrom, fileFrom }: FrameViewProps & Opens & { words: boolean; oneSign?: true }) {
  const w = (key: WordKey) => word(key, lang);
  // The name and how the call stands come first. A warning keeps its words; "Private" gives them up, and so does a web page, which has more buttons.
  const signOnly = !words || (oneSign && (privacy === "private" ? Boolean(signs) : foot !== undefined));
  return (
    <header className="mdf-top">
      <h1 className="mdf-only-heard">{w("L.win")}</h1>
      <AssistantMark />
      <div className="mdf-side-words">
        <FilePlace fixed={fileFixed} from={fileFrom} open={opened === "file"} reason={notYet("file", { works, lang })} onPress={() => onAction("file")}><FileName name={file?.name ?? w("L.noFile")} /></FilePlace>
        <div className="mdf-state">
          <span className="mdf-dot" aria-hidden="true" />
          <span className="mdf-state-word" role="status">{w(stateWord(moment, keepsNothing))}</span>
          {moment !== "before" && <CallClock time={time} />}
        </div>
      </div>
      <PrivacySign lang={lang} privacy={privacy} short={signOnly ? null : shortSign(privacy, lang)} />
      {signs}
      {foot !== undefined && adjust && <span ref={adjustFrom}><IconButton icon="adjust" label={w("L.adjust")} expanded={opened === "adjust"} onPress={() => onAction("adjust")} /></span>}
      <div className="mdf-window-buttons">
        {foot === undefined && <IconButton icon="whole" label={w("side.whole")} onPress={() => onAction("whole_window")} />}
        {ownButtons && <IconButton icon="close" label={w(closeWord(moment, { keepsNothing, onlyYou }))} onPress={() => onAction("close")} />}
      </div>
    </header>
  );
}

function TopBar({ lang, moment, keepsNothing, onlyYou, time, file, app, privacy, layout, onLayout, onAction, works, ownButtons, signs, foot, fileFixed, adjust, stacked, tight, short, wide, panelButton, opened, adjustFrom, fileFrom }: FrameViewProps & Opens & { stacked: boolean; tight?: true; /** No room for a second way to close. */ short: boolean; /** Room for the app and the layouts too; narrower, the layouts are in Adjust. */ wide: boolean; panelButton: ReactNode }) {
  const inCall = moment === "live" || moment === "paused";
  const w = (key: WordKey) => word(key, lang);
  return (
    <header className="mdf-top">
      <h1 className="mdf-only-heard">{w("L.win")}</h1>
      <FilePlace fixed={fileFixed} from={fileFrom} open={opened === "file"} reason={notYet("file", { works, lang })} onPress={() => onAction("file")}>
        <span className="mdf-file-icon" aria-hidden="true"><FrameIcon name="folder" /></span>
        <span className="mdf-file-words">
          <FileName name={file?.name ?? w("L.noFile")} />
          {file?.about && <span className="mdf-file-about"><bdi>{file.about}</bdi></span>}
        </span>
        {!fileFixed && <FrameIcon name="down" />}
      </FilePlace>
      <span className="mdf-rule" aria-hidden="true" />
      <div className="mdf-state">
        <span className="mdf-dot" aria-hidden="true" />
        <span className="mdf-state-word" role="status">{w(stateWord(moment, keepsNothing))}</span>
        {moment !== "before" && <CallClock time={time} />}
        {wide && inCall && app && <bdi className="mdf-app">{app}</bdi>}
      </div>
      <span className="mdf-gap" />
      {wide && inCall && (
        <div className="mdf-layouts" role="group" aria-label={w("L.layout")}>
          {LAYOUTS.map((l) => (
            <span key={l.layout} className="mdf-holder">
              <button type="button" className="mdf-layout" aria-label={w(l.name)} aria-pressed={layout === l.layout} onClick={() => onLayout(l.layout)}><FrameIcon name={l.icon} turns /></button>
              <span className="mdf-tip mdf-tip--below" aria-hidden="true">{w(l.name)}</span>
            </span>
          ))}
        </div>
      )}
      {!stacked && (
        <span ref={adjustFrom}>
          <button type="button" className="mdf-adjust" aria-expanded={opened === "adjust"} onClick={() => onAction("adjust")}><FrameIcon name="adjust" /><span>{w("L.adjust")}</span></button>
        </span>
      )}
      {/* Without the bottom bar there is no More to open Adjust from. */}
      {stacked && foot !== undefined && adjust && <span ref={adjustFrom}><IconButton icon="adjust" label={w("L.adjust")} expanded={opened === "adjust"} onPress={() => onAction("adjust")} /></span>}
      <PrivacySign lang={lang} privacy={privacy} short={!stacked ? w(PRIVACY[privacy].sign) : tight ? null : shortSign(privacy, lang)} />
      {signs}
      {panelButton}
      {ownButtons && (
        <div className="mdf-window-buttons">
          {/* The small bar takes the window away, and says nothing of what goes with it. */}
          {!short && !endsWithWindow(moment, keepsNothing) && <IconButton icon="mini" turns label={w("L.mini")} onPress={() => onAction("small_bar")} />}
          {!stacked && <IconButton icon="max" label={w("window.bigger")} onPress={() => onAction("bigger")} />}
          <IconButton icon="close" label={w(closeWord(moment, { keepsNothing, onlyYou }))} onPress={() => onAction("close")} />
        </div>
      )}
    </header>
  );
}

function BottomBar({ lang, moment, keepsNothing, noRecording, toSend, them, talking, captionsOn, voicesOff, onAction, works, whyNot, popUps, busy, said, startReason, stacked, side, opened, adjustFrom, toolsFrom }: FrameViewProps & Opens & { stacked: boolean; side: boolean }) {
  const [more, setMore] = useState(false);
  const moreId = useId();
  const w = (key: WordKey, fill?: Record<string, string>) => word(key, lang, fill);
  const why = moment === "before" ? w("L.needCall") : null;
  const cannot = (action: FrameAction) => notYet(action, { works, lang, keepsNothing, whyNot });
  const noStart = startReason || cannot("start");
  const heard = <p className="mdf-said" role="status" data-bad={said?.bad || undefined}>{said && <><FrameIcon name={said.bad ? "warn" : "check"} /><span>{said.text}</span></>}</p>;
  /** A pause ends the captions, and going on brings them back by itself. */
  const noCaptions = moment === "paused" ? w(keepsNothing ? "readOnly.paused" : "window.pausedStrip") : null;
  const talks = moment === "live" ? talking : null;
  const press = (action: FrameAction) => () => { setMore(false); onAction(action); };
  const tools = useMemo(() => [
    { icon: "languages", name: "bar.2", action: "languages", needsCall: false },
    { icon: "captions", name: "bar.3", action: "captions", needsCall: true, on: captionsOn },
    { icon: "screen", name: "bar.5", action: "look_at_screen", needsCall: true },
    { icon: "mark", name: "bar.6", action: "mark", needsCall: true },
    { icon: "readBack", name: "bar.7", action: "read_back", needsCall: true, look: "main" },
  ] as const, [captionsOn]);
  const [languages, , , , readBack] = tools;
  const button = (t: (typeof tools)[number]) => {
    const reason = offHere(t.action, { lang, keepsNothing }) ?? (t.needsCall ? why : null) ?? cannot(t.action) ?? (t.action === "captions" ? noCaptions : null);
    const opens = isTool(t.action) && popUps?.[t.action] ? t.action : null;
    const one = <BarButton key={t.action} icon={t.icon} label={w(t.name)} onPress={press(t.action)} reason={reason} on={"on" in t ? t.on : undefined} look={"look" in t && !why && !cannot(t.action) && moment !== "paused" ? t.look : "plain"} busy={busy === t.action} expanded={opens && !reason && !stacked ? opened === opens : undefined} />;
    // In More it goes with the list; what it opens then belongs to More.
    return opens && !stacked ? <span key={t.action} ref={toolsFrom[opens]} className="mdf-holder">{one}</span> : one;
  };
  const voice = (side: "me" | "them") => {
    const [action, isOff] = [side === "me" ? "your_voice" : "their_voice", voicesOff?.[side]] as const;
    return <BarButton icon={side === "me" ? (isOff ? "micOff" : "mic") : isOff ? "speakerOff" : "speaker"} look="voice" label={side === "me" ? w("bar.0") : w("bar.1", { name: them || w("before.they") })} beside={isOff ? undefined : <Bars side={side} on={talks === side} />} on={voicesOff ? !isOff : undefined} reason={why ?? cannot(action)} busy={busy === action} onPress={press(action)} />;
  };
  if (moment === "after") {
    return (
      <footer className="mdf-bottom">
        {!noRecording && <BarButton icon="play" label={w("bar.12")} look="outlined" reason={cannot("open_recording")} onPress={press("open_recording")} />}
        <BarButton icon="check" label={w("bar.13")} look={cannot("done") ? "plain" : toSend ? "outlined" : "main"} reason={cannot("done")} onPress={press("done")} />
      </footer>
    );
  }
  const ends = moment === "before" ? <BarButton icon="start" label={w("bar.10")} look={noStart ? "plain" : keepsNothing ? "main" : "record"} reason={noStart} busy={busy === "start"} onPress={press("start")} /> : (
    <>
      {moment === "paused" ? <BarButton icon="play" label={w("bar.11")} look={cannot("resume") ? "plain" : "main"} reason={cannot("resume")} busy={busy === "resume"} onPress={press("resume")} /> : <BarButton icon="pause" label={w("bar.8")} reason={cannot("pause")} busy={busy === "pause"} onPress={press("pause")} />}
      <BarButton icon="stop" label={w(keepsNothing ? "readOnly.stop" : "bar.9")} look={cannot("stop") ? "plain" : keepsNothing ? "outlined" : "record"} reason={cannot("stop")} busy={busy === "stop"} onPress={press("stop")} />
    </>
  );
  if (side) {
    return (
      <footer className="mdf-bottom">
        {heard}
        {button(languages)}
        <span ref={adjustFrom} className="mdf-holder"><BarButton icon="adjust" label={w("L.adjust")} expanded={opened === "adjust"} onPress={press("adjust")} /></span>
        {button(readBack)}
        {ends}
      </footer>
    );
  }
  if (stacked) {
    return (
      <footer className="mdf-bottom">
        {heard}
        {ends}
        <span ref={adjustFrom} className="mdf-more-place">
          <BarButton icon="more" label={w("window.more")} expanded={more} onPress={() => setMore(!more)} />
          {more && (
            <PopUp id={moreId} label={w("window.more")} from={adjustFrom} onClose={() => setMore(false)} className="mdf-more">
              {voice("me")}
              {voice("them")}
              {tools.map(button)}
              <BarButton icon="adjust" label={w("L.adjust")} onPress={press("adjust")} />
            </PopUp>
          )}
        </span>
      </footer>
    );
  }
  return (
    <footer className="mdf-bottom">
      {heard}
      {voice("me")}
      {voice("them")}
      <span className="mdf-rule" aria-hidden="true" />
      {tools.map(button)}
      <span className="mdf-rule" aria-hidden="true" />
      {ends}
    </footer>
  );
}
