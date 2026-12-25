// What an open question is between: the values that were heard for one fact, as a person reads them.
import type { CardValue, Fact } from "../store/events";
import type { WindowLang } from "../words";
import { valueText } from "./valueText";

/** The readings that can be the right one, each with its place in the fact. An ear that heard nothing is no answer, and two that
 *  read the same are one. */
export function answersOf(fact: Fact | undefined, lang: WindowLang): { reading: number; text: string }[] {
  const answers: { reading: number; text: string }[] = [];
  if (!fact) return answers;
  for (const [reading, { kind = fact.kind, value, unit, text: said }] of fact.readings.entries()) {
    if (value === null) continue;
    const text = (value === undefined ? undefined : valueText({ kind, value, unit } as CardValue, lang)) ?? said;
    if (text && !answers.some((answer) => answer.text === text)) answers.push({ reading, text });
  }
  return answers;
}
