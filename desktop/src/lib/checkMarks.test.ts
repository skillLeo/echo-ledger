// "Check amount" (GT-02): what a line says to check, its plain-text form and where the underline goes. The lines are the
// invented ones of services/madad-core/data/translation_cases.json.
import { describe, expect, it } from "vitest";
import { checkLabel, checkNotes, checksOf, checkText, doubtPieces } from "./checkMarks";
import { copiedTranscript, DEFAULT_UNSURE } from "./format";
import type { TranscriptViewsState, ViewCheck } from "./ipc";

const LINE = "The budget is 50,000 riyals";
const SAID = "خمستعش ألف ريال";
const AMOUNT: ViewCheck = { kind: "amount", heard: SAID, shown: "50,000 riyals", at: [14, 27] };
const views = (check: unknown, status = "ready"): TranscriptViewsState => ({
  status, available: ["english", "urdu"], roman: null, english: [LINE], urdu: ["بجٹ پچاس ہزار ریال ہے"], model: null, made_at: null, error: null, check,
}) as TranscriptViewsState;

describe("checkLabel", () => {
  it("has a word for a date and a time, and Check amount for everything else", () => {
    expect(["amount", "percent", "duration", "something new", "constructor"].map(checkLabel)).toEqual(Array(5).fill("Check amount"));
    expect(["number", "code", "date", "month", "time"].map(checkLabel)).toEqual(["Check number", "Check number", "Check date", "Check date", "Check time"]);
  });
});

describe("checksOf", () => {
  it("gives the line's checks in the view shown, and none in another view, another line or the original words", () => {
    const state = views({ english: { "0": [AMOUNT] } });
    expect(checksOf(state, "english", 0)).toEqual([AMOUNT]);
    expect(checksOf(state, "english", 1)).toEqual([]);
    expect(checksOf(state, "urdu", 0)).toEqual([]);
    expect(checksOf(state, "original", 0)).toEqual([]);
  });

  it("is empty for an older server, an empty answer, views not made and answers of another shape", () => {
    for (const check of [undefined, null, {}, [], { english: null }, { english: { "0": "x" } }, { english: { "0": [null, {}, { kind: 5 }] } }]) {
      expect(checksOf(views(check), "english", 0)).toEqual([]);
    }
    expect(checksOf(views({ english: { "0": [AMOUNT] } }, "making"), "english", 0)).toEqual([]);
    expect(checksOf(null, "english", 0)).toEqual([]);
  });

  it("reads the original's words without the pieces of an unsure mark, and a broken place as none", () => {
    const [check] = checksOf(views({ english: { "0": [{ kind: "amount", heard: "fifteen]  thousand\nriyals", shown: " ", at: [3] }] } }), "english", 0);
    expect(check).toEqual({ kind: "amount", heard: "fifteen thousand riyals", shown: null, at: null });
  });
});

describe("the mark in words", () => {
  it("says each thing once, and a label alone only without the same label with words", () => {
    const added: ViewCheck = { kind: "number", heard: null, shown: "500", at: [0, 3] };
    expect(checkNotes([AMOUNT, AMOUNT, { ...added, kind: "amount" }])).toEqual([{ label: "Check amount", heard: SAID }]);
    expect(checkNotes([added, { ...added, kind: "time" }])).toEqual([{ label: "Check number", heard: null }, { label: "Check time", heard: null }]);
  });

  it("stands behind a copied line, the original's words isolated for a person and plain for an AI", () => {
    expect(checkText([])).toBe("");
    expect(checkText([AMOUNT])).toBe(` [Check amount: \u2068${SAID}\u2069]`);
    expect(checkText([AMOUNT, { kind: "date", heard: null, shown: "15 February", at: null }], true)).toBe(` [Check amount: ${SAID}; Check date]`);
  });

  it("is in a copied transcript on its own line, and is not one of the unsure words the note explains", () => {
    const segments = [{ speaker: "Habib", start_ms: 0, text: "الميزانية خمستعش ألف ريال" }, { speaker: "Me", start_ms: 9000, text: "تمام" }];
    const text = copiedTranscript(segments, (i) => [LINE, "Fine"][i], true, DEFAULT_UNSURE, false, undefined, (i) => checkText(i === 0 ? [AMOUNT] : []));
    expect(text).toBe(`[0:00] Habib: ${LINE} [Check amount: \u2068${SAID}\u2069]\n[0:09] Me: Fine`);
  });
});

describe("doubtPieces", () => {
  const cut = (text: string, from: number, checks: ViewCheck[]) => doubtPieces(text, from, checks).map((p) => (p.doubt ? `<${p.text}>` : p.text)).join("|");

  it("cuts a line at the places to check, whatever their order", () => {
    expect(cut(LINE, 0, [AMOUNT])).toBe("The budget is |<50,000 riyals>");
    const line = "The first payment is 70% and the rest is 30%";
    const percent = (a: number, b: number): ViewCheck => ({ kind: "percent", heard: null, shown: line.slice(a, b), at: [a, b] });
    expect(cut(line, 0, [percent(41, 44), percent(21, 24)])).toBe("The first payment is |<70%>| and the rest is |<30%>");
  });

  it("counts UTF-16 units, also behind a letter of two units and in Urdu", () => {
    expect(cut("👍 50,000", 0, [{ ...AMOUNT, at: [3, 9] }])).toBe("👍 |<50,000>");
    expect(cut("بجٹ پچاس ہزار ریال ہے", 0, [{ ...AMOUNT, at: [4, 18] }])).toBe("بجٹ |<پچاس ہزار ریال>| ہے");
  });

  it("cuts a piece of a line by where the piece starts, and leaves text alone for places outside, reversed or missing", () => {
    expect(cut("50,000", 14, [AMOUNT])).toBe("<50,000>");
    expect(cut("The budget is ", 0, [AMOUNT])).toBe("The budget is ");
    expect(cut(LINE, 0, [{ ...AMOUNT, at: [90, 99] }, { ...AMOUNT, at: [9, 3] }, { ...AMOUNT, at: null }])).toBe(LINE);
    expect(cut(LINE, 0, [AMOUNT, { ...AMOUNT, at: [20, 27] }])).toBe("The budget is |<50,000 riyals>");
  });
});
