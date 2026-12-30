// What of a call stands in the strip: which places there are, how much of a private card this window may show, and what the user can answer.
import type { CallChoices } from "../adjust/choices";
import { langProps, localDigits } from "../bidi";
import { pointsOf } from "../cards/cardText";
import type { PrivacyKind } from "../frame/privacy";
import { cutAgreed } from "../rules";
import type { CallState, CheckCard, HiddenCard, Say } from "../store/events";
import type { Doubt } from "../store/doubt";
import type { CallView } from "../store/lineStore";
import { word, type WindowLang, type WordKey } from "../words";

export { answersOf } from "../cards";
export type Card = CheckCard | HiddenCard;
export type Digits = CallChoices["digits"];

/** A card about a rule of the user keeps its values only where the system said that the window is left out of screen shares; everywhere
 *  else, also while nobody knows, no more of it is handed on than that it is there. */
export function cardFor(card: Card | undefined, privacy: PrivacyKind): Card | undefined {
  if (!card || privacy === "private") return card;
  // The message says `private` itself; a rule in it is enough as well.
  if (!card.private && card.check !== 6 && !card.proof?.some((proof) => proof.kind === "rule")) return card;
  const { id, check, level, title_key, trial } = card;
  return { id, check, level, title_key, private: true, ...(trial && { trial }) };
}

/** What a sentence says, for its own window and for somebody who listens: the words to say, else the note, else what was missed, each point
 *  after `who` said it. */
export const toldOf = (say: Say, who?: (line_id: string) => string): string | undefined =>
  (say.text === undefined ? say.note?.text ?? pointsOf(say)?.map(({ line_id, text }) => (who ? `${who(line_id)}: ${text}` : text)).join(" ") : say.text) || undefined;

/** A sentence is never about a rule of the user, so a rule among its sources is a mistake somewhere. Its words may say the rule, so only a
 *  window nobody else sees has the sentence, without that source; every other one has none of it, as the web page that follows a call. One
 *  without words that can be read here (a purpose of a newer contract) leaves its place as it is instead of an empty card. */
export function sayFor(say: Say | undefined, privacy: PrivacyKind): Say | undefined {
  if (!say || !toldOf(say)) return undefined;
  const sources = say.sources?.filter((proof) => proof.kind !== "rule");
  if (sources?.length === say.sources?.length) return say;
  return privacy === "private" ? { ...say, sources } : undefined;
}

/** The call as this window may show it: no value that rests on a rule of the user, unless nobody else sees the window. The core takes none in
 *  such a value; this is the second lock, for the strip, the side panel and the pages before and after a call alike. */
export function callFor(call: CallView, privacy: PrivacyKind): CallView {
  const agreed = privacy === "private" ? call.agreed : cutAgreed(call.agreed);
  return agreed === call.agreed ? call : { ...call, agreed };
}

/** The core says "after" or "ended". */
export const isOver = (state: CallState | undefined) => state?.state === "after" || state?.state === "ended";

/** This call has had as many checks as it may, and it still runs. */
export const checksUsedUp = (state: CallState | undefined) => state?.checks === "paused" && state.checks_why === "used_up" && !isOver(state);

/** There is no translation and there are no checks for the language of this call yet, and it still runs. */
export const notReady = (state: CallState | undefined) => state?.checks === "paused" && state.checks_why === "language" && !isOver(state);

/** Nobody knows the language of this call yet, and until then there is no translation and there are no checks. It still runs. */
export const notKnown = (state: CallState | undefined) => state?.checks === "paused" && state.checks_why === "language_unknown" && !isOver(state);

/** This call has had as many suggested answers as it may, and it still runs. */
export const usedUp = (state: CallState | undefined) => state?.sentences === "off" && state.sentences_why === "used_up" && !isOver(state);

/** Why nobody can be asked for an answer now. What is used up does not come back by itself, so it is never "right now". */
export function whyNoAsk(state: CallState | undefined): WordKey {
  if (!state || isOver(state)) return "L.needCall";
  if (state.state === "paused") return "window.pausedStrip";
  if (checksUsedUp(state)) return "strip.checksUsedUp";
  if (notReady(state)) return "strip.language";
  if (notKnown(state)) return "strip.languageUnknown";
  if (usedUp(state)) return "strip.usedUp";
  if (state.checks !== "on") return "strip.noChecks";
  return state.sentences === "off" ? "strip.noAnswers" : "strip.firstWords";
}

/** Nothing is checked for a moment. While the line is lost no captions come either, and then nothing says that they go on. */
const noChecks = (state: CallState, lang: WindowLang) =>
  state.captions === "on" ? word("strip.noChecks", lang) : word("strip.noChecks", lang).replace(word("strip.captionsGoOn", lang), "").trim();

export function whyNoAskWords(state: CallState | undefined, lang: WindowLang): string {
  const why = whyNoAsk(state);
  return state && why === "strip.noChecks" ? noChecks(state, lang) : word(why, lang);
}

/** The words for it. That the rest goes on stands there only while it does. */
export const usedUpWords = (state: CallState, lang: WindowLang) =>
  [word("strip.usedUp", lang), ...(state.state === "live" && state.captions === "on" && state.checks === "on" ? [word("strip.goOn", lang)] : [])].join(" ");

/** Why nothing is checked now. A pause for a moment ends by itself; checks that are used up do not, so our user is told. */
const noChecksWords = (state: CallState, lang: WindowLang) =>
  notReady(state) || notKnown(state)
    // Not "the captions go on": in Arabic and Urdu that is the word for the translation, and there is none.
    ? [word(notReady(state) ? "strip.language" : "strip.languageUnknown", lang), ...(state.state === "live" ? [word("strip.restGoesOn", lang)] : [])].join(" ")
    : checksUsedUp(state)
    ? [word("strip.checksUsedUp", lang), ...(state.state === "live" && state.captions === "on" ? [word("strip.captionsGoOn", lang)] : [])].join(" ")
    : noChecks(state, lang);

/** What is not checked now, while the call runs: these words stand there and never "nothing to fix". `null`: all of it is checked. */
export function notChecked(state: CallState | undefined, lang: WindowLang): string | null {
  // Before the first message nobody knows anything of the call yet.
  if (!state) return word("strip.emptyCheck", lang);
  if (state.checks !== "on") return noChecksWords(state, lang);
  if (state.pack?.state !== "ready") return word(state.file_id ? "strip.fileNotRead" : "strip.noFile", lang);
  return state.looks === "off" ? word("strip.notAll", lang) : null;
}

/** The same in the word or two of a small place: that nothing is checked, or that there is no file to compare with, says itself there. */
export const notCheckedKey = (state: CallState | undefined): WordKey =>
  !state ? "switch.check" : state.checks !== "on" ? "line.notChecked" : state.pack?.state === "ready" || state.file_id ? "switch.check" : "L.noFile";

const OPEN: Record<Doubt, WordKey> = { listening: "line.listening", unclear: "strip.unclear", translation: "strip.mayBeWrong", notChecked: "strip.someNotChecked" };

/** Every check runs, and still nobody can say that nothing is to fix: the captions do not come, or a line of the call is open. `null`: it is true. */
export const stillOpen = ({ state, doubt }: CallView): WordKey | null =>
  state?.state === "live" && state.captions !== "on" ? "strip.notAll" : doubt ? OPEN[doubt] : null;

/** The card that stands now. The one of both sides' yes stands only while the deal is agreed: a point that is open again takes it away at
 *  once, also before the core does. */
export const cardNow = ({ card, agreed }: CallView): Card | undefined => (card?.check === 9 && agreed?.state !== "agreed" ? undefined : card);

/** The places the user wants. With "Captions only" there is none. After the call nothing is checked and nobody waits for an answer, so only
 *  a place that still holds something stays: a card, what both sides said yes to, a sentence. */
export function placesFor(call: CallView, choices: Pick<CallChoices, "check" | "say">) {
  const { state, say, agreed } = call;
  if (state?.level === "captions") return { check: false, say: false };
  const over = isOver(state);
  return { check: choices.check && (!over || !!cardNow(call) || !!agreed?.items.length), say: choices.say && (!over || !!say) };
}

/** ٠-٩ or ۰-۹ where the user wants them. */
export const inDigits = (text: string, lang: WindowLang, digits: Digits) => (digits === "local" ? localDigits(text, langProps(lang)["data-face"]) : text);
