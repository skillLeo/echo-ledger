// Cancel this change (contract 2.0.0-ap): the plan change waiting to start is cancelled, after "Stay on :plan?". A quiet
// red text button, as the web's; the question's buttons are Keep the change and Cancel this change. On success the
// plan is read again and "Change cancelled" is said; otherwise why not, in the window's words.
import { useState } from "react";
import { api, errorMessage } from "../../lib/ipc";
import { noteUpgradeRequest, refreshEntitlements } from "../../lib/entitlements";
import { cancelRefusalLine } from "../../lib/planChange";
import { Button, Dialog } from "../components";
import { lineDir, t } from "../../i18n";
import "./plan.css";

/** `plan`: the plan in use (the one the person stays on); `onCancelled`: after the change is cancelled. */
export function CancelChange({ plan, onCancelled }: { plan: string; onCancelled?: () => void }) {
  const [state, setState] = useState<"ask" | "busy" | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const close = () => {
    setState(null);
    setProblem(null);
  };
  const cancel = async () => {
    setState("busy");
    setProblem(null);
    try {
      const answer = await api.cancelPlanChange();
      void refreshEntitlements();
      if (answer.result === "cancelled") {
        noteUpgradeRequest(answer.request);
        close();
        onCancelled?.();
        return;
      }
      setProblem(cancelRefusalLine(answer));
    } catch (err) {
      setProblem(errorMessage(err));
    }
    setState("ask");
  };
  return (
    <>
      <Button variant="quiet" className="el-button--quiet-danger" onClick={() => { setProblem(null); setState("ask"); }}>{t("Cancel this change")}</Button>
      {state && (
        <Dialog open alert title={t("Stay on :plan?", { plan })}
          description={t("The change is cancelled and nothing else changes. If you paid for it, write to us and we will refund it.")}
          onClose={close}
          actions={<>
            {problem && <p dir={lineDir(problem)} className="el-field__error" role="alert">{problem}</p>}
            <Button onClick={close}>{t("Keep the change")}</Button>
            <Button variant="danger" loading={state === "busy"} onClick={() => void cancel()}>{t("Cancel this change")}</Button>
          </>} />
      )}
    </>
  );
}
