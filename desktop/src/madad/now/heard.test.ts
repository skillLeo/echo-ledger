import { describe, expect, it } from "vitest";
import type { Fact, FinishedLine } from "../store/events";
import type { CallView, StoredLine } from "../store/lineStore";
import { word } from "../words";
import { agreedIn, finished, priceIn, saidIn } from "./heard";
import { whatNow } from "./best";

const fact = (value: Partial<Fact>, n = 1): Fact => ({ id: `f${n}`, kind: "amount", value: 5000, unit: "SAR", state: "clear", in_shown: [0, 1], in_heard: [0, 1], sound: [1000 * n, 1000 * n + 500], ears: 2, readings: [], tries: 0, ...value }) as Fact;
let n = 0;
const line = (side: "me" | "them", text: string, facts: Fact[] = [], more: Partial<FinishedLine> = {}): StoredLine => {
  n++;
  return { record: { id: `${side}-${n}`, side, n, rev: 1, start_ms: n * 1000, end_ms: n * 1000 + 900, lang: "en", ears: 1, shown: { text, from: "ear1" }, state: "clear", heard: { text }, facts, ...more } };
};
const SAR = (value: number) => ({ kind: "amount", value, unit: "SAR" }) as const;
type Item = NonNullable<CallView["agreed"]>["items"][number];
type Proofs = NonNullable<Item["deal"]>["proof"];
const now = (line_id: string, ms: number, said_by: "me" | "them" = "them") => ({ kind: "this_call", line_id, start_ms: ms, end_ms: ms + 900, said_by, quote: "Fine", quote_lang: "en" }) as const;
const before = { kind: "call", recording_id: "r1", at: "2026-12-01T10:00:00+03:00", playable: true, start_ms: 1, end_ms: 2, said_by: "them", quote: "Fine", quote_lang: "en" } as const;
/** Said at 10 s, and the yes to it at 20 s. */
const YES: Proofs = [now("p-1", 10_000), now("p-2", 20_000)];
const point = (id: string, name: string, of: Pick<Item, "deal" | "offer">): Item => ({ id, version: 1, topic: { id, names: { en: name, ar: name, ur: name } }, ...of });
const deal = (...items: Item[]): CallView => ({ state: { file_id: "p_james" } as CallView["state"], agreed: { state: "draft", file_id: "p_james", items } });
const website = deal(point("ag-1", "Website", { deal: { value: SAR(5000), proof: YES } }));
/** A line after the yes. */
const later = (text: string, facts: Fact[], more: Partial<FinishedLine> = {}) => line("them", text, facts, { start_ms: 30_000, end_ms: 31_000, ...more });
const shown = (call: CallView, lines: StoredLine[] = [], lang: "en" | "ar" | "ur" = "en") => agreedIn(call, lines, lang).map(({ value }) => value);

describe("what stands under What was heard", () => {
  it("is only what both said yes to in this call, by its name", () => {
    expect(agreedIn(website, [], "en")).toEqual([{ id: "ag-1", value: "5,000 SAR", about: "Website \u00b7 Agreed", isPrice: true, proof: YES[0] }]);
    const offer = { value: SAR(4000), by: "them", state: "proposed", proof: [now("p-3", 25_000)] } as const;
    const others: Record<string, CallView> = {
      "a deal of an earlier call": deal(point("ag-1", "Website", { deal: { value: SAR(5000), proof: [before] } })),
      "a deal that one side wants to change": deal(point("ag-1", "Website", { deal: { value: SAR(5000), proof: YES }, offer: { ...offer, proof: [...offer.proof] } })),
      "what one side said": deal(point("ag-1", "Website", { offer: { ...offer, proof: [...offer.proof] } })),
      "the deal of another person": { ...website, agreed: { ...website.agreed!, file_id: "p_sana" } },
      "no deal": { ...website, agreed: { ...website.agreed!, state: "none" } },
      "a call without any": {},
    };
    for (const [what, call] of Object.entries(others)) expect([shown(call), priceIn(agreedIn(call, [], "en"))], what).toEqual([[], undefined]);
  });

  it("takes no value out of a single sentence, however clear, in no language", () => {
    const said = [line("them", "Fine, 5,000 for the website.", [fact({})]), line("me", "I will not pay 5,000", [fact({ kind: "not", value: "not", unit: undefined }, 2), fact({})]), line("me", "On Thursday then.", [fact({ kind: "weekday", value: "thursday", unit: undefined })])];
    for (const lang of ["en", "ar", "ur"] as const) expect(shown({}, said, lang), lang).toEqual([]);
  });

  it("leaves a deal out when a later line has something open about it, or another value", () => {
    const not = fact({ kind: "not", value: "not", unit: undefined }, 2);
    const four = fact({ value: 4000 });
    for (const state of ["held", "checking", "ask", "unsure", "not_checked"] as const) expect(shown(website, [later("Sorry, 4,000", [fact({ value: 4000, state })])]), state).toEqual([]);
    const against: Record<string, StoredLine> = {
      "another price": later("Sorry, 4,000", [four]),
      "a number without its money": later("Sorry, 4,000", [fact({ kind: "number", value: 4000, unit: undefined })]),
      "a discount": later("With 10 percent off", [fact({ kind: "percent", value: 10, unit: undefined })]),
      "other money": later("5,000 dollars", [fact({ unit: "USD" })]),
      "about": later("about 5,000", [fact({ soft: true })]),
      "two readings of it": later("5,000", [fact({ two_meanings: ["a", "b"] })]),
      "nobody could read it": later("5,000", [fact({ value: undefined, state: "unsure" })]),
      "a refusal": later("I will not pay 5,000", [not, fact({})]),
      "a refusal that is not sure": later("I will not pay 5,000", [{ ...not, state: "unsure" } as Fact, fact({})]),
      "a no": later("No, 5,000", [fact({ kind: "yesno", value: "no", unit: undefined }, 2), fact({})]),
      "a line that was cut off": later("Sorry, 4,0", [fact({})], { cut: true }),
      "a line that was cut off and tapped": { ...later("Sorry, 4,000", [fact({})]), wasCut: true },
      "a line that began before the yes was over": later("5, no, 4,000", [four], { start_ms: 19_500, end_ms: 21_000 }),
      "a line that still moves": { record: { ...later("4,000", []).record, state: "moving", facts: [{ id: "f1", kind: "amount", state: "held", in_shown: [0, 1] }] } as unknown as StoredLine["record"] },
      "the line of the deal itself, open again": line("them", "5,000", [fact({ state: "checking" })], { id: "p-1", start_ms: 10_000, end_ms: 10_900 }),
      "the line of the deal itself, taken back": { ...line("them", "5,000", [fact({})], { id: "p-1", start_ms: 10_000, end_ms: 10_900 }), gone: true },
    };
    for (const [what, one] of Object.entries(against)) expect(shown(website, [one]), what).toEqual([]);
  });

  it("keeps a deal when later lines only repeat what was agreed, or speak of something else", () => {
    const both = deal(point("ag-1", "Website", { deal: { value: SAR(5000), proof: YES } }), point("ag-2", "First payment", { deal: { value: { kind: "percent", value: 50 }, proof: YES } }),
      point("ag-3", "Go live", { deal: { value: { kind: "date", value: { day: 14, month: 1, year: 2027 } }, proof: YES } }));
    const all = ["5,000 SAR", "50%", "Thu 14 Jan"];
    const weekday = (value: string) => fact({ kind: "weekday", value: value as "friday", unit: undefined }, 2);
    expect(shown(both)).toEqual(all);
    expect(shown(both, [
      line("them", "4,000", [fact({ value: 4000 })], { start_ms: 5000, end_ms: 5900 }),
      later("So 5,000 riyals, 50 percent, on Thursday the 14th", [fact({ unit: "riyal" }), fact({ kind: "percent", value: 50, unit: undefined }), weekday("thursday"), fact({ kind: "date", value: { day: 14 }, unit: undefined })]),
      later("At nine I'll show it to my partner", [fact({ kind: "time", value: { min: 540 }, unit: undefined }), fact({ kind: "word", value: "partner", unit: undefined, state: "unsure" })]),
      { ...later("4,000", [fact({ value: 4000 })]), gone: true },
      later("4,000", [fact({ value: 4000 })], { echo: true }),
      later("nothing was said there", [fact({ value: null })]),
    ])).toEqual(all);
    // Another day opens the day alone, and another price the prices alone.
    expect(shown(both, [later("Friday is better", [weekday("friday")])])).toEqual(["5,000 SAR", "50%"]);
    expect(shown(both, [later("4,000", [fact({ value: 4000 })])])).toEqual(["Thu 14 Jan"]);
    // "Two weeks later" moves the day, and names none.
    for (const state of ["clear", "ask", "unsure"] as const) expect(shown(both, [later("Better two weeks later", [fact({ kind: "duration", value: 2, unit: "week", state })])]), state).toEqual(["5,000 SAR", "50%"]);
    // Refused is the one that is named.
    expect(shown(both, [later("not 50 percent", [fact({ kind: "not", value: "not", unit: undefined }, 2), fact({ kind: "percent", value: 50, unit: undefined })])])).toEqual(["5,000 SAR", "Thu 14 Jan"]);
  });

  it("says You heard the yes when only our user reported it, and gives no price to Yes, this is right", () => {
    const yes = (said_by?: "me" | "them") => ({ kind: "user", text: "", at: "2026-12-28T11:09:00+03:00", ...(said_by && { said_by }) }) as const;
    for (const by of ["them", undefined] as const) {
      const [one] = agreedIn(deal(point("ag-1", "Website", { deal: { value: SAR(5000), proof: [...YES, yes(by)] } })), [], "en");
      expect(one.about, String(by)).toBe(`Website \u00b7 ${word("agreed.heardByYou", "en")}`);
      expect(priceIn([one])).toBeUndefined();
    }
    expect(priceIn(agreedIn(website, [], "en"))).toBe("5,000 SAR");
    expect(priceIn(agreedIn(deal(point("ag-2", "First payment", { deal: { value: { kind: "percent", value: 50 }, proof: YES } })), [], "en"))).toBeUndefined();
  });
});

describe("the rules for the best way", () => {
  it("get no line that was cut off, taken back or came back as an echo", () => {
    const good = line("them", "5,000", [fact({})]);
    expect(finished([line("me", "5,000", [fact({})], { echo: true }), line("me", "5,000", [fact({})], { cut: true }), { ...good, gone: true }, { ...good, wasCut: true }, undefined])).toEqual([]);
    expect(finished([good])).toEqual([good.record]);
  });

  it("get only what is clear, so an unsure price asks no question", () => {
    const both = [line("me", "hello"), line("them", "maybe 15 or 50", [fact({ state: "ask" })])];
    expect(whatNow(saidIn(finished(both), { task: false })).best).toBe("none");
    expect(whatNow(saidIn(finished([...both, line("them", "5,000", [fact({})])]), { task: false }))).toEqual({ best: "confirm", why: "price" });
    // An unsure "not" turns the price of its sentence round, and the day too: nothing of it counts.
    const open = fact({ kind: "not", value: "not", unit: undefined, state: "unsure" }, 2);
    const big = line("them", "I will not pay 500,000 on Thursday", [fact({ value: 500_000 }), open, fact({ kind: "weekday", value: "thursday", unit: undefined }, 3)]);
    expect(saidIn(finished([line("me", "hello"), big]), { task: false })).toMatchObject({ price: null, date: false });
    expect(whatNow(saidIn(finished([line("me", "hello"), big]), { task: false })).best).toBe("none");
    const not = [line("me", "5,000", [fact({})]), line("them", "we need no contract", [fact({ kind: "not", value: "not" }, 2)])];
    expect(whatNow(saidIn(finished(not), { task: false })).best).toBe("confirm");
  });
});
