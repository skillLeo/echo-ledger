// Find and replace worked out before it runs, by the server's own rules (web TranscriptEditor: replace, pattern,
// cleanText), so the window can say how many places it changes, and whether replacing back gives every line as it was.

export type ReplaceAsk = { find: string; replace: string; matchCase: boolean; wholeWord: boolean };

/** A line as the server keeps it: single spaces, none at its ends. */
const clean = (text: string) => text.replace(/\s+/gu, " ").trim();
const endsInWord = /[\p{L}\p{N}_]$/u;
const startsWithWord = /^[\p{L}\p{N}_]/u;

/** Where `ask.find` stands in a line, as [start, end). Whole words are checked by hand: an older Mac's WebKit has no lookbehind. */
function placesIn(text: string, { find, matchCase, wholeWord }: ReplaceAsk): [number, number][] {
  const words = find.trim();
  if (!words) return [];
  const pattern = new RegExp(words.replace(/[\\^$.*+?()[\]{}|/]/g, "\\$&"), matchCase ? "gu" : "giu");
  const out: [number, number][] = [];
  for (let m = pattern.exec(text); m; m = pattern.exec(text)) {
    const end = m.index + m[0].length;
    if (wholeWord && (endsInWord.test(text.slice(0, m.index)) || startsWithWord.test(text.slice(end)))) pattern.lastIndex = m.index + 1;
    else out.push([m.index, end]);
  }
  return out;
}

/** The lines after it, how many places changed, and the words that stood there. A line it would empty stays as it is. */
export function replaceIn(lines: readonly string[], ask: ReplaceAsk): { lines: string[]; count: number; found: Set<string> } {
  const found = new Set<string>();
  let count = 0;
  const after = lines.map((text) => {
    const places = placesIn(text, ask);
    if (!places.length) return text;
    let next = "";
    let from = 0;
    for (const [start, end] of places) {
      next += text.slice(from, start) + ask.replace.trim();
      from = end;
    }
    next = clean(next + text.slice(from));
    if (!next) return text;
    count += places.length;
    for (const [start, end] of places) found.add(text.slice(start, end));
    return next;
  });
  return { lines: after, count, found };
}

/**
 * The replacement that brings every line back, or null when none does: the new words stood somewhere before too, the old
 * ones were written in more than one way, or the words were deleted.
 */
export function undoOf(before: readonly string[], after: readonly string[], ask: ReplaceAsk): ReplaceAsk | null {
  const { found } = replaceIn(before, ask);
  if (!ask.replace.trim() || found.size !== 1 || before.length !== after.length) return null;
  for (const wholeWord of [true, false]) {
    const back = { find: ask.replace.trim(), replace: [...found][0], matchCase: true, wholeWord };
    if (replaceIn(after, back).lines.every((line, i) => clean(line) === clean(before[i]))) return back;
  }
  return null;
}
