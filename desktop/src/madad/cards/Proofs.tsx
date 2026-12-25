// Where a card has it from: what was said or written, and when and where.
import type { ReactNode } from "react";
import type { Proof } from "../store/events";
import type { WindowLang } from "../words";
import { CardIcon } from "./CardIcon";
import { proofText } from "./cardText";
import { Said, type Digits } from "./Said";

/** Beside the two values and the sentence there is room for two. Where the card may grow (cards.css, mdc-place), all of
 *  them stand there and the "+2" goes. */
const ROOM = 2;
/** Between where it is from and the minute or the page. It goes with the first of them. */
const POINT = " · ";

export function Proofs({ proofs, lang, digits, action }: { proofs: readonly Proof[] | undefined; lang: WindowLang; digits?: Digits; action?: (n: number) => ReactNode }) {
  // `n` counts as the card does, also over a proof that is not drawn.
  const known = (proofs ?? []).flatMap((proof, n) => {
    const text = proofText(proof, lang);
    return text ? [{ n, ...text }] : [];
  });
  if (!known.length) return null;
  const more = known.length - ROOM;
  return (
    <ul className="mdc-proofs">
      {known.map(({ n, icon, quote, source, place, named }, i) => (
        <li key={n} className="mdc-proof">
          <CardIcon name={icon} />
          <span className="mdc-proof-text">
            {quote && <Said own={quote.own} className="mdc-quote" text={quote.text} lang={quote.lang} digits={quote.own ? digits : undefined} />}
            {source && !place && <Said own className={named ? "mdc-small mdc-name" : "mdc-small"} text={source} lang={named ? "" : lang} name={named} digits={named ? undefined : digits} />}
            {source && place && (
              <span className="mdc-small mdc-source">
                <span className="mdc-source-lead">
                  <Said own className="mdc-source-from" text={source.slice(0, -place.length)} lang={named ? "" : lang} name={named} digits={named ? undefined : digits} />
                  <span className="mdc-source-point">{POINT}</span>
                </span>
                <Said own className="mdc-source-place" text={place.slice(POINT.length)} lang={lang} digits={digits} />
              </span>
            )}
          </span>
          {more > 0 && i === ROOM - 1 && <Said own className="mdc-small mdc-more" text={`+${more}`} lang={lang} digits={digits} />}
          {action?.(n)}
        </li>
      ))}
    </ul>
  );
}
