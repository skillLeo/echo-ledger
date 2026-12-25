// The person's own rules never stand on a web page. The way to the page takes them out (contract 6.1); if it ever does not,
// they end here, before anything keeps them. The page puts this around every source it is given (CallPage.tsx), so no
// source has to think of it. The call window shows them: it follows without this.
import type { Agreed, CallEvent, CheckCard, HiddenCard, Proof, Say } from "../store/events";
import type { CallSource } from "./source";

/** Of a card with a rule in it only the title may be known. */
export function cutCard(card: CheckCard | HiddenCard): CheckCard | HiddenCard {
  if (card.private !== true && card.check !== 6 && !hasRule(card.proof)) return card;
  const { id, check, level, title_key } = card;
  return { id, check, level, title_key, private: true };
}

const isRule = (proof: Proof | undefined) => proof?.kind === "rule";
const hasRule = (proof: unknown) => Array.isArray(proof) && proof.some(isRule);
/** A sentence that leans on a rule may say it in its own words: it does not come at all. The relay sends an empty one in its place. */
const cutSay = (say: Say | undefined) => (say?.id && !hasRule(say.sources) ? say : undefined);
/** What was agreed or offered stays without the rule. Was the rule all that stood behind it, then the value is the rule's own
 *  number and goes too, and with the last value the whole point. */
const cutAgreed = (agreed: Agreed | undefined): Agreed | undefined => {
  const items = Array.isArray(agreed?.items) ? agreed.items : [];
  if (!agreed || !items.some(({ deal, offer }) => hasRule(deal?.proof) || hasRule(offer?.proof))) return agreed;
  const without = <T extends { proof: Proof[] }>(part: T | undefined): T | undefined => {
    if (!part || !hasRule(part.proof)) return part;
    const proof = part.proof.filter((one) => !isRule(one));
    return proof.length ? { ...part, proof } : undefined;
  };
  return {
    ...agreed,
    items: items.flatMap((item) => {
      if (!hasRule(item.deal?.proof) && !hasRule(item.offer?.proof)) return [item];
      const { deal, offer, ...rest } = item;
      const [first, second] = [without(deal), without(offer)];
      return first || second ? [{ ...rest, ...(first && { deal: first }), ...(second && { offer: second }) }] : [];
    }),
  };
};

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
