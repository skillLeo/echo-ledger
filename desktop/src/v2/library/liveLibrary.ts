// The recordings every list shows, kept live: one source for the Library and a project's page (PROJECT_LIVE.md), so
// the two can't drift. The list saved on this computer at once, then the server's; read again when the core says the
// library changed (a burst of changes is read once more at the end, never once per change); synced every 5 s while
// something uploads or is transcribed (classic's), once a minute after 10 minutes of that; and, while the window is in
// front, at once when it comes back and every 10 s, for what changed on the server alone (a phone's call, a filing
// rule, a request link's file) in case no change was heard.
import { useCallback, useEffect, useRef, useState, type Dispatch, type SetStateAction } from "react";
import { listen } from "@tauri-apps/api/event";
import { api, errorMessage, type LibraryItem } from "../../lib/ipc";
import { syncLibrary } from "./syncClock";

/** How often the list syncs while something uploads or is transcribed (classic's)… */
export const RESYNC_MS = 5000;
/** …for this long; something still under way after it (a transcript stuck waiting) is asked about once a minute. */
export const RESYNC_FAST_FOR_MS = 10 * 60_000;
export const RESYNC_SLOW_MS = 60_000;
/** While the window is in front and nothing else syncs, the list syncs this often (a missed change shows anyway). */
export const LIVE_FALLBACK_MS = 10_000;

/** A transcript is being made for it. */
export const isUnderWay = (i: LibraryItem) => ["pending", "submitted", "processing"].includes(i.transcript?.final_status ?? "");
/** It is still on its way: uploading, or its transcript is being made (the list syncs often then). */
export const isOnItsWay = (i: LibraryItem) => !i.deleted && (i.status === "uploading" || isUnderWay(i));

/** The window is in front: shown, and the one the person uses. */
const inFront = () => document.visibilityState === "visible" && document.hasFocus();

export type LiveLibrary = {
  /** The recordings (null until this computer's list is read). */
  items: LibraryItem[] | null;
  setItems: Dispatch<SetStateAction<LibraryItem[] | null>>;
  /** This computer's list couldn't be read. */
  error: string | null;
  setError: (error: string | null) => void;
  /** The server's list has come at least once. */
  synced: boolean;
  setSynced: (synced: boolean) => void;
  /** The last sync didn't reach the server: the list is what this computer saved. */
  syncError: string | null;
  setSyncError: (error: string | null) => void;
  /** Reads this computer's list again. */
  load: () => Promise<void>;
  /** Syncs with the server without a word (a row's work that ended, a view now written). */
  quietSync: () => void;
};

/**
 * The live list. `onChanged` runs with each change the core says (the Library reads which recordings it imported and
 * the projects then).
 */
export function useLiveLibrary(onChanged?: () => void): LiveLibrary {
  const [items, setItems] = useState<LibraryItem[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [synced, setSynced] = useState(false);
  const [syncError, setSyncError] = useState<string | null>(null);
  const reading = useRef(false);
  const again = useRef(false);
  const load = useCallback(async () => {
    try {
      setItems(await api.library());
      setError(null);
    } catch (e) {
      setError(errorMessage(e));
    }
  }, []);
  // A burst of changes (20 files imported at once): one read at a time, and one more after it for whatever came
  // meanwhile, never one each. The first read and Retry are plain reads.
  const reload = useCallback(() => {
    if (reading.current) {
      again.current = true;
      return;
    }
    reading.current = true;
    void (async () => {
      do {
        again.current = false;
        await load();
      } while (again.current);
      reading.current = false;
    })();
  }, [load]);
  const quietSync = useCallback(() => {
    syncLibrary().then((list) => { setItems(list); setSynced(true); }).catch(() => undefined);
  }, []);
  // An open page's check: the server's news, if any. The list is read again only when the core says it brought some
  // (library:updated, as every page hears it); a check with none leaves the list as it is, marks made here meanwhile
  // included.
  const check = useCallback(() => {
    syncLibrary({ quiet: true }).then(() => setSynced(true)).catch(() => undefined);
  }, []);
  const sync = useCallback(() => {
    syncLibrary().then((list) => { setItems(list); setSynced(true); setSyncError(null); }).catch((e) => setSyncError(errorMessage(e)));
  }, []);
  const changed = useRef(onChanged);
  changed.current = onChanged;

  useEffect(() => {
    void load().then(sync);
    const un = listen("library:updated", () => {
      reload();
      changed.current?.();
    });
    return () => {
      void un.then((f) => f());
    };
  }, [load, reload, sync]);

  // While something is on its way the list syncs every 5 s (classic's), until nothing is.
  const busy = (items ?? []).some(isOnItsWay);
  const fast = useRef(false);
  useEffect(() => {
    if (!busy) return;
    const started = Date.now();
    let timer = 0;
    const next = () => {
      fast.current = Date.now() - started < RESYNC_FAST_FOR_MS;
      timer = window.setTimeout(() => {
        sync();
        next();
      }, fast.current ? RESYNC_MS : RESYNC_SLOW_MS);
    };
    next();
    return () => {
      fast.current = false;
      window.clearTimeout(timer);
    };
  }, [busy, sync]);

  // In front: at once when the window comes back, and every 10 s while the 5 s sync isn't running.
  useEffect(() => {
    const back = () => {
      if (inFront()) check();
    };
    const timer = window.setInterval(() => {
      if (inFront() && !fast.current) check();
    }, LIVE_FALLBACK_MS);
    window.addEventListener("focus", back);
    document.addEventListener("visibilitychange", back);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener("focus", back);
      document.removeEventListener("visibilitychange", back);
    };
  }, [check]);

  return { items, setItems, error, setError, synced, setSynced, syncError, setSyncError, load, quietSync };
}

/**
 * The ids that just arrived in an open list (`scope`: the list's place, a project; a new place starts with none):
 * none at first, then each new one for `forMs` (its short highlight).
 */
export function useFreshIds(ids: readonly string[] | null, scope: string, forMs = 1600): ReadonlySet<string> {
  const known = useRef<{ scope: string; ids: Set<string> } | null>(null);
  const timers = useRef<number[]>([]);
  const [fresh, setFresh] = useState<ReadonlySet<string>>(() => new Set());
  const key = ids ? ids.join("\n") : null;
  useEffect(() => {
    if (!ids) return;
    if (!known.current || known.current.scope !== scope) {
      known.current = { scope, ids: new Set(ids) };
      setFresh(new Set());
      return;
    }
    const seen = known.current.ids;
    const added = ids.filter((id) => !seen.has(id));
    ids.forEach((id) => seen.add(id));
    if (!added.length) return;
    setFresh((f) => new Set([...f, ...added]));
    timers.current.push(window.setTimeout(() => setFresh((f) => new Set([...f].filter((id) => !added.includes(id)))), forMs));
  }, [key, scope]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => () => timers.current.forEach((timer) => window.clearTimeout(timer)), []);
  return fresh;
}

/**
 * Runs `refresh` again while the window is in front: at once when it comes back, every 10 s, and (`onLibrary`) when the
 * core says the library changed (a project's files and notes, read from the server, follow its recordings).
 */
export function useFrontRefresh(refresh: () => void, everyMs = LIVE_FALLBACK_MS, onLibrary = true): void {
  const run = useRef(refresh);
  run.current = refresh;
  useEffect(() => {
    const back = () => {
      if (inFront()) run.current();
    };
    const timer = window.setInterval(back, everyMs);
    window.addEventListener("focus", back);
    document.addEventListener("visibilitychange", back);
    const un = onLibrary ? listen("library:updated", () => run.current()) : null;
    return () => {
      window.clearInterval(timer);
      window.removeEventListener("focus", back);
      document.removeEventListener("visibilitychange", back);
      void un?.then((f) => f());
    };
  }, [everyMs, onLibrary]);
}

/**
 * A page that shows what the Library holds without holding the list (All projects' counts): it checks the server while
 * the window is in front, as the Library does, and its host reads the list again on library:updated.
 */
export function useServerCheck(): void {
  useFrontRefresh(() => void syncLibrary({ quiet: true }).catch(() => undefined), LIVE_FALLBACK_MS, false);
}
