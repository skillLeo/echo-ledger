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
const right = vi.fn<Again["right"]>();
const again: Again = { ask, right, now: () => now };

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
  return { send, store };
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
  right.mockReset();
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
    expect(buttons().map(({ textContent }) => textContent)).toEqual([word("again.ask", lang), word("again.askThem", lang)]);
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

describe("a grey value in a line that was cut", () => {
  const grey = (id: string, value: number, at: [number, number], inMeant: [number, number]) => ({ ...fact("not_checked"), id, value, in_heard: at, in_shown: at, in_translation: inMeant, readings: [{ value, text: `${value}%`, ears: 2 }] }) as unknown as FinishedLine["facts"][number];
  const FIRST = grey("f1", 15, [10, 13], [11, 14]);
  const text = "I pay 15% now, 50% later.";
  const meant = "أدفع 15% الآن و50% لاحقًا.";
  const TWO = [grey("f1", 15, [6, 9], [5, 8]), grey("f2", 50, [15, 18], [15, 18])];
  const cutLine = (n: number, change: Partial<FinishedLine> = {}) => lineOf(n, { state: "not_checked", cut: true, facts: [FIRST], ...change });
  const cutTwo = (n: number, change: Partial<FinishedLine> = {}) => cutLine(n, { heard: { text }, shown: { text, from: "ear1" }, translation: { lang: "ar", text: meant, state: "settled" }, facts: TWO, ...change });
  const rights = () => [...document.querySelectorAll<HTMLElement>(".mdg-right")];
  const seen = () => rights().filter((button) => button.dataset.seen !== undefined).map((button) => button.textContent);
  const pinned = () => document.querySelector(".mdg-place")?.hasAttribute("data-pinned");

  it.each(["en", "ar", "ur"] as const)("offers \"right\" beside \"listen again\" after a press on it, and one tap says it: %s", (lang) => {
    show([cutLine(1)], { lang });
    expect(pinned()).toBe(false);
    press("small", 11);
    expect([ask.mock.calls, right.mock.calls, pinned()]).toEqual([[], [], true]);
    expect(buttons().map(({ textContent }) => textContent)).toEqual([word("again.ask", lang), word("again.right", lang, { value: "15%" }), word("again.askThem", lang)]);
    fireEvent.click(rights()[0]);
    expect(right).toHaveBeenCalledExactlyOnceWith("them-1", "f1");
    expect(ask).not.toHaveBeenCalled();
  });

  it("stands beside \"Not checked\" under the newest line, in both rows, and hears that value again", () => {
    show([cutLine(1)]);
    expect(document.querySelector(".mdg-place[data-beside] > .mdg-note-room")).toHaveAttribute("data-words", word("line.notChecked", "en"));
    press("big", 12);
    expect(pinned()).toBe(true);
    fireEvent.click(buttons()[0]);
    expect(ask).toHaveBeenCalledExactlyOnceWith("them-1", [10, 13]);
  });

  it("is not offered in a line that was not cut", () => {
    show([lineOf(1, { state: "not_checked", facts: [FIRST] }), lineOf(2)]);
    expect(rights()).toEqual([]);
    press("small", 11);
    expect(ask).toHaveBeenCalledExactlyOnceWith("them-1", [10, 13]);
  });

  it("names the value that was pressed, and the other one after the first is clear, though the cut is gone by then", () => {
    const { send } = show([cutTwo(1)]);
    expect(seen()).toEqual(["Right: 15%"]);
    press("small", 16);
    expect(seen()).toEqual(["Right: 50%"]);
    fireEvent.click(rights()[1]);
    expect(right.mock.calls).toEqual([["them-1", "f2"]]);
    const clear = { ...TWO[1], state: "clear" } as typeof FIRST;
    send("fact.clear", { line: { ...cutTwo(1, { rev: 2, facts: [TWO[0], clear] }), cut: undefined }, fact_id: "f2", changed: false, by: "tap" });
    expect(seen()).toEqual(["Right: 15%"]);
    fireEvent.click(rights()[0]);
    expect(right).toHaveBeenLastCalledWith("them-1", "f1");
  });

  it("means both ends of a range where one is pressed, also when it is heard again", () => {
    const [low, high] = [{ ...TWO[0], range: { with: "f2", end: "low" } }, { ...TWO[1], range: { with: "f1", end: "high" } }] as FinishedLine["facts"];
    show([cutTwo(1, { facts: [low, high] })]);
    press("small", 16);
    expect(seen()).toEqual(["Right: 15% – 50%"]);
    fireEvent.click(buttons()[0]);
    expect(ask).toHaveBeenCalledExactlyOnceWith("them-1", [6, 18]);
  });

  it("changes nothing when the line has just gone, or another ear heard another number, and the window did not draw it yet", () => {
    for (const late of [["line.gone", { line_id: "them-1" }], ["fact.ask", { line: cutLine(1, { rev: 2, facts: [{ ...FIRST, state: "ask", readings: [{ value: 15, text: "15%", ears: 1 }, { value: 50, text: "50%", ears: 1 }] } as typeof FIRST] }), fact_id: "f1" }]] as const) {
      const { store } = show([cutLine(1)]);
      const [button] = rights();
      store.push({ v: 1, seq: 3, type: late[0], call: CALL, at_ms: now, data: late[1] } as unknown as CallEvent);
      expect(rights()).toEqual([button]);
      fireEvent.click(button);
      expect(right, late[0]).not.toHaveBeenCalled();
      act(() => void vi.advanceTimersByTime(200));
      expect(rights()).toEqual([]);
      cleanup();
    }
  });

  it("is said once: a second press waits until something answered, or nothing did for a while", () => {
    show([cutLine(1)]);
    fireEvent.click(rights()[0]);
    fireEvent.click(rights()[0]);
    expect(right).toHaveBeenCalledTimes(1);
    expect(rights()[0]).toHaveAttribute("aria-busy", "true");
    act(() => void vi.advanceTimersByTime(PRESS_AGAIN_MS));
    fireEvent.click(rights()[0]);
    expect(right).toHaveBeenCalledTimes(2);
  });

  it("can be said when the line cannot be heard again: its sound is gone, or nobody checks", () => {
    now = 1000 + STILL_HEARD_MS + 1;
    show([cutLine(1)]);
    expect(buttons()).toEqual([...rights(), document.querySelector(".mdg-ask")]);
    press("small", 11);
    expect([pinned(), ask.mock.calls]).toEqual([true, []]);
    // Any other word would be heard again, and that is not possible now.
    press("small", 7);
    expect(ask).not.toHaveBeenCalled();
    cleanup();
    now = 10_000;
    show([cutLine(1)], { state: { checks: "off" } });
    expect(buttons()).toEqual([...rights(), document.querySelector(".mdg-ask")]);
    expect(rights()).toHaveLength(1);
  });

  it("a press anywhere else and Escape take the offer away again", () => {
    show([cutLine(1)]);
    for (const leave of [() => fireEvent.pointerDown(document.body), () => fireEvent.keyDown(document.body, { key: "Escape" })]) {
      press("small", 11);
      expect(pinned()).toBe(true);
      leave();
      expect(pinned()).toBe(false);
    }
  });

  it("is reached with the arrows, and Tab still stops at \"listen again\", which makes nothing clear", () => {
    show([lineOf(1), cutTwo(2)]);
    expect(buttons().map((button) => button.tabIndex)).toEqual([-1, 0, -1, -1, -1]);
    buttons()[1].focus();
    fireEvent.keyDown(document.activeElement!, { key: "ArrowDown" });
    fireEvent.keyDown(document.activeElement!, { key: "ArrowDown" });
    expect(document.activeElement).toBe(rights()[1]);
    expect(seen()).toEqual(["Right: 50%"]);
    fireEvent.keyDown(document.activeElement!, { key: "ArrowUp" });
    fireEvent.keyDown(document.activeElement!, { key: "ArrowUp" });
    expect(document.activeElement).toBe(buttons()[1]);
  });

  it("finds the pressed place in an older line too, where a number and its word are kept together", () => {
    const spoken = "I pay 5 thousand riyals now, 50% later.";
    const price = { ...grey("f1", 5000, [6, 23], [5, 15]), kind: "amount", unit: "SAR", readings: [{ value: 5000, unit: "SAR", text: "5 thousand riyals", ears: 2 }] } as FinishedLine["facts"][number];
    const mine = cutLine(1, { side: "me", heard: { text: spoken }, shown: { text: spoken, from: "ear1" }, translation: { lang: "ar", text: "أدفع 5 آلاف ريال الآن و50% لاحقًا.", state: "settled" }, facts: [price, grey("f2", 50, [29, 32], [23, 26])] });
    show([mine, lineOf(2)]);
    press("big", 30);
    expect(seen()).toEqual(["Right: 50%"]);
    // Any other word is heard again where it was said, not where the translation has a value.
    press("big", 25);
    expect(ask).toHaveBeenCalledExactlyOnceWith("them-1", [24, 27]);
  });

  it("goes away when the keyboard goes on to another line, and stays while it is in its own", () => {
    show([cutLine(1), cutTwo(2)]);
    const open = () => document.querySelectorAll("[data-pinned]").length;
    act(() => rights()[2].focus());
    expect(open()).toBe(1);
    act(() => rights()[1].focus());
    expect([open(), seen()[1]]).toEqual([1, "Right: 15%"]);
    act(() => buttons()[0].focus());
    expect(open()).toBe(0);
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
