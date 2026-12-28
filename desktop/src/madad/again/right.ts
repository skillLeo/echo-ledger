// Which grey values of a line our user can say are right. Only in a line that was cut: there nobody else can make a value clear,
// and hearing it again never does. In every other line the record refuses the tap (docs/MADAD_CONTRACT.md, section 5).
import { valueText } from "../cards/valueText";
import type { CallState, CardValue, Fact } from "../store/events";
import type { StoredLine } from "../store/lineStore";
import type { WindowLang } from "../words";

export interface Right {
  /** The fact that is tapped. It has one reading, so that is the one that is right. */
  id: string;
  /** What gets clear with this one tap, as a person reads it. */
  text: string;
  /** The facts whose words mean this one when they are pressed. */
  covers: readonly string[];
}

const only = ({ readings }: Fact) => (readings.length === 1 && readings[0].value !== undefined && readings[0].value !== null ? readings[0] : undefined);

function textOf(fact: Fact, lang: WindowLang, as: object = {}): string {
  const { kind = fact.kind, value, unit, text } = only(fact)!;
  return valueText({ kind, value, unit, per: "per" in fact ? fact.per : undefined, ...as } as CardValue, lang) ?? text;
}

/** "4,000 – 5,000 SAR": the unit stands once when both ends have the same. */
function rangeText(low: Fact, high: Fact, lang: WindowLang): string {
  const isSame = low.kind === "amount" && high.kind === "amount" && only(low)!.unit === only(high)!.unit;
  return `${textOf(low, lang, isSame ? { kind: "number", unit: undefined } : {})} – ${textOf(high, lang)}`;
}

export function rightsOf({ record, gone, wasCut }: StoredLine, call: CallState | undefined, lang: WindowLang): Right[] {
  if (gone || !wasCut || record.state === "moving" || !call || call.state === "ended") return [];
  // While nobody checks, a value is grey only as long as the line says itself that it was cut (paintLine.ts).
  if (!record.cut && call.checks !== "on") return [];
  const { facts } = record;
  const rights: Right[] = [];
  for (const fact of facts) {
    if (fact.state !== "not_checked" || !only(fact) || rights.some(({ covers }) => covers.includes(fact.id))) continue;
    // Whoever taps one end of a range reads the other one with it, so the record makes both clear, and both are named.
    const other = facts.find(({ id, state }) => id === fact.range?.with && (state === "not_checked" || state === "held"));
    if (other && only(other)) {
      const [low, high] = fact.range?.end === "high" ? [other, fact] : [fact, other];
      rights.push({ id: fact.id, text: rangeText(low, high, lang), covers: [fact.id, other.id] });
    } else rights.push({ id: fact.id, text: textOf(fact, lang), covers: [fact.id] });
  }
  return rights;
}
