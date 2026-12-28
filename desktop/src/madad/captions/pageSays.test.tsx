// What the start test asks the call window's page (PAGE in src-tauri/src/smoke/stands.rs), tried on the real caption box: it tells
// the drawn lines apart by the id React keeps beside them, and a new React that keeps it elsewhere has to be seen here.
import { readFileSync } from "node:fs";
import { act, render } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import { LineStoreProvider } from "../store/hooks";
import { PAGE_LINES } from "../store/lineList";
import { createLineStore } from "../store/lineStore";
import { CALL, callState } from "../store/testCall";
import type { CallEvent } from "../store/events";
import { CaptionBox } from "./CaptionBox";

const PAGE = readFileSync("src-tauri/src/smoke/stands.rs", "utf8").match(/const PAGE: &str = r#"(.*?)"#;/s)![1];
const says = () => JSON.parse(new Function(`return ${PAGE}`)());

beforeEach(() => void vi.useFakeTimers());
afterEach(() => {
  vi.useRealTimers();
  delete (window as { smokeHeard?: unknown }).smokeHeard;
});

it.each(["split", "column"] as const)("knows which lines of a long call are drawn (%s)", (layout) => {
  const store = createLineStore();
  const times: Record<string, [number, number]> = {};
  Object.assign(window, { smokeHeard: { times, at: 0 } });
  let seq = 0;
  const send = (type: CallEvent["type"], data: unknown) => store.push({ v: 1, seq: ++seq, type, call: CALL, at_ms: seq, data } as CallEvent);
  const say = (n: number) => {
    const [side, start_ms, end_ms] = [n % 2 ? "me" : "them", n * 2000, n * 2000 + 1200];
    const id = `${side}-${n}`;
    times[id] = [start_ms, end_ms];
    return { id, side, n, rev: 1, state: "clear", start_ms, end_ms, lang: "en", ears: 1, heard: { text: "Made up." }, shown: { text: "Made up.", from: "ear1" }, facts: [], cut: false };
  };
  act(() => {
    send("call.state", callState);
    for (let n = 0; n < 3 * PAGE_LINES; n++) send("line.settled", { line: say(n), changed: false });
    vi.advanceTimersByTime(3000);
  });
  render(<LineStoreProvider value={store}><CaptionBox layout={layout} uiLang="en" /></LineStoreProvider>);
  act(() => void vi.advanceTimersByTime(3000));
  expect(says()).toMatchObject({ told: 3 * PAGE_LINES, lines: layout === "split" ? 2 * PAGE_LINES : PAGE_LINES, missing: [], twice: 0 });
  // One that the page was told of and does not draw.
  say(3 * PAGE_LINES);
  expect(says()).toMatchObject({ told: 3 * PAGE_LINES + 1, missing: [3 * PAGE_LINES * 2000] });
  // Once a second it looks, and three hours are 5,400 lines: when it searched all of them for each one, it held the page up by a
  // second itself.
  for (let n = 1; n <= 5_000; n++) times[`${n % 2 ? "me" : "them"}-before-${n}`] = [-n, -n];
  const searches = vi.spyOn(Array.prototype, "includes");
  const late = says();
  const many = searches.mock.calls.length;
  searches.mockRestore();
  expect(late).toMatchObject({ told: 3 * PAGE_LINES + 5_001, missing: [3 * PAGE_LINES * 2000], twice: 0 });
  expect(many).toBeLessThan(5_000);
});
