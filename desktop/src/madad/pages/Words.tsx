// Words of a page with the numbers, prices and Latin names in them each in its own place, so "+971 50 123 4567", "3 of 7" or "$500" keep
// their order in an Arabic or Urdu line. `lang`: the language the words stand in.
import { bidiRuns, langProps } from "../bidi";

export function Words({ lang, children }: { lang: string; children: string }) {
  return <>{bidiRuns(children, langProps(lang).dir === "rtl").map((run, n) => (run.isolate ? <bdi key={n}>{run.text}</bdi> : run.text))}</>;
}
