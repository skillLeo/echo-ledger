// A job interview's own parts of Get ready (V23-22, CA-B2): "The job (optional)" and "About you", where a saved CV is
// used again and a new one is offered to be kept ("Save this CV for next time?"). Practice is an interview with one
// box, "The job you want to practise for (optional)". There is no reminder line on the interview box (decision D9).
// PrepForm draws the boxes (prep.ts boxesOf) and this offer.
import { t } from "../../i18n";
import { Button } from "../components";

/** After the first CV attached here: keep it for next time, or not. */
export function SaveCvOffer({ name, busy, onSave, onNotNow }: { name: string; busy: boolean; onSave: () => void; onNotNow: () => void }) {
  return (
    <div className="el-prep-offer" role="group" aria-label={t("Save this CV for next time?")}>
      <span dir="auto">{t("Save this CV for next time?")} <bdi className="el-secondary">{name}</bdi></span>
      <span className="el-prep-offer__actions">
        <Button size="sm" variant="primary" loading={busy} onClick={onSave}>{t("Save")}</Button>
        <Button size="sm" variant="quiet" onClick={onNotNow}>{t("Not now")}</Button>
      </span>
    </div>
  );
}
