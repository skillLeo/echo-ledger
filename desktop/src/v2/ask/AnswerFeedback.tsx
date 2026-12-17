// What a person says about an AI answer, on Ask and on the Live Assist card (Google Play's AI content rule: a way to
// report an answer without leaving the app): Helpful / Not helpful, and "Report this answer" with a reason (Wrong,
// Harmful, Offensive, Other) and an optional note. Sent by the core (`ai_feedback`, POST /api/v1/ai-feedback) with the
// answer's first 2 000 characters, never the conversation around it. Small and quiet: the answer stays the point.
// On the card (`compact`) a report is one tap on its reason and has no note: the card's window never takes the keyboard,
// so the call app keeps its focus.
import { useState } from "react";
import { api, type FeedbackRating, type FeedbackReason, type FeedbackSurface } from "../../lib/ipc";
import { t } from "../../i18n";
import { Button, Icons, Radio, TextArea } from "../components";

/** The longest note, as the server takes it. */
export const NOTE_MAX = 500;
/** The most of the answer sent with it. */
export const EXCERPT_MAX = 2000;

/** The reasons, in the window's language. */
export function reasons(): { value: FeedbackReason; label: string }[] {
  return [
    { value: "wrong", label: t("Wrong") },
    { value: "harmful", label: t("Harmful") },
    { value: "offensive", label: t("Offensive") },
    { value: "other", label: t("Other") },
  ];
}

/** The answer's first `EXCERPT_MAX` characters (letters, never half of one). */
export function excerpt(answer: string): string {
  return Array.from(answer.trim()).slice(0, EXCERPT_MAX).join("");
}

type Sent = "idle" | "sending" | "failed";

export function AnswerFeedback({ surface, answer, compact = false }: {
  surface: FeedbackSurface;
  /** The answer as shown: its first 2 000 characters go with what is said. */
  answer: string;
  /** The Live Assist card: icons and a one-tap reason, no note. */
  compact?: boolean;
}) {
  const [rating, setRating] = useState<FeedbackRating | null>(null);
  const [rateState, setRateState] = useState<Sent>("idle");
  const [reporting, setReporting] = useState(false);
  const [reason, setReason] = useState<FeedbackReason | null>(null);
  const [note, setNote] = useState("");
  const [reportState, setReportState] = useState<Sent>("idle");
  const [reported, setReported] = useState(false);

  const rate = (next: FeedbackRating) => {
    if (rating === next || rateState === "sending") return;
    const before = rating;
    setRating(next);
    setRateState("sending");
    api.aiFeedback({ surface, rating: next, answerExcerpt: excerpt(answer) }).then(
      () => setRateState("idle"),
      () => {
        setRating(before);
        setRateState("failed");
      },
    );
  };
  const send = (why: FeedbackReason | null = reason) => {
    if (!why || reportState === "sending") return;
    setReason(why);
    setReportState("sending");
    const said = compact ? "" : note.trim();
    api.aiFeedback({ surface, reason: why, note: said || undefined, answerExcerpt: excerpt(answer) }).then(
      () => {
        setReportState("idle");
        setReporting(false);
        setReported(true);
      },
      () => setReportState("failed"),
    );
  };
  const cancel = () => {
    setReporting(false);
    setReason(null);
    setNote("");
    setReportState("idle");
  };

  const failed = rateState === "failed" || reportState === "failed";
  const thanks = reported ? t("Thanks. We'll look at this answer.") : rating && rateState === "idle" ? t("Thanks for telling us.") : null;
  const cls = `el-feedback${compact ? " el-feedback--compact" : ""}`;

  if (reporting && compact) {
    // One tap on the reason sends it; the card keeps its size (the row wraps like the actions).
    return (
      <div className={cls} role="group" aria-label={t("Report this answer")}>
        <span className="el-caption">{t("What's wrong?")}</span>
        {reasons().map((r) => (
          <Button key={r.value} size="sm" loading={reportState === "sending" && reason === r.value} onClick={() => send(r.value)}>{r.label}</Button>
        ))}
        <Button size="sm" variant="quiet" onClick={cancel}>{t("Cancel")}</Button>
        {failed && <span className="el-field__error" role="alert">{t("Couldn't send. Try again.")}</span>}
      </div>
    );
  }

  return (
    <div className={cls}>
      <div className="el-feedback__row" role="group" aria-label={t("How was this answer?")}>
        <Button size="sm" variant="quiet" icon={Icons.ThumbUpIcon} aria-label={t("Helpful")} title={t("Helpful")} aria-pressed={rating === "up"}
          onClick={() => rate("up")} />
        <Button size="sm" variant="quiet" icon={Icons.ThumbDownIcon} aria-label={t("Not helpful")} title={t("Not helpful")} aria-pressed={rating === "down"}
          onClick={() => rate("down")} />
        {!reported && (
          <Button size="sm" variant="quiet" aria-expanded={reporting} onClick={() => (reporting ? cancel() : setReporting(true))}>
            {compact ? t("Report") : t("Report this answer")}
          </Button>
        )}
        {thanks && !failed && <span className="el-caption" role="status">{thanks}</span>}
        {failed && !reporting && <span className="el-field__error" role="alert">{t("Couldn't send. Try again.")}</span>}
      </div>
      {reporting && (
        <div className="el-feedback__report">
          <fieldset className="el-radio-group">
            <legend>{t("What's wrong with this answer?")}</legend>
            {reasons().map((r) => (
              <Radio key={r.value} name="el-feedback-reason" value={r.value} label={r.label} checked={reason === r.value} onChange={() => setReason(r.value)} />
            ))}
          </fieldset>
          <TextArea label={t("Add a note (optional)")} value={note} rows={2} maxLength={NOTE_MAX} onChange={(e) => setNote(e.target.value)} />
          <div className="el-feedback__row">
            <Button size="sm" variant="primary" disabled={!reason} loading={reportState === "sending"} loadingLabel={t("Sending…")} onClick={() => send()}>
              {t("Send report")}
            </Button>
            <Button size="sm" variant="quiet" onClick={cancel}>{t("Cancel")}</Button>
            {reportState === "failed" && <span className="el-field__error" role="alert">{t("Couldn't send. Try again.")}</span>}
          </div>
        </div>
      )}
    </div>
  );
}
