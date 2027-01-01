// The Library's sync, and when it last worked (the panel's status line, UX-05: "Synced", and in its details "Synced 2 min
// ago" and Sync now). One sync at a time for the window; every caller hears how it went. A sync the person asked for
// (Sync now: the panel's, the File menu's, ⌘R or F5, the search's) is marked, so the line says "Syncing…" and then how it
// went; the Library's own syncs are quiet.
import { useEffect, useState, useSyncExternalStore } from "react";
import { api, errorMessage, type LibraryItem } from "../../lib/ipc";
import { listCame } from "../../lib/uploadsNow";
import { t, useLanguage } from "../../i18n";

type Clock = {
  at: number | null; syncing: boolean; error: string | null;
  /** The sync under way was asked for by the person. */
  asked: boolean;
  /** How many syncs the person asked for have ended (each is said once, even when it says what the last one said). */
  answered: number;
};
let clock: Clock = { at: null, syncing: false, error: null, asked: false, answered: 0 };
let running: Promise<LibraryItem[]> | null = null;
const listeners = new Set<() => void>();
const set = (next: Partial<Clock>) => {
  clock = { ...clock, ...next };
  listeners.forEach((l) => l());
};

/**
 * Syncs the Library with the server (the core's library_refresh): one at a time; a second call shares the first.
 * `asked`: the person asked for it (Sync now), so its end is said; asked while one runs, that one becomes asked.
 * `quiet`: an open page's check (every 10 s while the window is in front, and when it comes back): the window hears
 * library:updated only when something changed, so the pages that read the server again then don't each time.
 */
export function syncLibrary({ asked = false, quiet = false }: { asked?: boolean; quiet?: boolean } = {}): Promise<LibraryItem[]> {
  if (asked && !clock.asked) set({ asked: true });
  if (running) return running;
  set({ syncing: true });
  const ended = () => (clock.asked ? { asked: false, answered: clock.answered + 1 } : {});
  // Over before anyone hears it is: a sync started by a listener (the Library's own) is a new one, not this one.
  const mine: Promise<LibraryItem[]> = api.refreshLibrary(quiet && !asked).then((items) => {
    // Forgotten meanwhile (another sign-in): it is nobody's list any more.
    if (running !== mine) return items;
    running = null;
    if (Array.isArray(items)) listCame(items);
    set({ at: Date.now(), syncing: false, error: null, ...ended() });
    return items;
  }, (e) => {
    if (running === mine) {
      running = null;
      set({ syncing: false, error: errorMessage(e), ...ended() });
    }
    throw e;
  });
  running = mine;
  return mine;
}

/** Status lines in the window (the panel's, UX-05), each with whether it can show how a sync went now. */
const speakers = new Map<object, boolean>();
/**
 * Marks a status line in the window, and whether it can show how a sync went now (`shows`: nothing above a sync on it,
 * as a recording, a setup problem or failed or held uploads are).
 */
export function useSyncSpeaker(shows: boolean) {
  const [me] = useState(() => ({}));
  useEffect(() => {
    speakers.set(me, shows);
  }, [me, shows]);
  useEffect(() => () => {
    speakers.delete(me);
  }, [me]);
}
/**
 * Whether a status line in the window shows how an asked sync went, so the one who asked (⌘R, F5, File › Sync now, the
 * search's Sync the library) says nothing of their own: it is said once. With none, or while the line shows something
 * above it (a recording, a setup problem, failed or held uploads), they say an error themselves. Read when the sync ends.
 */
export const syncSaid = () => [...speakers.values()].some(Boolean);

/** Another sign-in, or none (MainApp), and tests: nothing was synced, and nothing is on its way. */
export function resetSyncClock() {
  clock = { at: null, syncing: false, error: null, asked: false, answered: 0 };
  running = null;
  listeners.forEach((l) => l());
}

const subscribe = (l: () => void) => {
  listeners.add(l);
  return () => listeners.delete(l);
};
const snapshot = () => clock;
/** When the list last came, and what kept it from coming since. */
export const syncedNow = (): Pick<Clock, "at" | "error"> => clock;

/** The line's words: "Syncing…", "Synced just now", "Synced 5 min ago", "Synced at 9:40", "Not synced". */
export function syncWords(state: Clock, now: number): string {
  if (state.syncing) return t("Syncing…");
  if (state.error && state.at === null) return t("Not synced");
  if (state.at === null) return t("Not synced yet");
  const minutes = Math.floor((now - state.at) / 60_000);
  if (minutes < 1) return state.error ? t("Last synced just now") : t("Synced just now");
  if (minutes < 60) return state.error ? t("Last synced :minutes min ago", { minutes }) : t("Synced :minutes min ago", { minutes });
  const time = new Date(state.at).toLocaleTimeString(undefined, { hour: "numeric", minute: "2-digit" });
  return state.error ? t("Last synced at :time", { time }) : t("Synced at :time", { time });
}

/** The sync's state and its words, the minutes kept up to date. */
export function useSyncClock(): Clock & { words: string } {
  // Its words follow the window's language.
  useLanguage();
  const state = useSyncExternalStore(subscribe, snapshot, snapshot);
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const timer = window.setInterval(() => setNow(Date.now()), 30_000);
    return () => window.clearInterval(timer);
  }, []);
  return { ...state, words: syncWords(state, Math.max(now, state.at ?? 0)) };
}
