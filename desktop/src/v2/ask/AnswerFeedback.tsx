// What a person says about an AI answer, on Ask and on the Live Assist card (Google Play's AI content rule: a way to
// report an answer without leaving the app): Helpful / Not helpful, and "Report this answer" with a reason (Wrong,
// Harmful, Offensive, Other) and an optional note. Sent by the core (`ai_feedback`, POST /api/v1/ai-feedback) with the
// answer's first 2 000 characters, never the conversation around it. Small and quiet: the answer stays the point.
// On the card (`compact`) a report is one tap on its reason and has no note: the card's window never takes the keyboard,
// so the call app keeps its focus.
import { useId, useRef, useState } from "react";
import { api, type FeedbackRating, type FeedbackReason, type FeedbackSurface } from "../../lib/ipc";
import { useLanguage, wordsIn, type Lang } from "../../i18n";
import { Button, Icons, Radio, TextArea } from "../components";

/** The longest note, as the server takes it. */
export const NOTE_MAX = 500;
/** The most of the answer sent with it. */
export const EXCERPT_MAX = 2000;

/** The reasons, in the window's language. */
export function reasons(lang?: Lang): { value: FeedbackReason; label: string }[] {
  const { t } = wordsIn(lang);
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

export function AnswerFeedback({ surface, answer, compact = false, lang }: {
  surface: FeedbackSurface;
  /** The answer as shown: its first 2 000 characters go with what is said. */
  answer: string;
  /** The Live Assist card: icons and a one-tap reason, no note. */
  compact?: boolean;
  /** Its words' language: the window's when left out; "en" on classic's English Projects page. */
  lang?: Lang;
}) {
  useLanguage();
  const { t } = wordsIn(lang);
  const [rating, setRating] = useState<FeedbackRating | null>(null);
  const [rateState, setRateState] = useState<Sent>("idle");
  const [reporting, setReporting] = useState(false);
  const [reason, setReason] = useState<FeedbackReason | null>(null);
  const [note, setNote] = useState("");
  const [reportState, setReportState] = useState<Sent>("idle");
  const [reported, setReported] = useState(false);
  /** The reasons' radios: their own name, so two answers' reports on one page never share one. */
  const reasonName = useId();
  /** The latest thumb asked for (the newest choice wins), and the newest one the server took and which it was. */
  const lastAsked = useRef(0);
  const takenAt = useRef(0);
  const taken = useRef<FeedbackRating | null>(null);

  const rate = (next: FeedbackRating) => {
    if (rating === next) return;
    const asked = ++lastAsked.current;
    setRating(next);
    setRateState("sending");
    api.aiFeedback({ surface, rating: next, answerExcerpt: excerpt(answer) }).then(
      () => {
        // An older reply coming after a newer one's never stands over it.
        if (asked >= takenAt.current) {
          takenAt.current = asked;
          taken.current = next;
        }
        if (asked === lastAsked.current) setRateState("idle");
      },
      () => {
        // Only the newest choice's answer counts: an older one failing says nothing about what is on screen now.
        if (asked !== lastAsked.current) return;
        setRating(taken.current);
        setRateState("failed");
      },
    );
  };
  /** A report starts afresh: a thumb's error belongs to the thumbs and goes. */
  const startReport = () => {
    if (rateState === "failed") setRateState("idle");
    setReporting(true);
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

  const rateFailed = rateState === "failed";
  const reportFailed = reportState === "failed";
  // A sent report's thanks always shows; a thumb's only while nothing about the thumbs failed.
  const thanks = reported ? t("Thanks. We'll look at this answer.") : rating && rateState === "idle" ? t("Thanks for telling us.") : null;
  const cls = `el-feedback${compact ? " el-feedback--compact" : ""}`;

  if (reporting && compact) {
    // One tap on the reason sends it; the card keeps its size (the row wraps like the actions).
    return (
      <div className={cls} role="group" aria-label={t("Report this answer")}>
        <span className="el-caption">{t("What's wrong?")}</span>
        {reasons(lang).map((r) => (
          <Button key={r.value} size="sm" loading={reportState === "sending" && reason === r.value} onClick={() => send(r.value)}>{r.label}</Button>
        ))}
        <Button size="sm" variant="quiet" onClick={cancel}>{t("Cancel")}</Button>
        {reportFailed && <span className="el-field__error" role="alert">{t("Couldn't send. Try again.")}</span>}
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
          // On the card the short word, its whole name for assistive tools and the tooltip.
          <Button size="sm" variant="quiet" aria-expanded={reporting} onClick={() => (reporting ? cancel() : startReport())}
            {...(compact ? { "aria-label": t("Report this answer"), title: t("Report this answer"), className: "el-feedback__report-word" } : {})}>
            {compact ? t("Report") : t("Report this answer")}
          </Button>
        )}
        {thanks && (reported || !rateFailed) && <span className="el-caption" role="status">{thanks}</span>}
        {rateFailed && <span className="el-field__error" role="alert">{t("Couldn't send. Try again.")}</span>}
      </div>
      {reporting && (
        <div className="el-feedback__report">
          <fieldset className="el-radio-group">
            <legend>{t("What's wrong with this answer?")}</legend>
            {reasons(lang).map((r) => (
              <Radio key={r.value} name={reasonName} value={r.value} label={r.label} checked={reason === r.value} onChange={() => setReason(r.value)} />
            ))}
          </fieldset>
          <TextArea label={t("Add a note (optional)")} value={note} rows={2} maxLength={NOTE_MAX} onChange={(e) => setNote(e.target.value)} />
          <div className="el-feedback__row">
            <Button size="sm" variant="primary" disabled={!reason} loading={reportState === "sending"} loadingLabel={t("Sending…")} onClick={() => send()}>
              {t("Send report")}
            </Button>
            <Button size="sm" variant="quiet" onClick={cancel}>{t("Cancel")}</Button>
            {reportFailed && <span className="el-field__error" role="alert">{t("Couldn't send. Try again.")}</span>}
          </div>
        </div>
      )}
    </div>
  );
}
