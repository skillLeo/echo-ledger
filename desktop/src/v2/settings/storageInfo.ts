// What the storage is (GET /api/storage), for the pages and cards that show it, read again when it changed here: Keep
// recordings for (RET-01) changes the days recordings are kept, which Storage and the profile card say.
import { useEffect, useState } from "react";
import { api, errorMessage, type StorageInfo } from "../../lib/ipc";

/** Said when the days recordings are kept changed here (Keep recordings for): what shows the storage reads it again. */
export const STORAGE_CHANGED_EVENT = "echoledger:storage-changed";
export function storageChanged(): void {
  window.dispatchEvent(new Event(STORAGE_CHANGED_EVENT));
}

/** GET /api/storage, read again when it changed here (`storageChanged`). */
export function useStorageInfo(): { info: StorageInfo | null | undefined; error: string | null } {
  const [info, setInfo] = useState<StorageInfo | null | undefined>(undefined);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    let live = true;
    const read = () => api.storage().then((s) => {
      if (!live) return;
      setInfo(s ?? null);
      setError(null);
    }, (e) => {
      if (!live) return;
      setInfo((known) => known ?? null);
      setError(errorMessage(e));
    });
    read();
    window.addEventListener(STORAGE_CHANGED_EVENT, read);
    return () => {
      live = false;
      window.removeEventListener(STORAGE_CHANGED_EVENT, read);
    };
  }, []);
  return { info, error };
}
