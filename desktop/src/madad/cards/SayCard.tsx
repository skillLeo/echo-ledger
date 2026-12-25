// One sentence to say: whole, already checked, in the other side's language, with its meaning in yours. Or a short hint.
import type { ReactNode } from "react";
import { langProps } from "../bidi";
import type { Say } from "../store/events";
import { word, type WindowLang } from "../words";
import { CardIcon } from "./CardIcon";
import { Proofs } from "./Proofs";
import { Said, type Digits } from "./Said";
import "../styles";
import "./cards.css";

export interface SayCardProps {
  say: Say;
  lang: WindowLang;
  digits?: Digits;
  /** One line only: the icon, the title and the sentence. */
  row?: boolean;
  actions?: {
    /** At the end of the title row. */
    end?: ReactNode;
    /** At the end of a source, by its place in the sentence's list. */
    source?: (n: number) => ReactNode;
  };
}

export function SayCard({ say, lang, digits, row = false, actions }: SayCardProps) {
  // The sentence itself is read aloud as it stands: its digits are its own.
  const main = say.text === undefined ? say.note : say;
  if (!main?.text) return null;
  const Row = row ? "span" : "div";
  const head = (
    <Row className="mdc-head">
      <CardIcon name="say" />
      <Said className="mdc-title" as="strong" text={word(say.text === undefined ? "L.whatT" : "L.sayT", lang)} lang={lang} />
      {row && <Said className="mdc-line" text={main.text} lang={main.lang} />}
      {actions?.end && <span className="mdc-end">{actions.end}</span>}
    </Row>
  );
  const box = { className: "mdc mdc--say", "data-long": main.text.length > 96 ? "" : undefined, ...langProps(lang) };
  if (row) return <span {...box} data-row="">{head}</span>;
  return (
    <div {...box}>
      {head}
      <div className="mdc-main">
        {say.text !== undefined && say.note && <Said className="mdc-note" as="p" text={say.note.text} lang={say.note.lang} digits={digits} />}
        <Said className={say.text === undefined ? "mdc-note" : "mdc-say"} as="p" text={main.text} lang={main.lang} />
        {say.text !== undefined && say.meaning && <Said className="mdc-meaning" as="p" text={say.meaning.text} lang={say.meaning.lang} digits={digits} />}
        <Proofs proofs={say.sources} lang={lang} digits={digits} action={actions?.source} />
      </div>
    </div>
  );
}
