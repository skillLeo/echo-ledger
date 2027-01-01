// What the window says of each point of the deal. It reads and never decides: a point is agreed only when the message gives it
// a deal and no open offer beside it (docs/MADAD_CONTRACT.md, 6.3).
import { dayText, isOtherYear, timeText, valueText } from "../cards";
import { proofText, type ProofText } from "../cards/cardText";
import type { Agreed, AgreedItem, CardValue, FinishedLine, Proof } from "../store/events";
import { word, type WindowLang } from "../words";

/** Without the signs that turn the text behind them round. In a name or a topic from outside, one of them would show the price beside it
 *  backwards, also in the message the client gets. */
export const plainWords = (text: string) => text.replace(/[\u202A-\u202E\u2066-\u2069]/g, "");
/** Words that come from outside (a name, a value) keep their own direction inside a sentence. */
export const own = (text: string) => `\u2068${plainWords(text)}\u2069`;
export const nameOf = (name: string | undefined, lang: WindowLang) => (name ? own(name) : word("before.they", lang));

export interface PartOfPoint {
  /** Only `agreed` is green. */
  tone: "agreed" | "said" | "open";
  /** 'Agreed 1 Dec', 'You said', 'James said', 'Not said yet'. */
  state: string;
  value?: string;
  /** Where the value was said or written. */
  proof?: ProofText;
}
export interface Point {
  id: string;
  topic: string;
  /** Two when one side says something else now: the older deal stays, and the offer stands under it. */
  parts: PartOfPoint[];
}

/** The second ear was off: that the other side said yes is the user's own word. A yes given by hand says whose it is (contract 1.3.0);
 *  one of an older version that does not say it is read the careful way. */
export const heardByYou = (proofs: readonly Proof[] | undefined) => Boolean(proofs?.some((proof) => proof.kind === "user" && (proof as { said_by?: string }).said_by !== "me"));

/** The day both said yes, when that was not in this call. */
function dealDay(proofs: readonly Proof[], lang: WindowLang): string | undefined {
  if (proofs.some(({ kind }) => kind === "this_call")) return undefined;
  const at = proofs.flatMap((proof) => ("at" in proof && proof.at ? [proof.at] : [])).sort().pop();
  return at && dayText(at.slice(0, 10), lang, { short: true, weekday: false, year: isOtherYear(at) });
}

/** A value, and a whole date always with its weekday: "Thu 14 Jan" in the lists of the window, of another year "Fri 14 Jan 2028", and
 *  "Thursday 14 January 2027" for the client (handover.ts). A wrong day is seen at once by its weekday. */
export function pointValue(value: CardValue, lang: WindowLang, how: { short?: boolean; year?: boolean }): string | undefined {
  if (value.kind === "date" && typeof value.value === "object" && value.value !== null) {
    const { day, month, year } = value.value as { day?: unknown; month?: unknown; year?: unknown };
    if (typeof day === "number" && typeof month === "number" && typeof year === "number") {
      const two = (n: number) => String(n).padStart(2, "0");
      const iso = `${year}-${two(month)}-${two(day)}`;
      const text = dayText(iso, lang, { ...how, year: how.year || isOtherYear(iso) });
      if (text) return text;
    }
  }
  const text = valueText(value, lang);
  return text && plainWords(text);
}

export function pointOf(item: AgreedItem, lang: WindowLang, name?: string): Point {
  const topic = plainWords(item.topic.names[lang] || item.topic.names.en);
  const part = (tone: PartOfPoint["tone"], state: string, given: { value: CardValue; proof: Proof[] }): PartOfPoint => ({
    tone,
    state,
    value: pointValue(given.value, lang, { short: true }),
    proof: given.proof[0] && proofText(given.proof[0], lang),
  });
  const parts: PartOfPoint[] = [];
  if (item.deal) {
    const day = dealDay(item.deal.proof, lang);
    // With an offer beside it, it is what was agreed before. It is not green: the point is open again.
    parts.push(part(item.offer ? "said" : "agreed", day ? word("agreed.on", lang, { day }) : word("W.agreed", lang), item.deal));
  }
  if (item.offer) parts.push(part("said", item.offer.by === "me" ? word("W.youS", lang) : word("W.he", lang, { name: nameOf(name, lang) }), item.offer));
  if (!parts.length) parts.push({ tone: "open", state: word("W.later", lang) });
  return { id: item.id, topic, parts };
}

/** The points that a yes counts for: those that were frozen when the read back began. */
export const inReadBack = (agreed: Agreed): AgreedItem[] => agreed.items.filter((item) => item.offer && item.offer.state !== "proposed");

/** "11:09 AM", from the date and time where the call was. */
export const clockOf = (at: string | undefined, lang: WindowLang) => timeText(/T(\d{2}:\d{2})/.exec(at ?? "")?.[1] ?? "", lang);
export const dayOf = (at: string | undefined, lang: WindowLang, how?: Parameters<typeof dayText>[2]) => dayText((at ?? "").slice(0, 10), lang, how);

/** Why a read back ended without a yes. */
export type NotAgreed = { why: "value"; value: CardValue } | { why: "no" | "unclear" | "changed" };

const same = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b);

/** Read from the two states and from what the other side answered. `undefined`: nothing to explain: it goes on, both said yes, or the
 *  user stopped it (then nobody answered). */
export function whyNotAgreed(before: Agreed, now: Agreed, answer?: FinishedLine): NotAgreed | undefined {
  if (before.state === "agreed") return now.state === "draft" ? { why: "changed" } : undefined;
  if (before.state !== "waiting_them" || now.state !== "draft") return undefined;
  for (const item of now.items) {
    const asked = before.items.find(({ id }) => id === item.id)?.offer;
    if (asked && item.offer?.by === "them" && item.offer.state === "proposed" && !same(asked.value, item.offer.value)) return { why: "value", value: item.offer.value };
  }
  if (!answer || answer.side !== "them") return undefined;
  const says = answer.facts.find((fact) => fact.kind === "yesno" && fact.state === "clear")?.value;
  return says === "no" ? { why: "no" } : { why: "unclear" };
}

export function notAgreedText(reason: NotAgreed, lang: WindowLang, name?: string): string {
  const them = nameOf(name, lang);
  if (reason.why === "value") {
    const value = valueText(reason.value, lang);
    if (value) return word("agreed.whyValue", lang, { name: them, value: own(value) });
  }
  if (reason.why === "no") return word("agreed.whyNo", lang, { name: them });
  return word(reason.why === "changed" ? "agreed.whyChanged" : "agreed.whyUnclear", lang);
}
