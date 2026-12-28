import { describe, expect, it } from "vitest";
import type { CallState, FinishedLine, LineRecord } from "../store/events";
import { callState } from "../store/testCall";
import { canAskAgain, STILL_HEARD_MS, wordsOf } from "./rule";
import { rightsOf } from "./right";

const live: CallState = { ...callState, state: "live", checks: "on" };
const fact = (state: string) => ({ id: "them-1/f1", kind: "percent", value: 15, state }) as unknown as FinishedLine["facts"][number];
const line = (change: Partial<FinishedLine> = {}): LineRecord => ({
  id: "them-1", side: "them", n: 1, rev: 3, start_ms: 10_000, end_ms: 12_000, ears: 2, lang: "en", state: "clear",
  heard: { text: "Fifteen percent." }, shown: { text: "15%.", from: "ear1" }, facts: [], ...change,
});
const NOW = 20_000;

describe("when a line can be heard again", () => {
  it("can on a finished line without a note, while the call runs and the checks are on", () => {
    expect(canAskAgain({ record: line() }, undefined, live, NOW)).toBe(true);
    expect(canAskAgain({ record: line({ facts: [fact("clear"), fact("unsure"), fact("not_checked")] }) }, undefined, live, NOW)).toBe(true);
  });

  it("cannot while the line still moves", () => {
    expect(canAskAgain({ record: { ...line(), state: "moving" } as unknown as LineRecord }, undefined, live, NOW)).toBe(false);
  });

  it("cannot while a note stands in its place", () => {
    for (const kind of ["listening", "clear", "notChecked", "translation"] as const) expect(canAskAgain({ record: line() }, { kind }, live, NOW), kind).toBe(false);
  });

  it("can beside \"Not heard clearly\", which comes when one points at the line", () => {
    expect(canAskAgain({ record: line({ facts: [fact("unsure")] }) }, { kind: "notHeard" }, live, NOW)).toBe(true);
  });

  it("cannot while the line is being listened to, also on an older line, which has no note", () => {
    expect(canAskAgain({ record: line({ facts: [fact("clear"), fact("checking")] }) }, undefined, live, NOW)).toBe(false);
  });

  it("cannot on a line that was taken back", () => {
    expect(canAskAgain({ record: line(), gone: true }, undefined, live, NOW)).toBe(false);
  });

  it("cannot once the sound may be gone", () => {
    expect(STILL_HEARD_MS).toBeLessThan(90_000);
    expect(canAskAgain({ record: line() }, undefined, live, 10_000 + STILL_HEARD_MS)).toBe(true);
    expect(canAskAgain({ record: line() }, undefined, live, 10_001 + STILL_HEARD_MS)).toBe(false);
  });

  it("can on a line of any age when the app can hand it over, and only then", () => {
    const old = { record: line() };
    expect(canAskAgain(old, undefined, live, 3_600_000, true)).toBe(true);
    expect(canAskAgain(old, undefined, live, 3_600_000, false)).toBe(false);
    // Everything else counts for an older line too.
    expect(canAskAgain({ ...old, gone: true }, undefined, live, 3_600_000, true)).toBe(false);
    expect(canAskAgain(old, { kind: "clear" }, live, 3_600_000, true)).toBe(false);
    for (const change of [{ checks: "off" }, { checks: "paused" }, { state: "paused" }, { state: "ended" }] as const) expect(canAskAgain(old, undefined, { ...live, ...change }, 3_600_000, true)).toBe(false);
  });

  it("cannot while the checks are off or paused, nor before, in a pause of and after a call", () => {
    for (const checks of ["off", "paused"] as const) expect(canAskAgain({ record: line() }, undefined, { ...live, checks }, NOW), checks).toBe(false);
    for (const state of ["before", "paused", "after", "ended"] as const) expect(canAskAgain({ record: line() }, undefined, { ...live, state }, NOW), state).toBe(false);
    expect(canAskAgain({ record: line() }, undefined, undefined, NOW)).toBe(false);
  });
});

describe("the values that our user can say are right", () => {
  type Given = { kind?: string; value?: unknown; unit?: string; state?: string; more?: object };
  const value = (id: string, { kind = "percent", value = 15, unit, state = "not_checked", more = {} }: Given = {}) =>
    ({ id, kind, value, unit, state, ears: 2, readings: [{ value, unit, text: String(value), ears: 2 }], ...more }) as unknown as FinishedLine["facts"][number];
  const cut = (facts: FinishedLine["facts"], change: Partial<FinishedLine> = { cut: true }) => ({ record: line({ facts, state: "not_checked", ...change }), wasCut: true as const });
  const texts = (...given: Parameters<typeof rightsOf>) => rightsOf(...given).map(({ text }) => text);

  it("are the grey ones of a line that was cut", () => {
    const facts = [value("a"), value("b", { state: "clear" }), value("c", { state: "unsure" }), value("d", { state: "ask" }), value("e", { state: "held" }), value("f", { state: "checking" }), value("g", { value: 50 })];
    expect(rightsOf(cut(facts), live, "en").map(({ id }) => id)).toEqual(["a", "g"]);
  });

  it("are none in a line that was not cut: the record refuses the tap there", () => {
    expect(rightsOf({ record: line({ facts: [value("a")], state: "not_checked" }) }, live, "en")).toEqual([]);
  });

  it("stay after the first tap took the cut away: every other value needs its own", () => {
    expect(texts(cut([value("a", { state: "clear" }), value("b", { value: 50 })], {}), live, "en")).toEqual(["50%"]);
  });

  it("are none in a line that was taken back or still moves, nor before a call is known and after its end", () => {
    const it = cut([value("a")]);
    expect(rightsOf({ ...it, gone: true }, live, "en")).toEqual([]);
    expect(rightsOf({ ...it, record: { ...it.record, state: "moving" } as unknown as LineRecord }, live, "en")).toEqual([]);
    expect(rightsOf(it, undefined, "en")).toEqual([]);
    expect(rightsOf(it, { ...live, state: "ended" }, "en")).toEqual([]);
  });

  it("do not need the relay, so they are there while nothing is checked, as long as the number is grey", () => {
    for (const checks of ["off", "paused"] as const) {
      expect(texts(cut([value("a")]), { ...live, checks }, "en"), checks).toEqual(["15%"]);
      // Without the cut such a number is not grey while nobody checks (paintLine.ts).
      expect(texts(cut([value("a")], {}), { ...live, checks }, "en"), checks).toEqual([]);
    }
  });

  it("have one value that can be read: what was never said, or is no number, cannot be right", () => {
    expect(rightsOf(cut([value("a", { value: null }), value("b", { more: { value: undefined, readings: [{ text: "8-1000", ears: 2 }] } }), value("c", { more: { readings: [] } })]), live, "en")).toEqual([]);
    expect(rightsOf(cut([value("a", { more: { readings: [{ value: 15, text: "15%", ears: 1 }, { value: 50, text: "50%", ears: 1 }] } })]), live, "en")).toEqual([]);
  });

  it("say all that one tap makes clear: both ends of a range, and how often an amount is paid", () => {
    const end = (id: string, n: number, other: string, which: string, more: object = {}) => value(id, { kind: "amount", value: n, unit: "SAR", more: { range: { with: other, end: which }, ...more } });
    const range = [end("a", 4000, "b", "low"), end("b", 5000, "a", "high", { per: "month" }), value("c")];
    expect(texts(cut(range), live, "en")).toEqual(["4,000 – 5,000 SAR per month", "15%"]);
    expect(rightsOf(cut(range), live, "en")[0].covers).toEqual(["a", "b"]);
    // The other end is clear already: only this one is asked for.
    expect(texts(cut([{ ...range[0], state: "clear" } as typeof range[number], range[1]]), live, "en")).toEqual(["5,000 SAR per month"]);
    // Two units: each says its own.
    expect(texts(cut([value("a", { kind: "duration", value: 3, unit: "day", more: { range: { with: "b", end: "low" } } }), value("b", { kind: "duration", value: 2, unit: "week", more: { range: { with: "a", end: "high" } } })]), live, "en")).toEqual(["3 days – 2 weeks"]);
  });
});

it("finds the words of a line without the signs around them", () => {
  const said = (text: string) => wordsOf(text).map((place) => text.slice(...place));
  expect(said("Yes, (5,000) SAR – by \"Friday\"?")).toEqual(["Yes", "5,000", "SAR", "by", "Friday"]);
  expect(said("We can't pay 50%…")).toEqual(["We", "can't", "pay", "50%"]);
  expect(said("أستطيع دفع ٥٠٪ أولًا، والباقي؟")).toEqual(["أستطيع", "دفع", "٥٠", "أولًا", "والباقي"]);
  expect(said("پہلے «پچاس» فیصد۔")).toEqual(["پہلے", "پچاس", "فیصد"]);
  expect(said(" … – ")).toEqual([]);
});
