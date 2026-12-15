// The "Storage full" sheet (STO-C, as the phone's): once a day while the account's storage is full, over whatever page is
// open. It says what happens to new recordings (they stay on this computer and upload later; with the safety net off,
// calls aren't recorded at all) and offers Free up space, Get more storage (Upgrade when the plan takes no add-ons) and
// Not now. The day it was answered is kept on this computer, so a restart doesn't bring it back the same day.
import { useEffect, useState } from "react";
import type { StorageSpace } from "../../lib/ipc";
import { fullSheetDue, getMoreLabel, noteFullSheet, openFreeUp, safetyNetOff } from "../../lib/storage";
import { Button, Dialog } from "../components";
import { t, useLanguage } from "../../i18n";

export function StorageFullSheet({ space, onGetMore }: { space: StorageSpace | null | undefined; onGetMore: () => void }) {
  useLanguage();
  // Asked once per storage answer that says full: shown at most once a day, and closed for this run once answered.
  const [open, setOpen] = useState(() => fullSheetDue(space));
  const due = fullSheetDue(space);
  useEffect(() => {
    if (due) setOpen(true);
  }, [due]);
  if (!open || !space) return null;
  // Answered (any button, Esc): not again today. Kept on the answer, not on the showing, so a page drawn again before
  // the person saw it (the window's first moments) still shows it.
  const close = () => {
    noteFullSheet();
    setOpen(false);
  };
  const body = safetyNetOff(space)
    ? t("New calls aren't recorded until you free up space or get more storage.")
    : t("New recordings stay on this computer and upload once you free up space or get more storage.");
  return (
    <div className="el-root el-embedded">
      <Dialog open title={t("Storage full")} description={body} onClose={close} actions={<>
        <Button onClick={close}>{t("Not now")}</Button>
        <Button onClick={() => {
          close();
          onGetMore();
        }}>{getMoreLabel(space)}</Button>
        <Button variant="primary" onClick={() => {
          close();
          openFreeUp();
        }}>{t("Free up space")}</Button>
      </>} />
    </div>
  );
}
