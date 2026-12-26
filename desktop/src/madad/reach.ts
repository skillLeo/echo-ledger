// How far the letters of a word reach under the line, as a share of their size (em), so the red wave hangs free under
// them (captions.css, --mdw-reach). Only as deep as the word needs: a wave that is deep under every word would lie on the
// tops of the row below. The numbers are the letters' own, measured in the two faces of the captions, IBM Plex Sans
// Arabic and Noto Nastaliq Urdu; scripts/madadShots.mjs (board "wave") measures the free space on the screen.
import type { Face } from "./bidi";

const LETTER = /[\u0620-\u064A\u066E-\u06D3\u06D5\u06FA-\u06FC]/;
/** No letter joins on after it, so it has its last shape: ي with its two dots under it, م with its long tail. */
const LAST = "(?![\\u064B-\\u0652\\u0670]*[\\u0620\\u0622-\\u064A\\u066E-\\u06D3])";
/** A short i under a letter, alone or doubled: قابلِ, جارٍ. */
const UNDER = "[\\u0650\\u064D]";

/** The deepest first. */
const ARABIC: [RegExp, number][] = [
  [new RegExp(UNDER), 0.63],
  [new RegExp(`[يى]ء|[سشصض]ي${LAST}`), 0.52],
  [new RegExp(`ي${LAST}`), 0.45],
  [new RegExp(`[ىئی]${LAST}`), 0.38],
  [LETTER, 0.31],
];
const NASTALIQ: [RegExp, number][] = [
  [new RegExp(UNDER), 0.69],
  [new RegExp(`م${LAST}|ے`), 0.66],
  [LETTER, 0.56],
];

/** 0 for numbers and Latin words: the styles know how deep Inter reaches. */
export function reach(text: string, face: Face): number {
  return (face === "ur" ? NASTALIQ : ARABIC).find(([letters]) => letters.test(text))?.[1] ?? 0;
}
