import { expect, it } from "vitest";
import { doubtOf } from "./doubt";
import type { Fact, FactState, FinishedLine, LineRecord, MovingLine } from "./events";
import { createLineStore } from "./lineStore";
import { paintLine } from "./paintLine";
import { CALL, callState, snapshotParts } from "./testCall";

const fact = (state: FactState, more: Partial<Fact> = {}) => ({ id: `f-${state}`, kind: "word", value: "ten", state, in_shown: [0, 3], in_heard: [0, 3], sound: [0, 1], ears: 1, readings: [], tries: 1, ...more }) as unknown as Fact;
const line = (id: string, facts: Fact[] = [], more: Partial<FinishedLine> = {}): FinishedLine => ({
  id, side: "them", n: Number(id.split("-")[1]), rev: 1, state: facts[0]?.state ?? "clear", start_ms: Number(id.split("-")[1]) * 1000, end_ms: 0, lang: "en", ears: 1, heard: { text: "ten" }, shown: { text: "ten", from: "ear1" }, facts, ...more,
});

it("a line is open while one of its facts is, its translation is in doubt, or it was cut off", () => {
  const cases: [LineRecord, ReturnType<typeof doubtOf>][] = [
    [line("them-1"), undefined],
    [line("them-1", [fact("clear")]), undefined],
    // Every line passes through these two within seconds, and the contract calls the quiet check one that nobody sees.
    [line("them-1", [fact("held")]), undefined],
    [{ ...line("them-1"), state: "moving", facts: [] } as unknown as MovingLine, undefined],
    [line("them-1", [fact("not_checked"), fact("unsure"), fact("checking")]), "listening"],
    [line("them-1", [fact("not_checked"), fact("ask")]), "unclear"],
    [line("them-1", [fact("not_checked"), fact("unsure")]), "unclear"],
    [line("them-1", [fact("not_checked")], { translation: { lang: "ar", text: "عشرة", state: "settled", doubt: [{ at: [0, 4] }] } }), "translation"],
    [line("them-1", [fact("not_checked")]), "notChecked"],
    [line("them-1", [], { state: "not_checked", cut: true }), "notChecked"],
    [line("them-1", [fact("clear")], { cut: true }), "notChecked"],
    // It was never said after all: nothing is painted for it either.
    [line("them-1", [fact("unsure", { value: null } as Partial<Fact>)], { state: "clear" }), undefined],
  ];
  for (const [record, doubt] of cases) expect(doubtOf(record), JSON.stringify([record.state, record.facts.map((f) => f.state)])).toBe(doubt);
});

it("says of a line what stands under it", () => {
  const notes = { listening: "listening", translation: "translation", notChecked: "notChecked" } as const;
  for (const record of [line("them-1", [fact("checking")]), line("them-1", [fact("not_checked")]), line("them-1", [], { cut: true }), line("them-1", [], { translation: { lang: "ar", text: "عشرة", state: "settled", doubt: [{ at: [0, 4] }] } })]) {
    expect(paintLine({ record }, { uiLang: "en", call: callState }).note?.kind).toBe(notes[doubtOf(record) as keyof typeof notes]);
  }
});

it("the call keeps the first of what is open in any line, and lets it go with the line", () => {
  const store = createLineStore();
  let seq = 0;
  const at = () => ({ v: 1 as const, call: CALL, seq: ++seq, at_ms: seq });
  const settled = (now: FinishedLine) => store.push({ ...at(), type: "line.settled", data: { line: now, changed: false } });
  store.push({ ...at(), type: "call.state", data: callState });
  settled(line("them-1", [fact("unsure")]));
  settled(line("them-2"));
  expect(store.call().doubt).toBe("unclear");
  settled(line("them-3", [fact("checking")]));
  expect(store.call().doubt).toBe("listening");
  const before = store.call();
  settled(line("them-4"));
  expect(store.call(), "one more clear line draws nothing around the lines again").toBe(before);
  store.push({ ...at(), type: "line.gone", data: { line_id: "them-3", reason: "echo" } });
  expect(store.call().doubt, "a line that was taken back doubts nothing").toBe("unclear");
  settled(line("them-1", [fact("clear")], { rev: 2 }));
  expect(store.call().doubt).toBeUndefined();

  // A window that opens late, and then the next call.
  const late = createLineStore();
  for (const part of snapshotParts([line("them-1", [fact("not_checked")]), line("them-2")], { call: callState, agreed: { state: "draft", items: [] } }, { seq: 9, at_ms: 9 })) late.push(part);
  expect(late.call().doubt).toBe("notChecked");
  late.push({ v: 1, call: "call-2", seq: 1, at_ms: 0, type: "call.state", data: callState });
  expect(late.call().doubt).toBeUndefined();
});
