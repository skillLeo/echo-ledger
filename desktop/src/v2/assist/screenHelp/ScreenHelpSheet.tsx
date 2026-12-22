// The first time screen help is turned on, on the card or in Settings: what it does in three lines, then Turn on or Not
// now. No warning line (the owner's plan D9). On the card it sits in the card (the card's window never takes the
// keyboard or the screen); in Settings it is a dialog.
import { useId } from "react";
import { t } from "../../../i18n";
import { Button, Dialog } from "../../components";
import { SHEET_LINES } from "./screenHelp";

/** Remembered once the first-time sheet was answered with Turn on (this computer; the card and Settings share it). */
export const INTRO_KEY = "echoledger-screen-help-intro";

export function introSeen(): boolean {
  try {
    return localStorage.getItem(INTRO_KEY) === "1";
  } catch {
    return false;
  }
}

/** The sheet answered with Turn on: it never shows again on this computer. */
export function rememberIntro(): void {
  try {
    localStorage.setItem(INTRO_KEY, "1");
  } catch {
    // A private window keeps nothing: the sheet shows again next time.
  }
}

export function ScreenHelpSheet({ dialog = false, open = true, onDone }: {
  /** Settings' dialog; the card's own panel otherwise. */
  dialog?: boolean;
  open?: boolean;
  /** Turn on (true) or Not now (false). */
  onDone: (turnOn: boolean) => void;
}) {
  const id = useId();
  if (!open) return null;
  const lines = (
    <ul className="el-sh__sheet-lines">
      {SHEET_LINES.map((line) => <li key={line}>{t(line)}</li>)}
    </ul>
  );
  // The main button last, as every dialog of the app.
  const buttons = (
    <>
      <Button size={dialog ? undefined : "sm"} variant="quiet" onClick={() => onDone(false)}>{t("Not now")}</Button>
      <Button size={dialog ? undefined : "sm"} variant="primary" onClick={() => onDone(true)}>{t("Turn on")}</Button>
    </>
  );
  if (dialog) return <Dialog open title={t("Turn on screen help?")} onClose={() => onDone(false)} actions={buttons}>{lines}</Dialog>;
  return (
    <div className="el-sh__sheet" role="group" aria-labelledby={`${id}-title`}>
      <h2 className="el-sh__sheet-title" id={`${id}-title`}>{t("Turn on screen help?")}</h2>
      {lines}
      <div className="el-sh__sheet-actions">{buttons}</div>
    </div>
  );
}
