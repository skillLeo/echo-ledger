// "How Call Assistant works" (V23-22, CA-B1's first run): on the first visit, about 75 words and the three steps, with
// OK, Try a practice first and Check my setup (V23-27). Once closed it stays closed on this computer.
import { useId } from "react";
import { t } from "../../i18n";
import { Button, Icon, Icons } from "../components";

export const HOW_IT_WORKS_WORDS =
  "Call Assistant helps you in job interviews and client calls. Before the call, tell it what you know: type, attach files or send a voice note, in any language. Press Get ready and it prepares your opening, the questions they may ask and short answers in your own words. During the call it listens and shows lines you can say, on a private card hidden from screen share. You can practise out loud first; no call is recorded.";

export const HOW_IT_WORKS_STEPS = ["Tell it about the call.", "Get ready.", "Start the call. It listens and helps."] as const;

/** `onCheck`: the first-run card's Check my setup (V23-27), the one place a first-run card opens it from. */
export function HowItWorks({ onOk, onPractice, onCheck }: { onOk: () => void; onPractice: () => void; onCheck?: () => void }) {
  const id = useId();
  return (
    <section className="el-how" aria-labelledby={id} data-testid="how-it-works">
      <span className="el-how__icon" aria-hidden="true"><Icon icon={Icons.HeadsetIcon} size="lg" /></span>
      <div className="el-how__text">
        <h2 className="el-title-s" id={id} dir="auto">{t("How Call Assistant works")}</h2>
        <p className="el-secondary" dir="auto">{t(HOW_IT_WORKS_WORDS)}</p>
        <ol className="el-how__steps">
          {HOW_IT_WORKS_STEPS.map((step) => <li key={step} dir="auto">{t(step)}</li>)}
        </ol>
        <div className="el-how__actions">
          <Button variant="primary" onClick={onOk}>{t("OK")}</Button>
          <Button variant="secondary" icon={Icons.PracticeIcon} onClick={onPractice}>{t("Try a practice first")}</Button>
          {onCheck && <Button variant="quiet" onClick={onCheck}>{t("Check my setup")}</Button>}
        </div>
      </div>
    </section>
  );
}
