// Words of a card: with their language, their direction, and each number or Latin name in its own place.
import type { ReactNode } from "react";
import { bidiRuns, langProps, localDigits } from "../bidi";
import { menuProps } from "../frame/menuText";
import type { WindowLang } from "../words";
import { MINUTES, UNITS } from "./valueText";

export type Digits = "latin" | "local";

export interface SaidProps {
  text: string;
  /** "" when nobody knows it: then the letters decide, also in which voice it is read aloud. */
  lang: string;
  digits?: Digits;
  /** The window's own words (a title, a label, a source): in the letters of its menus. What somebody said, or is to say,
   *  keeps the letters of its language: Urdu in Nastaliq. */
  own?: boolean;
  /** The name of a file: no number in it is a price or a date, so where it has no room it ends after any letter. "Quotation-v2.pdf"
   *  kept whole would leave nothing but "…". */
  name?: boolean;
  as?: "p" | "span" | "strong";
  className?: string;
  /** In front of and behind the words, without a language of their own. */
  before?: ReactNode;
  after?: ReactNode;
}

const RTL_LETTERS = /[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFC]/;
/** Letters that only Urdu writes, of the two languages the window knows. */
const URDU_LETTERS = /[ٹڈڑںھہےگپچژکی]/;
/** Words in such letters with what stands between them: “بعد المغرب” inside an English sentence. */
const RTL_WORDS = /[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFC]+(?:[\s\u200C\u200D]+[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFC]+)*/g;
const guess = (text: string) => (URDU_LETTERS.test(text) ? "ur" : RTL_LETTERS.test(text) ? "ar" : "en");

/** "one-five" is read aloud as one: it stays on one line. A longer chain may break, or it would leave the card. A number is whole
 *  or not there at all: "5,000", "$5k" or "15%" cut in the middle is another number, and so is "+2" without its sign. "3:12 PM" and "5,000 SAR" go as one:
 *  "PM" alone says nothing, and a number alone at the end of a row could be anything. So could "14:32" alone in the row below "minute". */
const NUMBER = "[+\u2212]?[$€£]?\\p{N}+(?:[.,:٫٬]\\p{N}+)*";
const UNIT = `(?:${UNITS.join("|")})(?![\\p{L}\\p{M}])`;
const MINUTE = `(?<![\\p{L}\\p{M}])(?:${MINUTES.join("|")})`;
const JOINED = new RegExp(`${MINUTE} ${NUMBER}|[\\p{L}\\p{N}]+(?:[-\u2010\u2013][\\p{L}\\p{N}]+)+|${NUMBER}(?:[%٪]|\\p{L}+|[ \u00A0]${UNIT})?`, "gu");
const LONGEST_JOINED = 24;
function together(text: string, from = 0): ReactNode[] {
  const out: ReactNode[] = [];
  let at = 0;
  for (const { 0: words, index } of text.matchAll(JOINED)) {
    if (words.length > LONGEST_JOINED) continue;
    out.push(text.slice(at, index), <span key={`w${from + index}`} className="mdc-whole">{words}</span>);
    at = index + words.length;
  }
  return [...out, text.slice(at)];
}

/** What runs the other way than its row, in a place of its own: a number or a Latin name in an Arabic row, "بعد المغرب" in an English one. */
interface Part {
  text: string;
  apart?: { "data-face"?: string; lang?: string };
}

/** A row in Latin letters: words in others get their own face, or the system takes any font that has them. */
function latinParts(text: string, own: boolean): Part[] {
  const out: Part[] = [];
  let at = 0;
  for (const { 0: words, index } of text.matchAll(RTL_WORDS)) {
    out.push({ text: text.slice(at, index) }, { text: words, apart: { "data-face": own ? "ar" : guess(words), lang: guess(words) } });
    at = index + words.length;
  }
  return [...out, { text: text.slice(at) }];
}
const rtlParts = (text: string): Part[] => bidiRuns(text, true).map((run) => ({ text: run.text, apart: run.isolate ? { lang: /\p{Script=Latin}/u.test(run.text) ? "en" : undefined } : undefined }));

/** The two halves of "4,000 ریال" and of "منٹ 14:32": the number runs the other way than its word, so they stand in two parts. */
const ENDS_IN_NUMBER = new RegExp(`${NUMBER}[ \u00A0]?$`, "u");
const BEGINS_WITH_UNIT = new RegExp(`^[ \u00A0]?${UNIT}`, "u");
const ENDS_IN_MINUTE = new RegExp(`${MINUTE} $`, "u");
const IS_NUMBER = new RegExp(`^${NUMBER}$`, "u");
function halves({ text, apart }: Part, next: Part | undefined): [string, string] | null {
  const minute = !apart && next?.apart && IS_NUMBER.test(next.text) && ENDS_IN_MINUTE.exec(text)?.[0];
  if (minute) return [minute, next.text];
  const number = ENDS_IN_NUMBER.exec(text)?.[0];
  const unit = number && next && BEGINS_WITH_UNIT.exec(next.text)?.[0];
  // A part of its own is never cut: its words would change places.
  if (!unit || !/[ \u00A0]/.test(number + unit) || (apart && number !== text) || (next.apart && unit !== next.text)) return null;
  return [number, unit];
}

function row(parts: Part[], name: boolean): ReactNode[] {
  if (name) return parts.map(({ text, apart }, i) => (apart ? <bdi key={`p${i}`} {...apart}>{text}</bdi> : text));
  const out: ReactNode[] = [];
  const put = (words: ReactNode, { apart }: Part, key: string) => (apart ? <bdi key={key} {...apart}>{words}</bdi> : words);
  let at = 0;
  let done = 0;
  parts.forEach((part, i) => {
    const text = part.text.slice(done);
    const pair = halves({ ...part, text }, parts[i + 1]);
    const rest = pair ? text.slice(0, -pair[0].length) : text;
    if (rest) out.push(...[put(together(rest, at + done), part, `p${i}`)].flat());
    if (pair) out.push(<span key={`u${i}`} className="mdc-whole">{put(pair[0], part, "n")}{put(pair[1], parts[i + 1], "u")}</span>);
    at += part.text.length;
    done = pair ? pair[1].length : 0;
  });
  return out;
}

export function Said({ text, lang, digits = "latin", own = false, name = false, as: Tag = "span", className, before, after }: SaidProps) {
  const props = langProps(lang || guess(text));
  const shown = digits === "local" ? localDigits(text, props["data-face"]) : text;
  const face = own ? menuProps(props.lang as WindowLang)["data-face"] : props["data-face"];
  return (
    <Tag className={className} {...props} data-face={face}>
      {before}
      {row(props.dir === "ltr" ? latinParts(shown, own) : rtlParts(shown), name)}
      {after}
    </Tag>
  );
}
