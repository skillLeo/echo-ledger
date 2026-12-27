// Words of a page with the numbers, prices and Latin names in them each in its own place, so "+971 50 123 4567", "3 of 7" or "$500" keep
// their order in an Arabic or Urdu line. `lang`: the language the words stand in.
import { Fragment, type ReactNode } from "react";
import { bidiRuns, langProps } from "../bidi";

const WITH_ITS_WORD = /(\p{N}[\p{N}.,:٫٬]* \p{L}+)/u;
const inOneLine = (text: string): ReactNode[] => text.split(WITH_ITS_WORD).map((part, n) => (n % 2 ? <span key={n} className="mdp-whole">{part}</span> : part));

/** `whole`: "5,000 SAR" and "20 December" go to the next line together, for a headline, where half of a price would stand alone. */
export function Words({ lang, whole = false, children }: { lang: string; whole?: boolean; children: string }) {
  const runs = bidiRuns(children, langProps(lang).dir === "rtl");
  if (!whole) return <>{runs.map((run, n) => (run.isolate ? <bdi key={n}>{run.text}</bdi> : run.text))}</>;
  const all: ReactNode[] = [];
  for (let n = 0; n < runs.length; n++) {
    const { isolate, text } = runs[n];
    // In an Arabic or Urdu line the number is a run of its own, and its word is the first one of the next.
    const word = isolate && /^[\p{N}.,:٫٬]+$/u.test(text) && runs[n + 1] && !runs[n + 1].isolate ? /^ \p{L}+/u.exec(runs[n + 1].text)?.[0] : undefined;
    if (word) {
      all.push(<span key={n} className="mdp-whole"><bdi>{text}</bdi>{word}</span>, <Fragment key={`${n} after`}>{inOneLine(runs[++n].text.slice(word.length))}</Fragment>);
    } else all.push(isolate ? <bdi key={n}>{inOneLine(text)}</bdi> : <Fragment key={n}>{inOneLine(text)}</Fragment>);
  }
  return <>{all}</>;
}
