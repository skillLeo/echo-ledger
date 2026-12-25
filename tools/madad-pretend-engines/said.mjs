// What a row says, the same for every engine, before each one writes it its own way: the words laid out over the length of
// the clip, or a judge's answer.

import { Mistake } from './mistake.mjs';

/** Words one after the other over the time they have, each as long as its letters. */
function spread(text, from, ms) {
  const words = text.split(/\s+/).filter(Boolean);
  const letters = words.reduce((sum, word) => sum + word.length, 0);
  let before = 0;
  const now = () => from + Math.floor((before / letters) * ms);
  return words.map((word) => {
    const start_ms = now();
    before += word.length;
    return { text: word, start_ms, end_ms: now() };
  });
}

/**
 * The phrases of a row: [{ text, locale, confidence, words: [{ text, start_ms, end_ms, confidence }] }], none for a clip
 * without speech. `write` is how the engine writes a word; the words a row names itself stay as they are.
 */
export function phrasesOf(row, ms, write = (word) => word) {
  const said = (row.phrases ?? [row]).filter((phrase) => phrase.text);
  const each = said.length ? Math.floor(ms / said.length) : 0;
  return said.map(({ text, locale, confidence, words }, i) => ({
    text,
    locale,
    confidence,
    words: words ?? spread(text, i * each, each).map((word) => ({ ...word, text: write(word.text) })),
  }));
}

/** A word as the pieces a model writes, `size` letters each: a word is seldom one piece. */
export function piecesOf(word, size) {
  const letters = [...word];
  return Array.from({ length: Math.ceil(letters.length / size) }, (_, i) => letters.slice(i * size, (i + 1) * size).join(''));
}

/**
 * What a judge writes: the row's `writes` as it stands, or the reading that has the words the row `hears`. The two
 * readings stand in the question as A: "…" and B: "…".
 */
export function judgedOf({ writes, hears }, question) {
  if (writes !== undefined) return writes;
  const [, a, b] = /\bA: "([^"]*)"\s+B: "([^"]*)"/.exec(question) ?? [];
  if (a === undefined) throw new Mistake('the question has no A: "…" and B: "…", so a row that "hears" cannot answer it; use "writes"');
  const plain = (text) => text.trim().toLowerCase();
  const answer = { [plain(b)]: 'B', [plain(a)]: 'A' }[plain(hears)] ?? 'other';
  return JSON.stringify({ answer, words: hears });
}
