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
/** A sentence that leans on a rule may say it in its own words: it does not come at all. */
const cutSay = (say: Say | undefined) => (hasRule(say?.sources) ? undefined : say);
const cutAgreed = (agreed: Agreed | undefined): Agreed | undefined => {
  const without = <T extends { proof: Proof[] }>(part: T) => ({ ...part, proof: part.proof.filter((proof) => !isRule(proof)) });
  const items = Array.isArray(agreed?.items) ? agreed.items : [];
  if (!agreed || !items.some(({ deal, offer }) => hasRule(deal?.proof) || hasRule(offer?.proof))) return agreed;
  return { ...agreed, items: items.map((item) => ({ ...item, ...(item.deal && { deal: without(item.deal) }), ...(item.offer && { offer: without(item.offer) }) })) };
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
