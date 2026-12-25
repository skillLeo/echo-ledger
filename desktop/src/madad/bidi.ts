// Language, direction and face of a row, and the numbers, prices and Latin words inside an Arabic or Urdu one: each goes
// in its own <bdi>, so "7,000", "15%" or "Harbor Foods" keep their order and never swap places with the words around
// them. This is drawing only: which words are numbers that matter is the core's business.

export interface Run {
  text: string;
  /** Draw in its own <bdi>. */
  isolate: boolean;
}

// One left-to-right word: letters and digits mixed (v2 · B2B · COVID-19), with their inside marks (7,000 · 3:12 · 1.5 ·
// 2026-12-25 · info@harbor.com), a sign or a currency before it ($500 · +971 · #3) and a percent or a currency after it.
// Any digits count, also ٠-٩ and ۰-۹ with their own separators.
const CORE = "[\\p{Script=Latin}\\p{Nd}]+";
const LTR_WORD = `[+\\-−±#@%]?[$€£¥₹]?${CORE}(?:[.,:/٫٬\\-–'’&+_@]${CORE})*[%٪‰°]?[$€£¥₹]?`;
/** Such words with only spaces between them are one run: a name of two words, a phone number, "5:20 PM". */
const LTR_RUN = new RegExp(`${LTR_WORD}(?:[ \\u00A0]+${LTR_WORD})*`, "gu");

/** Splits text into runs. In a left-to-right row nothing needs isolating, so the text comes back whole. */
export function bidiRuns(text: string, rtl: boolean): Run[] {
  if (!rtl || text === "") return text === "" ? [] : [{ text, isolate: false }];
  const out: Run[] = [];
  let at = 0;
  for (const m of text.matchAll(LTR_RUN)) {
    if (m.index > at) out.push({ text: text.slice(at, m.index), isolate: false });
    out.push({ text: m[0], isolate: true });
    at = m.index + m[0].length;
  }
  if (at < text.length) out.push({ text: text.slice(at), isolate: false });
  return out;
}

/** A piece of a row with one look: `of` is the number of the segment it belongs to. */
export interface Piece {
  text: string;
  of: number;
}

/** The pieces of a row in order. `isolate`: they are one left-to-right run together and stand in one <bdi>, so a name of two
 *  words keeps its order also when only one of them wears a look. A segment that holds whole runs only stays one piece. */
export function rowPieces(texts: readonly string[], rtl: boolean): { isolate: boolean; pieces: Piece[] }[] {
  const whole = texts.flatMap((text, of) => (text ? [{ isolate: false, pieces: [{ text, of }] }] : []));
  if (!rtl || texts.length < 2) return whole;
  const ends: number[] = [];
  texts.reduce((end, text, i) => (ends[i] = end + text.length), 0);
  const startOf = (of: number) => (of ? ends[of - 1] : 0);
  const at = (place: number) => ends.findIndex((end) => place < end);

  // The runs that go over the border of two segments, and the segments each of them touches.
  const shared: { from: number; to: number; first: number; last: number }[] = [];
  let from = 0;
  for (const { text, isolate } of bidiRuns(texts.join(""), true)) {
    const to = from + text.length;
    if (isolate && at(from) !== at(to - 1)) shared.push({ from, to, first: at(from), last: at(to - 1) });
    from = to;
  }
  if (!shared.length) return whole;

  const out: { isolate: boolean; pieces: Piece[] }[] = [];
  const add = (isolate: boolean, start: number, end: number) => {
    const pieces: Piece[] = [];
    texts.forEach((text, of) => {
      const part = text.slice(Math.max(0, start - startOf(of)), Math.max(0, end - startOf(of)));
      if (part) pieces.push({ text: part, of });
    });
    if (isolate) out.push({ isolate, pieces });
    else out.push(...pieces.map((piece) => ({ isolate, pieces: [piece] })));
  };
  let done = 0;
  for (const run of shared) {
    add(false, done, run.from);
    add(true, run.from, run.to);
    done = run.to;
  }
  add(false, done, ends[ends.length - 1]);
  return out;
}

const LOCAL_DIGITS: Partial<Record<Face, string>> = { ar: "٠١٢٣٤٥٦٧٨٩", ur: "۰۱۲۳۴۵۶۷۸۹" };
const LOCAL_SIGNS: Record<string, string> = { ",": "٬", ".": "٫", "%": "٪" };

/** The digits of the row's own letters, with their own signs between them: ٥٬٠٠٠ in Arabic, ۵٬۰۰۰ in Urdu. Every place in the
 *  text stays where it is, because each sign becomes exactly one other. A row in Latin letters keeps 0-9. */
export function localDigits(text: string, face: Face): string {
  const digits = LOCAL_DIGITS[face];
  if (!digits) return text;
  return text.replace(/\d(?:[.,]?\d)*%?/g, (number) => number.replace(/./g, (c) => LOCAL_SIGNS[c] ?? digits[Number(c)]));
}

/** The letters a row is drawn in (captions.css, data-face). Anything else has its face from the system. */
export type Face = "latin" | "ar" | "ur";

const RTL_LANGS = new Set(["ar", "ur", "fa", "ps", "ckb", "he"]);

/** A language tag can say its letters: "ur-Latn" is Urdu written in Latin letters, so it runs left to right. */
function read(lang: string) {
  const [name, ...rest] = lang.toLowerCase().split("-");
  return { name, rtl: RTL_LANGS.has(name) && !rest.includes("latn") };
}

export const isRtl = (lang: string): boolean => read(lang).rtl;

/** What an element with words of one language carries: its language, its direction and its face, always together. */
export function langProps(lang: string): { lang: string; dir: "ltr" | "rtl"; "data-face": Face } {
  const { name, rtl } = read(lang);
  return { lang, dir: rtl ? "rtl" : "ltr", "data-face": !rtl || name === "he" ? "latin" : name === "ur" ? "ur" : "ar" };
}
