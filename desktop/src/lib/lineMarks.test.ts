import { describe, expect, it } from "vitest";
import { fixPlaces, heardLine, piecesOf, viewLine, type Place } from "./lineMarks";

const word = (text: string, confidence = 0.9) => ({ text, start_ms: 0, end_ms: 100, confidence });

describe("the marks of a line", () => {
  it("cuts a line at its places and never changes a letter", () => {
    const text = "We pay fifteen thousand by Friday.";
    const places: Place<string>[] = [{ from: 7, to: 14, mark: "a" }, { from: 10, to: 20, mark: "over the first" }, { from: 27, to: 33, mark: "b" }];
    expect(piecesOf(text, 0, text.length, places).map((p) => [p.text, p.mark])).toEqual([["We pay ", undefined], ["fifteen", "a"], [" thous", "over the first"], ["and by ", undefined], ["Friday", "b"], [".", undefined]]);
    // A part of the line: the same places, each only as far as it reaches in.
    expect(piecesOf(text, 10, 30, places).map((p) => [p.text, p.from, p.to])).toEqual([["teen", 10, 14], [" thous", 14, 20], ["and by ", 20, 27], ["Fri", 27, 30]]);
    expect(piecesOf(text, 5, 5, places)).toEqual([]);
    for (let seed = 1; seed < 300; seed++) {
      const at = (n: number) => (seed * 7919 * (n + 3)) % (text.length + 1);
      const any = [0, 1, 2, 3].map((n) => ({ from: Math.min(at(n), at(n + 9)), to: Math.max(at(n), at(n + 9)), mark: n })).sort((a, b) => a.from - b.from);
      expect(piecesOf(text, 0, text.length, any).map((p) => p.text).join("")).toBe(text);
    }
  });

  it("finds each unsure word as heard in the line's own text, the same word twice and with its punctuation", () => {
    const line = heardLine("Ten, not ten. Ten!", [word("Ten"), word("not"), word("ten", 0.2), word("Ten", 0.3)]);
    expect(line.unsure.map((u) => [u.from, u.to, u.mark?.text])).toEqual([[9, 12, "ten"], [14, 17, "Ten"]]);
    // A word the line does not have (it was written another way) is left out, and those after it are found all the same.
    expect(heardLine("It's 15 thousand", [word("fifteen", 0.2), word("thousand", 0.2)]).unsure.map((u) => [u.from, u.to])).toEqual([[8, 16]]);
    expect(heardLine("No words", undefined).unsure).toEqual([]);
  });

  it("puts the suggested fixes in the line's order, and leaves out one over another and one whose words are gone", () => {
    const fixes = [{ from: "Omer" }, { from: "proforma to" }, { from: "the proforma" }, { from: "Friday" }];
    expect(fixPlaces("Send the proforma to Omer today", fixes).map((p) => [p.from, p.to, p.mark.from])).toEqual([[5, 17, "the proforma"], [21, 25, "Omer"]]);
    // Two that touch both stay.
    expect(fixPlaces("la ravel", [{ from: " ravel" }, { from: "la" }]).map((p) => p.mark.from)).toEqual(["la", " ravel"]);
  });

  it("a view's line loses its brackets, and what stood inside them keeps its mark and its place", () => {
    const raw = "Hum [?pandra] hazar [?denge] Friday ko";
    const line = viewLine(raw, [{ kind: "amount", heard: "15", shown: "pandra hazar", at: [6, 19] }, { kind: "date", heard: null, shown: "Friday", at: [29, 35] }, { kind: "number", heard: null, shown: null, at: null }] as never);
    expect(line.text).toBe("Hum pandra hazar denge Friday ko");
    expect(line.unsure.map((u) => line.text.slice(u.from, u.to))).toEqual(["pandra", "denge"]);
    expect(line.checks.map((c) => c.at && line.text.slice(c.at[0], c.at[1]))).toEqual(["pandra hazar", "Friday", null]);
    expect(viewLine("Nothing marked").unsure).toEqual([]);
    expect(viewLine("").text).toBe("");
  });
});
