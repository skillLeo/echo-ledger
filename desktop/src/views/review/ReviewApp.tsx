import { lazy, Suspense, useCallback, useEffect, useRef, useState, type MouseEvent } from "react";
import { announceReady, api, errorMessage, listenTo, type AfterCallState, type AfterEachCall, type AskAnswer, type AskPayload, type CallChoice, type CallDone, type CallGroup, type PendingItem } from "../../lib/ipc";
import { useHitRegions } from "../../lib/hitRegions";
import { useConcealed } from "../../lib/privacy";
import { alwaysIgnoreLabel, askSeconds, askSubject } from "../../lib/controls";
import { CALL_WORDS, alwaysOffer, cardMeta, cardName, doneText, groupHeadline, moreRows, ruleOfferText, useCardLine, useEscape, useUndoHover, visibleRows } from "../../lib/callChoice";
import { hideCard, shownCalls, useCardMoves, withoutPart, type CardPart, type CloseCard, type PartGone } from "../../lib/afterCallCard";
import { t } from "../../i18n";
import { hasSourceLogo, SourceLogo } from "../../components/SourceLogos";
import { CloseIcon, MicIcon, SourceAppIcon } from "../../components/Icons";
import "../controls.css";
import { useRisingCount, useUiFlags } from "../../v2/flags";
import { useWindowShown } from "../../lib/visibility";
import { keptWindowLanguage, useKeptLanguage } from "../../i18n/language";
import { NotRecordedCard } from "../../v2/controls/NotRecordedCard";
import { CardMenu, type MenuSpot } from "./CardMenu";

// The after-call card in the new look (ui_v2.after_call), loaded only when its flag is on.
const AfterCallStackV2 = lazy(() => import("../../v2/controls/AfterCallStack").then((m) => ({ default: m.AfterCallStack })));
// The small card (UX-12, v21_aftercall_card), loaded only when the core says it shows (`compact`).
const AfterCallMini = lazy(() => import("../../v2/controls/AfterCallMini"));

/** The card's full time (pending::CHIP_SECONDS, the call choice: 8 s). */
export { CARD_SECONDS as CHIP_SECONDS } from "../../lib/callChoice";

const EMPTY: AfterCallState = { ask: null, hint: false, held: [], done: null, group: null, refused: null };

/**
 * The `review` window (360 x 240, next to the recording pill): the call choice after a call (docs/v2/copy/call-choice.md)
 * and the ask chip for an unrecognised app. One thing at a time, as the core sends it (`aftercall:state`):
 * - the card (Ask me): the app's logo, the name or "Call" and "0:44 · just now"; Delete as a quiet text button and
 *   Transcribe as the one filled button; an 8 s line, then "Close to keep audio only": 8 s with no choice save
 *   the audio only. The first card ever adds where to change it. The name opens the recording to
 *   rename it or pick a project.
 * - one confirmation with Undo for 8 s: "Transcribing…", "Saved as audio · Transcribe", "Deleted"; the core applies the
 *   choice only then, so Undo brings the card back with nothing lost. Once, "Always do this?" [Yes].
 * - back-to-back calls: "3 calls saved as audio · Review", each call with what happens to it and its Undo.
 * Every one of them has a small ×; that, Esc and two fingers sideways put it away and touch nothing about the recording,
 * and a press that moves drags it to another place, where the next one shows too (afterCallCard.ts);
 * a right-click on it offers Reset position, which brings it back beside the pill (CardMenu.tsx).
 * A solid surface with radius 16 in the app's font, light and dark; it slides in over 200 ms, the line is its only
 * animation, and both stop under Reduce motion. No sound. The window never takes focus, so everything works on click
 * and only what is visible is reported as a hit region. The ask chip is time-critical (a call is starting), so it shows
 * in front of the others.
 */
export default function ReviewApp() {
  // The whole window speaks the main window's language, right to left in Urdu, as the other floating windows do; it is
  // drawn only once that language is in place (never a moment of English first).
  const lang = useKeptLanguage();
  const [state, setState] = useState<AfterCallState>(EMPTY);
  const [ask, setAsk] = useState<AskPayload | null>(null);
  // The ask chip `id` is over (answered or timed out here, or as the core says): another one in its place stays.
  const closeAsk = useCallback((id: string) => setAsk((current) => (current?.id === id ? null : current)), []);

  useEffect(() => {
    let alive = true;
    let heardEvent = false;
    api.afterCallState().then((s) => {
      if (alive && !heardEvent && s) setState({ ...EMPTY, ...s });
    }).catch(() => undefined);
    const subscriptions = [
      listenTo("aftercall:state", (s) => {
        heardEvent = true;
        setState(s ? { ...EMPTY, ...s } : EMPTY);
      }),
      listenTo("ask:show", setAsk),
      listenTo("ask:hide", closeAsk),
    ];
    announceReady(subscriptions, () => alive);
    return () => {
      alive = false;
      subscriptions.forEach((p) => p.then((unlisten) => unlisten()).catch(() => undefined));
    };
  }, [closeAsk]);

  const drop = useCallback<PartGone>((part, calls) => setState((s) => withoutPart(s, part, calls)), []);
  const dropRefused = useCallback(() => setState((s) => ({ ...s, refused: null })), []);

  // The interface flags are read again each time the window shows something, before it is drawn (v2/flags.ts);
  // `ui:flags` is left alone, so a card on screen never changes its look under the person.
  const windowShown = useWindowShown();
  const showKey = `show-${useRisingCount(windowShown && !!(ask || state.ask || state.done || state.group || state.refused))}`;
  const [ui, , flagsFor] = useUiFlags(true, showKey, false, { atOnce: false });

  // One status region at the window's root, there before any card and kept while cards come and go, so a screen reader
  // reads each new one; the small card says itself in it ("Ali · 2:38 saved", "Deleted · Ali"). Empty while hidden.
  const [status, setStatus] = useState<HTMLParagraphElement | null>(null);
  const region = <p className="sr-only" role="status" aria-live="polite" ref={setStatus} data-testid="card-status" />;

  const concealed = useConcealed();
  // The after-call card's one menu, a right-click on it. It goes with the card, also when another takes its place.
  const [menuAt, setMenuAt] = useState<MenuSpot | null>(null);
  const closeMenu = useCallback(() => setMenuAt(null), []);
  const cardUp = !ask && !concealed && !!(state.ask || state.done || state.group || state.refused);
  const cardKey = cardUp ? [state.ask ? "ask" : "", state.done?.kind ?? "", ...shownCalls(state)].join(",") : "";
  useEffect(() => closeMenu(), [cardKey, closeMenu]);
  const openMenu = (e: MouseEvent<HTMLElement>) => {
    if (!cardUp || !(e.target as Element).closest("section[data-hit]")) return;
    e.preventDefault();
    setMenuAt({ x: e.clientX, y: e.clientY });
  };
  useHitRegions([!!menuAt, ask?.id ?? null, state.ask?.id ?? null, state.ask?.deadlineAt ?? null, state.done?.id ?? null, state.done?.kind ?? null, !!state.done?.offerAlways, state.group?.count ?? null, state.refused?.until ?? null, concealed]);

  // The small card's look is the core's (`compact`), not the flags': it draws at once, never held for the flags read again
  // for this show (one more round trip to a busy core left the window empty for seconds after Stop and delete).
  const mini = !ask && state.compact === true;
  if (concealed || (!mini && flagsFor !== showKey) || lang !== keptWindowLanguage()) return <div className="review-root">{region}</div>;
  // A call not recorded (STO-C) shows only when nothing of a recording is on the card.
  const refused = !ask && !state.ask && !state.done && !state.group ? state.refused : null;
  return (
    <div className={mini ? "review-root el-mini-root" : "review-root"} onContextMenu={openMenu}>
      {region}
      {ask ? (
        <AskChip key={ask.id} ask={ask} onClose={closeAsk} />
      ) : refused ? (
        <NotRecordedCard key={refused.until} refused={refused} compact={mini} onGone={dropRefused} />
      ) : mini ? (
        <Suspense fallback={null}>
          <AfterCallMini state={state} onGone={drop} status={status} />
        </Suspense>
      ) : ui.flags["ui_v2.after_call"] ? (
        <Suspense fallback={null}>
          <AfterCallStackV2 state={state} onGone={drop} />
        </Suspense>
      ) : (
        <CallChoiceStack state={state} onGone={drop} />
      )}
      {cardUp && menuAt && <CardMenu at={menuAt} onClose={closeMenu} />}
    </div>
  );
}

/** Classic's card, confirmation or grouped card: one at a time. */
function CallChoiceStack({ state, onGone }: { state: AfterCallState; onGone: PartGone }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const act = async (fn: () => Promise<unknown>, part?: CardPart) => {
    if (busy) return;
    setBusy(true);
    setError(null);
    try {
      await fn();
      if (part) onGone(part);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };
  const close = () => hideCard(state, onGone, setError);
  const item = state.ask;
  const done = state.done;
  if (item) {
    return <CallCard key={item.id} item={item} hint={state.hint} held={state.held ?? []} busy={busy} error={error} onAnswer={(choice) => void act(() => api.callCardAnswer(item.id, choice))}
      onOpen={() => void act(() => api.pendingOpen(item.id, true), "ask")}
      onRowUndo={(id) => void act(() => api.callUndo(id))} onRowTranscribe={(id) => void act(() => api.callDoneTranscribe(id))} onClose={close} />;
  }
  if (state.group) {
    return <CallGroupLine group={state.group} busy={busy} error={error} onReview={() => void act(() => api.callGroupClose(true), "group")}
      onClose={close} onUndo={(id) => void act(() => api.callUndo(id))}
      onTranscribe={(id) => void act(() => api.callDoneTranscribe(id))} />;
  }
  if (done) {
    return <CallDoneLine key={`${done.id}-${done.kind}`} done={done} busy={busy} error={error} onUndo={() => void act(() => api.callUndo(done.id))}
      onTranscribe={() => void act(() => api.callDoneTranscribe(done.id))} onAlways={(value) => void act(() => api.callAlways(done.id, value))}
      onRuleOffer={(yes) => void act(() => api.callRuleOffer(done.id, yes))} onClose={close} />;
  }
  return error ? <p className="call-error" role="alert" data-hit>{error}</p> : null;
}

/** The app's own logo, as in the Library (the neutral glyph for an app without one). */
function AppLogo({ app }: { app: string }) {
  return (
    <span className={`call-card-logo${hasSourceLogo(app) ? " logo" : ""}`} aria-hidden="true">
      {hasSourceLogo(app) ? <SourceLogo app={app} size={36} /> : <SourceAppIcon app={app} size={18} />}
    </span>
  );
}

/** The card's ×, in every state. It works while an answer is on its way too: it only hides the card. */
function CloseButton({ onClose }: { onClose: CloseCard }) {
  return (
    <button type="button" className="rec-btn call-card-close" aria-label={t("Close")} title={t("Close")} onClick={() => void onClose()}>
      <CloseIcon size={15} />
    </button>
  );
}

/** The card: Delete (quiet), Transcribe (the one filled button), the 8 s line and "Close to keep audio only". */
function CallCard({ item, hint, held, busy, error, onAnswer, onOpen, onRowUndo, onRowTranscribe, onClose }: {
  item: PendingItem;
  hint: boolean;
  /** The rest of a grouped card, kept under the card with their own Undo until it is answered. */
  held: CallDone[];
  onRowUndo: (id: string) => void;
  onRowTranscribe: (id: string) => void;
  busy: boolean;
  error: string | null;
  onAnswer: (choice: CallChoice) => void;
  onOpen: () => void;
  onClose: CloseCard;
}) {
  const name = cardName(item);
  const meta = cardMeta(item.durationMs);
  useEscape(true, () => void onClose());
  const moves = useCardMoves(onClose);
  const line = useCardLine(item.deadlineAt, Date.now());
  return (
    <section className="call-card" data-hit data-testid="keep-chip" aria-label={name} aria-describedby={`call-close-${item.id}`} {...moves}>
      <div className="call-card-head">
        <AppLogo app={item.sourceApp} />
        <button type="button" className="call-card-name" data-drag title={t("Rename or choose a project")} aria-label={t(":name, :meta. Rename or choose a project", { name, meta })} onClick={onOpen}>
          <span className="call-card-title" dir="auto">{name}</span>
          <span className="call-card-meta" dir="auto">{meta}</span>
        </button>
        <CloseButton onClose={onClose} />
      </div>
      {error && <p className="call-error" role="alert">{error}</p>}
      <div className="call-card-actions">
        <button type="button" className="call-text-btn" disabled={busy} onClick={() => onAnswer("delete")}>{CALL_WORDS.delete}</button>
        <button type="button" className="ctl-btn primary" disabled={busy} onClick={() => onAnswer("transcribe")}>{CALL_WORDS.transcribe}</button>
      </div>
      <span className="call-card-line" aria-hidden="true"><span key={line.key} style={line.style} /></span>
      <p className="call-card-note" id={`call-close-${item.id}`} dir="auto">{CALL_WORDS.card_close_desktop}</p>
      {hint && <p className="call-card-note" data-testid="call-hint" dir="auto">{CALL_WORDS.card_first_hint}</p>}
      {held.length > 0 && <div className="call-held" data-testid="call-held"><CallRows calls={held} busy={busy} onUndo={onRowUndo} onTranscribe={onRowTranscribe} /></div>}
    </section>
  );
}

/** A grouped list's rows: every Delete with its Undo, always, and the newest others; the rest as "+N more". */
function CallRows({ calls, busy, onUndo, onTranscribe }: { calls: CallDone[]; busy: boolean; onUndo: (id: string) => void; onTranscribe: (id: string) => void }) {
  const { shown, more } = visibleRows(calls);
  return (
    <>
      {shown.map((c) => (
        <DoneRow key={c.id} done={c} busy={busy} testId="call-group-row" named onUndo={() => onUndo(c.id)} onTranscribe={() => onTranscribe(c.id)} />
      ))}
      {more > 0 && <p className="call-card-note" data-testid="call-more" dir="auto">{moreRows(more)}</p>}
    </>
  );
}

/** What was done to one call, its name on a line of its own, and its Transcribe (audio only) and Undo. */
function DoneRow({ done, busy, onUndo, onTranscribe, onClose, testId, named = false }: {
  done: CallDone;
  busy: boolean;
  onUndo: () => void;
  onTranscribe: () => void;
  /** The card's own × at the row's end (a row of the grouped card has none). */
  onClose?: CloseCard;
  testId?: string;
  named?: boolean;
}) {
  return (
    <div className="call-done-row" data-testid={testId}>
      <span className="call-done-text">
        <b dir="auto">{doneText(done)}</b>
        <span className="call-card-meta" dir="auto">{cardName(done)}</span>
      </span>
      {done.kind === "audio" && <button type="button" className="call-text-btn" disabled={busy} onClick={onTranscribe}>{CALL_WORDS.transcribe}</button>}
      <button type="button" className="call-text-btn" disabled={busy} onClick={onUndo} aria-label={named ? `${CALL_WORDS.undo}: ${cardName(done)}` : undefined}>{CALL_WORDS.undo}</button>
      {onClose && <CloseButton onClose={onClose} />}
    </div>
  );
}

/** One confirmation with Undo for 8 s; once, "Always do this? Transcribe every call" [Yes] under it. */
function CallDoneLine({ done, busy, error, onUndo, onTranscribe, onAlways, onRuleOffer, onClose }: {
  done: CallDone;
  busy: boolean;
  error: string | null;
  onUndo: () => void;
  onTranscribe: () => void;
  onAlways: (value: AfterEachCall) => void;
  onRuleOffer: (yes: boolean) => void;
  onClose: CloseCard;
}) {
  const offer = done.offerAlways;
  const rule = offer ? null : done.offerRule;
  const hover = useUndoHover();
  useEscape(true, () => void onClose());
  const moves = useCardMoves(onClose);
  return (
    <section className="call-card call-done" data-hit role="status" aria-label={`${doneText(done)} ${cardName(done)}`} data-testid="call-done" {...moves} {...hover}>
      <DoneRow done={done} busy={busy} onUndo={onUndo} onTranscribe={onTranscribe} onClose={onClose} />
      {offer && (
        <div className="call-done-row" data-testid="call-always">
          <span className="call-card-meta call-done-text" dir="auto">{alwaysOffer(offer)}</span>
          <button type="button" className="call-text-btn" disabled={busy} onClick={() => onAlways(offer)}>{CALL_WORDS.card_always_yes}</button>
        </div>
      )}
      {rule && (
        <div className="call-done-row" data-testid="call-rule-offer">
          <span className="call-card-meta call-done-text call-offer-text" dir="auto">{ruleOfferText(rule)}</span>
          <button type="button" className="call-text-btn" disabled={busy} onClick={() => onRuleOffer(true)}>{CALL_WORDS.card_always_yes}</button>
          <button type="button" className="call-text-btn" disabled={busy} onClick={() => onRuleOffer(false)}>{t("No")}</button>
        </div>
      )}
      {error && <p className="call-error" role="alert">{error}</p>}
    </section>
  );
}

/** Back-to-back calls in one card: "3 calls saved as audio · Review", and each call (the newest three) with its Undo. */
function CallGroupLine({ group, busy, error, onReview, onClose, onUndo, onTranscribe }: {
  group: CallGroup;
  busy: boolean;
  error: string | null;
  onReview: () => void;
  onClose: CloseCard;
  onUndo: (id: string) => void;
  onTranscribe: (id: string) => void;
}) {
  const calls = group.calls ?? [];
  const headline = groupHeadline(calls);
  const hover = useUndoHover();
  useEscape(true, () => void onClose());
  const moves = useCardMoves(onClose);
  return (
    <section className="call-card call-done" data-hit role="status" aria-label={headline} data-testid="call-group" {...moves} {...hover}>
      <div className="call-done-row">
        <b className="call-done-text call-group-headline" dir="auto">{headline}</b>
        <button type="button" className="call-text-btn" disabled={busy} onClick={onReview}>{CALL_WORDS.grouped_review}</button>
        <CloseButton onClose={onClose} />
      </div>
      <CallRows calls={calls} busy={busy} onUndo={onUndo} onTranscribe={onTranscribe} />
      {error && <p className="call-error" role="alert">{error}</p>}
    </section>
  );
}

/**
 * The unknown-app chip (A1.5): Record / Ignore / Always ignore, gone after `seconds` (8) without an answer. It stays while
 * an answer is tried, and its whole time again with the reason when that failed.
 */
function AskChip({ ask, onClose }: { ask: AskPayload; onClose: (id: string) => void }) {
  const seconds = askSeconds(ask);
  const [error, setError] = useState<string | null>(null);
  const [trying, setTrying] = useState(false);
  const busy = useRef(false);

  useEffect(() => {
    if (trying) return;
    const timer = window.setTimeout(() => onClose(ask.id), seconds * 1000);
    return () => window.clearTimeout(timer);
  }, [ask.id, seconds, onClose, trying]);

  const answer = async (value: AskAnswer) => {
    if (busy.current) return;
    busy.current = true;
    setTrying(true);
    setError(null);
    try {
      await api.askAnswer(ask.id, value);
      onClose(ask.id);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      busy.current = false;
      setTrying(false);
    }
  };

  const subject = askSubject(ask);
  const ignore = alwaysIgnoreLabel(ask);
  return (
    <section className="ask-chip" lang="en" dir="ltr" data-hit data-testid="ask-chip" aria-label="Microphone in use">
      <div className="ask-head">
        <span className="ask-icon"><MicIcon size={15} /></span>
        <div className="ask-text" data-testid="ask-text" title={`${subject} is using the microphone`}>
          <b>{subject}</b> is using the microphone
        </div>
      </div>
      {error && <div className="ask-error" role="alert">{error}</div>}
      <div className="ask-actions">
        <button type="button" className="ctl-btn primary" onClick={() => answer("record")}><span className="ask-rec-dot" aria-hidden="true" />Record</button>
        <button type="button" className="ctl-btn" onClick={() => answer("ignore")}>Ignore</button>
        {/* The line above names the app or site, so the button says only "Always ignore"; its name and tip say which. */}
        {ignore && <button type="button" className="ctl-btn" aria-label={ignore} title={ignore} onClick={() => answer("always_ignore")}>Always ignore</button>}
      </div>
      <div className="ask-progress" aria-hidden="true"><span key={error ? "again" : "first"} style={{ animationDuration: `${seconds}s`, animationPlayState: trying ? "paused" : undefined }} /></div>
    </section>
  );
}
