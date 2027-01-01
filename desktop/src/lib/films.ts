// Which imported files are films. The queue and the server know every import as a voice note, by its name without the
// ending, so its sign would say the same of a film and of a voice note. The import sheet still has the whole path: what
// it imports is remembered by its title until the recording has an id, and a film's id is kept on this computer, so the
// row keeps its sign. Names are never kept; an import from elsewhere (Open with) has the neutral sign.
import type { UploadItem } from "./ipc";
import { importTitle, isImportable } from "./importFiles";

export type FileKind = "film" | "sound";
const FILM = /\.(?:mp4|webm)$/i;
const KEY = "echoledger-films";
/** The newest films kept. */
const MOST = 300;

/** What the import sheet imported, by title; "both": a film and a sound of one name, which nobody can tell apart here. */
const byTitle = new Map<string, FileKind | "both">();
let ids: Set<string> | null = null;
const kept = (): Set<string> => {
  if (ids) return ids;
  try {
    const saved: unknown = JSON.parse(window.localStorage.getItem(KEY) ?? "[]");
    ids = new Set(Array.isArray(saved) ? saved.filter((id): id is string => typeof id === "string") : []);
  } catch {
    ids = new Set();
  }
  return ids;
};

/** The files about to be imported, by their paths. */
export function rememberFiles(paths: readonly string[]): void {
  for (const path of paths) {
    const title = isImportable(path) ? importTitle(path) : null;
    if (!title) continue;
    const kind: FileKind = FILM.test(path) ? "film" : "sound";
    byTitle.set(title, (byTitle.get(title) ?? kind) === kind ? kind : "both");
  }
}

/** A file's kind while it is in the queue; null when this window doesn't know it. */
export function kindOfUpload(item: Pick<UploadItem, "imported" | "title" | "sessionId">): FileKind | null {
  if (!item.imported) return null;
  if (isFilm(item.sessionId)) return "film";
  const known = item.title ? byTitle.get(item.title) : undefined;
  return known === "both" ? null : known ?? null;
}

/** Whether a recording came from a film imported on this computer. */
export const isFilm = (sessionId: string | null | undefined): boolean => !!sessionId && kept().has(sessionId);

/** Keeps the ids of the films among the uploads, as soon as the server has given them one. */
export function keepFilms(items: readonly UploadItem[]): void {
  const found = items.filter((i) => i.sessionId && !isFilm(i.sessionId) && kindOfUpload(i) === "film").map((i) => i.sessionId!);
  if (!found.length) return;
  ids = new Set([...kept(), ...found].slice(-MOST));
  try {
    window.localStorage.setItem(KEY, JSON.stringify([...ids]));
  } catch {
    // Kept for this session only.
  }
}

/** For tests: nothing imported yet. */
export function resetFilms(): void {
  byTitle.clear();
  ids = null;
}
