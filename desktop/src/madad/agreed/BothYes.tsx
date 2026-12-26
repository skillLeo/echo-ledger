// The green card: both sides said yes. The points it covers, the time, and both sentences word for word with their place in the call.
// It is the strip's card (cards/) with the deal in it, so it is drawn once.
import type { ReactNode } from "react";
import { menuProps } from "../frame/menuText";
import { CheckCardView, isHidden, type AnyCard } from "../cards";
import { Said, type Digits } from "../cards/Said";
import { FrameIcon } from "../frame/icons";
import type { Agreed } from "../store/events";
import { word, type WindowLang } from "../words";
import { clockOf, pointOf } from "./points";
import "./agreed.css";

/** As many points as stand in one row of the strip. With more, the last place says how many: all of them stand in the panel, and here
 *  where the card may grow (agreed.css, mdc-place). */
const ROOM = 4;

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
  const over = items.length > ROOM;
  return (
    <CheckCardView card={card} lang={lang} name={name} digits={digits} row={row} actions={{ end: time && <Said className="mdg-time" text={time} lang={lang} digits={digits} own />, proof }}
      deal={items.length > 0 && (
        <ul className="mdg-tiles" {...menuProps(lang)}>
          {items.map((item, n) => {
            const { id, topic, parts: [part] } = pointOf(item, lang, name);
            return (
              <li key={id} className="mdg-tile" data-over={over && n >= ROOM - 1 ? "" : undefined}>
                <Said className="mdg-topic" text={topic} lang={lang} own />
                {part.value !== undefined ? <Said className="mdg-value" text={part.value} lang={lang} digits={digits} own /> : part.proof?.quote && <Said className="mdg-value" text={part.proof.quote.text} lang={part.proof.quote.lang} />}
                <span className="mdg-ok"><FrameIcon name="check" /><Said text={word("W.agreed", lang)} lang={lang} own /></span>
              </li>
            );
          })}
          {over && <li className="mdg-tile mdg-tile--more"><Said text={`+${items.length - ROOM + 1}`} lang={lang} digits={digits} own /></li>}
        </ul>
      )} />
  );
}
