// The words typed in a transcript's lines that the server doesn't have yet: on their way, not saved (no connection), or
// not sent because the line had got a newer text. They are kept apart from the page, so nothing typed is lost: not when
// another line was opened meanwhile, not when the recording was left. In memory only, gone with the window: a
// transcript's words are never written to this computer's disk from here.
import { useSyncExternalStore } from "react";
import type { Segment, TranscriptDetail } from "../../lib/ipc";

export type UnsavedLine = {
  /** What was typed. */
  text: string;
  /** The line's text when typing began: what the person saw and changed. */
  base: string;
  /** On its way to the server now. */
  saving: boolean;
  /** Why the last try didn't save it: null before one failed, empty when nothing was sent (a newer text stood there). */
  why: string | null;
  /** The recording, and the moment in it (ms) of the line they were typed in: another version of its text has other lines. */
  recording: string;
  moment: number;
};
export type TypedLine = Pick<UnsavedLine, "text" | "base" | "recording" | "moment">;
/** By line. A line has more than one only when it was typed in again while older words still wait under its newer text. */
export type UnsavedLines = Readonly<Record<number, readonly UnsavedLine[]>>;

const NONE: UnsavedLines = {};
/** By transcript, then by line. */
let kept: Readonly<Record<string, UnsavedLines>> = {};
const listeners = new Set<() => void>();

/** `now` in the place of `was` (null: it goes); without a `was` that is kept it is added. */
const put = (transcript: string, index: number, was: UnsavedLine | undefined, now: UnsavedLine | null) => {
  const line = kept[transcript]?.[index] ?? [];
  const next = was && line.includes(was) ? line.flatMap((l) => (l !== was ? [l] : now ? [now] : [])) : now ? [...line, now] : line;
  kept = { ...kept, [transcript]: { ...kept[transcript], [index]: next } };
  listeners.forEach((l) => l());
};
const typedLine = ({ text, base, recording, moment }: TypedLine): TypedLine => ({ text, base, recording, moment });
const isKept = (transcript: string, index: number, line: UnsavedLine) => !!kept[transcript]?.[index]?.includes(line);

/** The same words as the server keeps them: spaces and line breaks in a row are one space (TranscriptEditor::cleanText). */
export const sameWords = (a: string, b: string): boolean => a.replace(/\s+/g, " ").trim() === b.replace(/\s+/g, " ").trim();
/** The line has a newer text than the one these words were typed over, and it isn't these words. */
export const hasNewerText = (line: Pick<UnsavedLine, "text" | "base">, now: string): boolean => !sameWords(now, line.base) && !sameWords(now, line.text);

/** The moment of a line by which it is found in another version: its middle. */
export const momentOf = (s: Pick<Segment, "start_ms" | "end_ms">): number => (s.start_ms + s.end_ms) / 2;
type Version = Pick<TranscriptDetail, "id" | "segments">;
/** The line of `version` at that moment: the last one that has begun. */
const lineAt = (version: Version, moment: number) => Math.max(0, version.segments.filter((s) => s.start_ms <= moment).length - 1);
/** Where words on their way wait when they are refused: the recording has shown another version since they were sent. */
const later = new WeakMap<UnsavedLine, { transcript: string; index: number }>();

/**
 * The recording's text is this version now: what waits in another one of its versions waits here, in or under the line at the
 * same moment. Words on their way wait for their answer first.
 */
export function bringLines(recording: string, now: Version): void {
  if (!now.segments.length) return;
  for (const [transcript, lines] of Object.entries(kept)) {
    for (const [index, all] of Object.entries(lines)) {
      for (const line of all) {
        if (line.recording !== recording) continue;
        const there = transcript === now.id ? Number(index) : lineAt(now, line.moment);
        if (line.saving) later.set(line, { transcript: now.id, index: there });
        else if (transcript !== now.id) {
          put(transcript, Number(index), line, null);
          put(now.id, there, undefined, line);
        }
      }
    }
  }
}

/** Words go to the server, in the place of `was`. What is handed back names this very try. */
export function sendingLine(transcript: string, index: number, words: TypedLine, was?: UnsavedLine): UnsavedLine {
  const line = { ...typedLine(words), saving: true, why: was?.why ?? null };
  put(transcript, index, was, line);
  return line;
}

const turns = new Map<string, Promise<unknown>>();
/**
 * Sends `line`, and when words of the same line are on their way already, after their answer: two at once could reach the
 * server the wrong way round. Not at all when the words aren't kept any more by then (another sign-in meanwhile).
 */
export function inTurn<T>(transcript: string, index: number, line: UnsavedLine, send: () => Promise<T>): Promise<T> {
  const place = `${transcript} ${index}`;
  const before = turns.get(place);
  const mine = before ? before.then(() => undefined, () => undefined).then(() => (isKept(transcript, index, line) ? send() : Promise.reject(new Error("not kept any more")))) : send();
  turns.set(place, mine);
  const over = () => { if (turns.get(place) === mine) turns.delete(place); };
  mine.then(over, over);
  return mine;
}

/** Words that aren't sent, because the line has a newer text than the one they were typed over: they wait under it. */
export function keepLine(transcript: string, index: number, words: TypedLine, was?: UnsavedLine): void {
  put(transcript, index, was, { ...typedLine(words), saving: false, why: was?.why ?? "" });
}

/** That try didn't save it, and why. False when the words aren't kept any more (another sign-in meanwhile). */
export function lineRefused(transcript: string, index: number, line: UnsavedLine, why: string): boolean {
  if (!isKept(transcript, index, line)) return false;
  const there = later.get(line);
  const moved = !!there && there.transcript !== transcript;
  put(transcript, index, line, moved ? null : { ...line, saving: false, why });
  if (moved) put(there.transcript, there.index, undefined, { ...line, saving: false, why });
  return true;
}

/**
 * That try wasn't saved, because the recording has a newer text by now (`now`, from the server). The words wait under their
 * line there: another version's line is the one at the same moment. False when the words aren't kept any more, or `now` has
 * no line yet.
 */
export function lineOutdated(transcript: string, index: number, line: UnsavedLine, now: Version): boolean {
  if (!isKept(transcript, index, line) || !now.segments.length) return false;
  put(transcript, index, line, null);
  put(now.id, now.id === transcript ? index : lineAt(now, line.moment), undefined, { ...line, saving: false, why: "" });
  return true;
}

const pages = new Set<(edited: TranscriptDetail) => void>();
/** That try saved it: the transcript as it is now goes to the page that shows it. */
export function lineSaved(transcript: string, index: number, line: UnsavedLine, edited: TranscriptDetail): void {
  put(transcript, index, line, null);
  pages.forEach((take) => take(edited));
}
/** A page hears of every line saved: the recording can have been left and opened again while one was on its way. */
export function onLineSaved(take: (edited: TranscriptDetail) => void): () => void {
  pages.add(take);
  return () => void pages.delete(take);
}

/** These words are given up, the line has the transcript's own; words on their way are not stopped. */
export function giveUpLine(transcript: string, index: number, line: UnsavedLine | undefined): void {
  if (line && !line.saving && isKept(transcript, index, line)) put(transcript, index, line, null);
}

/** The transcript as it is now: words that weren't saved but stand in their line were (only the answer got lost). */
export function settleLines(transcript: string, words: readonly string[]): void {
  for (const [index, lines] of Object.entries(kept[transcript] ?? NONE)) {
    for (const line of lines) if (sameWords(words[Number(index)] ?? "", line.text)) giveUpLine(transcript, Number(index), line);
  }
}

/** Forget them all: another sign-in, or none (MainApp), and tests. */
export function forgetUnsavedLines(): void {
  kept = {};
  listeners.forEach((l) => l());
}

const windows = new Set<(text: string, recording: string) => void>();
/** The window's own message line (MainApp): it says what a recording's page can't, because it was left before the answer. */
export function onWordsWait(say: (text: string, recording: string) => void): () => void {
  windows.add(say);
  return () => void windows.delete(say);
}
/** Says it there, wherever the person is by now; false in a window without such a line. */
export function sayWordsWait(text: string, recording: string): boolean {
  windows.forEach((say) => say(text, recording));
  return windows.size > 0;
}

const subscribe = (heard: () => void) => {
  listeners.add(heard);
  return () => void listeners.delete(heard);
};
/** The lines of a transcript that aren't saved yet, by line. */
export function useUnsavedLines(transcript: string | null): UnsavedLines {
  return useSyncExternalStore(subscribe, () => (transcript && kept[transcript]) || NONE);
}
