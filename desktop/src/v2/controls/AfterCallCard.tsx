// The after-call card in the new look (the call choice, docs/v2/copy/call-choice.md), next to the pill: the app's own
// logo (as in the Library), the name or "Call" and "0:44 · just now"; Delete as a quiet text button and Transcribe as
// the one filled button; an 8 s line, then "Close to keep audio only": 8 s with no choice save the audio only, the card
// closed or not. Every card's ×, Esc and two fingers sideways only put it away, and a press that moves drags it to
// another place (afterCallCard.ts). A solid surface with radius 16 in the app's font; it slides in over 200 ms, and the line is
// its only animation (both stop under Reduce motion). No sound. The name opens the recording to rename it or pick a
// project.
import type { AfterEachCall, CallDone, CallGroup, PendingItem } from "../../lib/ipc";
import { CALL_WORDS, alwaysOffer, cardMeta, cardName, doneText, groupHeadline, moreRows, ruleOfferText, useCardLine, useEscape, useUndoHover, visibleRows } from "../../lib/callChoice";
import { useCardMoves, type CloseCard } from "../../lib/afterCallCard";
import { t, tc } from "../../i18n";
import { SourceAvatar } from "../library/SourceAvatar";
import { Button, Icons } from "../components";

export type AfterCallActions = {
  /** A held row's Undo and Transcribe (the rest of a grouped card under the card). */
  onRowUndo?: (id: string) => void;
  onRowTranscribe?: (id: string) => void;
  onTranscribe: () => void;
  /** The ×, Esc or two fingers sideways: off the screen, nothing else. */
  onClose: CloseCard;
  onDelete: () => void;
  /** Opens the recording in the main window to rename it or pick a project. */
  onOpen: () => void;
};

/** The app's own logo, as the Library's rows show it (the neutral glyph for an app without one). */
function AppLogo({ app }: { app: string }) {
  return <span className="el-aftercall__logo" aria-hidden="true"><SourceAvatar item={{ source_app: app, source_app_label: undefined, source_device: undefined }} size="md" /></span>;
}

/** The card's ×, in every state. It works while an answer is on its way too: it only hides the card. */
function CloseButton({ onClose }: { onClose: CloseCard }) {
  return <Button variant="quiet" size="sm" icon={Icons.CloseIcon} className="el-aftercall__close" aria-label={t("Close")} title={t("Close")} onClick={() => void onClose()} />;
}

export function AfterCallCard({ item, hint = false, held = [], screens = 0, busy = false, error = null, actions, now = Date.now() }: {
  item: PendingItem;
  /** The first card ever: where to change it. */
  hint?: boolean;
  /** The rest of a grouped card, kept under the card with their own Undo until it is answered. */
  held?: CallDone[];
  /** Screen moments kept during the call (desktop). */
  screens?: number;
  busy?: boolean;
  error?: string | null;
  actions: AfterCallActions;
  /** For tests and screenshots: a fixed clock. */
  now?: number;
}) {
  const name = cardName(item);
  const meta = cardMeta(item.durationMs);
  useEscape(true, () => void actions.onClose());
  const moves = useCardMoves(actions.onClose);
  const line = useCardLine(item.deadlineAt, now);

  return (
    <section className="el-aftercall" data-hit aria-label={name} aria-describedby={`el-aftercall-close-${item.id}`} data-testid="after-call-card"
      {...moves}>
      <div className="el-aftercall__head">
        <AppLogo app={item.sourceApp} />
        <button type="button" className="el-aftercall__name" data-drag onClick={actions.onOpen} title={t("Rename or choose a project")}
          aria-label={screens > 0 ? t(":name, :meta, :screens. Rename or choose a project", { name, meta, screens: tc(":count screen|:count screens", screens) }) : t(":name, :meta. Rename or choose a project", { name, meta })}>
          {/* The name and the line under it as words apart (a space the column doesn't draw): its name holds them in order. */}
          <span className="el-aftercall__title" dir="auto">{name}</span>{" "}
          <span className="el-caption el-secondary" dir="auto">{meta}{screens > 0 ? ` · ${tc(":count screen|:count screens", screens)}` : ""}</span>
        </button>
        <CloseButton onClose={actions.onClose} />
      </div>
      {error && <p className="el-field__error" role="alert">{error}</p>}
      <div className="el-aftercall__actions">
        <Button variant="quiet" size="sm" disabled={busy} onClick={actions.onDelete}>{CALL_WORDS.delete}</Button>
        <Button variant="primary" size="sm" disabled={busy} onClick={actions.onTranscribe}>{CALL_WORDS.transcribe}</Button>
      </div>
      <span className="el-aftercall__line" aria-hidden="true"><span key={line.key} style={line.style} /></span>
      <p className="el-caption el-secondary el-aftercall__close-line" id={`el-aftercall-close-${item.id}`} dir="auto">{CALL_WORDS.card_close_desktop}</p>
      {hint && <p className="el-caption el-secondary" data-testid="call-hint" dir="auto">{CALL_WORDS.card_first_hint}</p>}
      {held.length > 0 && (
        <div className="el-aftercall__held" data-testid="call-held">
          <CallRows calls={held} busy={busy} onUndo={(id) => actions.onRowUndo?.(id)} onTranscribe={(id) => actions.onRowTranscribe?.(id)} />
        </div>
      )}
    </section>
  );
}

/** A grouped list's rows: every Delete with its Undo, always, and the newest others; the rest as "+N more". */
export function CallRows({ calls, busy, onUndo, onTranscribe }: { calls: CallDone[]; busy: boolean; onUndo: (id: string) => void; onTranscribe: (id: string) => void }) {
  const { shown, more } = visibleRows(calls);
  return (
    <>
      {shown.map((c) => (
        <DoneLine key={c.id} done={c} busy={busy} testId="call-group-row" named onUndo={() => onUndo(c.id)} onTranscribe={() => onTranscribe(c.id)} />
      ))}
      {more > 0 && <p className="el-caption el-secondary" data-testid="call-more" dir="auto">{moreRows(more)}</p>}
    </>
  );
}

/** What was done to one call, its name on a line of its own, and its Transcribe (audio only) and Undo. */
function DoneLine({ done, busy, onUndo, onTranscribe, onClose, testId, named = false }: {
  done: CallDone;
  busy: boolean;
  onUndo: () => void;
  onTranscribe: () => void;
  /** The card's own × at the line's end (a row of the grouped card has none). */
  onClose?: CloseCard;
  testId?: string;
  named?: boolean;
}) {
  return (
    <div className="el-aftercall__done el-aftercall__done--row" data-testid={testId}>
      <span className="el-aftercall__done-text">
        <span className="el-body-strong" dir="auto">{doneText(done)}</span>
        <span className="el-caption el-secondary el-aftercall__done-name" dir="auto">{cardName(done)}</span>
      </span>
      {done.kind === "audio" && <Button variant="quiet" size="sm" disabled={busy} onClick={onTranscribe}>{CALL_WORDS.transcribe}</Button>}
      <Button variant="quiet" size="sm" disabled={busy} onClick={onUndo} aria-label={named ? `${CALL_WORDS.undo}: ${cardName(done)}` : undefined}>{CALL_WORDS.undo}</Button>
      {onClose && <CloseButton onClose={onClose} />}
    </div>
  );
}

/** One confirmation with Undo for 8 s: "Transcribing…", "Saved as audio · Transcribe", "Deleted"; once, "Always do
 * this? Transcribe every call" [Yes] under it. */
export function CallDoneCard({ done, busy = false, error = null, onUndo, onTranscribe, onAlways, onRuleOffer, onClose }: {
  done: CallDone;
  busy?: boolean;
  error?: string | null;
  onUndo: () => void;
  onTranscribe: () => void;
  onAlways: (value: AfterEachCall) => void;
  /** "Always transcribe calls with Ahmed?" answered (2.0.0-x): Yes, or No. */
  onRuleOffer?: (yes: boolean) => void;
  onClose: CloseCard;
}) {
  const offer = done.offerAlways;
  const rule = !offer && onRuleOffer ? done.offerRule : null;
  const hover = useUndoHover();
  useEscape(true, () => void onClose());
  const moves = useCardMoves(onClose);
  return (
    <section className="el-aftercall el-aftercall--done" data-hit role="status" aria-label={`${doneText(done)} ${cardName(done)}`} data-testid="call-done" {...moves} {...hover}>
      <DoneLine done={done} busy={busy} onUndo={onUndo} onTranscribe={onTranscribe} onClose={onClose} />
      {offer && (
        <div className="el-aftercall__done" data-testid="call-always">
          <span className="el-caption el-secondary el-aftercall__done-text" dir="auto">{alwaysOffer(offer)}</span>
          <Button variant="quiet" size="sm" disabled={busy} onClick={() => onAlways(offer)}>{CALL_WORDS.card_always_yes}</Button>
        </div>
      )}
      {rule && (
        <div className="el-aftercall__done" data-testid="call-rule-offer">
          <span className="el-caption el-secondary el-aftercall__done-text" dir="auto">{ruleOfferText(rule)}</span>
          <Button variant="quiet" size="sm" disabled={busy} onClick={() => onRuleOffer?.(true)}>{CALL_WORDS.card_always_yes}</Button>
          <Button variant="quiet" size="sm" disabled={busy} onClick={() => onRuleOffer?.(false)}>{t("No")}</Button>
        </div>
      )}
      {error && <p className="el-field__error" role="alert">{error}</p>}
    </section>
  );
}

/** Back-to-back calls in one card, never a stack: "3 calls saved as audio · Review", and each call (the newest three)
 * with what happens to it and its Undo, so a choice made just before is never lost. */
export function CallGroupCard({ group, busy = false, error = null, lang, announce = true, onReview, onClose, onUndo, onTranscribe }: {
  group: CallGroup;
  busy?: boolean;
  error?: string | null;
  /** Its words' language when it is said apart from the window's (the small card names it); else the window's. */
  lang?: string;
  /** Whether it is a status itself; the small card's window says it in its one status region instead. */
  announce?: boolean;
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
    <section className="el-aftercall el-aftercall--done" lang={lang} data-hit role={announce ? "status" : undefined} aria-label={headline} data-testid="call-group" {...moves} {...hover}>
      <div className="el-aftercall__done">
        <span className="el-aftercall__done-text el-body-strong el-aftercall__headline" dir="auto">{headline}</span>
        <Button variant="quiet" size="sm" disabled={busy} onClick={onReview}>{CALL_WORDS.grouped_review}</Button>
        <CloseButton onClose={onClose} />
      </div>
      <CallRows calls={calls} busy={busy} onUndo={onUndo} onTranscribe={onTranscribe} />
      {error && <p className="el-field__error" role="alert">{error}</p>}
    </section>
  );
}
