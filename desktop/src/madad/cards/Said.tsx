// Words of a card: with their language, their direction, and each number or Latin name in its own place.
import type { ReactNode } from "react";
import { bidiRuns, langProps, localDigits } from "../bidi";
import { menuProps } from "../frame/menuText";
import type { WindowLang } from "../words";

export type Digits = "latin" | "local";

export interface SaidProps {
  text: string;
  /** "" when nobody knows it: then the letters decide. */
  lang: string;
  digits?: Digits;
  /** The window's own words (a title, a label, a source): in the letters of its menus. What somebody said, or is to say,
   *  keeps the letters of its language: Urdu in Nastaliq. */
  own?: boolean;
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
 *  or not there at all: "5,000", "$5k" or "15%" cut in the middle is another number, and so is "+2" without its sign. "3:12 PM" goes as one: "PM" alone says nothing. */
const JOINED = /[\p{L}\p{N}]+(?:[-\u2010\u2013][\p{L}\p{N}]+)+|[+\u2212]?[$€£]?\p{N}+(?:[.,:٫٬]\p{N}+)*(?:[%٪]|\p{L}+|[ \u00A0][AP]M\b)?/gu;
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

/** A row in Latin letters: words in others get their own face, or the system takes any font that has them. */
function latinRow(text: string, own: boolean): ReactNode[] {
  const out: ReactNode[] = [];
  let at = 0;
  for (const { 0: words, index } of text.matchAll(RTL_WORDS)) {
    out.push(...together(text.slice(at, index), at), <bdi key={index} data-face={own ? "ar" : guess(words)}>{words}</bdi>);
    at = index + words.length;
  }
  return [...out, ...together(text.slice(at), at)];
}

export function Said({ text, lang, digits = "latin", own = false, as: Tag = "span", className, before, after }: SaidProps) {
  const props = langProps(lang || guess(text));
  const shown = digits === "local" ? localDigits(text, props["data-face"]) : text;
  const face = own ? menuProps(props.lang as WindowLang)["data-face"] : props["data-face"];
  return (
    <Tag className={className} {...props} data-face={face} lang={lang || undefined}>
      {before}
      {props.dir === "ltr" ? latinRow(shown, own) : bidiRuns(shown, true).map((run, i) => (run.isolate ? <bdi key={i}>{together(run.text)}</bdi> : together(run.text)))}
      {after}
    </Tag>
  );
}
