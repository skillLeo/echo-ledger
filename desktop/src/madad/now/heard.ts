// "What Madad heard", right when a call ends: only what was heard clearly in its finished lines. What two ears heard differently, what is
// still being listened to and what was cut off stays out: it stands with its red line in the captions. Values and words come from the
// record; nothing is counted, joined or guessed.
import { pointOf } from "../agreed/points";
import { valueText } from "../cards";
import type { CardValue, Fact, FinishedLine, Proof } from "../store/events";
import type { CallView, StoredLine } from "../store/lineStore";
import type { WindowLang } from "../words";
import type { CallSaid, Spoken } from "./best";
import { say } from "./words";

/** One place of the call: the values that were heard there, and the words they stood in. */
export interface HeardAt {
  id: string;
  /** "5,000 SAR", "about 5,000 SAR", in the order they were said. */
  values: string[];
  side: FinishedLine["side"];
  /** What the call calls it: "Website · You said". Only for a point of the deal; else the words of the line stand there. */
  about?: string;
  quote?: { text: string; lang: string };
  /** A price of the deal. */
  isPrice?: true;
  /** Where it can be heard, always in this call. */
  proof: Extract<Proof, { kind: "this_call" }>;
}

const PRICE = new Set<Fact["kind"]>(["amount", "percent"]);
const DAY = new Set<Fact["kind"]>(["date", "weekday", "day"]);
/** More of them would not be read at a glance; the newest count. */
export const SHOWN = 4;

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

const textOf = (fact: Fact, lang: WindowLang) => {
  const value = isSure(fact) && (PRICE.has(fact.kind) || DAY.has(fact.kind)) ? valueText(fact as CardValue, lang) : undefined;
  return value && fact.soft ? say("about.value", lang, { value }) : value;
};

/** Nothing in the sentence is open any more. An unsure "not" or name beside a clear price turns round what the sentence says, and here it would
 *  stand without its red line. */
const isAllClear = ({ facts }: FinishedLine) => facts.every((fact) => fact.state === "clear" && !fact.two_meanings?.length);

/** The newest lines with a value, in the order they were said. The same value stands there once, where it was said last. */
export function heardIn(lines: readonly FinishedLine[], lang: WindowLang): HeardAt[] {
  const seen = new Set<string>();
  const out: HeardAt[] = [];
  for (let n = lines.length - 1; n >= 0 && out.length < SHOWN; n--) {
    const line = lines[n];
    if (!isAllClear(line)) continue;
    const values = [...new Set(line.facts.flatMap((fact) => textOf(fact, lang) ?? []))].filter((text) => !seen.has(text));
    if (!values.length) continue;
    values.forEach((text) => seen.add(text));
    const { id, side, start_ms, end_ms, shown } = line;
    const said = line.lang ?? line.side_lang ?? "";
    out.unshift({ id, values, side, quote: { text: shown.text, lang: said }, proof: { kind: "this_call", line_id: id, start_ms, end_ms, said_by: side, quote: shown.text, quote_lang: said } });
  }
  return out;
}

/** The points of the deal by their names, as far as they were said in this call: what one side says now, then what both had said yes to. A deal
 *  of an earlier call stands in the file of the person; here it would look like heard today. */
export function pointsIn(call: CallView, lang: WindowLang, name?: string): HeardAt[] {
  const { agreed, state } = call;
  // The deal of one person is never on the page of another.
  if (!agreed || agreed.state === "none" || (agreed.file_id !== undefined && agreed.file_id !== state?.file_id)) return [];
  return agreed.items.flatMap((item) => {
    const { topic, parts } = pointOf(item, lang, name);
    // With both, the deal is the first part and the offer the last one.
    return ([["offer", item.offer, parts[parts.length - 1]], ["deal", item.deal, parts[0]]] as const).flatMap(([is, given, part]): HeardAt[] => {
      const proof = given?.proof.find((one) => one.kind === "this_call");
      if (!given || !proof || !part?.value) return [];
      return [{ id: `${item.id} ${is}`, values: [part.value], side: proof.said_by, about: `${topic} · ${part.state}`, proof, ...(given.value.kind === "amount" && { isPrice: true as const }) }];
    });
  });
}

/** The price for the small picture of the page: of the deal, else the newest clear one. */
export function priceIn(call: CallView, lines: readonly FinishedLine[], lang: WindowLang): string | undefined {
  const deal = pointsIn(call, lang).find(({ isPrice }) => isPrice);
  if (deal) return deal.values[0];
  for (const line of [...lines].reverse()) if (isAllClear(line)) for (const fact of line.facts) if (fact.kind === "amount") { const text = textOf(fact, lang); if (text) return text; }
  return undefined;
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
