// The rail's Activity number from the server (UX-08, BE-04: `GET /api/badge`), the one number the phone and the web
// console show too. Read when the window opens or comes back, whenever the core says Activity changed (its poll, an
// item marked read, Retry all), and when the calls waiting change (a decided call the server counts). A failed read
// (offline, locked, the server busy) keeps the last number; null only before the first read, from a server older than
// the badge, and from a new sign-in until its own number is read, when the window counts its own (lib/badge.ts
// `railBadge`): one account's number never shows for another.
import { useEffect, useState } from "react";
import { api, listenTo, type ActivityBadge, type ActivityItem, type UploadItem } from "../../lib/ipc";
import { failedUploads } from "../../lib/pending";
import { useWindowShown } from "../../lib/visibility";

const valid = (b: unknown): b is ActivityBadge =>
  !!b && typeof b === "object" && typeof (b as ActivityBadge).count === "number" && Number.isFinite((b as ActivityBadge).count);

/** `signIn`: the core's id for this sign-in (AppStatus.signIn); a new one starts again from nothing. */
export function useActivityBadge(signedIn: boolean, signIn: string | null = null): ActivityBadge | null {
  const [badge, setBadge] = useState<ActivityBadge | null>(null);
  const shown = useWindowShown();
  useEffect(() => {
    setBadge(null);
  }, [signIn]);
  useEffect(() => {
    if (!signedIn) {
      setBadge(null);
      return;
    }
    if (!shown) return;
    let alive = true;
    const read = () => api.badge().then((b) => alive && setBadge(valid(b) ? b : null), () => undefined);
    void read();
    const uns = [listenTo("activity:updated", () => void read()), listenTo("pending:changed", () => void read())];
    return () => {
      alive = false;
      for (const un of uns) un.then((f) => f()).catch(() => undefined);
    };
  }, [signedIn, shown, signIn]);
  return badge;
}

/**
 * How many recordings of this account failed to upload on this computer and aren't in the server's number (`railBadge`'s
 * failedHere): not another account's, which wait for their own sign-in, and not one Activity has a line of the server's
 * for (`items`: the server counts that itself while it is unread). `failed`: how many the core knows of (AppStatus);
 * the list is read only while there are some, and again when the uploads change. A list that can't be read counts none.
 */
export function useFailedHere(failed: number, items: readonly Pick<ActivityItem, "kind" | "resolved" | "session_id">[], signIn: string | null = null): number {
  const [uploads, setUploads] = useState<UploadItem[]>([]);
  useEffect(() => {
    if (failed <= 0) {
      setUploads([]);
      return;
    }
    let alive = true;
    const read = () => api.uploadList().then((list) => alive && setUploads(Array.isArray(list) ? list : []), () => alive && setUploads([]));
    void read();
    const un = listenTo("uploads:changed", () => void read());
    return () => {
      alive = false;
      un.then((f) => f()).catch(() => undefined);
    };
  }, [failed, signIn]);
  const listed = new Set(items.filter((i) => i.kind === "upload_failed" && !i.resolved).map((i) => i.session_id));
  return failedUploads(uploads).filter((u) => !u.sessionId || !listed.has(u.sessionId)).length;
}
