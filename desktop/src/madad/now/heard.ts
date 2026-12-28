// "What Madad heard", right when a call ends: only what both sides said yes to in this call. A single sentence gives no value, however clear it
// is: it may be refused in the same breath, or changed in the next one, and here it would stand without that. Nothing is counted, joined or
// guessed; the words of the call stand in the captions, with their red lines.
import { heardByYou, pointOf } from "../agreed/points";
import type { AgreedItem, CardValue, Fact, FinishedLine, Proof } from "../store/events";
import type { CallView, StoredLine } from "../store/lineStore";
import { word, type WindowLang } from "../words";
import { SAID_AS, type CallSaid, type Spoken } from "./best";

type SaidHere = Extract<Proof, { kind: "this_call" }>;
/** One point that both sides said yes to in this call. */
export interface HeardAt {
  id: string;
  /** "5,000 SAR". */
  value: string;
  /** "Website · Agreed". */
  about: string;
  /** A price that may stand beside "Yes, this is right". */
  isPrice?: true;
  /** Where it can be heard. */
  proof: SaidHere;
}

const MONEY: readonly string[] = ["amount", "number", "percent", "per"];
const DAY: readonly string[] = ["date", "weekday", "day", "month", "event", "duration"];
const ALIKE = [MONEY, DAY, ["time", "prayer"], ["duration", "number"]];
/** A line does not say what its value is about. So every value of a like kind may be about the same thing. "Separate price" is a price in words. */
const alike = (kind: string) => (kind === "text" ? MONEY : [kind, ...ALIKE.filter((kinds) => kinds.includes(kind)).flat()]);

const isOpen = (fact: Fact) => fact.state !== "clear" || fact.value === undefined || Boolean(fact.two_meanings?.length);
const isSure = (fact: Fact) => !isOpen(fact) && fact.value !== null;
const turnsRound = ({ kind, value }: Fact) => kind === "not" || (kind === "yesno" && value !== "yes");

const WEEK = ["sunday", "monday", "tuesday", "wednesday", "thursday", "friday", "saturday"];
type Day = { day?: unknown; month?: unknown; year?: unknown };
function weekdayOf({ day, month, year }: Day): string | undefined {
  return typeof day === "number" && typeof month === "number" && typeof year === "number" ? WEEK[new Date(Date.UTC(year, month - 1, day)).getUTCDay()] : undefined;
}

/** The later line says this very value again. Everything that is not surely the same is another one. */
function saysAgain(deal: CardValue, fact: Fact): boolean {
  if (deal.kind === "text" || isOpen(fact) || fact.soft || fact.range) return false;
  if (deal.kind === "date" && fact.kind === "weekday") return weekdayOf(deal.value) === fact.value;
  if (deal.kind === "date" && fact.kind === "date") {
    const [agreed, said] = [deal.value as Day, fact.value as Day];
    return (["day", "month", "year"] as const).every((part) => said[part] === undefined || said[part] === agreed[part]);
  }
  if (fact.kind !== deal.kind && !(fact.kind === "number" && MONEY.includes(deal.kind))) return false;
  if (deal.kind === "amount" && fact.kind === "amount") {
    if (fact.per !== undefined && fact.per !== deal.per) return false;
    if (fact.unit !== undefined && fact.unit !== deal.unit && fact.unit !== SAID_AS[deal.unit ?? ""]) return false;
  } else if (fact.kind === deal.kind && "unit" in fact && fact.unit !== undefined && fact.unit !== (deal as { unit?: string }).unit) return false;
  return JSON.stringify(fact.value) === JSON.stringify(deal.value);
}

const saidHere = (proofs: readonly Proof[]) => proofs.filter((one): one is SaidHere => one.kind === "this_call");

/** Nothing after the yes, and nothing in its own lines, puts this point in doubt again. */
function stillStands({ value, proof }: NonNullable<AgreedItem["deal"]>, deals: readonly CardValue[], lines: readonly StoredLine[]): boolean {
  const kinds = alike(value.kind);
  const here = saidHere(proof);
  const yes = Math.max(...here.map(({ start_ms }) => start_ms));
  return lines.every(({ record, gone, wasCut }) => {
    const facts = record.facts as readonly Fact[];
    const isAlike = (fact: Fact) => kinds.includes(fact.kind) || Boolean(fact.readings?.some(({ kind }) => kind && kinds.includes(kind)));
    if (here.some(({ line_id }) => line_id === record.id)) return !gone && !facts.some((fact) => isOpen(fact) && (isAlike(fact) || turnsRound(fact) || fact.kind === "yesno"));
    if (gone || ("end_ms" in record && (record.echo || record.end_ms <= yes))) return true;
    // Listening again found that a fact without a value (null) was never said.
    const about = facts.filter((fact) => isAlike(fact) && fact.value !== null);
    if (!about.length) return true;
    if (wasCut || !("end_ms" in record) || record.cut) return false;
    const no = facts.some(turnsRound);
    return about.every((fact) => {
      const again = deals.filter((one) => saysAgain(one, fact));
      return again.length > 0 && !(no && again.includes(value));
    });
  });
}

/** What both said yes to in this call, by its name. A deal of an earlier call stands in the file of the person: here it would look like heard
 *  today. One that has an offer beside it is open again. */
export function agreedIn({ agreed, state }: CallView, lines: readonly StoredLine[], lang: WindowLang): HeardAt[] {
  // The deal of one person is never on the page of another.
  if (!agreed || agreed.state === "none" || (agreed.file_id !== undefined && agreed.file_id !== state?.file_id)) return [];
  const items = agreed.items.filter(({ deal, offer }) => deal && !offer && saidHere(deal.proof).length > 0);
  const deals = items.map(({ deal }) => deal!.value);
  return items.flatMap((item): HeardAt[] => {
    const deal = item.deal!;
    const { topic, parts: [part] } = pointOf(item, lang);
    if (!part.value || !stillStands(deal, deals, lines)) return [];
    // The second ear was off: that the other side said yes is our user's own word, and it is never more than that.
    const byYou = heardByYou(deal.proof);
    return [{ id: item.id, value: part.value, about: `${topic} · ${byYou ? word("agreed.heardByYou", lang) : part.state}`, ...(!byYou && deal.value.kind === "amount" && { isPrice: true as const }), proof: saidHere(deal.proof)[0] }];
  });
}

/** The price for the small picture of the page, where "Yes, this is right" stands beside it. Without one the picture has none. */
export const priceIn = (points: readonly HeardAt[]) => points.find(({ isPrice }) => isPrice)?.value;

/** The finished lines of the call, as both sides said them: for the rules below, which show no value. */
export function finished(lines: Iterable<StoredLine | undefined>): FinishedLine[] {
  const out: FinishedLine[] = [];
  for (const line of lines) {
    if (!line || line.gone || line.wasCut || line.record.state === "moving" || line.record.echo || line.record.cut) continue;
    out.push(line.record);
  }
  return out;
}

/** Every word of the call as far as anybody heard it, also of a line that was cut off or is open: for the question whether the call is private.
 *  What came back out of a loudspeaker was said by the other side already. */
export const allSaid = (lines: readonly StoredLine[]): { text: string; lang: string | null }[] =>
  lines.flatMap(({ record, gone }) => (gone || ("echo" in record && record.echo) ? [] : [{ text: record.shown.text, lang: record.lang ?? record.side_lang ?? null }]));

/** The same call for the rules of the best way (best.ts). A sentence in which anything is open gives them no price and no day: an unsure "not"
 *  would turn it round. */
export function saidIn(lines: readonly FinishedLine[], { task, country }: { task: boolean; country?: string }): CallSaid {
  let price: CallSaid["price"] = null;
  let date = false;
  const spoken = lines.map((line): Spoken => {
    const isAllClear = line.facts.every((fact) => fact.state === "clear" && !fact.two_meanings?.length);
    for (const fact of isAllClear ? line.facts : []) {
      if (!isSure(fact)) continue;
      if (fact.kind === "amount" && typeof fact.value === "number" && fact.value > (price?.value ?? 0)) price = { value: fact.value, unit: fact.unit };
      if (fact.kind === "date" || fact.kind === "weekday" || fact.kind === "day") date = true;
    }
    return { side: line.side, lang: line.lang ?? line.side_lang ?? "en", text: line.shown.text, not: line.facts.some((fact) => fact.kind === "not") };
  });
  return { lines: spoken, price, date, task, country };
}
