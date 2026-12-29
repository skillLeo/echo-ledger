// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import shared from "../../../../tokens/words/ask_again.json";
import { CaptionLine } from "../CaptionLine";
import type { CallEvent, CallState, FinishedLine } from "../store/events";
import { LineStoreProvider, useLine } from "../store/hooks";
import { createLineStore } from "../store/lineStore";
import { paintLine } from "../store/paintLine";
import { CALL, callState } from "../store/testCall";
import { word, type WindowLang } from "../words";
import { AgainProvider, AskAgain, type Again } from "./AskAgain";

const HEARD = "I can pay 15% or 50%? first.";
const fact = (state: string, change = {}) => ({
  id: "f", kind: "percent", value: 15, state, ears: 1, tries: 3, in_heard: [10, 13], in_shown: [10, 21], sound: [0, 1],
  readings: [{ value: 15, text: "15%", ears: 1 }, { value: 50, text: "50%", ears: 1 }],
  ...(state === "ask" ? { question: { lang: "en", text: "15% or 50%?" } } : {}), ...change,
}) as unknown as FinishedLine["facts"][number];
const lineOf = (n: number, change: Partial<FinishedLine> = {}): FinishedLine => ({
  id: `them-${n}`, side: "them", n, rev: 1, start_ms: n * 1000, end_ms: n * 1000 + 900, lang: "en", ears: 2, state: "clear", heard: { text: HEARD },
  shown: { text: HEARD, from: "ear1" }, translation: { lang: "ar", text: "", state: "settled" }, facts: [], ...change,
});
const open = (n: number, change: Partial<FinishedLine> = {}) => lineOf(n, { state: "ask", facts: [fact("ask")], ...change });
const unclear = (n: number, change: Partial<FinishedLine> = {}) => lineOf(n, { state: "unsure", facts: [fact("unsure", { kind: "word", value: "ship", readings: [] })], ...change });

const ask = vi.fn();
const right = vi.fn();
const wrote = vi.fn<(text: string) => Promise<void>>();
const again: Again = { ask, right, now: () => 5_000 };

function Drawn({ id, last, lang, pointed }: { id: string; last: boolean; lang: WindowLang; pointed?: boolean }) {
  const line = useLine(id);
  const painted = line && paintLine(line, { uiLang: lang, old: !last, pointed, call: { ...callState, state: "live", checks: "on" } });
  return line && painted ? <CaptionLine line={painted} under={<AskAgain line={line} painted={painted} />} /> : null;
}

function show(lines: FinishedLine[], { state = {}, lang = "en", gives = again, pointed }: { state?: Partial<CallState>; lang?: WindowLang; gives?: Again; pointed?: boolean } = {}) {
  const store = createLineStore();
  let seq = 0;
  const send = (type: CallEvent["type"], data: unknown) => act(() => {
    store.push({ v: 1, seq: ++seq, type, call: CALL, at_ms: 5_000, data } as CallEvent);
    vi.advanceTimersByTime(200);
  });
  send("call.state", { ...callState, state: "live", checks: "on", ...state });
  for (const line of lines) send("line.settled", { line, changed: false });
  render(
    <LineStoreProvider value={store}><AgainProvider value={gives}><div className="mdb"><div className="mdb-box">
      {lines.map(({ id }, n) => <Drawn key={id} id={id} last={n === lines.length - 1} lang={lang} pointed={pointed} />)}
    </div></div></AgainProvider></LineStoreProvider>,
  );
  return { send, store };
}
const buttons = () => [...document.querySelectorAll<HTMLButtonElement>(".mdg-ask")];
const card = () => screen.queryByRole("dialog");

beforeEach(() => {
  for (const one of [ask, right, wrote]) one.mockReset();
  wrote.mockResolvedValue();
  vi.useFakeTimers();
  Object.defineProperty(navigator, "clipboard", { value: { writeText: wrote }, configurable: true });
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

describe("\"Ask again\" on a line that stays unclear", () => {
  it.each(["en", "ar", "ur"] as const)("shows the sentence in their language and what it means, and sends nothing: %s", (lang) => {
    show([open(1)], { lang });
    expect(buttons().map(({ textContent }) => textContent)).toEqual([word("again.askThem", lang)]);
    fireEvent.click(buttons()[0]);
    expect(document.querySelector(".mdg-says-it")).toHaveTextContent("Sorry, did you say 15% or 50%? One-five or five-zero?");
    expect(document.querySelector(".mdg-says-it")).toHaveAttribute("lang", "en");
    expect(document.querySelector(".mdg-means")?.textContent).toBe(lang === "en" ? undefined : shared.sentences.either[lang].replace("{a}", "15%").replace("{b}", "50%"));
    expect([ask.mock.calls, right.mock.calls, wrote.mock.calls]).toEqual([[], [], []]);
  });

  it("copies the sentence alone, without its meaning, and says so", async () => {
    show([open(1)], { lang: "ur" });
    fireEvent.click(buttons()[0]);
    await act(async () => void fireEvent.click(screen.getByRole("button", { name: word("strip.copy", "ur") })));
    expect(wrote.mock.calls).toEqual([["Sorry, did you say 15% or 50%? One-five or five-zero?"]]);
    expect(screen.getByRole("button", { name: word("strip.copied", "ur") })).toBeInTheDocument();
  });

  it("says when it could not be copied, and the words can still be marked", async () => {
    wrote.mockRejectedValue(new Error("no"));
    show([open(1)]);
    fireEvent.click(buttons()[0]);
    await act(async () => void fireEvent.click(screen.getByRole("button", { name: word("strip.copy", "en") })));
    expect(screen.getByRole("alert")).toHaveTextContent(word("yes.copyFailed", "en"));
  });

  it("is on the lines that stay unclear and on no other one", () => {
    show([lineOf(1), lineOf(2, { side: "me", id: "me-2", state: "ask", facts: [fact("ask")] }), unclear(3)]);
    expect(buttons()).toHaveLength(1);
    expect(buttons()[0].closest(".mdw-line")).toBe([...document.querySelectorAll(".mdw-line")][2]);
  });

  it("asks for \"the last part\" only as long as nothing newer came from the other side, whatever our user says meanwhile", () => {
    const { send } = show([unclear(1), lineOf(2, { side: "me", id: "me-2" })]);
    expect(buttons(), "our own line changes nothing").toHaveLength(1);
    send("line.settled", { line: lineOf(3), changed: false });
    expect(buttons()).toHaveLength(0);
  });

  it("keeps an either-or question on an older line, which names what it asks for", () => {
    show([open(1), lineOf(2)]);
    expect(buttons()).toHaveLength(1);
  });

  it("goes when the line gets clear, and opens nothing when it got clear just before the press", () => {
    const { send, store } = show([open(1)]);
    const [button] = buttons();
    const clear = { line: open(1, { rev: 2, state: "clear", facts: [fact("clear")] }), fact_id: "f", changed: false, by: "tap" };
    act(() => store.push({ v: 1, seq: 3, type: "fact.clear", call: CALL, at_ms: 5_000, data: clear } as unknown as CallEvent));
    fireEvent.click(button);
    expect(card()).toBeNull();
    act(() => void vi.advanceTimersByTime(200));
    expect(buttons()).toEqual([]);
    send("line.settled", { line: lineOf(4), changed: false });
    expect(buttons()).toEqual([]);
  });

  it("keeps the words of the open card while the talk goes on, and opens one card for two presses", () => {
    const { send } = show([open(1)]);
    fireEvent.click(buttons()[0]);
    fireEvent.click(buttons()[0]);
    expect(screen.getAllByRole("dialog")).toHaveLength(1);
    const before = card()!.textContent;
    send("line.settled", { line: lineOf(2), changed: false });
    send("fact.ask", { line: open(1, { rev: 2, facts: [fact("ask", { readings: [{ value: 13, text: "13%", ears: 1 }, { value: 30, text: "30%", ears: 1 }] })] }), fact_id: "f" });
    expect(card()!.textContent).toBe(before);
  });

  it("closes with Escape and with its button, and the keyboard is back on \"Ask again\"", () => {
    show([open(1)]);
    for (const close of [() => fireEvent.keyDown(document, { key: "Escape" }), () => fireEvent.click(screen.getByRole("button", { name: word("again.close", "en") }))]) {
      fireEvent.click(buttons()[0]);
      expect(buttons()[0]).toHaveAttribute("aria-expanded", "true");
      close();
      expect(card()).toBeNull();
      expect(document.activeElement).toBe(buttons()[0]);
    }
  });

  it("closes when the call is over: there is nobody to ask", () => {
    const { send } = show([open(1)]);
    fireEvent.click(buttons()[0]);
    send("call.state", { ...callState, state: "after" });
    expect(card()).toBeNull();
    expect(buttons()).toEqual([]);
  });

  it("brings no \"Right\" beside an open question, though the line has a grey value too", () => {
    const grey = fact("not_checked", { id: "g", kind: "amount", value: 5000, unit: "riyal", in_shown: [0, 5], readings: [{ value: 5000, unit: "riyal", text: "5,000 riyals", ears: 1 }] });
    show([open(1, { cut: true, facts: [fact("ask"), grey] })], { pointed: true });
    expect(buttons()).toHaveLength(1);
    expect(document.querySelector(".mdg-right")).toBeNull();
  });

  it("does not ask for \"the last part\" when their next words are there and not drawn yet", () => {
    const { store } = show([unclear(1)]);
    const says = { v: 1, seq: 3, type: "line.settled", call: CALL, at_ms: 5_000, data: { line: lineOf(2), changed: false } };
    fireEvent.pointerDown(buttons()[0]);
    store.push(says as unknown as CallEvent);
    fireEvent.click(buttons()[0]);
    expect(card()).toBeNull();
  });

  it("does not ask for the second question while the note still asks the first one", () => {
    const seven = fact("ask", { id: "g", kind: "amount", value: 7000, in_shown: [0, 1], readings: [{ value: 7000, text: "7,000", ears: 1 }], question: { lang: "en", text: "7,000?" } });
    const { store } = show([open(1, { facts: [seven, fact("ask")] })]);
    store.push({ v: 1, seq: 3, type: "line.settled", call: CALL, at_ms: 5_000, data: { line: lineOf(2), changed: false } } as unknown as CallEvent);
    fireEvent.click(buttons()[0]);
    expect(card()).toBeNull();
  });

  it("tells the question how much room it takes, so that the question ends before it", () => {
    const wide = vi.spyOn(HTMLElement.prototype, "offsetWidth", "get").mockReturnValue(103);
    show([open(1)]);
    expect(document.querySelector<HTMLElement>(".mdw-note--ask")!.style.getPropertyValue("--mdg-ask-wide")).toBe("103px");
    wide.mockRestore();
  });

  it("stands on the page that only reads, where nothing can be sent", () => {
    show([unclear(1)], { gives: { now: () => 5_000 } });
    expect(screen.getAllByRole("button")).toEqual(buttons());
    fireEvent.click(buttons()[0]);
    expect(card()).toHaveTextContent(shared.sentences.last.en);
  });

  it("is seen without pointing where the note always stands, and only by pointing where the note comes with it", () => {
    show([open(1)]);
    expect(buttons()[0]).toHaveAttribute("data-stays");
    cleanup();
    show([unclear(1)], { pointed: true });
    expect(buttons()[0]).not.toHaveAttribute("data-stays");
  });
});
