// What of a call stands in the strip: which places there are, how much of a private card this window may show, and what the user can answer.
import type { CallChoices } from "../adjust/choices";
import { langProps, localDigits } from "../bidi";
import { pointsOf } from "../cards/cardText";
import type { PrivacyKind } from "../frame/privacy";
import type { CheckCard, HiddenCard, Level, Say } from "../store/events";
import type { WindowLang } from "../words";

export { answersOf } from "../cards";
export type Card = CheckCard | HiddenCard;
export type Digits = CallChoices["digits"];

/** A card about a rule of the user keeps its values only where the system said that the window is left out of screen shares; everywhere
 *  else, also while nobody knows, no more of it is handed on than that it is there. */
export function cardFor(card: Card | undefined, privacy: PrivacyKind): Card | undefined {
  if (!card || privacy === "private") return card;
  // The message says `private` itself; a rule in it is enough as well.
  if (!card.private && card.check !== 6 && !card.proof?.some((proof) => proof.kind === "rule")) return card;
  const { id, check, level, title_key } = card;
  return { id, check, level, title_key, private: true };
}

/** What a sentence says, for its own window and for somebody who listens: the words to say, else the note, else what was missed. */
export const toldOf = (say: Say): string | undefined => (say.text === undefined ? say.note?.text ?? pointsOf(say)?.map((point) => point.text).join(" ") : say.text) || undefined;

/** A sentence is never about a rule of the user, so a rule among its sources is a mistake somewhere. Its words may say the rule, so only a
 *  window nobody else sees has the sentence, without that source; every other one has none of it, as the web page that follows a call. One
 *  without words that can be read here (a purpose of a newer contract) leaves its place as it is instead of an empty card. */
export function sayFor(say: Say | undefined, privacy: PrivacyKind): Say | undefined {
  if (!say || !toldOf(say)) return undefined;
  const sources = say.sources?.filter((proof) => proof.kind !== "rule");
  if (sources?.length === say.sources?.length) return say;
  return privacy === "private" ? { ...say, sources } : undefined;
}

/** The places the user wants. With "Captions only" there is none. */
export const placesFor = (level: Level | undefined, { check, say }: Pick<CallChoices, "check" | "say">) => (level === "captions" ? { check: false, say: false } : { check, say });

/** ٠-٩ or ۰-۹ where the user wants them. */
export const inDigits = (text: string, lang: WindowLang, digits: Digits) => (digits === "local" ? localDigits(text, langProps(lang)["data-face"]) : text);
