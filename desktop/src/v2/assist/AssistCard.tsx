// The Live Assist card (v1.9 L4): the question in small grey, the first line big and bold, up to three bullets, an
// optional "Say next" and the language line; the captions strip under it (Them / Me, last two lines); the in-call
// controls on its top bar. Rendered token by token from the card state (card.ts). The window is the core's: hidden from
// screen shares unless the person shows it with its toggle (in the bar), with its line at its foot and a dashed frame
// while hidden; [data-hit] marks what stays clickable. The app's words
// are in the window's language (D-264); the suggestions, the captions and the consent line (said to the other side,
// English in every language) are shown as they are.
import { useEffect, useLayoutEffect, useRef, useState, type PointerEvent, type ReactNode } from "react";
import { ScreenHelpMenuItem } from "./screenHelp/useScreenHelp";
import { ResizeHandles } from "../../components/ResizeHandles";
import { dragsFromHeader } from "../../lib/floatingDrag";
import type { ResizeEdge } from "../../lib/ipc";
import { isRtl, lineDir, t, tc, useLanguage } from "../../i18n";
import { Button, Icons, Progress, Segmented } from "../components";
import { edgeAttributes, useScrollEdges } from "../components/scrollEdges";
import { AnswerFeedback } from "../ask/AnswerFeedback";
import { CONSENT_LINE, THINKING_LEVELS, type AssistMode, type HintLevel, type SendKind, type Thinking, type YourNotes } from "./adapter";
import { PracticeArea, PracticeHold } from "./PracticeArea";
import { PhoneLine, PhoneMenuItem, type PhoneMenu } from "./phoneView";
import { boldParts, errorText, modeLabel, modeNote, offerQuestion, parseSuggestion, practiceHolds, sessionActiveWords, shown, thinkingWords, waitWords, type CardState, type ParsedSuggestion } from "./card";

export { CONSENT_LINE } from "./adapter";


/** A hint level's name, in the window's language. */
export function hintWords(level: HintLevel): string {
  switch (level) {
    case "keywords": return t("Keywords");
    case "outline": return t("Outline");
    case "full": return t("Full answer");
    case "natural": return t("Humanize answers");
  }
}
const NEXT_HINT: Record<HintLevel, HintLevel> = { keywords: "outline", outline: "full", full: "natural", natural: "keywords" };
/** A relay before 1.9.0-s has no natural style: the core sends it `full`, so the card shows and cycles without it. */
const NEXT_HINT_BEFORE: Record<HintLevel, HintLevel> = { keywords: "outline", outline: "full", full: "keywords", natural: "keywords" };

/**
 * The rewrites of the suggestion on the card (1.9.0-s): the first ones in the row, the rest behind "More rewrites" in
 * the same row (the bar's own More is its menu), so everything stays inside the card's clickable area. Professional is the relay's `formal`, Explain in Urdu its
 * `translate`.
 */
const REWRITES: readonly { kind: SendKind; words: () => string; controls?: true }[] = [
  { kind: "regenerate", words: () => t("Regenerate") },
  { kind: "shorter", words: () => t("Shorter") },
  { kind: "detailed", words: () => t("Detailed"), controls: true },
  { kind: "formal", words: () => t("Professional") },
  { kind: "humanize", words: () => t("Humanize"), controls: true },
  { kind: "translate", words: () => t("Explain in Urdu") },
];
const IN_ROW = 3;

/** The name of the language a suggestion's language line is in, in the window's language. */
function languageName(label: NonNullable<ParsedSuggestion["language"]>["label"]): string {
  switch (label) {
    case "Urdu": return t("Urdu");
    case "Roman Urdu": return t("Roman Urdu");
    case "Arabic": return t("Arabic");
  }
}

export type AssistCardActions = {
  onSend: (kind: SendKind) => void;
  onMode: (mode: AssistMode) => void;
  onHint: (level: HintLevel) => void;
  /** Less, Medium or More thinking, from the next answer on (1.9.0-s). */
  onThinking: (level: Thinking) => void;
  onMute: () => void;
  onHide: () => void;
  /** A press on the card's bar, where the window is dragged from (anywhere but its buttons): the core's drag. */
  onDragStart?: () => void;
  /** A press on one of the card's edges or corners: the core resizes its window while it is held. */
  onResize?: (edge: ResizeEdge) => void;
  /** More › Reset position: the card goes back to its own place and size. */
  onResetPlace?: () => void;
  onCopyConsent: () => void;
  /** The core's offer: Start (with the call's client_ref) or Not now. */
  onStartOffer: () => void;
  onDismissOffer: () => void;
  /** 409 session_active: end the running session and start this one; or keep it running (closing the card too). */
  onEndAndStart: () => void;
  onKeepRunning: () => void;
  /** A start the server holds back, before any session: stop it (as the menus' Stop Call Assistant and the pill's End). */
  onStopStart?: () => void;
  /** Practice (V23-08): Next question, and Practice again once it is done (its Close is the card's ×). */
  onPracticeNext?: () => void;
  onPracticeAgain?: () => void;
  /** A practice's mute or pause ends (its microphone hears again). */
  onUnmute?: () => void;
  /** "I can't hear the other person yet" › Fix it (V23-27): a Mac's System Audio Recording, Windows's sound output. */
  onFixAudio?: () => void;
  /** A Mac's Try again, once Fix it was pressed: the call's system side opened again. */
  onRetryAudio?: () => void;
  /** The card drew "Headphones stop that": never suggested again on this computer. */
  onHeadphonesShown?: () => void;
  /** The headphones line's OK. */
  onHeadphonesOk?: () => void;
  /** Card v2's Show on "New question": the answer waiting off the card takes it. */
  onShowWaiting?: () => void;
};

/** Your notes (V23-27), from the prep held on this computer: the opening or introduction, the stories, the questions to
 * ask. Words of the prep are shown as they are; the headings are the window's. Longer than the room the card leaves
 * them, they scroll inside their box, ending at a whole line as the answer does; the edge with more says so (the
 * shared scroll edges), and a box that scrolls takes the keyboard (Tab, then the arrow keys). */
function NotesView({ notes }: { notes: YourNotes }) {
  const first = notes.opening ?? notes.intro;
  const box = useRef<HTMLElement>(null);
  useLayoutEffect(() => {
    const el = box.current;
    if (!el) return;
    const fit = () => void fitWholeLines(el);
    fit();
    // As the answer's: on a resize of the box or of the card's scroll area (a resized card), on the next frame.
    let frame = 0;
    const later = () => {
      cancelAnimationFrame(frame);
      frame = requestAnimationFrame(fit);
    };
    const resized = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(later);
    resized?.observe(el);
    if (el.parentElement) resized?.observe(el.parentElement);
    return () => {
      cancelAnimationFrame(frame);
      resized?.disconnect();
    };
  });
  const edges = useScrollEdges(box);
  return (
    <section ref={box} className="el-assist__notes" aria-label={t("Your notes")} data-testid="assist-notes"
      tabIndex={edges.above || edges.below ? 0 : undefined} {...edgeAttributes(edges)}>
      {first && (
        <div>
          <h3 className="el-caption el-body-strong">{notes.opening ? t("Your opening") : t("Your introduction")}</h3>
          <p dir="auto">{first}</p>
        </div>
      )}
      {notes.stories.length > 0 && (
        <div>
          <h3 className="el-caption el-body-strong">{t("Your stories")}</h3>
          <ul>{notes.stories.map((story, i) => <li key={i} dir="auto"><strong>{story.title}</strong>{story.line ? <span className="el-secondary"> · {story.line}</span> : null}</li>)}</ul>
        </div>
      )}
      {notes.ask.length > 0 && (
        <div>
          <h3 className="el-caption el-body-strong">{t("Questions to ask")}</h3>
          <ul>{notes.ask.map((q, i) => <li key={i} dir="auto">{q}</li>)}</ul>
        </div>
      )}
    </section>
  );
}

/**
 * The card's measured lines under its bar (V23-27), one card or the other:
 * - "I can't hear the other person yet." with Fix it, while a call has recorded a while with nothing from them (not
 *   while paused). On a Mac (`canRetry`), once Fix it was pressed the same place says Try again (the call's system side
 *   opened again, no restart), then what came of it; on Windows, Fix it stays, saying to choose the call's speakers;
 * - while the connection is down, that it reconnects, with Your notes when the prep has them (they are on this
 *   computer, so they work offline); notes opened stay until hidden, the line keeping its place meanwhile, so its
 *   button never moves under the pointer;
 * - headphones, suggested once, until OK (saved as shown once drawn).
 * One live region stays mounted for all of them, so each line is announced as it comes.
 */
export function CallLines({ state, paused = false, onFix, onRetry, onHeadphonesShown, onHeadphonesOk }: {
  state: CardState;
  paused?: boolean;
  onFix?: () => void;
  onRetry?: () => void;
  onHeadphonesShown?: () => void;
  onHeadphonesOk?: () => void;
}) {
  const [notesOpen, setNotesOpen] = useState(false);
  const off = state.ended || state.practice;
  const silent = !off && state.otherSilent && !paused;
  const headphones = !off && state.headphones;
  const shownHeadphones = useRef(onHeadphonesShown);
  shownHeadphones.current = onHeadphonesShown;
  useEffect(() => {
    if (headphones) shownHeadphones.current?.();
  }, [headphones]);
  const notes = off ? null : state.notes;
  const reconnectLine = !off && (state.offline || (notesOpen && !!notes));
  const line = state.offline ? (notes ? t("Reconnecting. Your notes work offline.") : t("Reconnecting…")) : t("Connected again.");
  const silentLine = silentWords(state);
  // Mac: after Fix it, Try again (in Fix it's place); after a retry that couldn't be, no button. Windows: Fix it stays.
  const fixButton = state.canRetry && state.audioFix === "failed" ? null
    : state.canRetry && state.audioFix !== "none" ? onRetry && <Button size="sm" variant="quiet" onClick={onRetry}>{t("Try again")}</Button>
    : onFix && <Button size="sm" variant="quiet" onClick={onFix}>{t("Fix it")}</Button>;
  const headphonesLine = t("Your microphone hears the other person through your speakers. Headphones stop that.");
  return (
    <>
      <div className="el-visually-hidden" role="status" data-testid="assist-call-lines-said">
        {silent && <span>{silentLine}</span>}
        {reconnectLine && <span>{line}</span>}
        {headphones && <span>{headphonesLine}</span>}
      </div>
      {silent && (
        <div className="el-assist__note" data-testid="assist-other-silent">
          <span dir="auto">{silentLine}</span>
          {fixButton}
        </div>
      )}
      {reconnectLine && (
        <div className="el-assist__note" data-testid="assist-offline">
          <span dir="auto">{line}</span>
          {notes && (
            <Button size="sm" variant="quiet" aria-expanded={notesOpen} onClick={() => setNotesOpen((open) => !open)}>
              {notesOpen ? t("Hide your notes") : t("Your notes")}
            </Button>
          )}
        </div>
      )}
      {notes && notesOpen && <NotesView notes={notes} />}
      {headphones && (
        <div className="el-assist__note" data-testid="assist-headphones">
          <span dir="auto">{headphonesLine}</span>
          <Button size="sm" variant="quiet" onClick={onHeadphonesOk}>{t("OK")}</Button>
        </div>
      )}
    </>
  );
}

/** "I can't hear the other person yet", as far as Fix it got: a Mac's Try again and what came of it, Windows's speakers. */
function silentWords(state: CardState): string {
  if (!state.canRetry) {
    return state.audioFix === "none" ? t("I can't hear the other person yet.") : t("I can't hear the other person yet. Choose the speakers or headset your call plays through.");
  }
  switch (state.audioFix) {
    case "none": return t("I can't hear the other person yet.");
    case "opened": return t("I can't hear the other person yet. Once you've allowed it, press Try again.");
    case "retried": return t("Listening again. If they're still quiet, quit and reopen EchoLedger.");
    case "failed": return t("That didn't help. Quit and reopen EchoLedger to use the new setting.");
  }
}

/**
 * Lets the answer take the room the card gives it, and when it doesn't all fit there, ends the visible part at the
 * bottom of the last line that fits whole (the rest scrolls). Returns whether more is below.
 */
export function fitWholeLines(el: HTMLElement): boolean {
  el.style.maxBlockSize = "";
  if (el.scrollHeight <= el.clientHeight + 1) return false;
  const range = document.createRange();
  range.selectNodeContents(el);
  if (typeof range.getClientRects !== "function") return true;
  const top = el.getBoundingClientRect().top;
  // The gap kept above the hairline (data-below's padding), so no ink touches it.
  const gap = Number.parseFloat(getComputedStyle(el).paddingBlockEnd) || 0;
  const limit = top + el.clientHeight - gap;
  let cut = 0;
  for (const line of Array.from(range.getClientRects())) {
    if (line.height > 0 && line.bottom <= limit + 0.5 && line.bottom > cut) cut = line.bottom;
  }
  if (cut > top) el.style.maxBlockSize = `${Math.ceil(cut - top + gap)}px`;
  return true;
}

/** A primary press on the bar anywhere but its buttons tells the core a drag starts. */
function dragStart(e: PointerEvent, actions: AssistCardActions) {
  if (dragsFromHeader(e.target, e.button)) actions.onDragStart?.();
}

function Bold({ text }: { text: string }) {
  return <>{boldParts(text).map((p, i) => (p.bold ? <strong key={i}>{p.text}</strong> : <span key={i}>{p.text}</span>))}</>;
}

export function AssistCard({ state, hint, muted, paused = false, badge, offerBadge = false, shareLine, shareNote, frame = null, screenHelp, screenHelpMenu = null, phoneMenu = null, actions, reveal = 0, helpWaiting = false, names = false }: {
  state: CardState;
  hint: HintLevel;
  muted: boolean;
  /** Live Assist is paused (the core's settings): a practice's microphone is held as when muted. */
  paused?: boolean;
  /** Counts the times the person asked for the card (the pill's or the captions' Live Assist button): it opens up. */
  reveal?: number;
  /** Help me now was pressed before the relay was ready: it asks once connected, and another press waits for that. */
  helpWaiting?: boolean;
  /** The assistant's new name (`ca_names`): its Stop says "Stop Call Assistant", else "Stop Live Assist". */
  names?: boolean;
  /** The card's screen-share toggle, in its header. */
  badge?: ReactNode;
  /** Screen help's panel (screenHelp/ScreenHelpPanel), under the answer's actions. */
  screenHelp?: ReactNode;
  /** Screen help on or off in More (shown while screen help may be used). */
  screenHelpMenu?: { on: boolean; onToggle: () => void } | null;
  /** Show on my phone in More (V23-33: `ca_phone_view`, and a relay that takes it). */
  phoneMenu?: PhoneMenu | null;
  /** The offer before a session shows the toggle too (CA-A4, with ca_privacy_v2). */
  offerBadge?: boolean;
  /** The quiet line at its foot: what screen shares and recordings see of the card now. */
  shareLine?: ReactNode;
  /** Its frame: dashed while hidden from screen shares, solid while shown. */
  frame?: "hidden" | "shown" | null;
  /** CA-A5's tip before a whole-screen share on a Mac, or its line after one. */
  shareNote?: ReactNode;
  actions: AssistCardActions;
}) {
  const framed = frame ? ` el-share-frame el-share-frame--${frame}` : "";
  const lang = useLanguage();
  const rtlWindow = isRtl(lang);
  const [noteSeen, setNoteSeen] = useState(false);
  const [moreRewrites, setMoreRewrites] = useState(false);
  // An answer taller than the card scrolls. It then ends at its last whole line (fitWholeLines), never through the
  // middle of one, with a hairline under it as the sign that more is below.
  const body = useRef<HTMLDivElement>(null);
  const [below, setBelow] = useState(false);
  useLayoutEffect(() => {
    const el = body.current;
    if (!el) return;
    const fit = () => setBelow(fitWholeLines(el));
    fit();
    const resized = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(fit);
    resized?.observe(el);
    return () => resized?.disconnect();
  });
  /** Minimised to its bar: the person keeps the call in view and opens the card again when they want it. */
  const [minimised, setMinimised] = useState(false);
  useEffect(() => {
    if (reveal) setMinimised(false);
  }, [reveal]);
  /** More: Reset position, under the bar. */
  const [menuOpen, setMenuOpen] = useState(false);
  // A practice's answer to its question waits until the person has said theirs (V23-08): nothing of it shows before.
  const held = practiceHolds(state);
  const s = held ? null : shown(state);
  // The relay takes the answer controls of 1.9.0-s once it has told the thinking waits (its `ready.thinking`); before
  // that (an older relay) the card has no Thinking, Detailed, Humanize or natural style.
  const controls = state.thinking.waits !== null;
  const style: HintLevel = !controls && hint === "natural" ? "full" : hint;
  const nextStyle = (controls ? NEXT_HINT : NEXT_HINT_BEFORE)[style];
  const rewrites = REWRITES.filter((r) => controls || !r.controls);
  // One rewrite at a time: none while the card's suggestion is still being written.
  const writing = s?.status === "streaming";
  const parsed = s?.text ? parseSuggestion(s.text) : null;
  // In a practice the question is in its own area above: the hint never says it twice.
  const turnText = s?.turnId ? state.turns[s.turnId] : null;
  const question = turnText && turnText !== state.practiceQuestion?.text ? turnText : null;
  // A practice that asked every question shows Practice done alone.
  const done = state.practice && !!state.practiceDone;
  const captionsOnly = state.mode === "captions_only";
  const heardNothing = state.captions.length === 0 && Object.keys(state.turns).length === 0;
  const modes = state.allowedModes;
  const nextMode = modes.length > 1 && !captionsOnly ? modes[(modes.indexOf(state.mode as AssistMode) + 1) % modes.length] : null;
  // The consent line for a meeting the person says it in; never a warning about interviews (decision D9).
  const reminder = noteSeen || !state.meetingType || state.meetingType === "interview" ? null : "consent";
  const rtl = parsed?.language && parsed.language.label !== "Roman Urdu";
  // In a right-to-left window the consent line is still English: in the English face, left to right.
  const english = rtlWindow ? { lang: "en", dir: "ltr" as const } : {};
  const offer = state.offer ? offerQuestion(state.offer) : null;

  // Only with a start to make again: the card's own (its offer) or the one the core says was refused (`again`).
  const activeWords = state.sessionActive ? sessionActiveWords(state.sessionActive) : null;
  const note = state.modeChange ? modeNote(state.modeChange.mode, state.modeChange.reason) : null;
  // "Another session is running": its words and buttons in one banner, and × at its end when nothing is above it.
  const activeBanner = (close?: ReactNode) => state.sessionActive && state.pendingStart && (
    <div className="el-assist__note" role="alert" onPointerDown={close ? (e) => dragStart(e, actions) : undefined}>
      <span dir={lineDir(activeWords?.text ?? "")}>{activeWords?.text}</span>
      <Button size="sm" variant="primary" onClick={actions.onEndAndStart}>{activeWords?.action}</Button>
      <Button size="sm" variant="quiet" onClick={actions.onKeepRunning}>{t("Keep running")}</Button>
      {close}
    </div>
  );
  const sessionActive = activeBanner();
  // What the state keeps (codes, the core's own words) is worded here, at draw time, so it follows a language change.
  const errorLine = state.error ? errorText(state.error, undefined, state.practice) : "";
  const error = state.error && <p className="el-field__error" role="alert" dir={lineDir(errorLine)}>{errorLine}</p>;
  // Before a session: the core's offer for a prepared meeting's call (it never starts by itself); or, while the server
  // holds a start back (CA-A9), that it is starting, with nothing to help with or change yet. One way out each: while it
  // starts, Stop (it ends the start, the menus' word for it); else × only hides the card, in the bar when the bar says
  // something (the offer's privacy badge), else at the end of the first row: no empty band above it.
  if (!state.sessionId) {
    const startingOnly = state.starting && !offer && !sessionActive;
    if (!state.offer && !sessionActive && !state.error && !startingOnly) return null;
    const stop = startingOnly && actions.onStopStart
      ? <Button size="sm" variant="quiet" onClick={actions.onStopStart}>{names ? t("Stop Call Assistant") : t("Stop Live Assist")}</Button>
      : null;
    const hide = stop ? null : <Button size="sm" variant="quiet" icon={Icons.CloseIcon} aria-label={t("Hide the card")} onClick={actions.onHide} />;
    const withBar = startingOnly || (offerBadge && !!badge);
    const inRow = withBar ? null : hide;
    const lead = (content: ReactNode, close: ReactNode) => (
      <div className="el-assist__lead" onPointerDown={(e) => dragStart(e, actions)}>{content}{close}</div>
    );
    return (
      <section className={`el-assist el-assist--offer${framed}`} data-hit aria-label={t("Live Assist")} data-testid="assist-card">
        {withBar && (
          <div className="el-assist__bar" onPointerDown={(e) => dragStart(e, actions)}>
            <span className="el-assist__session">
              {startingOnly && <span className="el-assist__listening" role="status"><span className="el-assist__listening-dot" aria-hidden="true" />{t("Starting…")}</span>}
            </span>
            {offerBadge && badge}
            {stop}
            {hide}
          </div>
        )}
        {offer && (
          <div className="el-assist__offer">
            {lead(<p className="el-assist__first" dir={lineDir(offer)}>{offer}</p>, inRow)}
            <div className="el-assist__actions">
              <Button size="sm" variant="primary" onClick={actions.onStartOffer}>{t("Start")}</Button>
              <Button size="sm" variant="quiet" onClick={actions.onDismissOffer}>{t("Not now")}</Button>
            </div>
          </div>
        )}
        {offer ? sessionActive : activeBanner(inRow ?? undefined)}
        {!offer && !sessionActive && inRow ? lead(error, inRow) : error}
        {shareLine}
      </section>
    );
  }

  const mode = modeLabel(state.mode);
  const minutesLeft = state.budget.left != null ? Math.round(state.budget.left / 60) : 0;
  return (
    <section className={`el-assist${minimised ? " el-assist--minimised" : ""}${framed}`} data-hit aria-label={t("Live Assist")} data-testid="assist-card">
      <div className="el-assist__bar" onPointerDown={(e) => dragStart(e, actions)}>
        {badge}
        {/* Practice done: nothing left to tune; the bar keeps its end buttons where they were. */}
        {!done && <>
        <Button size="sm" variant="quiet" disabled={!nextMode}
          aria-label={nextMode ? t("Mode: :mode. Change to :next", { mode, next: modeLabel(nextMode) }) : t("Mode: :mode", { mode })}
          onClick={() => nextMode && actions.onMode(nextMode)}>{mode}</Button>
        <Button size="sm" variant="quiet" disabled={captionsOnly} aria-label={t("Hints: :level. Change to :next", { level: hintWords(style), next: hintWords(nextStyle) })}
          onClick={() => actions.onHint(nextStyle)}>{hintWords(style)}</Button>
        <Button size="sm" variant="quiet" aria-pressed={muted} disabled={captionsOnly} onClick={actions.onMute}>{muted ? t("Muted for 60 s") : t("Mute 60 s")}</Button>
        </>}
        {!done && state.budget.left != null && state.budget.total ? (
          <span className="el-assist__budget">
            <Progress label={t("Assist time left")} value={state.budget.left} max={state.budget.total} valueText={tc(":count minute of assist left this month|:count minutes of assist left this month", minutesLeft)} />
          </span>
        ) : <span className="el-assist__budget" />}
        {(actions.onResetPlace || screenHelpMenu || phoneMenu) && (
          <Button size="sm" variant="quiet" icon={Icons.MoreIcon} aria-label={t("More")} title={t("More")} aria-haspopup="menu" aria-expanded={menuOpen}
            onClick={() => setMenuOpen((open) => !open)} />
        )}
        <Button size="sm" variant="quiet" icon={minimised ? Icons.ChevronDownIcon : Icons.MinusIcon} aria-expanded={!minimised}
          aria-label={minimised ? t("Show the whole card") : t("Minimize the card")} title={minimised ? t("Show the whole card") : t("Minimize the card")}
          onClick={() => setMinimised((m) => !m)} />
        {/* A practice's × ends it (nothing brings its card back); a call's only hides the card. */}
        <Button size="sm" variant="quiet" icon={Icons.CloseIcon} aria-label={done ? t("Close") : state.practice ? t("End practice") : t("Hide the card")}
          title={done ? t("Close") : state.practice ? t("End practice") : undefined} onClick={actions.onHide} />
      </div>
      {menuOpen && (actions.onResetPlace || screenHelpMenu || phoneMenu) && (
        <div className="el-assist__menu" role="menu" aria-label={t("Live Assist")}>
          {screenHelpMenu && <ScreenHelpMenuItem on={screenHelpMenu.on} onToggle={() => { setMenuOpen(false); screenHelpMenu.onToggle(); }} />}
          {phoneMenu && <PhoneMenuItem menu={phoneMenu} className="el-button el-button--quiet el-button--sm" onPick={() => { setMenuOpen(false); phoneMenu.onToggle(); }} />}
          {actions.onResetPlace && <Button size="sm" variant="quiet" role="menuitem" onClick={() => { setMenuOpen(false); actions.onResetPlace?.(); }}>{t("Reset position")}</Button>}
        </div>
      )}
      {/* Minimised: its bar alone, and a question about a running session, which waits for an answer. */}
      {minimised ? sessionActive : <>
      {/* Below the bar it scrolls, the answer giving way first (to its question and one line), so a small card keeps its actions and
          Thinking in reach; the bar and the edges stay where they are. */}
      <div className="el-assist__scroll">
      {shareNote}
      {reminder && (
        <div className="el-assist__note" role="note">
          <span {...english}>{CONSENT_LINE}</span>
          <Button size="sm" variant="quiet" onClick={actions.onCopyConsent}>{t("Copy")}</Button>
          <Button size="sm" variant="quiet" onClick={() => setNoteSeen(true)}>{t("OK")}</Button>
        </div>
      )}
      {!state.ended && <PhoneLine phone={state.phone} />}
      {note && <p className="el-assist__mode el-caption" role="status">{note}</p>}
      <CallLines key={state.sessionId ?? ""} state={state} paused={paused} onFix={actions.onFixAudio} onRetry={actions.onRetryAudio} onHeadphonesShown={actions.onHeadphonesShown} onHeadphonesOk={actions.onHeadphonesOk} />
      {sessionActive}
      <PracticeArea state={state} actions={{ onNext: () => actions.onPracticeNext?.(), onAgain: () => actions.onPracticeAgain?.(), onClose: actions.onHide }} />

      {!done && <div className="el-assist__body" ref={body} data-below={below || undefined} tabIndex={below ? 0 : undefined}>
      {/* What is said is read out as it comes; the feedback row after it is not part of that. */}
      <div className="el-assist__said" aria-live="polite" aria-busy={s?.status === "streaming"}>
        {question && <p className="el-assist__question el-caption" dir="auto" title={question}>{question}</p>}
        {captionsOnly ? null : parsed && parsed.first ? (
          <>
            <p className="el-assist__first" dir="auto"><Bold text={parsed.first} /></p>
            {parsed.bullets.length > 0 && (
              // In a right-to-left window the list takes its bullets' direction, so an English list keeps its markers inside.
              <ul className="el-assist__bullets" dir={rtlWindow ? "auto" : undefined}>{parsed.bullets.map((b, i) => <li key={i} dir="auto"><Bold text={b} /></li>)}</ul>
            )}
            {parsed.sayNext && (
              <p className="el-assist__next" dir="auto"><span className="el-caption">{t("Say next")}</span> {rtlWindow ? <bdi>{parsed.sayNext}</bdi> : parsed.sayNext}</p>
            )}
            {parsed.language && (
              <p className="el-assist__language" lang={parsed.language.label === "Arabic" ? "ar" : parsed.language.label === "Urdu" ? "ur" : "en"} dir={rtl ? "rtl" : "ltr"}>
                <span className="el-caption" {...(rtlWindow ? { lang, dir: "rtl" as const } : { dir: "ltr" as const })}>{languageName(parsed.language.label)}</span> {parsed.language.text}
              </p>
            )}
          </>
        ) : s?.status === "streaming" ? (
          <p className="el-caption">{t("Writing a suggestion")}</p>
        ) : held ? (
          <PracticeHold starting={state.starting} muted={muted || paused} onUnmute={actions.onUnmute} />
        ) : state.skipped ? (
          <p className="el-caption">{t("No reply needed")}</p>
        ) : !state.error && !state.ended ? (
          <>
            {/* Nothing heard yet: it says it listens, never a blank card; before the relay is ready, that it connects. */}
            {(heardNothing || state.starting) && <p className="el-assist__listening" role="status"><span className="el-assist__listening-dot" aria-hidden="true" />{state.starting ? t("Starting…") : t("Listening…")}</p>}
            <p className="el-caption" role={helpWaiting ? "status" : undefined}>
              {state.connected ? t("Suggestions appear here when they ask you something.") : helpWaiting ? t("Will ask once connected") : t("Connecting to Live Assist…")}
            </p>
          </>
        ) : null}
        {error}
      </div>
      {/* Once written: Helpful, Not helpful, Report (a tap on its reason). At the answer's end, so it scrolls with it
          and the card's least size stays as measured; outside the live region, so it is never read out with the answer. */}
      {!captionsOnly && parsed?.first && s?.status === "done" && (
        <AnswerFeedback key={s.id} compact surface={state.practice ? "practice" : "live_assist"} answer={s.text} />
      )}
      </div>}

      {/* After the call nothing here asks the relay: only what stays (screen help's list) is under the answer. */}
      {!captionsOnly && !state.ended && !done && (
        <div className="el-assist__actions">
          <Button size="sm" variant="primary" disabled={helpWaiting || held} onClick={() => actions.onSend("help_now")}>{t("Help me now")}</Button>
          {(controls && !moreRewrites ? rewrites.slice(0, IN_ROW) : rewrites).map((r) => (
            <Button key={r.kind} size="sm" disabled={!s || writing} onClick={() => actions.onSend(r.kind)}>{r.words()}</Button>
          ))}
          {controls && (
            <Button size="sm" variant="quiet" aria-expanded={moreRewrites} onClick={() => setMoreRewrites(!moreRewrites)}>
              {moreRewrites ? t("Fewer rewrites") : t("More rewrites")}
            </Button>
          )}
        </div>
      )}
      {!captionsOnly && !done && state.thinking.waits && (
        <div className="el-assist__thinking">
          <span className="el-caption" aria-hidden>{t("Thinking")}</span>
          <Segmented label={t("Thinking")} value={state.thinking.level} onChange={actions.onThinking}
            options={THINKING_LEVELS.map((level) => ({ value: level, label: `${thinkingWords(level)} ${waitWords(state.thinking.waits![level])}` }))} />
        </div>
      )}

      {screenHelp}
      {state.captions.length > 0 && !done && (
        <ol className="el-assist__captions" aria-label={t("Captions")}>
          {state.captions.map((c) => (
            <li key={c.turnId} className={c.final ? undefined : "el-assist__partial"}>
              <span className="el-assist__who">{c.channel === "other" ? t("Them") : t("Me")}</span> <span dir="auto">{c.text}</span>
            </li>
          ))}
        </ol>
      )}
      </div>
      {shareLine}
      {/* Its edges and corners resize the window (the core follows the pointer). */}
      {actions.onResize && <ResizeHandles onResize={actions.onResize} />}
      </>}
    </section>
  );
}
