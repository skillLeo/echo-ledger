import type { TextRange } from "./events";

/** The places in `after` whose words are not in `before`: whole words, compared letter by letter, meaning nothing. */
export function newWords(before: string, after: string): TextRange[] {
  const old = before.match(/\S+/g) ?? [];
  const now = [...after.matchAll(/\S+/g)];
  // shared[i][j]: how many words the two texts have in common, in order, from word i of the new and j of the old one.
  const shared = Array.from({ length: now.length + 1 }, () => new Uint16Array(old.length + 1));
  for (let i = now.length - 1; i >= 0; i--) {
    for (let j = old.length - 1; j >= 0; j--) {
      shared[i][j] = now[i][0] === old[j] ? shared[i + 1][j + 1] + 1 : Math.max(shared[i + 1][j], shared[i][j + 1]);
    }
  }
  const places: [from: number, to: number][] = [];
  let j = 0;
  let open = false;
  now.forEach(({ 0: word, index: from }, i) => {
    while (j < old.length && old[j] !== word && shared[i][j + 1] >= shared[i + 1][j]) j++;
    const known = old[j] === word;
    if (known) j++;
    // New words side by side are one place.
    else if (open) places[places.length - 1][1] = from + word.length;
    else places.push([from, from + word.length]);
    open = !known;
  });
  return places;
}
