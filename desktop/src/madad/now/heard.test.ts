import { describe, expect, it } from "vitest";
import type { Fact, FinishedLine } from "../store/events";
import type { CallView, StoredLine } from "../store/lineStore";
import { finished, heardIn, pointsIn, priceIn, saidIn, SHOWN } from "./heard";
import { whatNow } from "./best";

const fact = (value: Partial<Fact>, n = 1): Fact => ({ id: `f${n}`, kind: "amount", value: 5000, unit: "SAR", state: "clear", in_shown: [0, 1], in_heard: [0, 1], sound: [1000 * n, 1000 * n + 500], ears: 2, readings: [], tries: 0, ...value }) as Fact;
let n = 0;
const line = (side: "me" | "them", text: string, facts: Fact[] = [], more: Partial<FinishedLine> = {}): StoredLine => {
  n++;
  return { record: { id: `${side}-${n}`, side, n, rev: 1, start_ms: n * 1000, end_ms: n * 1000 + 900, lang: "en", ears: 1, shown: { text, from: "ear1" }, state: "clear", heard: { text }, facts, ...more } };
};
const texts = (lines: StoredLine[]) => heardIn(finished(lines), "en").flatMap(({ values }) => values);

describe("what was heard clearly in the call", () => {
  it("shows a price and a day with the words they were said in", () => {
    const [price, day] = heardIn(finished([line("them", "Fine, 5,000 for the website.", [fact({})]), line("me", "On Thursday then.", [fact({ kind: "weekday", value: "thursday", unit: undefined })])]), "en");
    expect(price).toMatchObject({ values: ["5,000 SAR"], side: "them", quote: { text: "Fine, 5,000 for the website." }, proof: { kind: "this_call", said_by: "them" } });
    expect(day).toMatchObject({ values: ["Thursday"], side: "me" });
    // Several values of one sentence stand together, so the sentence is there once.
    const [both, ...more] = heardIn(finished([line("me", "5,000, on Thursday", [fact({}), fact({ kind: "weekday", value: "thursday", unit: undefined }, 2)])]), "en");
    expect([both.values, more]).toEqual([["5,000 SAR", "Thursday"], []]);
  });

  it("never shows as heard what is not clear", () => {
    for (const state of ["held", "checking", "ask", "unsure", "not_checked"] as const) expect(texts([line("them", "15 or 50", [fact({ state })])]), state).toEqual([]);
    expect(texts([line("them", "a", [fact({ value: null })]), line("them", "b", [fact({ value: undefined })]), line("them", "c", [fact({ two_meanings: ["yesterday", "tomorrow"] })])])).toEqual([]);
  });

  it("leaves out a line that was cut off, taken back or came back as an echo", () => {
    const good = line("them", "5,000", [fact({})]);
    expect(texts([line("me", "5,000", [fact({})], { echo: true }), line("me", "5,000", [fact({})], { cut: true }), { ...good, gone: true }, { ...good, wasCut: true }])).toEqual([]);
  });

  it("says about where about was said, a value once, and only the newest few", () => {
    expect(texts([line("me", "about 5,000", [fact({ soft: true })])])).toEqual(["about 5,000 SAR"]);
    expect(texts([line("me", "5,000", [fact({})]), line("me", "900", [fact({ value: 900 })]), line("them", "yes, 5,000", [fact({})])])).toEqual(["900 SAR", "5,000 SAR"]);
    expect(texts(Array.from({ length: 9 }, (_, i) => line("me", "x", [fact({ value: 100 + i })])))).toHaveLength(SHOWN);
  });

  it("names the points of the deal and says who said them, but never those of another person", () => {
    const proof = { kind: "this_call", line_id: "them-1", start_ms: 9000, end_ms: 9900, said_by: "them", quote: "Fine", quote_lang: "en" } as const;
    const item = { id: "ag-1", version: 1, topic: { id: "t-1", names: { en: "Website", ar: "الموقع", ur: "ویب سائٹ" } }, offer: { value: { kind: "amount", value: 5000, unit: "SAR" }, by: "them", state: "proposed", proof: [proof] } } as const;
    const state = { file_id: "p_james" } as CallView["state"];
    const call = (file_id: string | undefined, is: "draft" | "none" = "draft"): CallView => ({ state, agreed: { state: is, file_id, items: [{ ...item, offer: { ...item.offer, proof: [proof] } }] } });
    expect(pointsIn(call("p_james"), "en", "James")).toMatchObject([{ about: expect.stringMatching(/^Website · .*James.* said$/), values: ["5,000 SAR"], proof }]);
    // The small picture of the page has the price of the deal.
    expect(priceIn(call("p_james"), finished([line("me", "4,000?", [fact({ value: 4000 })])]), "en")).toBe("5,000 SAR");
    expect(pointsIn(call("p_sana"), "en", "James")).toEqual([]);
    expect(pointsIn(call("p_james", "none"), "en", "James")).toEqual([]);
  });

  it("takes only a clear price for the small picture of the page", () => {
    expect(priceIn({}, finished([line("me", "5,000", [fact({})]), line("them", "4,000?", [fact({ value: 4000, state: "ask" })])]), "en")).toBe("5,000 SAR");
    expect(priceIn({}, finished([line("me", "on Thursday", [fact({ kind: "weekday", value: "thursday", unit: undefined })])]), "en")).toBeUndefined();
  });

  it("gives the rules only what is clear, so an unsure price asks no question", () => {
    const both = [line("me", "hello"), line("them", "maybe 15 or 50", [fact({ state: "ask" })])];
    expect(whatNow(saidIn(finished(both), { task: false })).best).toBe("none");
    expect(whatNow(saidIn(finished([...both, line("them", "5,000", [fact({})])]), { task: false }))).toEqual({ best: "confirm", why: "price" });
    const not = [line("me", "5,000", [fact({})]), line("them", "we need no contract", [fact({ kind: "not", value: "not" }, 2)])];
    expect(whatNow(saidIn(finished(not), { task: false })).best).toBe("confirm");
  });
});
