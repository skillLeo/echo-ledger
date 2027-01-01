// The files this computer brought in, until their recordings are ready: by the id the server gave each, in the order they
// went up. They stand in the Library's group Importing the whole way, while they go up, are transcribed and improved, and
// go to their day only when they are ready, so nobody looks for a film that changed its place in between. The group is the
// same after a restart.
import { useSyncExternalStore } from "react";
import type { LibraryItem, UploadItem } from "./ipc";
import { keptIds } from "./keptIds";

const kept = keptIds("echoledger-importing");
const listeners = new Set<() => void>();
const keep = (next: readonly string[]) => {
  kept.keep(next);
  listeners.forEach((l) => l());
};

/** The files among the core's uploads that the server has an id for, from now on. */
export function keepImporting(uploads: readonly UploadItem[]): void {
  const mine = uploads.filter((u) => u.imported && u.sessionId && !u.heldFor);
  const known = new Set(kept.all());
  const found = mine.filter((u) => !known.has(u.sessionId!)).map((u) => u.sessionId!);
  if (found.length) keep([...kept.all(), ...new Set(found)]);
  const read = mine.filter((u) => u.durationMs > 0 && soundOf(u.sessionId!) === null).map((u) => `${u.sessionId} ${u.durationMs}`);
  if (read.length) sounds.keep([...sounds.all(), ...read]);
}

/** How long the sound of each is, as this computer read it from the file ("id ms"): the server doesn't know it of a film. */
const sounds = keptIds("echoledger-imported-sound");
/** In ms; null where nobody has measured it. */
export const soundOf = (id: string): number | null => Number(sounds.all().find((s) => s.startsWith(`${id} `))?.split(" ")[1]) || null;

/**
 * Those of them the server has as a whole: this computer saw them go. The list of recordings saved here may not know it
 * for a while, without internet, and would call them waiting to upload.
 */
const sent = keptIds("echoledger-imported");
export function importsSent(ids: readonly string[]): void {
  sent.keep([...sent.all().filter((id) => !ids.includes(id)), ...ids]);
  listeners.forEach((l) => l());
}
/** Whether the server has all of it, whatever the list says. */
export const isSent = (id: string): boolean => sent.has(id) && kept.has(id);

/** These are ready, or stopped: they stand in their day from now on, whatever is done with them later. */
export function importingDone(done: readonly string[]): void {
  const left = kept.all().filter((id) => !done.includes(id));
  if (left.length === kept.all().length) return;
  sent.keep(sent.all().filter((id) => !done.includes(id)));
  keep(left);
}

/**
 * Those that became ready while a page showed them, until somebody opens them: they have a name of their own since, and
 * whoever had looked at one before still finds it by its file's name.
 */
const unopened = new Set<string>();
export const importReady = (id: string) => void unopened.add(id);
export const importOpened = (id: string) => void unopened.delete(id);
/** The recording as its row shows it: not opened yet while nobody has since it became ready. */
export const asNew = <T extends Pick<LibraryItem, "id" | "opened">>(item: T): T => (unopened.has(item.id) ? { ...item, opened: false } : item);

const subscribe = (l: () => void) => {
  listeners.add(l);
  return () => {
    listeners.delete(l);
  };
};
/** The ids of the files that aren't ready yet, the one that went up first first. */
export const useImporting = (): readonly string[] => useSyncExternalStore(subscribe, kept.all, kept.all);

/** Those of them the server has as a whole. */
export const useImportsSent = (): readonly string[] => useSyncExternalStore(subscribe, sent.all, sent.all);

/** For tests: as after a restart. */
export const resetImporting = () => {
  kept.forget();
  sent.forget();
  sounds.forget();
  unopened.clear();
};
