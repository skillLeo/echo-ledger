// Find and replace worked out before it runs: the server's rules (web tests of TranscriptEditor), and an Undo only when it
// gives every line back exactly.
import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { runInNewContext } from "node:vm";
import ts from "typescript";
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

  it("Whole words with a sign of two units beside a word (ok👍) comes to an end", () => {
    // Chrome's engine (the Windows app, and Node) goes back to the start of such a sign when it is asked to go on from its
    // middle: the count never ended and the window stood still. In a run with a limit, so that would be red, not endless.
    const file = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "replacePlan.ts"), "utf8");
    const js = ts.transpileModule(file, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText;
    const count = (lines: string[], a: ReplaceAsk) =>
      runInNewContext(`${js}; JSON.stringify(exports.replaceIn(${JSON.stringify(lines)}, ${JSON.stringify(a)}).lines)`, { exports: {} }, { timeout: 2000 }) as string;
    const whole = { wholeWord: true };
    expect(JSON.parse(count(["ok👍 fine 👍"], ask("👍", "Good", whole)))).toEqual(["ok👍 fine Good"]);
    expect(JSON.parse(count(["👍👍ok"], ask("👍", "Good", whole)))).toEqual(["Good👍ok"]);
    expect(JSON.parse(count(["cocoa co"], ask("co", "Co", whole)))).toEqual(["cocoa Co"]);
  });

  it("says what is really found, and which lines stay because a line can't be empty", () => {
    const calls = ["Okay", "We go", "Okay", "Okay then"];
    expect(replaceIn(calls, ask("Okay", ""))).toMatchObject({ places: 3, count: 1, kept: 2, lines: ["Okay", "We go", "Okay", "then"] });
    expect(replaceIn(calls, ask("Okay", "Fine"))).toMatchObject({ places: 3, count: 3, kept: 0 });
    expect(replaceIn(calls, ask("We go", ""))).toMatchObject({ places: 1, count: 0, kept: 1, lines: calls });
    expect(replaceIn(calls, ask("zebra", ""))).toMatchObject({ places: 0, count: 0, kept: 0 });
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
