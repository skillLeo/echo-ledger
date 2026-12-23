// A practice's end (V23-23), on the practice card and on the card's own practice area: how many questions and minutes,
// what went well, the two to practise again, the pace and filler words against last time; a practice the server stopped
// (API 2.0.0-ax) says why. Each part under a heading of
// its own; a question in English keeps its bullet on the page's side, its words in their own direction.
import { useEffect, useState, type ReactNode } from "react";
import { t, tc } from "../../i18n";
import { practiceStoppedWords, type CardState } from "./card";
import { scriptLang } from "./AssistCardV2";
import { endFillerWords, lastFillerRate, practiceSummary, rememberFillerRate } from "./practice";

/** The practice's minutes so far (at least one), from when it started; none when it never said. */
export function practiceMinutes(startedAt: number | null, now: number = Date.now()): number | null {
  return startedAt ? Math.max(1, Math.round((now - startedAt) / 60_000)) : null;
}

/** A practice's minutes as its end shows them: from its start to when the end came, standing still from then on. */
export function endMinutes(state: Pick<CardState, "startedAt" | "practiceDone">): number | null {
  return practiceMinutes(state.startedAt, state.practiceDone?.endedAt ?? Date.now());
}

/**
 * The end. `again` lists the questions to practise again (the practice card, whose answers had feedback); a card's
 * practice area, which has no feedback to choose them by, leaves them out and puts its buttons under it (`children`).
 */
export function PracticeEnd({ state, minutes, again = true, children }: { state: CardState; minutes: number | null; again?: boolean; children?: ReactNode }) {
  // Last time's rate is read once, before this practice's is kept for the next.
  const [last] = useState(() => lastFillerRate(state.prepId));
  const summary = practiceSummary(state.practiceLog, minutes ?? 0, last);
  useEffect(() => {
    if (summary.fillerRate != null) rememberFillerRate(state.prepId, summary.fillerRate);
    // Once, when the practice is done.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  const asked = state.practiceDone?.asked ?? summary.asked;
  const head = [tc(":count question|:count questions", asked), minutes != null ? tc(":count minute|:count minutes", minutes) : null].filter(Boolean).join(" · ");
  const pace = summary.pace === "calm" ? t("Your pace stayed calm.") : summary.pace === "fast" ? t("Your pace was a bit fast.") : summary.pace === "slow" ? t("Your pace was a bit slow.") : null;
  const fillers = endFillerWords(summary.fillerRate, summary.lastFillerRate);
  const toPractise = again ? summary.again : [];
  return (
    <div className="el-practice__done" data-testid="practice-done" role="status">
      <p className="el-assist__practice-title">{state.practiceDone?.stopped ? t("Practice stopped") : t("Practice done")}</p>
      {state.practiceDone?.stopped && <p dir="auto" data-testid="practice-stopped">{practiceStoppedWords(state.practiceDone.stopped)}</p>}
      <p className="el-caption">{head}</p>
      {summary.wentWell.length > 0 && (
        <section className="el-practice__part">
          <h3 className="el-body-strong el-practice__heading">{t("What went well")}</h3>
          <ul className="el-practice__list">{summary.wentWell.map((w, i) => <li key={i}><span className="el-practice__line" dir="auto">{w}</span></li>)}</ul>
        </section>
      )}
      {toPractise.length > 0 && (
        <section className="el-practice__part">
          <h3 className="el-body-strong el-practice__heading">{t("Practice these again")}</h3>
          <ul className="el-practice__list">{toPractise.map((r) => <li key={r.id}><span className="el-practice__line" dir="auto" lang={scriptLang(r.text)}>{r.text}</span></li>)}</ul>
        </section>
      )}
      {(pace || fillers) && <p className="el-practice__part" dir="auto">{[pace, fillers].filter(Boolean).join(" ")}</p>}
      {children}
    </div>
  );
}
