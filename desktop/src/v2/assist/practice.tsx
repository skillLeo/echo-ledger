// Practice on the card (V23-08): the question to answer now ("Your turn · Question 2 of 8", the question, Next question),
// and once every question was asked, Practice done with Practice again and Close. The person answers out loud: the
// microphone alone hears them (no recording), and their words go to the relay as their turns.
import type { CardState } from "./card";
import { Button } from "../components";
import { t } from "../../i18n";

export type PracticeActions = { onNext: () => void; onAgain: () => void; onClose: () => void };

/** The card's practice area; nothing outside a practice. */
export function PracticeArea({ state, actions }: { state: CardState; actions: PracticeActions }) {
  if (!state.practice) return null;
  if (state.practiceDone) {
    return (
      <div className="el-assist__practice el-assist__practice--done" data-testid="practice-done" role="status">
        <p className="el-assist__practice-title">{t("Practice done")}</p>
        <p className="el-caption">{t("Questions asked: :count", { count: state.practiceDone.asked })}</p>
        <div className="el-assist__practice-actions">
          <Button size="sm" variant="primary" onClick={actions.onAgain}>{t("Practice again")}</Button>
          <Button size="sm" variant="quiet" onClick={actions.onClose}>{t("Close")}</Button>
        </div>
      </div>
    );
  }
  const q = state.practiceQuestion;
  if (!q) {
    // Before question 1: it says it is coming; an error meanwhile (said in the answer area) lets the person ask again.
    const again = state.connected && !!state.error && !state.practiceAsking;
    return (
      <div className="el-assist__practice" data-testid="practice-waiting" role="status">
        {again ? (
          <div className="el-assist__practice-actions">
            <Button size="sm" onClick={actions.onNext}>{t("Next question")}</Button>
          </div>
        ) : (
          <p className="el-caption">{state.connected ? t("Getting your first question…") : t("Connecting…")}</p>
        )}
      </div>
    );
  }
  return (
    <div className="el-assist__practice" data-testid="practice-question">
      <p className="el-caption el-assist__practice-turn">{t("Your turn · Question :index of :total", { index: q.index, total: q.total })}</p>
      {/* Read out as each one comes. */}
      <p className="el-assist__practice-question" dir="auto" aria-live="polite">{q.text}</p>
      <div className="el-assist__practice-actions">
        {/* Waits for the next question once pressed (in place: nothing moves under the pointer). */}
        <Button size="sm" loading={state.practiceAsking} onClick={actions.onNext}>{t("Next question")}</Button>
      </div>
    </div>
  );
}
