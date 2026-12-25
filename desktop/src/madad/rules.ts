// A rule of our user ("never under 4,000") may stand behind something the call says. What leans on one is only for the user: the web page that
// follows a call never gets it (web/withoutRules.ts), and the window shows it only where nobody else sees it (strip/shown.ts).
import type { Agreed, Proof } from "./store/events";

const isRule = (proof: Proof | undefined) => proof?.kind === "rule";
export const hasRule = (proof: unknown) => Array.isArray(proof) && proof.some(isRule);
/** What was agreed or offered stays without the rule. Was the rule all that stood behind it, then the value is the rule's own
 *  number and goes too, and with the last value the whole point. */
export const cutAgreed = (agreed: Agreed | undefined): Agreed | undefined => {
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
