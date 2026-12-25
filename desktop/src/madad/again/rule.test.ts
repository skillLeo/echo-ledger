import { describe, expect, it } from "vitest";
import type { CallState, FinishedLine, LineRecord } from "../store/events";
import { callState } from "../store/testCall";
import { canAskAgain, STILL_HEARD_MS, wordsOf } from "./rule";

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

it("finds the words of a line without the signs around them", () => {
  const said = (text: string) => wordsOf(text).map((place) => text.slice(...place));
  expect(said("Yes, (5,000) SAR – by \"Friday\"?")).toEqual(["Yes", "5,000", "SAR", "by", "Friday"]);
  expect(said("We can't pay 50%…")).toEqual(["We", "can't", "pay", "50%"]);
  expect(said("أستطيع دفع ٥٠٪ أولًا، والباقي؟")).toEqual(["أستطيع", "دفع", "٥٠", "أولًا", "والباقي"]);
  expect(said("پہلے «پچاس» فیصد۔")).toEqual(["پہلے", "پچاس", "فیصد"]);
  expect(said(" … – ")).toEqual([]);
});
