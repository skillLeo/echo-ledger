// "Try a sentence" (docs/MADAD_API.md, MM-15b). The relay chose the card, with the checks of a call; here it gets the words
// that the call window has for it, and nothing about it is decided again.
import { valueText, sentenceOf, titleOf } from "../../madad/cards";
import { noteOf, trialOf } from "../../madad/cards/cardText";
import type { CheckCard } from "../../madad/store/events";
import { word } from "../../madad/words";
import { proofOf } from "./answers";
import { PeopleError, type TryAnswer } from "./data";
import type { Words } from "./words";

export type Tried = { answer: "card"; card: CheckCard } | { answer: "quiet" | "not_checked" | "off"; card: null };
/** Who it is about: as they are called, and the rules in the order of the page. */
export interface About { name?: string; rules: readonly string[] }

const QUIET: TryAnswer = { kind: "quiet", title: "", text: "", proof: null, ruleNumber: null, say: [] };

export function triedFrom({ answer, card }: Tried, { name, rules }: About, { lang }: Words): TryAnswer {
  if (answer === "quiet") return QUIET;
  // Only a kind of warning that is off for this person had something to say. That is not "nothing to fix" either.
  if (answer === "off") throw new PeopleError("kind_off");
  // Nobody could look at it. It is never told as "nothing to fix".
  if (answer !== "card" || !card) throw new PeopleError("not_checked");
  const title = titleOf(card, lang, name);
  // A check that only a newer version of the app knows.
  if (!title) throw new PeopleError("failed");
  const [before, now] = card.check === 1 ? [valueText(card.vars.agreed, lang), valueText(card.vars.now, lang)] : [];
  // The call window draws the days of the week for a day off. Here the better day stands in words.
  const spoken = card.check === 4 ? { ...card, vars: { ...card.vars, days: undefined } } : card;
  const lines = [before && now && word("card.wasNow", lang, { before, now }), sentenceOf(card, lang, { name }), noteOf(spoken, lang)];
  const rule = card.proof?.find((proof) => proof.kind === "rule");
  const at = rule ? rules.indexOf(rule.rule_id) : -1;
  return {
    kind: card.check === 6 ? "rule" : card.level === "amber" || card.level === "red" ? "changed" : "note",
    title, trial: trialOf(card, lang), text: [...new Set(lines.filter(Boolean))].join("\n"),
    proof: card.proof?.map(proofOf).find((proof) => proof !== null) ?? null,
    ruleNumber: at < 0 ? null : at + 1,
    private: card.check === 6 || card.private === true || rule !== undefined,
    say: [],
    check: card.check,
  };
}
