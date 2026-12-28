// Which way "What now?" shows as the best one, and why: counted from what was said, never by a model. The same rules, in the same order, as
// the page on the web (web/app/Services/Madad/Agreed/Draft/WhatNow.php), with the same table of words and the same cases as its test.
import table from "../../../../services/madad-core/data/page_words.json";

export type Best = "keep" | "none" | "confirm" | "agreement" | "look";
export type Why = "private" | "nothing" | "oneSide" | "office" | "signing" | "big" | "price" | "task";

export interface Spoken {
  side: string | null;
  lang: string;
  text: string;
  /** A "not" stands in it. */
  not?: boolean;
}
export interface CallSaid {
  lines: readonly Spoken[];
  /** The biggest one, in whole units of its money. */
  price?: { value: number; unit?: string } | null;
  date?: boolean;
  task?: boolean;
  private?: boolean;
  about?: string | null;
  office?: boolean;
  country?: string | null;
}

/** As privateIn (private.ts) names them. A call that nobody can read counts as one. */
const PRIVATE = ["health", "a court case", "bank codes", "a family matter", "not readable"];
type ByLang = Record<string, readonly string[]>;
const SIGN: ByLang = table.wants_to_sign;
const OFFICE = Object.values(table.official_office).filter((one): one is Exclude<typeof one, string> => typeof one !== "string") as readonly ByLang[];
const BIG = table.big_amount as unknown as Record<string, { unit: string; from: number } | undefined>;
/** How the money of a country is called when nobody says the country with it. */
export const SAID_AS: Record<string, string> = { AED: "dirham", SAR: "riyal" };

// One form of a letter that is written in several ways, as every reader of the shared tables does it (KeyFacts/Text.php).
const MARKS = /[\u0610-\u061a\u0640\u064b-\u065f\u0670\u06d6-\u06ed\u200b-\u200f\u202a-\u202e\u2066-\u2069\u061c]/g;
const SAME: Record<string, string> = { أ: "ا", إ: "ا", ٱ: "ا", ى: "ي", ی: "ي", ې: "ي", ے: "ي", ۓ: "ي", ئ: "ي", ؤ: "و", ة: "ه", ۃ: "ه", ہ: "ه", ھ: "ه", ە: "ه", ۀ: "ه", ۂ: "ه", ک: "ك", ں: "ن", ء: "", "’": "'", "`": "'" };
export const fold = (text: string, lang: string) => {
  const one = text.normalize("NFKC").replace(MARKS, "").replace(/./gu, (letter) => SAME[letter] ?? letter).toLowerCase();
  return lang === "ur" ? one : one.replace(/آ/g, "ا");
};
const wordsOf = (text: string, lang: string) => fold(text, lang).match(/[\p{L}\p{N}]+(?:'[\p{L}\p{N}]+)*/gu) ?? [];
const PREFIXES = ["وبال", "وال", "بال", "فال", "كال", "هال", "ولل", "لل", "ال", "وب", "ول", "و", "ب", "ل", "ف", "ك"];
/** The word as it stands, and without what Arabic writes in front of it. */
export const formsOf = (word: string, lang: string) => [word, ...(word.endsWith("'s") ? [word.slice(0, -2)] : []), ...(lang === "ar" ? PREFIXES.filter((one) => word.startsWith(one) && word.length - one.length >= 2).map((one) => word.slice(one.length)) : [])];

/** The lists of the letters it is written in: an engine may call Urdu in Latin letters only "ur". */
function listOf(lang: string, text: string): string {
  const name = lang.toLowerCase().split("-")[0];
  if (name === "ur") return /\p{Script=Arabic}/u.test(text) ? "ur" : "ur-Latn";
  return name === "ar" && /\p{Script=Arabic}/u.test(text) ? "ar" : "en";
}

function has(lists: ByLang, { text, lang }: Spoken): boolean {
  const list = listOf(lang, text);
  const said: string[] = wordsOf(text, list);
  return (lists[list] ?? []).some((phrase) => {
    const [first, ...rest] = wordsOf(phrase, list);
    return first !== undefined && said.some((word, at) => formsOf(word, list).includes(first) && rest.every((next, n) => said[at + 1 + n] === next));
  });
}

export function whatNow({ lines, price = null, date, task, about, office, country, ...call }: CallSaid): { best: Best; why: Why } {
  if (call.private || PRIVATE.includes(about ?? "")) return { best: "keep", why: "private" };
  if (!price && !date && !task) return { best: "none", why: "nothing" };
  const sides = lines.map(({ side }) => side);
  if (lines.length > 0 && !(sides.includes("me") && sides.includes("them"))) return { best: "look", why: "oneSide" };
  if (office || lines.some((line) => OFFICE.some((lists) => has(lists, line)))) return { best: "confirm", why: "office" };
  if (lines.some((line) => !line.not && has(SIGN, line))) return { best: "agreement", why: "signing" };
  const big = BIG[country ?? ""];
  if (big && price && (price.unit === big.unit || price.unit === SAID_AS[big.unit]) && price.value >= big.from) return { best: "agreement", why: "big" };
  return { best: "confirm", why: price || date ? "price" : "task" };
}
