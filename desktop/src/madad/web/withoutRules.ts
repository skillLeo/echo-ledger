// The person's own rules never stand on a web page. The way to the page takes them out (contract 6.1); if it ever does not,
// they end here, before anything keeps them. The page puts this around every source it is given (CallPage.tsx), so no
// source has to think of it. The call window shows them, as long as nobody else can see it (strip/shown.ts).
import { cutAgreed, hasRule } from "../rules";
import type { Agreed, CallEvent, CheckCard, HiddenCard, Say } from "../store/events";
import type { CallSource } from "./source";

/** Of a card with a rule in it only the title may be known. */
export function cutCard(card: CheckCard | HiddenCard): CheckCard | HiddenCard {
  if (card.private !== true && card.check !== 6 && !hasRule(card.proof)) return card;
  const { id, check, level, title_key } = card;
  return { id, check, level, title_key, private: true };
}

/** A sentence that leans on a rule may say it in its own words: it does not come at all. The relay sends an empty one in its place. */
const cutSay = (say: Say | undefined) => (say?.id && !hasRule(say.sources) ? say : undefined);

/** What the page may get of a message. Without its sentence a `say.text` only takes the one before it away. */
function cut(message: CallEvent): CallEvent {
  switch (message.type) {
    case "check.card":
      return { ...message, data: { card: cutCard(message.data.card) } };
    case "say.text":
      return { ...message, data: cutSay(message.data) as Say };
    case "agreed.changed":
      return { ...message, data: cutAgreed(message.data) as Agreed };
    case "call.snapshot": {
      const { card, say, agreed } = message.data;
      return { ...message, data: { ...message.data, card: card && cutCard(card), say: cutSay(say), agreed: cutAgreed(agreed) } };
    }
    default:
      return message;
  }
}

export const withoutRules = (source: CallSource): CallSource => ({
  open: (from, listener) => source.open(from, { ...listener, message: (message) => listener.message(cut(message)) }),
});
