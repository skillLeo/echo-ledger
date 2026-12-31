// The small after-call card (UX-12, interface flag v21_aftercall_card): 320 x 72 next to the recording pill, in the
// pill's floating look (the overlay surface, a hairline, the small shadow). Its first line is the app's logo and
// "Ali · 2:38 saved", the name opening the recording; under it Transcribe, the one filled button, and a quiet Delete. A
// line along its foot runs its 8 s and stops while the mouse is over it; doing nothing saves the audio only and the card
// goes. Delete turns the same card into "Deleted · Undo" for 8 s. In every state its ×, Esc and two fingers sideways
// only put the card away, and a press that moves drags it to another place (afterCallCard.ts). The core decides what shows
// and for how long (after_call_card.rs) and applies every choice as the larger card's (`call_card_answer`, `call_undo`);
// this draws it and sends the answers. It speaks the main window's language (Urdu: Nastaliq, right to left), as the whole
// after-call window does (ReviewApp).
import { useEffect, useLayoutEffect, useRef, useState, type ReactNode } from "react";
import { createPortal } from "react-dom";
import { api, errorMessage, type AfterCallState, type AfterEachCall, type CallChoice, type CallDone, type PendingItem } from "../../lib/ipc";
import { CALL_WORDS, alwaysOffer, cardName, doneText, groupHeadline, ruleOfferText, useCardLine, useEscape, useUndoHover } from "../../lib/callChoice";
import { hideCard, useCardMoves, type CardMoves, type CardPart, type CloseCard, type PartGone } from "../../lib/afterCallCard";
import { reviewDuration } from "../../lib/controls";
import { t, withParts } from "../../i18n";
import { keptWindowLanguage, useKeptLanguage } from "../../i18n/language";
import { SourceAvatar } from "../library/SourceAvatar";
import { Button, Icons } from "../components";
import { CallGroupCard, CallRows } from "./AfterCallCard";

export { heldAt } from "../../lib/callChoice";

function Logo({ app }: { app: string }) {
  return <span className="el-mini__logo" aria-hidden="true"><SourceAvatar item={{ source_app: app, source_app_label: undefined, source_device: undefined }} size="sm" /></span>;
}

/** "Ali · 2:38 saved": the name a button that opens the recording, the length in digits. */
function SavedLine({ item, onOpen, busy }: { item: PendingItem; onOpen: () => void; busy: boolean }) {
  const name = cardName(item);
  const duration = reviewDuration(item.durationMs);
  return (
    <span className="el-mini__text">
      {withParts(t(":name · :duration saved"), {
        name: <button type="button" className="el-mini__name" data-drag disabled={busy} onClick={onOpen} title={t("Open")} dir="auto">{name}</button>,
        duration: <span className="el-mini__time">{duration}</span>,
      })}
    </span>
  );
}

/** The small × at the end of the card's first line, in every state: off the screen, nothing else. */
function CloseButton({ onClose }: { onClose: CloseCard }) {
  return <Button variant="quiet" size="sm" icon={Icons.CloseIcon} className="el-mini__close" aria-label={t("Close")} title={t("Close")} onClick={() => void onClose()} />;
}

/** The small card's frame: its two lines, the slide and the drag, and the mouse over it. A region named by its whole line ("Ali ·
 * 2:38 saved"); the window's one status region says it when it comes (miniStatus). */
function Frame({ label, testId, className = "", children, line, moves, onHover, hold }: {
  label: string;
  testId: string;
  className?: string;
  children: ReactNode;
  line?: ReactNode;
  moves: CardMoves;
  onHover?: (over: boolean) => void;
  /** The Undo card's hold (`useUndoHover`): the mouse over it or the focus inside it. */
  hold?: ReturnType<typeof useUndoHover>;
}) {
  return (
    <section className={`el-mini ${className}`.trim()} data-hit data-testid={testId} aria-label={label}
      {...moves}
      onPointerEnter={onHover ? () => onHover(true) : undefined} onPointerLeave={onHover ? () => onHover(false) : undefined} {...hold}>
      {children}
      {line}
    </section>
  );
}

/** The card asking: Transcribe or Delete, 8 s held while the mouse is over it. */
function AskMini({ item, busy, error, onAnswer, onOpen, onClose, now }: {
  item: PendingItem;
  busy: boolean;
  error: string | null;
  onAnswer: (choice: CallChoice) => void;
  onOpen: () => void;
  onClose: CloseCard;
  now?: number;
}) {
  const [hovered, setHovered] = useState(false);
  const over = useRef(false);
  useEscape(true, () => void onClose());
  const moves = useCardMoves(onClose);
  const line = useCardLine(item.deadlineAt, now ?? Date.now());
  // A new deadline from the core is its answer to the mouse: the hold shows from the deadline from then on.
  useEffect(() => setHovered(false), [item.deadlineAt]);
  const hover = (isOver: boolean) => {
    if (over.current === isOver) return;
    over.current = isOver;
    setHovered(isOver);
    void api.callCardHover(item.id, isOver).catch(() => undefined);
  };
  // Gone while the mouse was over it: the core counts on (it ignores a card no longer on screen).
  useEffect(() => () => {
    if (over.current) void api.callCardHover(item.id, false).catch(() => undefined);
  }, [item.id]);
  const paused = hovered || line.held;
  return (
    <Frame label={askLine(item)} testId="after-call-mini" className={paused ? "el-mini--held" : ""} moves={moves} onHover={hover}
      line={<span className="el-mini__line" aria-hidden="true"><span key={line.key} style={line.style} /></span>}>
      <div className="el-mini__row">
        <Logo app={item.sourceApp} />
        {error ? <span className="el-mini__text el-mini__error" role="alert" dir="auto">{error}</span> : <SavedLine item={item} onOpen={onOpen} busy={busy} />}
        <CloseButton onClose={onClose} />
      </div>
      <div className="el-mini__row el-mini__actions el-mini__actions--choice">
        <Button variant="primary" size="sm" disabled={busy} onClick={() => onAnswer("transcribe")}>{CALL_WORDS.transcribe}</Button>
        <Button variant="quiet" size="sm" disabled={busy} onClick={() => onAnswer("delete")}>{CALL_WORDS.delete}</Button>
      </div>
    </Frame>
  );
}

/** What was done, on the same card: "Deleted · Undo" (8 s), "Transcribing… · Undo", "Saved as audio · Transcribe ·
 * Undo"; once, an offer under it. */
function DoneMini({ done, busy, error, onUndo, onTranscribe, onAlways, onRuleOffer, onClose }: {
  done: CallDone;
  busy: boolean;
  error: string | null;
  onUndo: () => void;
  onTranscribe: () => void;
  onAlways: (value: AfterEachCall) => void;
  onRuleOffer: (yes: boolean) => void;
  onClose: CloseCard;
}) {
  const name = cardName(done);
  const offer = done.offerAlways;
  const rule = offer ? null : done.offerRule;
  const hover = useUndoHover();
  useEscape(true, () => void onClose());
  const moves = useCardMoves(onClose);
  return (
    <Frame label={`${doneText(done)} · ${name}`} testId="after-call-mini-done" className="el-mini--done" moves={moves} hold={hover}>
      <div className="el-mini__row">
        <Logo app={done.sourceApp} />
        {/* In the window's direction (the name in its own, isolated), so Urdu reads "Ali · 2:38" from the right. */}
        <span className="el-mini__text">
          <bdi className="el-mini__name el-mini__name--plain">{name}</bdi>
          {" · "}
          <span className="el-mini__time">{reviewDuration(done.durationMs)}</span>
        </span>
        <CloseButton onClose={onClose} />
      </div>
      <div className="el-mini__row el-mini__actions">
        <span className={`el-mini__status${error ? " el-mini__error" : ""}`} role={error ? "alert" : undefined} dir="auto">{error ?? doneText(done)}</span>
        {done.kind === "audio" && <Button variant="quiet" size="sm" disabled={busy} onClick={onTranscribe}>{CALL_WORDS.transcribe}</Button>}
        <Button variant="quiet" size="sm" disabled={busy} onClick={onUndo}>{CALL_WORDS.undo}</Button>
      </div>
      {offer && (
        <div className="el-mini__row el-mini__actions" data-testid="call-always">
          <span className="el-mini__status" dir="auto">{alwaysOffer(offer)}</span>
          <Button variant="quiet" size="sm" disabled={busy} onClick={() => onAlways(offer)}>{CALL_WORDS.card_always_yes}</Button>
        </div>
      )}
      {rule && (
        <div className="el-mini__row el-mini__actions" data-testid="call-rule-offer">
          <span className="el-mini__status" dir="auto">{ruleOfferText(rule)}</span>
          <Button variant="quiet" size="sm" disabled={busy} onClick={() => onRuleOffer(true)}>{CALL_WORDS.card_always_yes}</Button>
          <Button variant="quiet" size="sm" disabled={busy} onClick={() => onRuleOffer(false)}>{t("No")}</Button>
        </div>
      )}
    </Frame>
  );
}

/** The rest of a grouped card under the card asking, each call with its Undo. One card with the one above it: sliding
 * it puts both away (their × is the upper one's), dragging it moves both. */
function HeldCalls({ calls, busy, onUndo, onTranscribe, onClose }: {
  calls: CallDone[];
  busy: boolean;
  onUndo: (id: string) => void;
  onTranscribe: (id: string) => void;
  onClose: CloseCard;
}) {
  const moves = useCardMoves(onClose);
  return (
    <section className="el-aftercall el-aftercall--done" data-hit data-testid="call-held" {...moves}>
      <CallRows calls={calls} busy={busy} onUndo={onUndo} onTranscribe={onTranscribe} />
    </section>
  );
}

/** What `stack` draws, its shadow's room under it (the window root's padding) included, against the view of the window
 * (`root`, which fills it), in CSS px. */
function drawnHeight(stack: HTMLElement, root: HTMLElement): { needed: number; view: number } {
  const room = Number.parseFloat(getComputedStyle(root).paddingBottom) || 0;
  const needed = Math.ceil(stack.getBoundingClientRect().bottom - root.getBoundingClientRect().top + root.scrollTop + room);
  return { needed, view: root.clientHeight };
}

/** The window holds the whole card (UX-12): the core sizes it for English at 100 % text, and Nastaliq's taller lines
 * or a larger text size draw more; whenever what is drawn outgrows the view, the core is asked for that height (it
 * grows the window, at most as far as it ever goes, and keeps it until the window has nothing to show). */
function useWholeCardInWindow(stack: HTMLElement | null) {
  useLayoutEffect(() => {
    const root = stack?.parentElement;
    if (!stack || !root) return;
    let asked = 0;
    const measure = () => {
      const { needed, view } = drawnHeight(stack, root);
      if (view > 0 && needed > view + 1 && needed > asked) {
        asked = needed;
        void api.callCardFit(needed, view).catch(() => undefined);
      }
    };
    measure();
    if (typeof ResizeObserver === "undefined") return;
    // Measured on the next frame, never inside the observer's own delivery (a window grown meanwhile is a size change
    // of what it watches).
    let frame = 0;
    const watch = new ResizeObserver(() => {
      cancelAnimationFrame(frame);
      frame = requestAnimationFrame(measure);
    });
    watch.observe(stack);
    watch.observe(root);
    return () => {
      cancelAnimationFrame(frame);
      watch.disconnect();
    };
  }, [stack]);
}

/** The asking card's whole line: "Ali · 2:38 saved". */
function askLine(item: PendingItem): string {
  return t(":name · :duration saved", { name: cardName(item), duration: reviewDuration(item.durationMs) });
}

/** What the window's one status region says for the card on screen, in the order the window draws them: "Ali · 2:38
 * saved", the grouped card's "2 calls", "Deleted · Ali"; nothing without a card. */
export function miniStatus(state: AfterCallState): string {
  if (state.ask) return askLine(state.ask);
  if (state.group) return groupHeadline(state.group.calls ?? []);
  if (state.done) return `${doneText(state.done)} · ${cardName(state.done)}`;
  return "";
}

/** The after-call window with the small card: the card, what was done on it, or the grouped card. Nothing when the
 * core has nothing for it (the card went: its 8 s, closed, or a notification shows instead). */
export function AfterCallMini({ state, onGone, now, status }: {
  state: AfterCallState;
  /** A part the person answered: the window drops it before the core's next state. */
  onGone: PartGone;
  /** For tests and screenshots: a fixed clock. */
  now?: number;
  /** The window's one status region, at its root and there before any card (ReviewApp): each card says itself in it
   * as it comes, in the card's language. */
  status?: HTMLElement | null;
}) {
  // The main window's language, drawn only once it is in place (never a moment of English first); the window keeps it
  // when the card goes (ReviewApp follows it for the whole window).
  const lang = useKeptLanguage();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [stack, setStack] = useState<HTMLDivElement | null>(null);
  useWholeCardInWindow(stack);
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
  const held = state.held ?? [];
  if (lang !== keptWindowLanguage()) return null;
  const said = miniStatus(state);
  return (
    <div className="el-root el-embedded el-mini-stack" ref={setStack}>
      {status && said ? createPortal(said, status) : null}
      {item ? (
        <>
          <AskMini key={item.id} item={item} busy={busy} error={error} now={now}
            onAnswer={(choice) => void act(() => api.callCardAnswer(item.id, choice))}
            onOpen={() => void act(() => api.pendingOpen(item.id, true), "ask")} onClose={close} />
          {held.length > 0 && (
            <HeldCalls calls={held} busy={busy} onUndo={(id) => void act(() => api.callUndo(id))} onTranscribe={(id) => void act(() => api.callDoneTranscribe(id))} onClose={close} />
          )}
        </>
      ) : state.group ? (
        <CallGroupCard group={state.group} busy={busy} error={error} lang={lang} announce={false} onReview={() => void act(() => api.callGroupClose(true), "group")}
          onClose={close} onUndo={(id) => void act(() => api.callUndo(id))}
          onTranscribe={(id) => void act(() => api.callDoneTranscribe(id))} />
      ) : done ? (
        <DoneMini key={`${done.id}-${done.kind}`} done={done} busy={busy} error={error}
          onUndo={() => void act(() => api.callUndo(done.id))}
          onTranscribe={() => void act(() => api.callDoneTranscribe(done.id))}
          onAlways={(value) => void act(() => api.callAlways(done.id, value))}
          onRuleOffer={(yes) => void act(() => api.callRuleOffer(done.id, yes))} onClose={close} />
      ) : null}
    </div>
  );
}

export default AfterCallMini;
