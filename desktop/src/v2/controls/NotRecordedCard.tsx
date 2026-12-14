// The after-call card of a detected call the core did not record (STO-C): the storage is full and the plan keeps
// nothing on this computer, so nothing was recorded and there is no recording to choose for. It says "Not recorded ·
// storage full", with Free up space (the main window, on the sheet) as the one filled button and a quiet Not now; Esc
// is Not now. The core takes it away after its time (after_call.rs, REFUSED_SECONDS). In the larger card's look, or the
// small card's (UX-12) when that is what shows.
import { useEffect, useState } from "react";
import { api, errorMessage, type CallRefused } from "../../lib/ipc";
import { useEscape } from "../../lib/callChoice";
import { PILL_NOT_RECORDED } from "../../lib/storage";
import { setLanguage, t } from "../../i18n";
import { keptWindowLanguage, useKeptLanguage } from "../../i18n/language";
import { Button } from "../components";

export function NotRecordedCard({ refused, compact, onGone }: {
  refused: CallRefused;
  /** The small card's look (the core's `compact`), which speaks the main window's language. */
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
  const parts = { refused, busy, error, onAnswer: (freeUp: boolean) => void answer(freeUp) };
  return compact ? <SmallCard {...parts} /> : <LargerCard {...parts} />;
}

interface Parts {
  refused: CallRefused;
  busy: boolean;
  error: string | null;
  onAnswer: (freeUp: boolean) => void;
}

/** Not now, quiet, at the start; Free up space, the one filled button, at the end. */
function Buttons({ busy, onAnswer, words }: { busy: boolean; onAnswer: (freeUp: boolean) => void; words: (text: string) => string }) {
  return (
    <>
      <Button variant="quiet" size="sm" disabled={busy} onClick={() => onAnswer(false)}>{words("Not now")}</Button>
      <Button variant="primary" size="sm" disabled={busy} onClick={() => onAnswer(true)}>{words("Free up space")}</Button>
    </>
  );
}

/** The larger card's look, in English as the rest of the larger after-call card. */
function LargerCard({ refused, busy, error, onAnswer }: Parts) {
  return (
    <div className="el-root el-embedded el-aftercall-stack">
      <section className="el-aftercall" lang="en" data-hit role="alert" aria-label={PILL_NOT_RECORDED} data-testid="call-not-recorded" data-source={refused.sourceApp}>
        <p className="el-aftercall__title" dir="auto">{PILL_NOT_RECORDED}</p>
        {error && <p className="el-field__error" role="alert">{error}</p>}
        <div className="el-aftercall__actions"><Buttons busy={busy} onAnswer={onAnswer} words={(text) => text} /></div>
      </section>
    </div>
  );
}

/** The small card's look (UX-12), in the main window's language; the window is English again when it goes. */
function SmallCard({ refused, busy, error, onAnswer }: Parts) {
  const lang = useKeptLanguage();
  useEffect(() => () => void setLanguage("en"), []);
  if (lang !== keptWindowLanguage()) return null;
  const line = t(PILL_NOT_RECORDED);
  return (
    <div className="el-root el-embedded el-mini-stack">
      <section className="el-mini el-mini--refused" data-hit role="alert" aria-label={line} data-testid="call-not-recorded" data-source={refused.sourceApp}>
        <div className="el-mini__row">
          <span className="el-mini__text el-body-strong" dir="auto">{line}</span>
        </div>
        <div className="el-mini__row el-mini__actions"><Buttons busy={busy} onAnswer={onAnswer} words={(text) => t(text)} /></div>
        {error && <p className="el-mini__status el-mini__error" role="alert">{error}</p>}
      </section>
    </div>
  );
}
