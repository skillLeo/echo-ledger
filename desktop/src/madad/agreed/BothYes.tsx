// The green card: both sides said yes. The points it covers, the time, and both sentences word for word with their place in the call.
// It is the strip's card (cards/) with the deal in it, so it is drawn once.
import type { ReactNode } from "react";
import { langProps } from "../bidi";
import { CheckCardView, isHidden, type AnyCard } from "../cards";
import { Said, type Digits } from "../cards/Said";
import { FrameIcon } from "../frame/icons";
import type { Agreed } from "../store/events";
import { word, type WindowLang } from "../words";
import { clockOf, heardByYou, pointOf } from "./points";
import "./agreed.css";

export interface BothYesProps {
  card: AnyCard;
  agreed: Agreed;
  lang: WindowLang;
  name?: string;
  digits?: Digits;
  row?: boolean;
  /** At the end of a sentence, by its place in the card's list: "Hear it". */
  proof?: (n: number) => ReactNode;
}

export function BothYes({ card, agreed, lang, name, digits, row, proof }: BothYesProps) {
  if (card.check !== 9 || agreed.state !== "agreed") return null;
  const time = clockOf(agreed.agreed_at, lang);
  const ids = isHidden(card) ? [] : card.vars.item_ids;
  // Only what is agreed: a point that is open again has no place on a green card.
  const items = agreed.items.filter((item) => ids.includes(item.id) && item.deal && !item.offer);
  const byYou = !isHidden(card) && heardByYou(card.proof);
  return (
    <CheckCardView card={card} lang={lang} name={name} digits={digits} row={row} actions={{ end: time && <Said className="mdg-time" text={time} lang={lang} digits={digits} />, proof }}
      deal={
        <>
          <ul className="mdg-tiles" {...langProps(lang)}>
            {items.map((item) => {
              const { id, topic, parts: [part] } = pointOf(item, lang, name);
              return (
                <li key={id} className="mdg-tile">
                  <Said className="mdg-topic" text={topic} lang={lang} />
                  {part.value !== undefined ? <Said className="mdg-value" text={part.value} lang={lang} digits={digits} /> : part.proof?.quote && <Said className="mdg-value" text={part.proof.quote.text} lang={part.proof.quote.lang} />}
                  <span className="mdg-ok"><FrameIcon name="check" /><Said text={word("W.agreed", lang)} lang={lang} /></span>
                </li>
              );
            })}
          </ul>
          {byYou && <Said className="mdg-by-you" text={word("agreed.heardByYou", lang)} lang={lang} />}
        </>
      } />
  );
}
