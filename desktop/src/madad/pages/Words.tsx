// Words of a page with the numbers, prices and Latin names in them each in its own place, so "+971 50 123 4567", "3 of 7" or "$500" keep
// their order in an Arabic or Urdu line. `lang`: the language the words stand in.
import { Fragment, type ReactNode } from "react";
import { bidiRuns, langProps } from "../bidi";
import { MINUTES } from "../cards/valueText";

const WITH_ITS_WORD = /(\p{N}[\p{N}.,:٫٬]* \p{L}+)/u;
/** The place in a recording, "minute 14:32": the number alone on the next line could be anything. */
const MINUTE = `(?<![\\p{L}\\p{M}])(?:${MINUTES.join("|")}) `;
const PLACE = new RegExp(`(${MINUTE}[\\p{N}:]+)`, "u");
const ENDS_IN_MINUTE = new RegExp(`${MINUTE}$`, "u");
const inOneLine = (text: string, what: RegExp): ReactNode[] => text.split(what).map((part, n) => (n % 2 ? <span key={n} className="mdp-whole">{part}</span> : part));

/** `whole`: "5,000 SAR" and "20 December" go to the next line together, for a headline, where half of a price would stand alone. */
export function Words({ lang, whole = false, children }: { lang: string; whole?: boolean; children: string }) {
  const runs = bidiRuns(children, langProps(lang).dir === "rtl");
  const what = whole ? WITH_ITS_WORD : PLACE;
  const all: ReactNode[] = [];
  for (let n = 0; n < runs.length; n++) {
    const { isolate, text } = runs[n];
    const next = runs[n + 1];
    // In an Arabic or Urdu line the number is a run of its own: its word is the first one of the next run, and "minute" the last of the one before.
    const word = whole && isolate && /^[\p{N}.,:٫٬]+$/u.test(text) && next && !next.isolate ? /^ \p{L}+/u.exec(next.text)?.[0] : undefined;
    const minute = !isolate && next?.isolate && /^[\p{N}:]+$/u.test(next.text) ? ENDS_IN_MINUTE.exec(text)?.[0] : undefined;
    if (word) {
      all.push(<span key={n} className="mdp-whole"><bdi>{text}</bdi>{word}</span>, <Fragment key={`${n} after`}>{inOneLine(runs[++n].text.slice(word.length), what)}</Fragment>);
    } else if (minute) {
      all.push(<Fragment key={`${n} before`}>{inOneLine(text.slice(0, -minute.length), what)}</Fragment>, <span key={n} className="mdp-whole">{minute}<bdi>{runs[++n].text}</bdi></span>);
    } else all.push(isolate ? <bdi key={n}>{inOneLine(text, what)}</bdi> : <Fragment key={n}>{inOneLine(text, what)}</Fragment>);
  }
  return <>{all}</>;
}
