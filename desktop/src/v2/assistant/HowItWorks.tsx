// "How Call Assistant works" (V23-22, CA-B1's first run): on the first visit, a plain card with the three steps, OK,
// Try a practice first and Check my setup (V23-27). The page's line above it already says what Call Assistant is. Once
// closed it stays closed on this computer, and it never shows during a call (the call's own row is what matters then).
import { useId } from "react";
import { t } from "../../i18n";
import { Button, Icons } from "../components";

export const HOW_IT_WORKS_STEPS = ["Tell it about the call.", "Get ready.", "Start the call. It listens and helps."] as const;

/** `onCheck`: the first-run card's Check my setup (V23-27), the one place a first-run card opens it from. */
export function HowItWorks({ onOk, onPractice, onCheck }: { onOk: () => void; onPractice: () => void; onCheck?: () => void }) {
  const id = useId();
  return (
    <section className="el-card el-how" aria-labelledby={id} data-testid="how-it-works">
      <h2 className="el-title-s" id={id} dir="auto">{t("How Call Assistant works")}</h2>
      <ol className="el-how__steps">
        {HOW_IT_WORKS_STEPS.map((step) => <li key={step} dir="auto">{t(step)}</li>)}
      </ol>
      <div className="el-how__actions">
        <Button variant="secondary" onClick={onOk}>{t("OK")}</Button>
        <Button variant="quiet" icon={Icons.PracticeIcon} onClick={onPractice}>{t("Try a practice first")}</Button>
        {onCheck && <Button variant="quiet" onClick={onCheck}>{t("Check my setup")}</Button>}
      </div>
    </section>
  );
}
