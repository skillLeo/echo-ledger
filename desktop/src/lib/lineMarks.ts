// The marks of a line on the recording page: a suggested fix, a word that Find found and a word the engine was not sure of
// stand in it at the same time, and its words stay the same, letter for letter.
import type { Segment, ViewCheck } from "./ipc";
import { suggestionSpan, uncertainWord } from "./player";

type Word = NonNullable<Segment["words"]>[number];
/** A place in a line, from `from` up to `to` in its text, and what stands there. */
export type Place<M> = { from: number; to: number; mark: M };
export type Piece<M> = { from: number; to: number; text: string; mark?: M };
/** A line as it is shown, the places of its unsure words (with the word as heard, where its time is known) and what to check. */
export type ShownLine = { text: string; unsure: Place<Word | null>[]; checks: ViewCheck[] };

/** `text` between `from` and `to`, cut at `places` (in order; one over another is left out): each piece with the mark it has. */
export function piecesOf<M>(text: string, from: number, to: number, places: readonly Place<M>[]): Piece<M>[] {
  const out: Piece<M>[] = [];
  let pos = from;
  for (const place of places) {
    const start = Math.max(pos, place.from);
    const end = Math.min(to, place.to);
    if (end <= start) continue;
    if (start > pos) out.push({ from: pos, to: start, text: text.slice(pos, start) });
    out.push({ from: start, to: end, text: text.slice(start, end), mark: place.mark });
    pos = end;
  }
  if (pos < to) out.push({ from: pos, to, text: text.slice(pos, to) });
  return out;
}

/** The suggested fixes of a line at their places in `text`, in order. One whose words are gone, or that stands over another, is left out. */
export function fixPlaces<F extends { from: string }>(text: string, fixes: readonly F[]): Place<F>[] {
  const places = fixes.flatMap((fix) => {
    const span = suggestionSpan(text, fix.from);
    return span ? [{ from: span[0], to: span[1], mark: fix }] : [];
  }).sort((a, b) => a.from - b.from);
  return places.filter((place, n) => !places.slice(0, n).some((before) => before.to > place.from));
}

/**
 * The words with timings join back into the line's text, ignoring spaces, punctuation and capitals (engines send words
 * without the line's commas and full stops): only then are they drawn one by one.
 */
export function wordsMatch(words: readonly { text: string }[], text: string): boolean {
  // An apostrophe joins its word ("don't" is one word whether an engine sends "don't" or "dont"); other marks split.
  const squash = (t: string) => t.toLowerCase().replace(/['’‘`ʼ]/g, "").replace(/[^\p{L}\p{M}\p{N}]+/gu, " ").trim();
  return squash(words.map((w) => w.text).join(" ")) === squash(text);
}

/** A line's words with timings when they are its text's; none of an edited line, which has others by now. */
export const wordsOf = (line: Pick<Segment, "text" | "words">): readonly Word[] | null => (line.words && wordsMatch(line.words, line.text) ? line.words : null);

/** The words as heard: those the engine was not sure of, each found in the line's own text, in its order. */
export function heardLine(text: string, words: readonly Word[] | null | undefined): ShownLine {
  const unsure: Place<Word | null>[] = [];
  let end = 0;
  for (const word of words ?? []) {
    const from = word.text ? text.indexOf(word.text, end) : -1;
    if (from < 0) continue;
    end = from + word.text.length;
    if (uncertainWord(word)) unsure.push({ from, to: end, mark: word });
  }
  return { text, unsure, checks: [] };
}

/** A Show as view's line without the brackets of its "[?word]" marks: their words keep the place, and what to check moves along. */
export function viewLine(raw: string, checks: readonly ViewCheck[] = []): ShownLine {
  const unsure: Place<Word | null>[] = [];
  /** Where each letter of `raw` stands in the text shown; a bracket has the place of the letter after it. */
  const at: number[] = [];
  let text = "";
  for (const part of raw.split(/(\[\?[^\]]+\])/)) {
    const marked = /^\[\?([^\]]+)\]$/.exec(part);
    const words = marked ? marked[1] : part;
    if (marked) {
      unsure.push({ from: text.length, to: text.length + words.length, mark: null });
      at.push(text.length, text.length);
    }
    for (let k = 0; k < words.length; k++) at.push(text.length + k);
    text += words;
    if (marked) at.push(text.length);
  }
  at.push(text.length);
  const place = (n: number) => at[Math.min(Math.max(n, 0), at.length - 1)];
  return { text, unsure, checks: checks.map((c) => (c.at ? { ...c, at: [place(c.at[0]), place(c.at[1])] } : c)) };
}
