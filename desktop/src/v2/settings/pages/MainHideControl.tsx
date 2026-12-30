// The end of the main window's row in Screen-share privacy: "Show now" while it is hidden, else how long to hide it for,
// in the app's own menu. "Custom…" asks for the time in a small window. What it sends is components/ShareVisibility.tsx's.
import { useState } from "react";
import { api, errorMessage, type HideFor, type PrivacyStatus } from "../../../lib/ipc";
import { CUSTOM_RANGE, CUSTOM_UNITS, UNIT_WORDS, customMinutes, hideChoices, type CustomUnit } from "../../../components/ShareVisibility";
import { Button, Dialog, Icons, Menu, Select, TextField } from "../../components";
import { t } from "../../../i18n";

export function MainHideControl({ status }: { status: PrivacyStatus | null }) {
  const [custom, setCustom] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  if (!status) return null;
  const hide = (choice: HideFor) => {
    setProblem(null);
    return api.privacyMainHide(choice).then(() => setCustom(false)).catch((e) => setProblem(errorMessage(e)));
  };
  return (
    <>
      {status.mainHide
        ? <Button size="sm" onClick={() => { setProblem(null); void api.privacyMainShow().catch((e) => setProblem(errorMessage(e))); }}>{t("Show now")}</Button>
        : <Menu label={t("Hide from screen shares")} button={{ size: "sm", iconEnd: Icons.ChevronDownIcon, text: t("Hide from screen shares") }}
            items={() => hideChoices(!!status.callDetected).map(({ choice, label }) => ({ label, onPick: () => { if (choice) void hide(choice); else setCustom(true); } }))} />}
      {custom && <CustomTime onClose={() => setCustom(false)} onHide={(minutes) => void hide({ kind: "custom", minutes })} problem={problem} />}
      {problem && !custom && <span className="el-field__error" role="alert">{problem}</span>}
    </>
  );
}

/** Custom…: a number and its unit, 1 minute to 7 days. */
function CustomTime({ onClose, onHide, problem }: { onClose: () => void; onHide: (minutes: number) => void; problem: string | null }) {
  const [amount, setAmount] = useState("30");
  const [unit, setUnit] = useState<CustomUnit>("minutes");
  const minutes = customMinutes(Number(amount), unit);
  const send = () => { if (minutes !== null) onHide(minutes); };
  return (
    <Dialog open title={t("Hide from screen shares")} onClose={onClose}
      actions={<><Button onClick={onClose}>{t("Cancel")}</Button><Button variant="primary" disabled={minutes === null} onClick={send}>{t("Hide")}</Button></>}>
      <form className="el-form el-form--flush" onSubmit={(e) => { e.preventDefault(); send(); }}>
        <div className="el-form__row">
          <TextField label={t("How long")} type="number" inputMode="numeric" min={1} value={amount} onChange={(e) => setAmount(e.target.value)} autoFocus />
          <Select label={t("Unit")} value={unit} options={CUSTOM_UNITS.map(([u]) => ({ value: u, label: UNIT_WORDS[u] }))} onChange={(u) => setUnit(u as CustomUnit)} />
        </div>
        {minutes === null && <p className="el-field__error" role="alert">{t(CUSTOM_RANGE)}</p>}
        {problem && <p className="el-field__error" role="alert">{problem}</p>}
      </form>
    </Dialog>
  );
}
