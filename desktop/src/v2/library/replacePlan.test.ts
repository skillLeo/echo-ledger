// Find and replace worked out before it runs: the server's rules (web tests of TranscriptEditor), and an Undo only when it
// gives every line back exactly.
import { describe, expect, it } from "vitest";
import { replaceIn, undoOf, type ReplaceAsk } from "./replacePlan";

const ask = (find: string, replace: string, more: Partial<ReplaceAsk> = {}): ReplaceAsk => ({ find, replace, matchCase: false, wholeWord: false, ...more });
const LINES = ["Hello, this is Sam.", "Hi sam, the same shop?", "Yes."];

describe("replaceIn", () => {
  it("counts every place and gives the lines after it, as the server does", () => {
    expect(replaceIn(LINES, ask("sam", "Samir"))).toMatchObject({ count: 3, lines: ["Hello, this is Samir.", "Hi Samir, the Samire shop?", "Yes."] });
    expect(replaceIn(LINES, ask("sam", "Samir", { wholeWord: true })).count).toBe(2);
    expect(replaceIn(LINES, ask("sam", "Samir", { matchCase: true })).count).toBe(2);
    expect(replaceIn(LINES, ask("sam", "Samir", { matchCase: true, wholeWord: true })).count).toBe(1);
    expect(replaceIn(LINES, ask(" Sam ", "Samir", { matchCase: true })).count, "spaces round what was typed do not count").toBe(1);
    expect(replaceIn(LINES, ask("  ", "x")).count).toBe(0);
  });

  it("whole words in Urdu, and signs taken as they are typed", () => {
    expect(replaceIn(["بل ادا کریں", "بلال نے بل بھیجا"], ask("بل", "انوائس", { wholeWord: true })).count).toBe(2);
    expect(replaceIn(["$5 (five)", "a+b"], ask("$5 (", "5 (")).count).toBe(1);
    expect(replaceIn(["$5 (five)", "a+b"], ask(".", "x")).count).toBe(0);
  });

  it("deleting leaves one space where the word stood, and never empties a line", () => {
    expect(replaceIn(["the shop, the door", "The"], ask("the", ""))).toMatchObject({ count: 2, lines: ["shop, door", "The"] });
  });
});

describe("undoOf", () => {
  const undo = (lines: string[], a: ReplaceAsk) => undoOf(lines, replaceIn(lines, a).lines, a);

  it("the same words the other way round, when that gives every line back", () => {
    const lines = ["la ravel is good", "we use la ravel"];
    const back = undo(lines, ask("la ravel", "Laravel"))!;
    expect(back).toMatchObject({ find: "Laravel", replace: "la ravel", matchCase: true });
    expect(replaceIn(replaceIn(lines, ask("la ravel", "Laravel")).lines, back).lines).toEqual(lines);
  });

  it("none when the new words stood there before, the old ones were written in two ways, or they were deleted", () => {
    expect(undo(["Laravel and la ravel"], ask("la ravel", "Laravel"))).toBeNull();
    expect(undo(["La ravel", "la ravel"], ask("la ravel", "Laravel"))).toBeNull();
    expect(undo(["la ravel is good"], ask("la ravel", ""))).toBeNull();
  });

  it("none when the server's lines are not the ones worked out here", () => {
    expect(undoOf(["la ravel", "Hello"], ["Laravel", "Hello there"], ask("la ravel", "Laravel"))).toBeNull();
  });
});
