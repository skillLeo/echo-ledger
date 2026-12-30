// One sentence to say: whole, already checked, in the other side's language, with its meaning in yours. Or a short hint, or
// what the person missed: the last minute in at most three points.
import type { ReactNode } from "react";
import { menuProps } from "../frame/menuText";
import type { Say } from "../store/events";
import { word, type WindowLang } from "../words";
import { CardIcon } from "./CardIcon";
import { meaningOf, pointFrom, pointsOf } from "./cardText";
import { Proofs } from "./Proofs";
import { Said, type Digits } from "./Said";
import "../styles";
import "./cards.css";

export interface SayCardProps {
  say: Say;
  lang: WindowLang;
  digits?: Digits;
  /** The other side's name, and when a line began: a point says whose line it is from. */
  name?: string;
  lineStart?: (line_id: string) => number | undefined;
  /** One line only: the icon, the title and the sentence. Of what was missed only the title: a point never stands without who said it and when,
   *  and for all of that a line has no room. */
  row?: boolean;
  actions?: {
    /** At the end of the title row. */
    end?: ReactNode;
    /** At the end of a source or a point, by its place in the sentence's list. */
    source?: (n: number) => ReactNode;
  };
}

export function SayCard({ say, lang, digits, name, lineStart, row = false, actions }: SayCardProps) {
  const points = pointsOf(say);
  // The sentence itself is read aloud as it stands: its digits are its own.
  const main = say.purpose === "missed" ? points && { lang: say.lang, text: points[points.length - 1].text } : say.text === undefined ? say.note : say;
  if (!main?.text) return null;
  const Row = row ? "span" : "div";
  const head = (
    <Row className="mdc-head">
      <CardIcon name="say" />
      <Said own className="mdc-title" as="strong" text={word(points ? "phone.missed" : say.text === undefined ? "L.whatT" : "L.sayT", lang)} lang={lang} />
      {row && !points && <Said own={say.text === undefined} className="mdc-line" text={main.text} lang={main.lang} />}
      {actions?.end && <span className="mdc-end">{actions.end}</span>}
    </Row>
  );
  const box = { className: "mdc mdc--say", "data-long": main.text.length > 96 ? "" : undefined, ...menuProps(lang) };
  if (row) return <span {...box} data-row="" data-missed={points && ""}>{head}</span>;
  if (say.purpose === "missed") {
    return (
      <div {...box} data-points="">
        {head}
        <ol className="mdc-points">
          {points?.map(({ line_id, text }, n) => (
            <li key={n} className="mdc-point">
              <span className="mdc-point-text">
                <Said className="mdc-point-says" text={text} lang={main.lang} digits={digits} />
                <Said own className="mdc-small" text={pointFrom(line_id, lineStart?.(line_id), lang, name)} lang={lang} digits={digits} />
              </span>
              {actions?.source?.(n)}
            </li>
          ))}
        </ol>
      </div>
    );
  }
  const meaning = say.text !== undefined && meaningOf(say);
  return (
    <div {...box}>
      {head}
      <div className="mdc-main">
        {say.text !== undefined && say.note && <Said own className="mdc-note" as="p" text={say.note.text} lang={say.note.lang} digits={digits} />}
        <Said own={say.text === undefined} className={say.text === undefined ? "mdc-note" : "mdc-say"} as="p" text={main.text} lang={main.lang} />
        {meaning && <Said className="mdc-meaning" as="p" text={meaning.text} lang={meaning.lang} digits={digits} />}
        <Proofs proofs={say.sources} lang={lang} digits={digits} action={actions?.source} />
      </div>
    </div>
  );
}
