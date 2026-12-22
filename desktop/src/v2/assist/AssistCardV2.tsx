// The Call Assistant's card v2 (PLAN_CALL_ASSISTANT CA-A2, wireframe 7.3), behind `ca_card_v2`: fewer buttons, Natural
// first. The header says the session (● 5:55 · its name), the window's privacy, ⋯, minimise and hide. The body is the
// question in one small grey line and the answer in large text, its key words (⟦ ⟧ from the relay) tinted, never
// bracketed. Under it the chips the relay takes (Shorter · More detail · Go deeper) and, on the right, Help me now.
// Everything else is in ⋯, which the keyboard reaches and Esc closes before the card.
// Nothing is cut with "…": the card grows to its window, then scrolls. Older answers fold under "Earlier answers (n)";
// the transcript is hidden until ⋯ › Show transcript. Tab order: header → answer → chips → Help me now.
import { ONE_LINE } from "./screenHelp/screenHelp";
import { menuWords } from "./screenHelp/useScreenHelp";
import { useEffect, useLayoutEffect, useRef, useState, type KeyboardEvent, type PointerEvent, type ReactNode } from "react";
import { ResizeHandles } from "../../components/ResizeHandles";
import { dragsFromHeader } from "../../lib/floatingDrag";
import { formatTimer, sourceLabel } from "../../lib/controls";
import { isRtl, lineDir, t, tc, useLanguage } from "../../i18n";
import { Button, Icons } from "../components";
import { AnswerFeedback } from "../ask/AnswerFeedback";
import type { HintLevel, SendKind } from "./adapter";
import type { AssistCardActions } from "./AssistCard";
import { fitWholeLines } from "./AssistCard";
import { PracticeArea, PracticeHold } from "./PracticeArea";
import { errorText, modeNote, offerQuestion, planLineWords, practiceHolds, sessionActiveWords, shown, type CardState, type Suggestion, type TierPlans } from "./card";

/** The marks a key word comes in (⟦ ⟧, CA-A3) or, from an older relay, bold (`**`). */
const KEY = /(⟦[^⟦⟧]+⟧|\*\*[^*]+\*\*)/;

/** A line's parts (pure): its key words marked, every bracket and bold mark gone (one still streaming in too). */
export function keyParts(line: string): { text: string; key: boolean }[] {
  return line.split(KEY).filter(Boolean).map((part) => {
    const key = (part.startsWith("⟦") && part.endsWith("⟧")) || (part.startsWith("**") && part.endsWith("**") && part.length > 4);
    const text = key ? part.replace(/^(⟦|\*\*)/, "").replace(/(⟧|\*\*)$/, "") : part.replace(/[⟦⟧]/g, "").replace(/\*\*/g, "");
    return { text, key };
  });
}

/** The answer as Copy answer puts it on the clipboard (pure): its words, without the key words' marks. */
export function plainAnswer(text: string): string {
  return text.replace(/[⟦⟧]/g, "").replace(/\*\*/g, "").split("\n").map((l) => l.trim()).filter(Boolean).join("\n");
}

type Line = { kind: "said" | "bullet" | "next" | "language"; text: string; label?: string };

/** An answer's lines (pure): what to say (every line, none dropped), bullets, "Say next" and the language line. */
export function answerLines(text: string): Line[] {
  return text.split("\n").map((l) => l.trim()).filter(Boolean).map((line): Line => {
    const language = /^(Urdu|Roman Urdu|Arabic):\s*(.*)$/.exec(line);
    if (language) return { kind: "language", label: language[1], text: language[2] };
    if (/^say next:/i.test(line)) return { kind: "next", text: line.replace(/^say next:\s*/i, "") };
    if (/^[-•*]\s+/.test(line)) return { kind: "bullet", text: line.replace(/^[-•*]\s+/, "") };
    return { kind: "said", text: line };
  });
}

/** ⋯'s information line about the model, as the plan's choice names it (Light, Standard, Best); another model by its
 * own name. None until the relay says which. */
export function modelLine(model: string | null): string | null {
  if (!model) return null;
  const m = model.toLowerCase();
  if (m.includes("haiku") || m.includes("gpt-oss")) return t("Model: Light");
  if (m.includes("sonnet")) return t("Model: Standard");
  if (m.includes("opus")) return t("Model: Best");
  return t("Model: :name", { name: model });
}

/** Card v2's three styles, as the relay names them: Professional is the full answer. */
const STYLES: readonly { level: HintLevel; words: () => string }[] = [
  { level: "natural", words: () => t("Natural") },
  { level: "keywords", words: () => t("Key words only") },
  { level: "full", words: () => t("Professional") },
];
/** A style kept from the card before v2 (Outline), shown ticked until another is chosen. */
const OLDER_STYLE: Partial<Record<HintLevel, () => string>> = { outline: () => t("Outline") };

/** Which of the three chips the relay takes (pure): the ones its `ready.rewrites` lists; from an older relay, Shorter,
 * and More detail with the answer controls (1.9.0-s). Go deeper when listed, and on a plan without it (Free, which a
 * 1.10.1 relay leaves out of its rewrites) when the relay says the plan's limits (V23-21): its press is the same
 * `deeper` rewrite, and the relay answers with the plan's line, starting nothing (as on the phone). Never in a practice
 * whose relay leaves it out. */
export function chipsShown(rewrites: readonly string[] | null, controls: boolean, features: readonly string[] | null = null, practice = false): { shorter: boolean; detailed: boolean; deeper: boolean } {
  if (rewrites) {
    const free = !practice && !!features?.includes("plan_limits");
    return { shorter: rewrites.includes("shorter"), detailed: rewrites.includes("detailed"), deeper: rewrites.includes("deeper") || free };
  }
  return { shorter: true, detailed: controls, deeper: false };
}

/** The session's time, ticking a second at a time on its own (the rest of the card draws only when it changes). */
function Elapsed({ startedAt, ended }: { startedAt: number; ended: boolean }) {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    if (ended) return;
    const timer = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(timer);
  }, [ended]);
  return <><span className="el-assist__time">{formatTimer(Math.max(0, now - startedAt))}</span><span aria-hidden="true"> · </span></>;
}

const EXPLAIN: readonly { kind: SendKind; words: () => string }[] = [
  { kind: "translate", words: () => t("Urdu") },
  { kind: "translate_roman_urdu", words: () => t("Roman Urdu") },
  { kind: "translate_arabic", words: () => t("Arabic") },
];

/** A line's language as its letters say (pure): Urdu or Arabic letters keep the window's; Latin ones are English. */
export function scriptLang(text: string): "en" | undefined {
  return /[\u0600-\u06FF]/.test(text) ? undefined : "en";
}

/** Earlier answers by the question they answered, newest first (pure): a question asked again keeps its answers together. */
export function groupByTurn(answers: readonly Suggestion[]): { key: string; turnId: string | null; answers: Suggestion[] }[] {
  const groups: { key: string; turnId: string | null; answers: Suggestion[] }[] = [];
  for (const answer of answers) {
    const same = answer.turnId ? groups.find((g) => g.turnId === answer.turnId) : undefined;
    if (same) same.answers.push(answer);
    else groups.push({ key: answer.turnId ?? answer.id, turnId: answer.turnId, answers: [answer] });
  }
  return groups;
}

function Keyed({ text }: { text: string }) {
  return <>{keyParts(text).map((p, i) => (p.key ? <mark key={i} className="el-assist__key">{p.text}</mark> : <span key={i}>{p.text}</span>))}</>;
}

/** One answer's words, large: every line whole. */
function Answer({ text, rtlWindow }: { text: string; rtlWindow: boolean }) {
  const lines = answerLines(text);
  const bullets = lines.filter((l) => l.kind === "bullet");
  return (
    <>
      {/* The answer's own language: Latin letters read in the English face and line, whatever the window speaks. */}
      {lines.filter((l) => l.kind === "said").map((l, i) => <p key={i} className="el-assist__answer" dir="auto" lang={scriptLang(l.text)}><Keyed text={l.text} /></p>)}
      {bullets.length > 0 && (
        <ul className="el-assist__bullets" dir={rtlWindow ? "auto" : undefined}>{bullets.map((b, i) => <li key={i} dir="auto"><Keyed text={b.text} /></li>)}</ul>
      )}
      {lines.filter((l) => l.kind === "next").map((l, i) => (
        <p key={`n${i}`} className="el-assist__next" dir="auto"><span className="el-caption">{t("Say next")}</span> <bdi><Keyed text={l.text} /></bdi></p>
      ))}
      {lines.filter((l) => l.kind === "language").map((l, i) => (
        <p key={`l${i}`} className="el-assist__language" lang={l.label === "Arabic" ? "ar" : l.label === "Urdu" ? "ur" : "en"} dir={l.label === "Roman Urdu" ? "ltr" : "rtl"}>{plainAnswer(l.text)}</p>
      ))}
    </>
  );
}

/**
 * The plan's line by the chips (7.8): its words, See plans, and Keep fast answers when it offers them. It says while the
 * pointer or focus is in it (`onHold`), so its time waits; Keep fast answers, or the line going with focus in it, puts
 * focus `back` on the chips, never on the page. The card's status box reads it out, never the line itself.
 */
function PlanLineBox({ words, onPlans, onKeepFast, onHold, back }: {
  words: { text: string; keepFast: boolean };
  onPlans?: () => void;
  onKeepFast?: () => void;
  onHold?: (held: boolean) => void;
  back: () => void;
}) {
  const el = useRef<HTMLParagraphElement>(null);
  const inside = useRef({ pointer: false, focus: false, said: false });
  const latest = useRef({ onHold, back });
  useLayoutEffect(() => {
    latest.current = { onHold, back };
  });
  const tell = (next: { pointer?: boolean; focus?: boolean }) => {
    const now = Object.assign(inside.current, next);
    const held = now.pointer || now.focus;
    if (held === now.said) return;
    now.said = held;
    latest.current.onHold?.(held);
  };
  // Going: React runs this before the line leaves the page, so focus in it is still there to move.
  useLayoutEffect(() => () => {
    const line = el.current;
    if (line && line.contains(document.activeElement)) latest.current.back();
    if (inside.current.said) {
      inside.current.said = false;
      latest.current.onHold?.(false);
    }
  }, []);
  return (
    <p ref={el} className="el-assist__plan el-caption" data-testid="assist-plan-line"
      onPointerEnter={() => tell({ pointer: true })} onPointerLeave={() => tell({ pointer: false })}
      onFocus={() => tell({ focus: true })}
      onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node | null)) tell({ focus: false }); }}>
      <span dir={lineDir(words.text)}>{words.text}</span>
      <span className="el-assist__plan-actions">
        {onPlans && <Button size="sm" variant="quiet" onClick={onPlans}>{t("See plans")}</Button>}
        {words.keepFast && onKeepFast && (
          <Button size="sm" variant="quiet" onClick={() => { onKeepFast(); back(); }}>{t("Keep fast answers")}</Button>
        )}
      </span>
    </p>
  );
}

function dragStart(e: PointerEvent, actions: AssistCardActions) {
  if (dragsFromHeader(e.target, e.button)) actions.onDragStart?.();
}

export type AssistCardV2Actions = AssistCardActions & {
  /** ⋯ › Copy answer: the answer's words, without its marks. */
  onCopy: (text: string) => void;
  /** The plan's line: See plans (Plan & usage in the main window), and Keep fast answers, which puts it away. */
  onPlans?: () => void;
  onKeepFast?: () => void;
  /** The pointer or focus came into the plan's line (true) or left it, or the line went (false): its time waits meanwhile. */
  onPlanLineHold?: (held: boolean) => void;
  /** The card's Esc before the window's: closes ⋯ first (true when it did). The window asks it before hiding the card. */
  registerEscape?: (first: (() => boolean) | null) => void;
};

export function AssistCardV2({ state, hint, muted, paused = false, badge, offerBadge = false, shareLine, shareNote, frame = null, screenHelp, screenHelpMenu = null, actions, reveal = 0, helpWaiting = false, name, names = false, tierPlans = {} }: {
  state: CardState;
  hint: HintLevel;
  muted: boolean;
  /** Live Assist is paused (the core's settings): a practice's microphone is held as when muted. */
  paused?: boolean;
  /** The window's privacy in screen shares: its toggle (ca_privacy_v2), else its badge. */
  badge?: ReactNode;
  /** The offer before a session shows the toggle too (CA-A4). */
  offerBadge?: boolean;
  /** The quiet line at its foot: what screen shares and recordings see of the card now. */
  shareLine?: ReactNode;
  /** Its frame: dashed while hidden from screen shares, solid while shown. */
  frame?: "hidden" | "shown" | null;
  /** CA-A5's tip before a whole-screen share on a Mac, or its line after one. */
  shareNote?: ReactNode;
  actions: AssistCardV2Actions;
  reveal?: number;
  helpWaiting?: boolean;
  /** The feature's name as the window says it (`ca_names`: Call Assistant; before it, Live Assist). */
  name?: string;
  /** The assistant's new name (`ca_names`): its Stop says "Stop Call Assistant", else "Stop Live Assist". */
  names?: boolean;
  /** Screen help's panel (screenHelp/ScreenHelpPanel): its row under the chips. */
  screenHelp?: ReactNode;
  /** Screen help on or off for this call, in the menu (shown while screen help may be used). */
  screenHelpMenu?: { on: boolean; onToggle: () => void } | null;
  /** The plan each Go deeper tier comes with, for the plan's line ("…, which comes with Pro."). */
  tierPlans?: TierPlans;
}) {
  const framed = frame ? ` el-share-frame el-share-frame--${frame}` : "";
  const lang = useLanguage();
  const rtlWindow = isRtl(lang);
  const [minimised, setMinimised] = useState(false);
  useEffect(() => {
    if (reveal) setMinimised(false);
  }, [reveal]);
  const [menu, setMenu] = useState<"main" | "style" | "explain" | null>(null);
  const [transcript, setTranscript] = useState(false);
  const [earlier, setEarlier] = useState(false);
  const featureName = name ?? t("Live Assist");
  // ⋯: the first item takes the keyboard when it opens; Esc, a press outside it or a pick closes it, and the keyboard
  // goes back to ⋯; the arrow keys move between its items.
  const moreButton = useRef<HTMLButtonElement>(null);
  const menuEl = useRef<HTMLDivElement>(null);
  const wasOpen = useRef(false);
  useEffect(() => {
    if (menu) {
      menuEl.current?.querySelector<HTMLElement>("[role^=menuitem]:not([disabled])")?.focus();
      wasOpen.current = true;
    } else if (wasOpen.current) {
      wasOpen.current = false;
      moreButton.current?.focus();
    }
  }, [menu]);
  useEffect(() => {
    if (!menu) return;
    const outside = (e: globalThis.PointerEvent) => {
      const target = e.target as Node | null;
      if (!menuEl.current?.contains(target) && !moreButton.current?.contains(target)) setMenu(null);
    };
    window.addEventListener("pointerdown", outside, true);
    return () => window.removeEventListener("pointerdown", outside, true);
  }, [menu]);
  const menuOpen = useRef(false);
  menuOpen.current = menu !== null;
  useEffect(() => {
    actions.registerEscape?.(() => {
      if (!menuOpen.current) return false;
      setMenu(null);
      return true;
    });
    return () => actions.registerEscape?.(null);
  }, [actions.registerEscape]);
  const arrows = (e: KeyboardEvent<HTMLDivElement>) => {
    if (e.key !== "ArrowDown" && e.key !== "ArrowUp" && e.key !== "Home" && e.key !== "End") return;
    const items = [...(menuEl.current?.querySelectorAll<HTMLElement>("[role^=menuitem]:not([disabled])") ?? [])];
    if (!items.length) return;
    e.preventDefault();
    const at = items.indexOf(document.activeElement as HTMLElement);
    const next = e.key === "Home" ? 0 : e.key === "End" ? items.length - 1
      : e.key === "ArrowDown" ? (at + 1) % items.length : (at - 1 + items.length) % items.length;
    items[next].focus();
  };
  // The answer takes the room the card gives it, and scrolls past that, ending at a whole line (never "…").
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
  // Screen help's panel is open under the chips (it renders nothing while off): the plan's line then goes under the
  // chips, taking the panel's room, else just above them, taking the answer's. Either way the chips never move under
  // the pointer when it comes or goes.
  const cardEl = useRef<HTMLElement>(null);
  const chipsRow = useRef<HTMLDivElement>(null);
  const deeperChip = useRef<HTMLButtonElement>(null);
  const [panelOpen, setPanelOpen] = useState(false);
  useLayoutEffect(() => {
    const open = [...(cardEl.current?.children ?? [])].some((child) => child.classList.contains("el-sh"));
    setPanelOpen((was) => (was === open ? was : open));
  });

  // A practice's answer to its question waits until the person has said theirs (V23-08): nothing of it shows before.
  const held = practiceHolds(state);
  const s = held ? null : shown(state);
  const controls = state.thinking.waits !== null;
  const writing = s?.status === "streaming";
  // In a practice the question is in its own area above: the hint never says it twice.
  const turnText = s?.turnId ? state.turns[s.turnId] : null;
  const question = turnText && turnText !== state.practiceQuestion?.text ? turnText : null;
  // A practice that asked every question shows Practice done alone.
  const done = state.practice && !!state.practiceDone;
  const captionsOnly = state.mode === "captions_only";
  const older: Suggestion[] = state.suggestions
    .filter((x) => x.id !== state.shownId && x.text && x.status === "done" && !(held && x.turnId && x.turnId === state.practiceQuestion?.turnId))
    .reverse();
  const note = state.modeChange ? modeNote(state.modeChange.mode, state.modeChange.reason) : null;
  const errorLine = state.error ? errorText(state.error, undefined, state.practice) : "";
  const error = state.error && <p className="el-field__error" role="alert" dir={lineDir(errorLine)}>{errorLine}</p>;
  const activeWords = state.sessionActive ? sessionActiveWords(state.sessionActive) : null;
  const sessionActive = state.sessionActive && state.pendingStart && (
    <div className="el-assist__note" role="alert">
      <span dir={lineDir(activeWords?.text ?? "")}>{activeWords?.text}</span>
      <Button size="sm" variant="primary" onClick={actions.onEndAndStart}>{activeWords?.action}</Button>
      <Button size="sm" variant="quiet" onClick={actions.onKeepRunning}>{t("Keep running")}</Button>
    </div>
  );

  // Before a session: the core's offer for a prepared meeting's call, as on the card before; or, while the server holds
  // a start back (CA-A9), that it is starting. Nothing to help with or to change yet: no Help me now, no modes; Stop
  // ends the start (the menus' word for it), × only hides the card.
  if (!state.sessionId) {
    const offer = state.offer ? offerQuestion(state.offer) : null;
    const startingOnly = state.starting && !offer && !sessionActive;
    if (!offer && !sessionActive && !state.error && !startingOnly) return null;
    return (
      <section className={`el-assist el-assist--offer el-assist--v2${framed}`} data-hit aria-label={featureName} data-testid="assist-card">
        <div className="el-assist__bar" onPointerDown={(e) => dragStart(e, actions)}>
          <span className="el-assist__session">
            {startingOnly && <span className="el-assist__listening" role="status"><span className="el-assist__listening-dot" aria-hidden="true" />{t("Starting…")}</span>}
          </span>
          {offerBadge && badge}
          {startingOnly && actions.onStopStart && <Button size="sm" variant="quiet" onClick={actions.onStopStart}>{names ? t("Stop Call Assistant") : t("Stop Live Assist")}</Button>}
          <Button size="sm" variant="quiet" icon={Icons.CloseIcon} aria-label={t("Hide the card")} onClick={actions.onHide} />
        </div>
        {offer && (
          <div className="el-assist__offer">
            <p className="el-assist__answer" dir={lineDir(offer)}>{offer}</p>
            <div className="el-assist__actions">
              <Button size="sm" variant="primary" onClick={actions.onStartOffer}>{t("Start")}</Button>
              <Button size="sm" variant="quiet" onClick={actions.onDismissOffer}>{t("Not now")}</Button>
            </div>
          </div>
        )}
        {sessionActive}
        {error}
        {shareLine}
      </section>
    );
  }

  const sessionName = state.title ?? (state.sourceApp && state.sourceApp !== "other" ? sourceLabel(state.sourceApp) : t("This call"));
  const pick = (run: () => void) => () => {
    setMenu(null);
    run();
  };
  const model = modelLine(state.model);
  const minutesLeft = state.budget.left != null ? Math.round(state.budget.left / 60) : null;
  const hasAnswer = !!s?.text && !writing;
  const chips = chipsShown(state.rewrites, controls, state.features, state.practice);
  // The plan stopped a Go deeper: one quiet line by the chips (never in the answer, never a warning), read out as it
  // comes from the card's status box; the answer and the chips stay as they were.
  const planWords = state.planLine && !captionsOnly && !state.ended && !done ? planLineWords(state.planLine, tierPlans) : null;
  const backToChips = () => {
    const row = chipsRow.current;
    const to = [deeperChip.current, ...(row ? Array.from(row.querySelectorAll("button")) : [])].find((b) => b && b.isConnected && !b.disabled);
    to?.focus();
  };
  const planLine = planWords && (
    <PlanLineBox words={planWords} onPlans={actions.onPlans} onKeepFast={actions.onKeepFast} onHold={actions.onPlanLineHold} back={backToChips} />
  );
  const asked = Object.keys(state.turns).length > 0;
  const styles = OLDER_STYLE[hint] ? [...STYLES, { level: hint, words: OLDER_STYLE[hint]! }] : STYLES;
  const send = (kind: SendKind) => actions.onSend(kind);

  return (
    <section ref={cardEl} className={`el-assist el-assist--v2${minimised ? " el-assist--minimised" : ""}${framed}`} data-hit aria-label={featureName} data-testid="assist-card">
      <div className="el-assist__bar" onPointerDown={(e) => dragStart(e, actions)}>
        {/* ● 5:55 · the session's name: what this card is about, never a button. */}
        <span className="el-assist__session" data-testid="assist-session">
          <span className={`el-assist__live${state.ended ? " el-assist__live--off" : ""}`} aria-hidden="true" />
          {state.startedAt && <Elapsed startedAt={state.startedAt} ended={state.ended} />}
          <span className="el-assist__title" dir="auto">{sessionName}</span>
        </span>
        {/* The window's privacy in screen shares. */}
        <span className="el-assist__privacy">{badge}</span>
        <Button ref={moreButton} size="sm" variant="quiet" icon={Icons.MoreIcon} aria-label={t("More")} title={t("More")} aria-haspopup="menu" aria-expanded={menu !== null}
          onClick={() => setMenu((open) => (open ? null : "main"))} />
        <Button size="sm" variant="quiet" icon={minimised ? Icons.ChevronDownIcon : Icons.MinusIcon} aria-expanded={!minimised}
          aria-label={minimised ? t("Show the whole card") : t("Minimize the card")} title={minimised ? t("Show the whole card") : t("Minimize the card")}
          onClick={() => setMinimised((m) => !m)} />
        <Button size="sm" variant="quiet" icon={Icons.CloseIcon} aria-label={state.practice ? t("End practice") : t("Hide the card")}
          title={state.practice ? t("End practice") : undefined} onClick={actions.onHide} />
      </div>
      {menu && (
        <div ref={menuEl} className="el-assist__menu el-assist__menu--v2" role="menu" aria-label={t("More")} onKeyDown={arrows}>
          {menu === "main" ? (
            <>
              <button type="button" role="menuitem" className="el-assist__item" disabled={!hasAnswer || captionsOnly} onClick={pick(() => send("regenerate"))}>{t("New answer")}</button>
              <button type="button" role="menuitem" className="el-assist__item" aria-haspopup="menu" disabled={captionsOnly} onClick={() => setMenu("style")}>
                {t("Style")}<span className="el-assist__more" aria-hidden="true"> ›</span>
              </button>
              <button type="button" role="menuitem" className="el-assist__item" aria-haspopup="menu" disabled={!asked || captionsOnly || held} onClick={() => setMenu("explain")}>
                {t("Explain the question in")}<span className="el-assist__more" aria-hidden="true"> ›</span>
              </button>
              <button type="button" role="menuitem" className="el-assist__item" disabled={!hasAnswer} onClick={pick(() => s && actions.onCopy(plainAnswer(s.text)))}>{t("Copy answer")}</button>
              <button type="button" role="menuitemcheckbox" aria-checked={transcript} className="el-assist__item" onClick={pick(() => setTranscript((on) => !on))}>
                {transcript ? t("Hide transcript") : t("Show transcript")}
              </button>
              <button type="button" role="menuitemcheckbox" aria-checked={muted} className="el-assist__item" disabled={captionsOnly} onClick={pick(actions.onMute)}>
                {muted ? t("Muted for 60 s") : t("Mute for 60 s")}
              </button>
              <button type="button" role="menuitem" className="el-assist__item" onClick={pick(actions.onCopyConsent)}>{t("Copy recording notice")}</button>
              {screenHelpMenu && (
                <button type="button" role="menuitemcheckbox" aria-checked={screenHelpMenu.on} className="el-assist__item" title={t(ONE_LINE, { name: featureName })} onClick={pick(screenHelpMenu.onToggle)}>
                  {menuWords(screenHelpMenu.on)}
                </button>
              )}
              {actions.onResetPlace && <button type="button" role="menuitem" className="el-assist__item" onClick={pick(() => actions.onResetPlace?.())}>{t("Reset position")}</button>}
              {/* Information only: never a button. */}
              {(model || minutesLeft != null) && <span className="el-assist__sep" role="separator" />}
              {model && <span className="el-assist__info" role="none" data-testid="assist-model">{model}</span>}
              {minutesLeft != null && <span className="el-assist__info" role="none">{tc(":count minute of assist left this month|:count minutes of assist left this month", minutesLeft)}</span>}
            </>
          ) : menu === "style" ? (
            <>
              <button type="button" role="menuitem" className="el-assist__item el-assist__heading" onClick={() => setMenu("main")}>
                <span aria-hidden="true">‹ </span>{t("Style")}
              </button>
              {styles.map((style) => (
                <button key={style.level} type="button" role="menuitemradio" aria-checked={hint === style.level} className="el-assist__item"
                  onClick={pick(() => actions.onHint(style.level))}>
                  <span className="el-assist__mark" aria-hidden="true">{hint === style.level ? <Icons.CheckIcon /> : null}</span>{style.words()}
                </button>
              ))}
            </>
          ) : (
            <>
              <button type="button" role="menuitem" className="el-assist__item el-assist__heading" onClick={() => setMenu("main")}>
                <span aria-hidden="true">‹ </span>{t("Explain the question in")}
              </button>
              {EXPLAIN.map((explain) => (
                <button key={explain.kind} type="button" role="menuitem" className="el-assist__item" onClick={pick(() => send(explain.kind))}>{explain.words()}</button>
              ))}
            </>
          )}
        </div>
      )}
      {/* The plan's line is read out from here: a status box there from the start (one that comes with its words is
          often not read), holding the line's words while it is on, minimised or not. */}
      <p className="el-visually-hidden" role="status" data-testid="assist-plan-status">
        {planWords && <span dir={lineDir(planWords.text)}>{planWords.text}</span>}
      </p>
      {minimised ? sessionActive : <>
        <div className="el-assist__scroll">
          {shareNote}
          {note && <p className="el-assist__mode el-caption" role="status">{note}</p>}
          {sessionActive}
          <PracticeArea state={state} actions={{ onNext: () => actions.onPracticeNext?.(), onAgain: () => actions.onPracticeAgain?.(), onClose: actions.onHide }} />
          {!done && <div className="el-assist__body" ref={body} data-below={below || undefined} tabIndex={0} aria-label={t("Answer")} data-testid="assist-answer">
            <div className="el-assist__said" aria-live="polite" aria-busy={writing}>
              {question && <p className="el-assist__question el-caption" dir="auto" lang={scriptLang(question)}>{question}</p>}
              {captionsOnly ? null : s?.text ? (
                <Answer text={s.text} rtlWindow={rtlWindow} />
              ) : writing ? (
                <p className="el-caption">{t("Writing a suggestion")}</p>
              ) : held ? (
                <PracticeHold starting={state.starting} muted={muted || paused} onUnmute={actions.onUnmute} />
              ) : state.skipped ? (
                <p className="el-caption">{t("No reply needed")}</p>
              ) : !state.error && !state.ended ? (
                <>
                  {(state.starting || (state.captions.length === 0 && Object.keys(state.turns).length === 0)) && (
                    <p className="el-assist__listening" role="status"><span className="el-assist__listening-dot" aria-hidden="true" />{state.starting ? t("Starting…") : t("Listening…")}</p>
                  )}
                  <p className="el-caption" role={helpWaiting ? "status" : undefined}>
                    {state.connected ? t("Suggestions appear here when they ask you something.") : helpWaiting ? t("Will ask once connected") : t("Connecting to :name…", { name: featureName })}
                  </p>
                </>
              ) : null}
              {error}
            </div>
            {/* Under the answer, in the same scroll: how it was (Google Play's AI content rule), the earlier answers folded,
                and the transcript when asked for. */}
            {!captionsOnly && s?.text && s.status === "done" && (
              <AnswerFeedback key={s.id} compact surface={state.practice ? "practice" : "live_assist"} answer={plainAnswer(s.text)} />
            )}
            {older.length > 0 && (
              <div className="el-assist__earlier">
                <button type="button" className="el-assist__disclosure" aria-expanded={earlier} onClick={() => setEarlier((open) => !open)}>
                  <span aria-hidden="true">{earlier ? "▾ " : rtlWindow ? "◂ " : "▸ "}</span>{t("Earlier answers (:count)", { count: older.length })}
                </button>
                {earlier && (
                  <ol className="el-assist__older">
                    {groupByTurn(older).map((group) => (
                      <li key={group.key}>
                        {group.turnId && state.turns[group.turnId] && <p className="el-assist__question el-caption" dir="auto" lang={scriptLang(state.turns[group.turnId])}>{state.turns[group.turnId]}</p>}
                        {group.answers.map((o) => (
                          <p key={o.id} className="el-assist__older-text" dir="auto" lang={scriptLang(o.text)}><Keyed text={answerLines(o.text).map((l) => l.text).join(" ")} /></p>
                        ))}
                      </li>
                    ))}
                  </ol>
                )}
              </div>
            )}
            {transcript && state.captions.length > 0 && (
              <ol className="el-assist__captions" aria-label={t("Captions")}>
                {state.captions.map((c) => (
                  <li key={c.turnId} className={c.final ? undefined : "el-assist__partial"}>
                    <span className="el-assist__who">{c.channel === "other" ? t("Them") : t("Me")}</span> <span dir="auto">{c.text}</span>
                  </li>
                ))}
              </ol>
            )}
          </div>}
        </div>
        {/* After the call nothing here asks the relay: only what stays (screen help's list) is under the answer. */}
        {!panelOpen && planLine}
        {!captionsOnly && !state.ended && !done && (
          <div ref={chipsRow} className="el-assist__actions el-assist__chips">
            {/* Only the rewrites this relay takes (its ready.rewrites); each waits for an answer. On Free, Go deeper
                is the same rewrite: the relay answers with the plan's line and starts nothing (no "writing" either). */}
            {chips.shorter && <Button size="sm" disabled={!hasAnswer} onClick={() => send("shorter")}>{t("Shorter")}</Button>}
            {chips.detailed && <Button size="sm" disabled={!hasAnswer} onClick={() => send("detailed")}>{t("More detail")}</Button>}
            {chips.deeper && <Button ref={deeperChip} size="sm" disabled={!hasAnswer} onClick={() => send("deeper")}>{t("Go deeper")}</Button>}
            <Button size="sm" variant="primary" className="el-assist__help" disabled={helpWaiting || held} onClick={() => send("help_now")}>{t("Help me now")}</Button>
          </div>
        )}
        {panelOpen && planLine}
        {screenHelp}
        {shareLine}
        {actions.onResize && <ResizeHandles onResize={actions.onResize} />}
      </>}
    </section>
  );
}

