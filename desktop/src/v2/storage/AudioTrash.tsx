// A recording whose audio Free up space sent to the Trash (contract 2.0.0-al, `audio_deleted_at`): the page says so in
// place of the player, with Restore audio. Once the Trash let go of it (`409 audio_gone`) the audio is gone for good and
// the line says that, without the button. The transcript, notes and screens stay either way.
import { useState } from "react";
import { api, AUDIO_GONE_TEXT, errorMessage, type LibraryItem } from "../../lib/ipc";
import { Button, Icon, Icons } from "../components";
import { lineDir, t, useLanguage } from "../../i18n";
import "./storage.css";

export type AudioTrashState = "trash" | "gone";

/** Whether a recording's audio is in the Trash now (its own field, or what this page learnt since). */
export const audioInTrash = (item: Pick<LibraryItem, "audio_deleted_at">): boolean => !!item.audio_deleted_at;

/** The line in place of the player; `onRestored` hears the recording once its audio is back. */
export function AudioTrashLine({ id, state, onRestored, onGone, say }: {
  id: string;
  state: AudioTrashState;
  onRestored: (item: LibraryItem) => void;
  onGone: () => void;
  /** Tells the person what happened (the page's message line). */
  say?: (text: string, error?: boolean) => void;
}) {
  useLanguage();
  const [busy, setBusy] = useState(false);
  const restore = async () => {
    setBusy(true);
    try {
      const item = await api.restoreAudio(id);
      say?.(t("Audio restored"));
      onRestored(item);
    } catch (e) {
      const message = errorMessage(e);
      if (message === AUDIO_GONE_TEXT) onGone();
      else say?.(message === "" ? t("The audio couldn't be restored. Try again.") : message, true);
    } finally {
      setBusy(false);
    }
  };
  const text = state === "gone" ? t("This audio was deleted for good. The transcript stays.") : t("Audio is in the Trash. The transcript stays.");
  return (
    <div className="el-audio-trash" data-testid="audio-trash" data-state={state} role="status">
      <span className="el-audio-trash__icon" aria-hidden="true"><Icon icon={state === "gone" ? Icons.InfoIcon : Icons.TrashIcon} /></span>
      <span className="el-audio-trash__text" dir={lineDir(text)}>{text}</span>
      {state === "trash" && (
        <Button size="sm" variant="secondary" loading={busy} loadingLabel={t("Restoring…")} onClick={() => void restore()}>{t("Restore audio")}</Button>
      )}
    </div>
  );
}
