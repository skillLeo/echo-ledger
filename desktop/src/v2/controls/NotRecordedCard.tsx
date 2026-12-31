// The after-call card of a detected call the core did not record (STO-C): the storage is full and the plan keeps
// nothing on this computer, so nothing was recorded and there is no recording to choose for. It says "Not recorded ·
// storage full", with Free up space (the main window, on the sheet) as the one filled button and a quiet Not now. Its
// ×, Esc and two fingers sideways are Not now too, and a press that moves drags it, as the other after-call cards. The
// core takes it away after its time (after_call.rs, REFUSED_SECONDS). In the larger card's look, or the small card's
// (UX-12) when that is what shows; in the window's language (ReviewApp follows the main window's).
import { useState } from "react";
import { api, errorMessage, type CallRefused } from "../../lib/ipc";
import { useEscape } from "../../lib/callChoice";
import { useCardMoves, type CardMoves } from "../../lib/afterCallCard";
import { PILL_NOT_RECORDED } from "../../lib/storage";
import { t } from "../../i18n";
import { Button, Icons } from "../components";

export function NotRecordedCard({ refused, compact, onGone }: {
  refused: CallRefused;
  /** The small card's look (the core's `compact`). */
  compact: boolean;
  /** Answered: the window drops it before the core's next state. */
  onGone: () => void;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const answer = async (freeUp: boolean) => {
    if (busy) return;
    setBusy(true);
    setError(null);
    try {
      await api.afterCallRefused(freeUp);
      onGone();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  };
  useEscape(!busy, () => void answer(false));
  const moves = useCardMoves(() => answer(false));
  const parts = { refused, busy, error, moves, onAnswer: (freeUp: boolean) => void answer(freeUp) };
  return compact ? <SmallCard {...parts} /> : <LargerCard {...parts} />;
}

interface Parts {
  refused: CallRefused;
  busy: boolean;
  error: string | null;
  moves: CardMoves;
  onAnswer: (freeUp: boolean) => void;
}

/** The ×: Not now, as every after-call card has one. */
function CloseButton({ className, busy, onAnswer }: { className: string } & Pick<Parts, "busy" | "onAnswer">) {
  return <Button variant="quiet" size="sm" icon={Icons.CloseIcon} className={className} aria-label={t("Close")} title={t("Close")} disabled={busy} onClick={() => onAnswer(false)} />;
}

/** Not now, quiet, at the start; Free up space, the one filled button, at the end. */
function Buttons({ busy, onAnswer }: { busy: boolean; onAnswer: (freeUp: boolean) => void }) {
  return (
    <>
      <Button variant="quiet" size="sm" disabled={busy} onClick={() => onAnswer(false)}>{t("Not now")}</Button>
      <Button variant="primary" size="sm" disabled={busy} onClick={() => onAnswer(true)}>{t("Free up space")}</Button>
    </>
  );
}

/** The larger card's look. */
function LargerCard({ refused, busy, error, moves, onAnswer }: Parts) {
  const line = t(PILL_NOT_RECORDED);
  return (
    <div className="el-root el-embedded el-aftercall-stack">
      <section className="el-aftercall" data-hit role="alert" aria-label={line} data-testid="call-not-recorded" data-source={refused.sourceApp} {...moves}>
        <div className="el-aftercall__done">
          <p className="el-aftercall__done-text" dir="auto"><span className="el-aftercall__title">{line}</span></p>
          <CloseButton className="el-aftercall__close" busy={busy} onAnswer={onAnswer} />
        </div>
        {error && <p className="el-field__error" role="alert">{error}</p>}
        <div className="el-aftercall__actions"><Buttons busy={busy} onAnswer={onAnswer} /></div>
      </section>
    </div>
  );
}

/** The small card's look (UX-12). */
function SmallCard({ refused, busy, error, moves, onAnswer }: Parts) {
  const line = t(PILL_NOT_RECORDED);
  return (
    <div className="el-root el-embedded el-mini-stack">
      <section className="el-mini el-mini--refused" data-hit role="alert" aria-label={line} data-testid="call-not-recorded" data-source={refused.sourceApp} {...moves}>
        <div className="el-mini__row">
          <span className="el-mini__text el-body-strong" dir="auto">{line}</span>
          <CloseButton className="el-mini__close" busy={busy} onAnswer={onAnswer} />
        </div>
        <div className="el-mini__row el-mini__actions"><Buttons busy={busy} onAnswer={onAnswer} /></div>
        {error && <p className="el-mini__status el-mini__error" role="alert">{error}</p>}
      </section>
    </div>
  );
}
