// "What Madad heard", right when a call ends: only what was heard clearly in its finished lines. What two ears heard differently, what is
// still being listened to and what was cut off stays out: it stands with its red line in the captions. Values and words come from the
// record; nothing is counted, joined or guessed.
import { valueText } from "../cards";
import type { CardValue, Fact, FinishedLine } from "../store/events";
import type { StoredLine } from "../store/lineStore";
import type { WindowLang } from "../words";
import type { CallSaid, Spoken } from "./best";
import { say } from "./words";

export interface HeardValue {
  id: string;
  line_id: string;
  fact_id: string;
  /** "5,000 SAR", "about 5,000 SAR". */
  text: string;
  side: FinishedLine["side"];
  /** The words of the line it was said in. */
  quote: string;
  quote_lang: string;
  start_ms: number;
}

const PRICE = new Set<Fact["kind"]>(["amount", "percent"]);
const DAY = new Set<Fact["kind"]>(["date", "weekday", "day"]);
/** More of them would not be read at a glance; the newest count. */
export const SHOWN = 6;

const isSure = (fact: Fact) => fact.state === "clear" && fact.value !== undefined && fact.value !== null && !fact.two_meanings?.length;

/** The finished lines of the call, as both sides said them. */
export function finished(lines: Iterable<StoredLine | undefined>): FinishedLine[] {
  const out: FinishedLine[] = [];
  for (const line of lines) {
    if (!line || line.gone || line.wasCut || line.record.state === "moving" || line.record.echo || line.record.cut) continue;
    out.push(line.record);
  }
  return out;
}

/** The newest values, in the order they were said. The same value stands there once, where it was said last. */
export function heardIn(lines: readonly FinishedLine[], lang: WindowLang): HeardValue[] {
  const by = new Map<string, HeardValue>();
  for (const line of lines) {
    for (const fact of line.facts) {
      if (!isSure(fact) || !(PRICE.has(fact.kind) || DAY.has(fact.kind))) continue;
      const value = valueText(fact as CardValue, lang);
      if (!value) continue;
      const text = fact.soft ? say("about.value", lang, { value }) : value;
      by.delete(text);
      by.set(text, { id: `${line.id} ${fact.id}`, line_id: line.id, fact_id: fact.id, text, side: line.side, quote: line.shown.text, quote_lang: line.lang ?? line.side_lang ?? "", start_ms: fact.sound[0] });
    }
  }
  return [...by.values()].slice(-SHOWN);
}

/** The same call for the rules of the best way (best.ts). */
export function saidIn(lines: readonly FinishedLine[], { task, country }: { task: boolean; country?: string }): CallSaid {
  let price: CallSaid["price"] = null;
  let date = false;
  const spoken = lines.map((line): Spoken => {
    for (const fact of line.facts) {
      if (!isSure(fact)) continue;
      if (fact.kind === "amount" && typeof fact.value === "number" && fact.value > (price?.value ?? 0)) price = { value: fact.value, unit: fact.unit };
      if (DAY.has(fact.kind)) date = true;
    }
    return { side: line.side, lang: line.lang ?? line.side_lang ?? "en", text: line.shown.text, not: line.facts.some((fact) => fact.kind === "not") };
  });
  return { lines: spoken, price, date, task, country };
}
