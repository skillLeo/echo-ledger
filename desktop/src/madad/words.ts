// The call window's words, from the one file the computer, the phone and the web share (tokens/words/call.json).
// Only the window's own words: the captions themselves come from the core.
import file from "../../../tokens/words/call.json";

export type WindowLang = "en" | "ar" | "ur";

interface Entry {
  en: string;
  ar: string;
  ur: string;
  not_this_round?: boolean;
  note?: string;
}

const WORDS: Record<string, Entry> = file.words;

export type WordKey = keyof typeof file.words;

const HOLE = /\{(\w+)\}/g;

/** One of the window's words in a language, with {name}, {value} and the like filled in. A place can be in one
 *  language only (Arabic says the name where English says "Their voice"), so every caller gives all the places the
 *  key has in any language; while building, a missing one is an error, whatever language is on. */
export function word(key: WordKey, lang: WindowLang, fill: Record<string, string | number> = {}): string {
  const entry = WORDS[key];
  if (!entry) throw new Error(`call window word missing: ${key}`);
  // Drawn nowhere this round, so it cannot reach a screen by mistake.
  if (entry.not_this_round) throw new Error(`call window word not drawn this round: ${key}`);
  if (import.meta.env.DEV) {
    const places = [...`${entry.en}${entry.ar}${entry.ur}`.matchAll(HOLE)].map((m) => m[1]);
    const missing = [...new Set(places)].filter((k) => !(k in fill));
    if (missing.length > 0) throw new Error(`call window word ${key} needs: ${missing.join(", ")}`);
  }
  return entry[lang].replace(HOLE, (_, k: string) => String(fill[k] ?? ""));
}
