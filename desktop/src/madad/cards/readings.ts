// What an open question is between: the values that were heard for one fact, as a person reads them.
import type { CardValue, Fact } from "../store/events";
import type { WindowLang } from "../words";
import { valueText } from "./valueText";

/** Fifteen and fifty, 4:13 and 4:30, 118,000 and 180,000: said in English they sound almost the same. The two numbers that differ, in the
 *  order they came, when the two texts differ in nothing but such a pair; 150 and 500 are none, and neither are 1.15 and 1.50. */
export function alikeDigits(a: string, b: string): [string, string] | undefined {
  let [from, end] = [0, 0];
  while (from < a.length && a[from] === b[from]) from += 1;
  while (end < Math.min(a.length, b.length) - from && a[a.length - 1 - end] === b[b.length - 1 - end]) end += 1;
  const two = [a, b].map((text) => text.slice(from, text.length - end)) as [string, string];
  const [low, high] = [...two].sort();
  return /^1[3-9]$/.test(low) && high === `${low[1]}0` && !/\d\.$/.test(a.slice(0, from)) && !/^\d/.test(a.slice(a.length - end)) ? two : undefined;
}
export const soundAlike = (a: string, b: string): boolean => alikeDigits(a, b) !== undefined;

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
