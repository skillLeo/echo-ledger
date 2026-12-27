import { act, render } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import type { CallEvent, FinishedLine, MovingLine } from "./events";
import { LineStoreProvider, useLine, useTalking } from "./hooks";
import { createLineStore } from "./lineStore";
import { CALL } from "./testCall";

beforeEach(() => void vi.useFakeTimers());
afterEach(() => void vi.useRealTimers());

const moving = (n: number, text: string, rev = 1): MovingLine => ({ id: `them-${n}`, side: "them", n, rev, state: "moving", start_ms: n * 1000, lang: "en", ears: 1, shown: { text, from: "ear1", stable: text.length }, facts: [] });
const finished = (n: number, text: string): FinishedLine => ({ ...moving(n, text, 9), state: "clear", end_ms: n * 1000 + 900, heard: { text }, shown: { text, from: "ear1" }, facts: [] });

it("a word is drawn first: who is talking is told right after its frame, and only when that is another one", () => {
  /** The store asks for a frame, and the test gives it. */
  let frame: ((now: number) => void) | undefined;
  let now = 0;
  const store = createLineStore({ clock: { now: () => now, later: (run, ms) => void setTimeout(run, ms), frame: (run) => void (frame = run) } });
  let seq = 0;
  const say = (line: MovingLine | FinishedLine) => {
    store.push({ v: 1, seq: ++seq, type: line.state === "moving" ? "line.words" : "line.final", call: CALL, at_ms: seq, data: { line } } as CallEvent);
    now += 1000;
    act(() => frame!(now));
  };
  const told: boolean[] = [];
  const Who = () => void told.push(useTalking("them")) ?? null;
  const Words = () => useLine("them-1")?.record.shown.text ?? "";
  const { container } = render(<LineStoreProvider value={store}><Who /><p><Words /></p></LineStoreProvider>);
  const after = () => act(() => void vi.advanceTimersByTime(1));

  say(moving(1, "We"));
  expect([container.textContent, told]).toEqual(["We", [false]]);
  after();
  expect(told).toEqual([false, true]);
  say(moving(1, "We can", 2));
  after();
  say(finished(1, "We can."));
  expect([container.textContent, told]).toEqual(["We can.", [false, true]]);
  after();
  expect(told).toEqual([false, true, false]);
  // The next line has a word at once, and nobody else is drawn for a line that came and is over.
  say(finished(2, "Yes."));
  after();
  expect(told).toEqual([false, true, false]);
});
