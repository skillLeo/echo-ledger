// Free up space (STO-C, PLAN_STORAGE §2): one guided sheet with a preview of what each choice frees before anything
// happens. Old audio of transcribed recordings (older than 30 to 365 days, previewed again on each change), the audio
// of large imported files already transcribed, and Empty Trash. Audio goes to the Trash (transcripts, notes and screens
// stay; its space comes back once the Trash is emptied); emptying the Trash is for good, so it says so and asks once
// more. The button says what the press does: "Move 1.4 GB to Trash" for audio, "Free 30 MB" for what is free at once
// (the server empties the Trash first, so audio sent there by the same press waits for the next time). It is off with
// nothing chosen.
import { useEffect, useRef, useState } from "react";
import { api, errorMessage, type FreeUp } from "../../lib/ipc";
import type { Notify } from "../../lib/notice";
import {
  chosenSpace, choiceLine, closeFreeUp, freedText, freeUpLabel, freeUpRequest, nothingToFree, OLD_AUDIO_DAYS, OLD_AUDIO_DEFAULT, previewAll, sizeText, useFreeUpRequest,
  type FreeUpChoice,
} from "../../lib/storage";
import { Banner, Button, Checkbox, Dialog, EmptyState, Icons, Loading, Select, SkeletonRow } from "../components";
import { lineDir, t, tc, useLanguage } from "../../i18n";
import "./storage.css";

type Preview = { state: "loading" } | { state: "error"; message: string } | { state: "ready"; value: FreeUp };

/** What each choice is called. */
function choiceTitle(choice: FreeUpChoice): string {
  switch (choice) {
    case "old_audio": return t("Delete old audio of transcribed recordings");
    case "large_imports": return t("Delete audio of large imported files you've already transcribed");
    case "empty_trash": return t("Empty Trash");
  }
}

/** The window's one Free up space sheet, opened with `openFreeUp()` (lib/storage). */
export function FreeUpHost({ notify }: { notify: Notify }) {
  const request = useFreeUpRequest();
  useLanguage();
  if (!request) return null;
  // In the new design's frame (its fonts and colours) wherever the window is drawn, as its other sheets are.
  return <div className="el-root el-embedded"><FreeUpSheet key={request} notify={notify} onClose={closeFreeUp} /></div>;
}

export function FreeUpSheet({ notify, onClose }: { notify: Notify; onClose: () => void }) {
  const [days, setDays] = useState<number>(OLD_AUDIO_DEFAULT);
  const [preview, setPreview] = useState<Preview>({ state: "loading" });
  // Audio first (it can be restored from the Trash); emptying the Trash is for good, so it is never chosen for the person.
  const [chosen, setChosen] = useState<ReadonlySet<FreeUpChoice>>(() => new Set<FreeUpChoice>(["old_audio", "large_imports"]));
  const [confirming, setConfirming] = useState(false);
  const [busy, setBusy] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const asked = useRef(0);

  useEffect(() => {
    const mine = ++asked.current;
    setPreview((was) => (was.state === "ready" ? was : { state: "loading" }));
    api.freeUp(previewAll(days)).then(
      (value) => mine === asked.current && setPreview({ state: "ready", value }),
      (e) => mine === asked.current && setPreview({ state: "error", message: errorMessage(e) }),
    );
  }, [days, attempt]);

  const value = preview.state === "ready" ? preview.value : null;
  const space = chosenSpace(value, chosen);
  const none = space.now + space.later === 0;
  const permanent = !!value && chosen.has("empty_trash") && value.items.empty_trash.count > 0 && value.items.empty_trash.permanent;
  const nothing = nothingToFree(value);

  const toggle = (choice: FreeUpChoice, on: boolean) => {
    setConfirming(false);
    setChosen((was) => {
      const next = new Set(was);
      if (on) next.add(choice);
      else next.delete(choice);
      return next;
    });
  };
  const apply = async () => {
    if (!value || none || busy) return;
    if (permanent && !confirming) {
      setConfirming(true);
      return;
    }
    // Only the choices that have something to free are sent.
    const sent = new Set([...chosen].filter((c) => value.items[c].count > 0));
    setBusy(true);
    try {
      const done = await api.freeUp(freeUpRequest(sent, days, false));
      notify(freedText(done, sent), false, { kind: "account", section: "storage" });
      onClose();
    } catch (e) {
      notify(errorMessage(e), true);
      setBusy(false);
    }
  };

  const actions = nothing ? <Button variant="primary" onClick={onClose}>{t("Done")}</Button> : (
    <>
      <Button onClick={confirming ? () => setConfirming(false) : onClose} disabled={busy}>{confirming ? t("Back") : t("Cancel")}</Button>
      <Button variant={confirming ? "danger" : "primary"} disabled={!value || none} loading={busy} loadingLabel={permanent ? t("Freeing…") : t("Moving…")}
        onClick={() => void apply()} data-testid="free-up-apply">
        {!confirming ? freeUpLabel(space) : space.now > 0 ? t("Empty Trash and free :size", { size: sizeText(space.now) }) : t("Empty Trash")}
      </Button>
    </>
  );
  const note = t("Audio goes to the Trash. Transcripts, notes and screens stay.");
  return (
    <Dialog open title={t("Free up space")} description={nothing ? undefined : note} onClose={onClose} actions={actions} alert={confirming}>
      <div className="el-freeup" data-testid="free-up-sheet">
        {preview.state === "loading" && (
          <Loading label={t("Checking what can be freed")}><SkeletonRow end={false} /><SkeletonRow end={false} /><SkeletonRow end={false} /></Loading>
        )}
        {preview.state === "error" && (
          <EmptyState tone="error" icon={Icons.WarningIcon} title={t("Couldn't check what can be freed")} body={preview.message}
            action={<Button onClick={() => setAttempt((n) => n + 1)}>{t("Try again")}</Button>} />
        )}
        {value && nothing && (
          <EmptyState icon={Icons.ReadyIcon} title={t("Nothing to free")} body={t("Old audio and the Trash are already clear.")} />
        )}
        {value && !nothing && !confirming && (
          <ul className="el-freeup__choices" aria-label={t("What to free")}>
            {(["old_audio", "large_imports", "empty_trash"] as const).map((choice) => {
              const item = value.items[choice];
              const line = choiceLine(choice, item);
              const hint = choice === "empty_trash" && item.count > 0 && item.permanent ? `${line} · ${t("Can't be undone")}` : line;
              return (
                <li key={choice} className="el-freeup__choice" data-choice={choice}>
                  <Checkbox label={choiceTitle(choice)} hint={<span dir={lineDir(hint)}>{hint}</span>} checked={chosen.has(choice) && item.count > 0}
                    disabled={item.count === 0 || busy} onChange={(e) => toggle(choice, e.currentTarget.checked)} />
                  {choice === "old_audio" && (
                    <div className="el-freeup__days">
                      <Select label={t("Older than")} value={String(days)} disabled={busy} onChange={(v) => setDays(Number(v))}
                        options={OLD_AUDIO_DAYS.map((d) => ({ value: String(d), label: tc(":count day|:count days", d) }))} />
                    </div>
                  )}
                </li>
              );
            })}
          </ul>
        )}
        {value && !nothing && !confirming && space.later > 0 && (
          <p className="el-caption el-secondary el-freeup__later" dir="auto">
            {permanent ? t("The audio's space comes back the next time the Trash is emptied.") : t("The space comes back when the Trash is emptied.")}
          </p>
        )}
        {value && confirming && (
          <Banner tone="danger" icon={Icons.WarningIcon} live={false}>
            {t("Everything in the Trash is deleted for good. This can't be undone.")}
          </Banner>
        )}
      </div>
    </Dialog>
  );
}
