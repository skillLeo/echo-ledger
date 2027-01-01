// Which imported files are films. The queue and the server know every import as a voice note, by its name without the
// ending, so the app would say the same of a film and of a voice note. The import sheet still has the whole path: what
// it imports is remembered by its title until the recording has an id, and a film's id is kept on this computer, so the
// row keeps its sign. Names are never kept. An import from elsewhere (Open with, a phone, the website) is a film where its
// name says so, and has the neutral sign where it doesn't.
import type { LibraryItem, UploadItem } from "./ipc";
import { importTitle, isImportable } from "./importFiles";
import { keptIds } from "./keptIds";

export type FileKind = "film" | "sound";
const FILM = /\.(?:mp4|webm)$/i;
/** A name that says it is a film: as WhatsApp saves one on a computer and on a phone, or with a film's ending. */
const FILM_NAME = /^(?:WhatsApp Video \d|VID[-_]\d)|\.(?:mp4|webm|mov|m4v)$/i;
const films = keptIds("echoledger-films");

/** What the import sheet imported, by title; "both": a film and a sound of one name, which nobody can tell apart here. */
const byTitle = new Map<string, FileKind | "both">();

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
  return known === "both" ? null : known ?? (FILM_NAME.test(item.title ?? "") ? "film" : null);
}

/** Whether a recording came from a film imported on this computer. */
export const isFilm = (sessionId: string | null | undefined): boolean => !!sessionId && films.has(sessionId);

/** The same, or by the name its file had, which the server keeps (`file_name`). */
export const isFilmOf = (item: Partial<Pick<LibraryItem, "id" | "file_name">>): boolean => isFilm(item.id) || FILM_NAME.test(item.file_name ?? "");

/** Keeps the ids of the films among the uploads, as soon as the server has given them one. */
export function keepFilms(items: readonly UploadItem[]): void {
  const found = items.filter((i) => i.sessionId && !isFilm(i.sessionId) && kindOfUpload(i) === "film").map((i) => i.sessionId!);
  if (found.length) films.keep([...films.all(), ...found]);
}

/** For tests: nothing imported yet. */
export function resetFilms(): void {
  byTitle.clear();
  films.forget();
}
