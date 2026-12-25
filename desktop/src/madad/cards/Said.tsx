// Words of a card: with their language, their direction, and each number or Latin name in its own place.
import type { ReactNode } from "react";
import { bidiRuns, langProps, localDigits } from "../bidi";

export type Digits = "latin" | "local";

export interface SaidProps {
  text: string;
  /** "" when nobody knows it: then the letters decide. */
  lang: string;
  digits?: Digits;
  as?: "p" | "span" | "strong";
  className?: string;
  /** In front of and behind the words, without a language of their own. */
  before?: ReactNode;
  after?: ReactNode;
}

const RTL_LETTERS = /[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFC]/;
/** Letters that only Urdu writes, of the two languages the window knows. */
const URDU_LETTERS = /[ٹڈڑںھہےگپچژکی]/;
const guess = (text: string) => (URDU_LETTERS.test(text) ? "ur" : RTL_LETTERS.test(text) ? "ar" : "en");

export function Said({ text, lang, digits = "latin", as: Tag = "span", className, before, after }: SaidProps) {
  const props = langProps(lang || guess(text));
  const shown = digits === "local" ? localDigits(text, props["data-face"]) : text;
  return (
    <Tag className={className} {...props} lang={lang || undefined}>
      {before}
      {bidiRuns(shown, props.dir === "rtl").map((run, i) => (run.isolate ? <bdi key={i}>{run.text}</bdi> : run.text))}
      {after}
    </Tag>
  );
}
