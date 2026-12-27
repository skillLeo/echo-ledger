// The end of a call that keeps nothing, as the core sends it (madad/desk.rs, `empty`): the whole call once more, without a line.
// "When it ends, or when you close this window, the text is gone" (tokens/words/call.json) is true because of it.
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import type { CallEvent } from "../store/events";
import { createLineStore, type LineStore } from "../store/lineStore";
import { CALL, callState, fastCall } from "../store/testCall";

beforeEach(() => void vi.useFakeTimers());
afterEach(() => void vi.useRealTimers());

const over = { ...callState, state: "ended", captions: "off", checks: "off" } as const;
const nothing = (seq: number, at_ms: number): CallEvent => ({
  v: 1, seq, type: "call.snapshot", call: CALL, at_ms, data: { part: 1, last: true, older: 0, call: over, agreed: { state: "none", items: [] }, lines: [] },
});
const linesOf = (store: LineStore) => Object.values(store.lists).flatMap((list) => list.ids());

it.each(["every message came", "messages before the end were lost"])("leaves no line in the window: %s", (how) => {
  const asked = vi.fn();
  const store = createLineStore({ needsCatchUp: asked });
  const said = fastCall({ minutes: 1 });
  said.forEach(store.push);
  vi.advanceTimersByTime(1_000);
  const ids = linesOf(store);
  expect(ids.length).toBeGreaterThan(10);

  const { seq, at_ms } = said[said.length - 1];
  const last = seq + (how === "every message came" ? 1 : 5);
  store.push({ v: 1, seq: last, type: "call.state", call: CALL, at_ms, data: over });
  store.push(nothing(last, at_ms));
  asked.mockClear();
  vi.advanceTimersByTime(60_000);

  expect(linesOf(store)).toEqual([]);
  expect(ids.filter((id) => store.line(id))).toEqual([]);
  expect(store.call().state?.state).toBe("ended");
  expect(asked).not.toHaveBeenCalled();
});
