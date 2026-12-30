// The words typed in a transcript's lines that the server doesn't have yet: on their way, or not saved (no connection).
// They are kept apart from the page, so a save that fails never loses them: not when another line was opened meanwhile,
// not when the recording was left. The line stands open again with its words and the reason. In memory only, gone with the
// window: a transcript's words are never written to this computer's disk from here.
import { useSyncExternalStore } from "react";
import type { TranscriptDetail } from "../../lib/ipc";

export type UnsavedLine = {
  /** What was typed. */
  text: string;
  /** On its way to the server now. */
  saving: boolean;
  /** Why the last try didn't save it; null before one failed. */
  why: string | null;
};
export type UnsavedLines = Readonly<Record<number, UnsavedLine>>;

const NONE: UnsavedLines = {};
/** By transcript, then by line. */
let kept: Readonly<Record<string, UnsavedLines>> = {};
const listeners = new Set<() => void>();

const put = (transcript: string, index: number, line: UnsavedLine | null) => {
  const { [index]: _, ...others } = kept[transcript] ?? NONE;
  kept = { ...kept, [transcript]: line ? { ...others, [index]: line } : others };
  listeners.forEach((l) => l());
};

/** A line goes to the server. What is handed back names this very try: a later one of the same line is another. */
export function sendingLine(transcript: string, index: number, text: string): UnsavedLine {
  const line = { text, saving: true, why: kept[transcript]?.[index]?.why ?? null };
  put(transcript, index, line);
  return line;
}

/** That try didn't save it, and why. A newer try of the line has its own end. */
export function lineRefused(transcript: string, index: number, line: UnsavedLine, why: string): void {
  if (kept[transcript]?.[index] === line) put(transcript, index, { text: line.text, saving: false, why });
}

const pages = new Set<(edited: TranscriptDetail) => void>();
/** That try saved it: the transcript as it is now goes to the page that shows it. */
export function lineSaved(transcript: string, index: number, line: UnsavedLine, edited: TranscriptDetail): void {
  if (kept[transcript]?.[index] === line) put(transcript, index, null);
  pages.forEach((take) => take(edited));
}
/** A page hears of every line saved: the recording can have been left and opened again while one was on its way. */
export function onLineSaved(take: (edited: TranscriptDetail) => void): () => void {
  pages.add(take);
  return () => void pages.delete(take);
}

/** The old text is back in a line that wasn't saved; one on its way is not stopped. */
export function giveUpLine(transcript: string, index: number): void {
  if (kept[transcript]?.[index]?.saving === false) put(transcript, index, null);
}

/** A transcript was read: a line that wasn't saved but stands there with its words was (only the answer got lost). */
export function settleLines(transcript: string, words: readonly string[]): void {
  for (const [index, line] of Object.entries(kept[transcript] ?? NONE)) {
    if (words[Number(index)]?.trim() === line.text) giveUpLine(transcript, Number(index));
  }
}

/** Forget them all: another sign-in, or none (MainApp), and tests. */
export function forgetUnsavedLines(): void {
  kept = {};
  listeners.forEach((l) => l());
}

const subscribe = (heard: () => void) => {
  listeners.add(heard);
  return () => void listeners.delete(heard);
};
/** The lines of a transcript that aren't saved yet, by line. */
export function useUnsavedLines(transcript: string | null): UnsavedLines {
  return useSyncExternalStore(subscribe, () => (transcript && kept[transcript]) || NONE);
}
