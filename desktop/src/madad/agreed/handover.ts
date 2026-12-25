// What "Send on WhatsApp" takes along: the card as a picture, in both languages, and a short text with the link. Nothing here sends: whoever
// asked for it does, after the user's press. The picture and its file name hold no name of a person (security D-28).
import type { AfterData, CardSide } from "../pages/data";
import type { Agreed, AgreedItem } from "../store/events";
import { word, type WindowLang } from "../words";
import { clockOf, dayOf, heardByYou, plainWords, pointValue } from "./points";

/** `senderHeard`: Madad could not hear the other side's yes, so it is the user's own word, and the card says that it is. */
export type Card = AfterData["card"] & { senderHeard?: true };

/** The languages the card can be written in. Everybody else reads English. */
export const cardLang = (lang: string): WindowLang => (/^ar\b/i.test(lang) ? "ar" : /^ur\b(?!-latn)/i.test(lang) ? "ur" : "en");

/** What counts for a point now: the open offer, else the deal. */
const valueOf = ({ deal, offer }: AgreedItem) => (offer ?? deal)?.value;

/** The card in the user's language and the other side's: the same points in the same order. `undefined`: there is no point yet, or one that
 *  cannot be written in both. A card that leaves a point out says something else than what was agreed. */
export function cardOf(agreed: Agreed, mine: string, theirs: string): Card | undefined {
  const items = agreed.items.filter(valueOf);
  if (!items.length) return undefined;
  const senderHeard = agreed.state === "agreed" && items.some(({ deal }) => heardByYou(deal?.proof));
  const sides: CardSide[] = [];
  // Theirs first: the client reads this card.
  for (const lang of new Set([cardLang(theirs), cardLang(mine)])) {
    const rows = items.flatMap((item) => {
      const [topic, value] = [plainWords(item.topic.names[lang] ?? ""), pointValue(valueOf(item)!, lang, { year: true })];
      return topic && value ? [{ topic, value }] : [];
    });
    if (rows.length !== items.length) return undefined;
    const [day, time] = [dayOf(agreed.agreed_at, lang, { year: true }), clockOf(agreed.agreed_at, lang)];
    sides.push({ lang, rows, yes: agreed.state === "agreed" && day && time ? `${day} · ${word(senderHeard ? "agreed.senderHeard" : "agreed.both", lang, { time })}` : undefined });
  }
  // Left to right first, as people read the two halves of the picture.
  sides.sort((a, b) => Number(a.lang !== "en") - Number(b.lang !== "en"));
  return { state: agreed.state === "agreed" ? "agreed" : "said", sides, ...(senderHeard && { senderHeard }) };
}

/** The message that goes with the card, in the other side's language. */
export function messageText(card: Card, { theirs, name, link, day }: { theirs: string; name?: string; link: string; day?: string }): string {
  const lang = cardLang(theirs);
  const them = name && plainWords(name).replace(/\s+/g, " ").trim();
  const on = dayOf(day, lang);
  return [[them && word("agreed.hello", lang, { name: them }), card.state === "agreed" && on ? word("agreed.message", lang, { day: on }) : word("agreed.messageNow", lang)].filter(Boolean).join(" "), link].join("\n");
}

export interface Handover {
  /** Null: it could not be made. The text goes alone, and the window says so. */
  picture: File | null;
  text: string;
}

export async function makeHandover(agreed: Agreed, { mine, theirs, name, link }: { mine: string; theirs: string; name?: string; link: string }, draw: (card: Card) => Promise<Blob | null>): Promise<Handover | undefined> {
  const card = cardOf(agreed, mine, theirs);
  if (!card) return undefined;
  const drawn = await draw(card).catch(() => null);
  const day = agreed.agreed_at?.slice(0, 10);
  return { picture: drawn && new File([drawn], `agreement${day ? `-${day}` : ""}.png`, { type: "image/png" }), text: messageText(card, { theirs, name, link, day }) };
}
