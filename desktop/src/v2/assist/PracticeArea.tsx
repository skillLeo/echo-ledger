// Practice on the card (V23-08): the question to answer now ("Your turn · Question 2 of 8", the question, Next question),
// and once every question was asked, Practice done with Practice again and Close. The person answers out loud: the
// microphone alone hears them (no recording), and their words go to the relay as their turns.
import { practiceStoppedWords, type CardState } from "./card";
import { Button } from "../components";
import { t } from "../../i18n";

export type PracticeActions = { onNext: () => void; onAgain: () => void; onClose: () => void };

/** The card's practice area; nothing outside a practice. */
export function PracticeArea({ state, actions }: { state: CardState; actions: PracticeActions }) {
  if (!state.practice) return null;
  if (state.practiceDone) {
    // Stopped by the server (API 2.0.0-ax): why; with its Practice time used up, nothing to start again this month.
    const stopped = state.practiceDone.stopped;
    return (
      <div className="el-assist__practice el-assist__practice--done" data-testid="practice-done" role="status">
        <p className="el-assist__practice-title">{stopped ? t("Practice stopped") : t("Practice done")}</p>
        {stopped && <p dir="auto" data-testid="practice-stopped">{practiceStoppedWords(stopped)}</p>}
        <p className="el-caption">{t("Questions asked: :count", { count: state.practiceDone.asked })}</p>
        <div className="el-assist__practice-actions">
          {stopped !== "budget" && <Button size="sm" variant="primary" onClick={actions.onAgain}>{t("Practice again")}</Button>}
          <Button size="sm" variant="quiet" onClick={actions.onClose}>{t("Close")}</Button>
        </div>
      </div>
    );
  }
  const q = state.practiceQuestion;
  if (!q) {
    // Before question 1: it says it is coming; an error that answers it (said in the answer area) lets the person ask
    // again, in the place Next question always has.
    const again = state.connected && state.practiceStuck && !state.practiceAsking;
    return (
      <div className="el-assist__practice" data-testid="practice-waiting" role="status">
        <div className="el-assist__practice-head">
          <p className="el-caption el-assist__practice-turn">{state.connected ? t("Getting your first question…") : t("Connecting…")}</p>
          {again && <Button size="sm" onClick={actions.onNext}>{t("Next question")}</Button>}
        </div>
      </div>
    );
  }
  return (
    <div className="el-assist__practice" data-testid="practice-question">
      {/* Next question at the end of the "Your turn" line: in the same place whatever the question's length, and it waits
          in place once pressed (nothing moves under the pointer). */}
      <div className="el-assist__practice-head">
        <p className="el-caption el-assist__practice-turn">{t("Your turn · Question :index of :total", { index: q.index, total: q.total })}</p>
        <Button size="sm" loading={state.practiceAsking} onClick={actions.onNext}>{t("Next question")}</Button>
      </div>
      {/* Read out as each one comes. */}
      <p className="el-assist__practice-question" dir="auto" aria-live="polite">{q.text}</p>
    </div>
  );
}

/**
 * What the card says while it holds a practice's answer back (V23-08): that the person answers first; "Starting…" beside
 * it while the speech engine is busy; and while the card is muted or paused, that the microphone is muted, with Unmute.
 */
export function PracticeHold({ starting, muted, onUnmute }: { starting: boolean; muted: boolean; onUnmute?: () => void }) {
  if (muted) {
    return (
      <div className="el-assist__practice-hold" role="status">
        <p className="el-caption">{t("Your microphone is muted, so practice can't hear you.")}</p>
        {onUnmute && <Button size="sm" onClick={onUnmute}>{t("Unmute")}</Button>}
      </div>
    );
  }
  return (
    <>
      {starting && <p className="el-assist__listening" role="status"><span className="el-assist__listening-dot" aria-hidden="true" />{t("Starting…")}</p>}
      <p className="el-caption el-assist__practice-hold" role="status">{t("Answer out loud first. A suggestion shows after you've answered.")}</p>
    </>
  );
}
