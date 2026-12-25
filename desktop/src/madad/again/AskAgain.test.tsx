// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { CaptionLine } from "../CaptionLine";
import type { CallEvent, CallState, FinishedLine } from "../store/events";
import { LineStoreProvider, useLine } from "../store/hooks";
import { createLineStore } from "../store/lineStore";
import { paintLine } from "../store/paintLine";
import { CALL, callState } from "../store/testCall";
import { word, type WindowLang } from "../words";
import { AgainProvider, AskAgain, PRESS_AGAIN_MS, type Again } from "./AskAgain";
import { STILL_HEARD_MS } from "./rule";

const HEARD = "I can pay 15% first.";
const MEANT = "أستطيع دفع 15% أولًا.";
const fact = (state: string) => ({ id: "f", kind: "percent", value: 15, state, ears: 2, tries: 0, in_heard: [10, 13], in_shown: [10, 13], in_translation: [11, 14], sound: [0, 1], readings: [] }) as unknown as FinishedLine["facts"][number];
const lineOf = (n: number, change: Partial<FinishedLine> = {}): FinishedLine => ({
  id: `them-${n}`, side: "them", n, rev: 1, start_ms: n * 1000, end_ms: n * 1000 + 900, lang: "en", ears: 2, state: "clear", heard: { text: HEARD },
  shown: { text: HEARD, from: "ear1" }, translation: { lang: "ar", text: MEANT, state: "settled" }, facts: [fact("clear")], ...change,
});

let now: number;
const ask = vi.fn<Again["ask"]>();
const again: Again = { ask, now: () => now };

/** A caption line with the button in its place. */
function Drawn({ id, old, lang, pointed }: { id: string; old: boolean; lang: WindowLang; pointed?: boolean }) {
  const line = useLine(id);
  const painted = line && paintLine(line, { uiLang: lang, old, pointed, hearsName: "Adam", call: { ...callState, state: "live", checks: "on" } });
  return line && painted ? <CaptionLine line={painted} under={<AskAgain line={line} painted={painted} />} /> : null;
}

function show(lines: FinishedLine[], { state = {}, lang = "en", provider = true, pointed, older }: { state?: Partial<CallState>; lang?: WindowLang; provider?: boolean; pointed?: boolean; older?: boolean } = {}) {
  const store = createLineStore();
  let seq = 0;
  const send = (type: CallEvent["type"], data: unknown) => act(() => {
    store.push({ v: 1, seq: ++seq, type, call: CALL, at_ms: now, data } as CallEvent);
    vi.advanceTimersByTime(200);
  });
  send("call.state", { ...callState, state: "live", checks: "on", ...state });
  for (const line of lines) send("line.settled", { line, changed: false });
  const all = <div className="mdb-box">{lines.map(({ id }, n) => <Drawn key={id} id={id} old={n < lines.length - 1} lang={lang} pointed={pointed} />)}</div>;
  render(<LineStoreProvider value={store}>{provider ? <AgainProvider value={older === undefined ? again : { ...again, older }}>{all}</AgainProvider> : all}</LineStoreProvider>);
  return { send };
}
const buttons = () => screen.queryAllByRole("button");

/** jsdom draws nothing: every letter is 10 px wide, the small row stands at 0 and the big one at 100. */
function letters(this: Range) {
  const row = this.startContainer.parentElement!.closest("p")!;
  const before = document.createRange();
  before.setStart(row, 0);
  before.setEnd(this.startContainer, this.startOffset);
  const [left, top] = [before.toString().length * 10, row.className === "mdw-big" ? 100 : 0];
  return [{ left, right: left + this.toString().length * 10, top, bottom: top + 20 }] as unknown as DOMRectList;
}
const press = (row: "big" | "small", letter: number) => fireEvent.click(document.querySelector(`.mdw-${row}`)!.firstElementChild!, { clientX: letter * 10 + 5, clientY: row === "big" ? 110 : 10 });

beforeEach(() => {
  now = 10_000;
  ask.mockReset();
  vi.useFakeTimers();
  Object.defineProperty(Range.prototype, "getClientRects", { value: letters, configurable: true });
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

describe("the button that asks for a line again", () => {
  it("sends the line alone, and is named with the words of the line in three languages", () => {
    for (const lang of ["en", "ar", "ur"] as const) {
      show([lineOf(1)], { lang });
      const button = screen.getByRole("button", { name: word("again.askFor", lang, { words: HEARD }) });
      expect(button.textContent).toBe(word("again.ask", lang));
      // What is read on it is a part of its name, for people who speak to the computer.
      expect(button.getAttribute("aria-label")).toContain(button.textContent!);
      fireEvent.click(button);
      expect(ask.mock.calls).toEqual([["them-1", undefined]]);
      ask.mockReset();
      cleanup();
    }
  });

  it("is not there on a page that only reads", () => {
    show([lineOf(1)], { provider: false });
    expect(buttons()).toEqual([]);
    press("small", 11);
    expect(ask).not.toHaveBeenCalled();
  });

  it("is not there while a note stands in its place", () => {
    show([lineOf(1, { state: "checking", facts: [fact("checking")] })]);
    expect(buttons()).toEqual([]);
  });

  it.each(["en", "ar", "ur"] as const)("stands beside \"Not heard clearly\" when one points at a word that stayed red, and the word can be pressed: %s", (lang) => {
    show([lineOf(1, { facts: [fact("unsure")] })], { lang, pointed: true });
    expect(buttons()).toHaveLength(1);
    expect(document.querySelector(".mdg-place[data-beside] > .mdg-note-room")).toHaveAttribute("data-words", word("line.notHeard", lang));
    press("small", 11);
    expect(ask).toHaveBeenCalledExactlyOnceWith("them-1", [10, 13]);
  });

  it("goes by itself when the sound may be gone, also when nobody speaks", () => {
    now = 1000 + STILL_HEARD_MS - 500;
    show([lineOf(1)]);
    expect(buttons()).toHaveLength(1);
    now = 1000 + STILL_HEARD_MS + 100;
    act(() => void vi.advanceTimersByTime(700));
    expect(buttons()).toEqual([]);
  });

  it("stays on every line when the app can hand older ones over", () => {
    now = 3_600_000;
    show([lineOf(1), lineOf(2), lineOf(3)], { older: true });
    expect(buttons()).toHaveLength(3);
    act(() => void vi.advanceTimersByTime(120_000));
    expect(buttons()).toHaveLength(3);
    fireEvent.click(buttons()[0]);
    expect(ask).toHaveBeenCalledExactlyOnceWith("them-1", undefined);
  });

  it("stands on no older line when the app cannot", () => {
    now = 3_600_000;
    show([lineOf(1), lineOf(2)], { older: false });
    expect(buttons()).toEqual([]);
  });

  it("sends nothing when the sound went between the drawing and the press", () => {
    show([lineOf(1)]);
    now = 1001 + STILL_HEARD_MS;
    fireEvent.click(buttons()[0]);
    expect(ask).not.toHaveBeenCalled();
  });

  it("goes when the checks are paused", () => {
    const { send } = show([lineOf(1)]);
    expect(buttons()).toHaveLength(1);
    send("call.state", { ...callState, state: "live", checks: "paused" });
    expect(buttons()).toEqual([]);
  });

  it("asks once: a second press does nothing until something answered, or nothing did for a while", () => {
    show([lineOf(1)]);
    fireEvent.click(buttons()[0]);
    fireEvent.click(buttons()[0]);
    press("small", 11);
    expect(ask).toHaveBeenCalledTimes(1);
    expect(buttons()[0]).toHaveAttribute("aria-busy", "true");
    act(() => void vi.advanceTimersByTime(PRESS_AGAIN_MS));
    fireEvent.click(buttons()[0]);
    expect(ask).toHaveBeenCalledTimes(2);
  });
});

describe("a press on a word", () => {
  it("sends the place of a value as the line gives it, and of any other word", () => {
    show([lineOf(1)]);
    press("small", 11);
    expect(ask.mock.calls).toEqual([["them-1", [10, 13]]]);
    act(() => void vi.advanceTimersByTime(PRESS_AGAIN_MS));
    press("small", 7);
    expect(ask).toHaveBeenLastCalledWith("them-1", [6, 9]);
  });

  it("means the whole value where one word of it is pressed", () => {
    const text = "Then five thousand it is.";
    const value = { ...fact("clear"), kind: "number", value: 5000, in_heard: [5, 18], in_shown: [5, 18] } as unknown as FinishedLine["facts"][number];
    show([lineOf(1, { heard: { text }, shown: { text, from: "ear1" }, facts: [value] })]);
    press("small", text.indexOf("thousand") + 2);
    expect(ask.mock.calls).toEqual([["them-1", [5, 18]]]);
  });

  it("in the translation only a value has a place in what was said", () => {
    show([lineOf(1)]);
    press("big", 2);
    expect(ask).not.toHaveBeenCalled();
    press("big", 12);
    expect(ask.mock.calls).toEqual([["them-1", [10, 13]]]);
  });

  it("finds a value behind \"Adam hears:\", which stands before the translation of your newest line", () => {
    show([lineOf(1, { id: "me-1", side: "me" })]);
    const before = document.querySelector(".mdw-small")!.textContent!.indexOf(MEANT);
    expect(before).toBeGreaterThan(5);
    // As far into the row as the value is into the translation: no word of it stands there.
    press("small", 12);
    expect(ask).not.toHaveBeenCalled();
    press("small", before + 12);
    expect(ask.mock.calls).toEqual([["me-1", [10, 13]]]);
  });

  it("does nothing between two words, and nothing while words are marked to be copied", () => {
    show([lineOf(1)]);
    press("small", 9);
    expect(ask).not.toHaveBeenCalled();
    const marked = vi.spyOn(window, "getSelection").mockReturnValue({ isCollapsed: false } as Selection);
    press("small", 11);
    expect(ask).not.toHaveBeenCalled();
    marked.mockRestore();
  });
});

describe("with the keyboard", () => {
  it("only the newest button is a stop of the Tab key, and the arrows go from line to line", () => {
    show([lineOf(1), lineOf(2), lineOf(3)]);
    const stops = () => buttons().map((button) => button.tabIndex);
    expect(stops()).toEqual([-1, -1, 0]);
    buttons()[2].focus();
    fireEvent.keyDown(buttons()[2], { key: "ArrowUp" });
    expect(document.activeElement).toBe(buttons()[1]);
    expect(stops()).toEqual([-1, 0, -1]);
    fireEvent.keyDown(buttons()[1], { key: "ArrowDown" });
    fireEvent.keyDown(buttons()[2], { key: "ArrowDown" });
    expect(document.activeElement).toBe(buttons()[2]);
  });

  it("takes an arrow only while there is a button to go to: past the last one it scrolls the lines", () => {
    show([lineOf(1), lineOf(2)]);
    buttons()[1].focus();
    /** Whether the button took the key. */
    const takes = (key: string) => !fireEvent.keyDown(document.activeElement!, { key });
    expect([takes("ArrowDown"), takes("ArrowUp"), takes("ArrowUp"), takes("ArrowDown")]).toEqual([false, true, false, true]);
  });
});
