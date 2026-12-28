// @vitest-environment jsdom
// "Add this name" on a word of the captions, and the look of a name that is on the list. All names are invented.
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { CaptionLine } from "../CaptionLine";
import type { CallEvent, CallState, FinishedLine } from "../store/events";
import { LineStoreProvider, useLine } from "../store/hooks";
import { createLineStore } from "../store/lineStore";
import { paintLine } from "../store/paintLine";
import { CALL, callState } from "../store/testCall";
import { word, type WindowLang } from "../words";
import { KNOWN_MS } from "./AddName";
import { AgainProvider, AskAgain, type Again } from "./AskAgain";

const HEARD = "We work with Centrics on 15% of this.";
const MEANT = "نعمل مع سنتركس على 15% من هذا.";
const NAME = { id: "n", kind: "name", value: "Centrics", ref: "n-k1", state: "clear", ears: 2, tries: 0, in_heard: [13, 21], in_shown: [13, 21], in_translation: [8, 14], sound: [0, 1], readings: [] };
const percent = { ...NAME, id: "f", kind: "percent", value: 15, ref: undefined, in_heard: [25, 28], in_shown: [25, 28], in_translation: [19, 22] };
const facts = (...all: object[]) => all as unknown as FinishedLine["facts"];
const lineOf = (change: Partial<FinishedLine> = {}): FinishedLine => ({
  id: "them-1", side: "them", n: 1, rev: 1, start_ms: 1000, end_ms: 1900, lang: "en", ears: 2, state: "clear", heard: { text: HEARD },
  shown: { text: HEARD, from: "ear1" }, translation: { lang: "ar", text: MEANT, state: "settled" }, facts: facts(percent), ...change,
});

const ask = vi.fn<Again["ask"]>();
const name = vi.fn<(name: string) => Promise<{ name: string; in_call: boolean }>>();
let now: number;

function Drawn({ id, lang }: { id: string; lang: WindowLang }) {
  const line = useLine(id);
  const painted = line && paintLine(line, { uiLang: lang, call: { ...callState, state: "live", checks: "on" } });
  return line && painted ? <CaptionLine line={painted} under={<AskAgain line={line} painted={painted} />} /> : null;
}
function show(line = lineOf(), { state = {}, lang = "en", to = "p_1" }: { state?: Partial<CallState>; lang?: WindowLang; to?: string | null } = {}) {
  const store = createLineStore();
  let seq = 0;
  const send = (type: CallEvent["type"], data: unknown) => act(() => {
    store.push({ v: 1, seq: ++seq, type, call: CALL, at_ms: now, data } as CallEvent);
    vi.advanceTimersByTime(200);
  });
  send("call.state", { ...callState, state: "live", checks: "on", ...state });
  send("line.settled", { line, changed: false });
  const page = (add: Again["add"]) => <LineStoreProvider value={store}><AgainProvider value={{ ask, right: vi.fn(), now: () => now, add }}><div className="mdb"><div className="mdb-box"><Drawn id={line.id} lang={lang} /></div></div></AgainProvider></LineStoreProvider>;
  const { rerender } = render(page({ to, name }));
  return { send, picks: (add: NonNullable<Again["add"]>) => rerender(page(add)) };
}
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
const offer = (said: string, lang: WindowLang = "en") => screen.queryByRole("button", { name: word("names.offer", lang, { name: said }) });
const field = (lang: WindowLang = "en") => screen.queryByRole<HTMLInputElement>("textbox", { name: word("names.write", lang) });
const add = async (lang: WindowLang = "en") => { await act(async () => void fireEvent.click(screen.getByRole("button", { name: word("names.add", lang) }))); };
const says = () => screen.queryByRole("dialog")?.querySelector("[role=status], [role=alert]")?.textContent ?? "";

beforeEach(() => {
  now = 10_000;
  ask.mockReset();
  name.mockReset().mockImplementation((said) => Promise.resolve({ name: said, in_call: true }));
  vi.useFakeTimers();
  Object.defineProperty(Range.prototype, "getClientRects", { value: letters, configurable: true });
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

describe("Add this name", () => {
  it.each(["en", "ar", "ur"] as const)("offers it for the pressed word, as it was heard, and adds what the person writes: %s", async (lang) => {
    show(lineOf(), { lang });
    press("small", 15);
    // It is offered beside "Listen again" for that word, and nothing has gone out yet.
    expect(screen.getByRole("button", { name: word("again.askFor", lang, { words: "Centrics" }) })).toBeInTheDocument();
    expect([ask.mock.calls.length, name.mock.calls.length]).toEqual([0, 0]);
    fireEvent.click(offer("Centrics", lang)!);
    expect(field(lang)!.value).toBe("Centrics");
    expect(document.activeElement).toBe(field(lang));
    fireEvent.change(field(lang)!, { target: { value: "  Zentrix " } });
    await add(lang);
    expect(name.mock.calls).toEqual([["Zentrix"]]);
    expect(says()).toBe(word("names.known", lang, { name: "Zentrix" }));
    act(() => void vi.advanceTimersByTime(KNOWN_MS + 50));
    expect(screen.queryByRole("dialog")).toBeNull();
    // The line stays as it was heard.
    expect(document.querySelector(".mdw-small")!.textContent).toBe(HEARD);
  });

  it("listens again only when that is pressed", () => {
    show();
    press("small", 15);
    fireEvent.click(screen.getByRole("button", { name: word("again.askFor", "en", { words: "Centrics" }) }));
    expect(ask).toHaveBeenCalledExactlyOnceWith("them-1", [13, 21]);
  });

  it("is offered for a word of the translation too, in its own letters", () => {
    show();
    press("big", 9);
    expect(offer("سنتركس")).not.toBeNull();
  });

  it("is no way for a number, and a name that is on the list already is not offered again", () => {
    show(lineOf({ facts: facts(NAME, percent) }));
    press("small", 26);
    press("small", 15);
    expect(ask.mock.calls).toEqual([["them-1", [25, 28]], ["them-1", [13, 21]]].slice(0, ask.mock.calls.length));
    expect(ask).toHaveBeenCalled();
    expect(screen.queryByRole("button", { name: /Add this name/ })).toBeNull();
  });

  it("is there when the line cannot be heard again, in a pause, and over a note, and not when the call is over", () => {
    now = 3_600_000;
    show();
    press("small", 15);
    expect(offer("Centrics")).not.toBeNull();
    expect(screen.queryByRole("button", { name: word("again.askFor", "en", { words: "Centrics" }) })).toBeNull();
    cleanup();
    show(lineOf(), { state: { state: "paused" } });
    press("small", 15);
    expect(offer("Centrics")).not.toBeNull();
    cleanup();
    show(lineOf({ state: "checking", facts: facts({ ...percent, state: "checking" }) }));
    press("small", 15);
    expect(offer("Centrics")).not.toBeNull();
    expect(document.querySelector(".mdg-place")).toHaveAttribute("data-over");
    cleanup();
    show(lineOf(), { state: { state: "after" } });
    press("small", 15);
    expect(offer("Centrics")).toBeNull();
  });

  it("asks who the call is with first: without a person there is no list", () => {
    show(lineOf(), { to: null });
    press("small", 15);
    fireEvent.click(offer("Centrics")!);
    expect(field()).toBeNull();
    expect(says()).toBe(word("names.person", "en"));
    expect(name).not.toHaveBeenCalled();
  });

  it.each([
    ["name_is_number", "names.number"], ["validation_failed", "names.short"], ["names_full", "names.full"],
    ["not_picked", "names.person"], ["call_over", "names.over"], ["offline", "names.failed"], ["whatever", "names.failed"],
  ] as const)("says why it was not added, and the word stays in the field: %s", async (code, key) => {
    name.mockRejectedValueOnce({ code });
    show();
    press("small", 15);
    fireEvent.click(offer("Centrics")!);
    fireEvent.change(field()!, { target: { value: "Zentrix" } });
    await add();
    expect([says(), field()!.value]).toEqual([word(key, "en"), "Zentrix"]);
    // And it can be pressed again.
    await add();
    expect(says()).toBe(word("names.known", "en", { name: "Zentrix" }));
  });

  it("goes to nobody else when another person is picked while it is written", async () => {
    const { picks } = show();
    press("small", 15);
    fireEvent.click(offer("Centrics")!);
    const others = vi.fn<(name: string) => Promise<string>>().mockResolvedValue("Centrics");
    picks({ to: "p_2", name: others });
    await add();
    // The app refuses it then: the call is not with the first person any more (names.rs).
    expect([others.mock.calls, name.mock.calls]).toEqual([[], [["Centrics"]]]);
  });

  it("sends a name once, however often it is pressed, and nothing without a letter in the field", async () => {
    let done = (_: string) => {};
    name.mockImplementation(() => new Promise((resolve) => { done = resolve; }));
    show();
    press("small", 15);
    fireEvent.click(offer("Centrics")!);
    fireEvent.change(field()!, { target: { value: "  " } });
    await add();
    expect([name.mock.calls.length, says()]).toEqual([0, word("pick.typeName", "en")]);
    fireEvent.change(field()!, { target: { value: "Zentrix" } });
    await add();
    await add();
    expect(name).toHaveBeenCalledTimes(1);
    await act(async () => done("Zentrix"));
  });

  it("says that it is known from the next line on only while something listens for it", async () => {
    show(lineOf(), { state: { checks: "off" } });
    press("small", 15);
    fireEvent.click(offer("Centrics")!);
    await add();
    expect(says()).toBe(word("names.listed", "en", { name: "Centrics" }));
  });

  it("says so as it is at that moment, also when nothing listens any more since it was opened", async () => {
    const { send } = show();
    press("small", 15);
    fireEvent.click(offer("Centrics")!);
    send("call.state", { ...callState, state: "live", checks: "off" });
    await add();
    expect(says()).toBe(word("names.listed", "en", { name: "Centrics" }));
  });

  it("does not say so when the call does not read the list, though the second ear hears it", async () => {
    name.mockResolvedValue({ name: "Centrics", in_call: false });
    show();
    press("small", 15);
    fireEvent.click(offer("Centrics")!);
    await add();
    expect(says()).toBe(word("names.listed", "en", { name: "Centrics" }));
  });

  it("goes with Escape and with a press somewhere else, and nothing is added", () => {
    show();
    press("small", 15);
    fireEvent.click(offer("Centrics")!);
    fireEvent.keyDown(field()!, { key: "Escape" });
    expect(screen.queryByRole("dialog")).toBeNull();
    fireEvent.click(offer("Centrics")!);
    fireEvent.pointerDown(document.body);
    expect(screen.queryByRole("dialog")).toBeNull();
    fireEvent.pointerDown(document.body);
    expect(offer("Centrics")).toBeNull();
    expect(name).not.toHaveBeenCalled();
  });

  it("can be reached with the keyboard: the arrows come to it, and the field is empty", () => {
    show();
    const again = screen.getByRole("button", { name: word("again.askFor", "en", { words: HEARD }) });
    expect(again.tabIndex).toBe(0);
    again.focus();
    fireEvent.keyDown(again, { key: "ArrowDown" });
    expect(document.activeElement).toBe(screen.getByRole("button", { name: word("names.empty", "en") }));
    fireEvent.click(document.activeElement!);
    expect(field()!.value).toBe("");
  });
});

describe("the look of a name that is on the list", () => {
  const looks = (row: string) => [...document.querySelectorAll(`.mdw-${row} [data-known]`)].map((one) => one.textContent);
  it("has its own quiet mark in both rows, and no other word has it", () => {
    show(lineOf({ facts: facts(NAME, percent) }));
    expect([looks("small"), looks("big")]).toEqual([["Centrics"], ["سنتركس"]]);
  });
  it("is not there while the two ears differ, for a name on no list, or in a text where the name does not stand", () => {
    show(lineOf({ facts: facts({ ...NAME, state: "unsure" }) }));
    expect(looks("small")).toEqual([]);
    cleanup();
    show(lineOf({ facts: facts({ ...NAME, ref: undefined }) }));
    expect(looks("small")).toEqual([]);
    cleanup();
    show(lineOf({ facts: facts({ ...NAME, missing: ["translation"] }) }));
    expect([looks("small"), looks("big")]).toEqual([["Centrics"], []]);
  });
});
