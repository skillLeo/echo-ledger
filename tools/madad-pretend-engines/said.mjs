// What a row says, laid out over the length of the clip: the same for every engine, before each one writes it its own way.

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
