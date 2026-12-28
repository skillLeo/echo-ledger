import { act, fireEvent, render } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { AgainProvider, PRESS_AGAIN_MS, type Again } from "../again/AskAgain";
import type { CallEvent, CallState, FinishedLine, LineRecord, MovingLine, Side } from "../store/events";
import { LineStoreProvider } from "../store/hooks";
import { PAGE_LINES } from "../store/lineList";
import { createLineStore } from "../store/lineStore";
import { CALL, callState, fastCall } from "../store/testCall";
import { word } from "../words";
import { CaptionBox, type CaptionBoxProps } from "./CaptionBox";
import { clockTime, nameOf } from "./people";

const call: CallState = { ...callState, sides: { me: { lang: "ar", name: "Rayan" }, them: { lang: "en", name: "James" } } };

/** `them-3`: the third line, by the other side, six seconds into the call. */
const head = (id: string) => {
  const [side, n] = [id.split("-")[0] as Side, Number(id.split("-")[1])];
  return { id, side, n, start_ms: n * 2000, lang: side === "me" ? "ar" : "en", ears: 1 };
};
const other = (id: string) => (id.startsWith("me") ? "en" : "ar");
const moving = (id: string, text: string, meant?: string, rev = 1): MovingLine => ({
  ...head(id), rev, state: "moving", shown: { text, from: "ear1", stable: text.length }, facts: [],
  ...(meant === undefined ? {} : { translation: { lang: other(id), text: meant, state: "moving", stable: meant.length } }),
});
const finished = (id: string, text: string, meant: string, more: Partial<FinishedLine> = {}): FinishedLine => ({
  ...head(id), rev: 5, state: "clear", end_ms: head(id).start_ms + 900, ears: 2, heard: { text }, shown: { text, from: "ear1" }, translation: { lang: other(id), text: meant, state: "settled" }, facts: [], ...more,
});

function open(props: Partial<CaptionBoxProps> = {}, before: LineRecord[] = [], state = call, again: Again | null = null) {
  const store = createLineStore();
  let seq = 0;
  const send = (type: CallEvent["type"], data: unknown) => store.push({ v: 1, seq: ++seq, type, call: CALL, at_ms: seq, data } as CallEvent);
  const line = (record: LineRecord) => send(record.state === "moving" ? "line.words" : "line.settled", record.state === "moving" ? { line: record } : { line: record, changed: false });
  const paint = (run: () => void) => act(() => { run(); vi.advanceTimersByTime(200); });
  paint(() => {
    send("call.state", state);
    before.forEach(line);
  });
  const box = (more: Partial<CaptionBoxProps>) => <LineStoreProvider value={store}><AgainProvider value={again}><CaptionBox layout="split" uiLang="ar" {...props} {...more} /></AgainProvider></LineStoreProvider>;
  const { container, rerender, getByRole, queryByRole } = render(box({}));
  return {
    container, getByRole, queryByRole, store,
    lines: (...records: LineRecord[]) => paint(() => records.forEach(line)),
    gone: (line_id: string) => paint(() => send("line.gone", { line_id, reason: "echo" })),
    corrected: (record: FinishedLine) => paint(() => send("fact.clear", { line: record, fact_id: record.facts[0].id, changed: true, by: "listen_again" })),
    correctedAs: (seq: number, record: FinishedLine) => paint(() => store.push({ v: 1, seq, type: "fact.clear", call: CALL, at_ms: 1e7, data: { line: record, fact_id: record.facts[0].id, changed: true, by: "listen_again" } } as CallEvent)),
    messages: (events: CallEvent[]) => paint(() => events.forEach(store.push)),
    now: (more: Partial<CaptionBoxProps>) => rerender(box(more)),
    /** The page after the call: the captions are gone, the rest of the window is there. */
    after: () => rerender(<LineStoreProvider value={store}><AgainProvider value={again}><p>After</p></AgainProvider></LineStoreProvider>),
    /** The big words of every line that is drawn, with a star for the ones in big letters. */
    big: (within = "") => [...container.querySelectorAll(`${within} .mdw-line`)].map((el) => `${el.querySelector(".mdw-big")!.textContent}${el.classList.contains("mdw-line--old") ? "" : " *"}`),
    told: () => [...container.querySelectorAll("[role=log] p")].map((p) => p.textContent),
  };
}

beforeEach(() => void vi.useFakeTimers());
afterEach(() => {
  vi.useRealTimers();
  vi.restoreAllMocks();
});

const talk = [finished("me-1", "بعد المغرب.", "After sunset."), finished("them-2", "I can pay first.", "أستطيع الدفع أولًا."), finished("me-3", "ممتاز.", "Great."), finished("them-4", "See you.", "أراك.")];

describe("two sides", () => {
  it("puts each side's lines in its own column, in the order they were spoken, the newest one big", () => {
    const it = open({}, talk);
    expect([it.big("[data-list=me]"), it.big("[data-list=them]")]).toEqual([["بعد المغرب.", "ممتاز. *"], ["أستطيع الدفع أولًا.", "أراك. *"]]);
    it.lines(moving("me-5", "إلى", "To"));
    expect([it.big("[data-list=me]"), it.big("[data-list=them]")]).toEqual([["بعد المغرب.", "ممتاز.", "إلى *"], ["أستطيع الدفع أولًا.", "أراك. *"]]);
  });

  it("says whose words these are to people who listen to the screen, and lets them scroll with the keyboard", () => {
    const it = open({}, talk);
    expect([...it.container.querySelectorAll("[role=region]")].map((el) => [el.getAttribute("aria-label"), (el as HTMLElement).tabIndex])).toEqual([["أنت", 0], ["James", 0]]);
  });

  it("keeps a place for what stands above each side and for what moves the line between them", () => {
    const it = open({ split: 0.4, letters: 36, heads: { me: <i>mine</i>, them: <i>theirs</i> }, divider: <b>grip</b> }, talk);
    expect(it.container.querySelector(".mdb-side--me > :first-child")!.textContent).toBe("mine");
    expect(it.container.querySelector(".mdb-side--them > :first-child")!.textContent).toBe("theirs");
    expect(it.container.querySelector(".mdb-edge")!.textContent).toBe("grip");
    const { style } = it.container.querySelector<HTMLElement>(".mdb")!;
    expect([style.getPropertyValue("--mdb-split"), style.getPropertyValue("--mdw-size")]).toEqual(["0.4", "36px"]);
  });
});

describe("one column", () => {
  it("shows everybody in the order they spoke, with the letter, the name and the time; only the last line is big", () => {
    const it = open({ layout: "column" }, talk);
    expect(it.big()).toEqual(["بعد المغرب.", "أستطيع الدفع أولًا.", "ممتاز.", "أراك. *"]);
    const parts = [...it.container.querySelectorAll<HTMLElement>(".mdb-row")].map((row) => [row.dataset.side, ...[".mdb-face", ".mdb-name", ".mdb-time"].map((of) => row.querySelector(of)!.textContent)]);
    expect(parts).toEqual([["me", "R", "أنت", "0:02"], ["them", "J", "James", "0:04"], ["me", "R", "أنت", "0:06"], ["them", "J", "James", "0:08"]]);
  });

  it("writes the small row above the big one on both sides", () => {
    const it = open({ layout: "column" }, talk);
    for (const line of it.container.querySelectorAll(".mdw-line")) {
      const [top, big] = [...line.children];
      expect([top.querySelector(".mdw-small") !== null, big.className]).toEqual([true, "mdw-big"]);
    }
  });

  it("never invents a name when one microphone hears everybody", () => {
    const it = open({ layout: "column" }, [finished("both-1", "Good morning.", "صباح الخير.", { speaker: "s2" })]);
    expect([it.container.querySelector(".mdb-face")!.textContent, it.container.querySelector(".mdb-name")]).toEqual(["2", null]);
  });

  it("the round picture stands where the big words begin, whatever the window's language", () => {
    const it = open({ layout: "column", uiLang: "en" }, talk);
    const ways = () => [...it.container.querySelectorAll<HTMLElement>(".mdb-row")].map((row) => row.dir);
    expect(ways()).toEqual(["rtl", "rtl", "rtl", "rtl"]);
    // Only what was said: Arabic from one side, English from the other.
    it.now({ uiLang: "en", translation: false });
    expect(ways()).toEqual(["rtl", "ltr", "rtl", "ltr"]);
  });
});

describe("only the last line", () => {
  it("shows one line with who said it, and keeps it until the next one has words to read", () => {
    const it = open({ layout: "focus" }, talk);
    expect([it.big(), it.container.querySelector(".mdb-who")!.textContent]).toEqual([["أراك. *"], "JJames"]);
    // The other side starts, and nothing is translated yet.
    it.lines(moving("them-6", "One more", ""));
    expect(it.big()).toEqual(["أراك. *"]);
    it.lines(moving("them-6", "One more thing", "شيء", 2));
    expect(it.big()).toEqual(["شيء *"]);
  });

  it("goes back to the line before when the last one is taken back", () => {
    const it = open({ layout: "focus" }, talk);
    it.lines(moving("me-7", "نعم", "Yes"));
    expect(it.big()).toEqual(["نعم *"]);
    it.gone("me-7");
    it.lines(finished("them-8", "Bye.", "وداعًا."));
    expect(it.big()).toEqual(["وداعًا. *"]);
  });

  it("who said it stands where the big words begin, whatever the window's language", () => {
    const it = open({ layout: "focus", uiLang: "en" }, talk);
    expect(it.container.querySelector<HTMLElement>(".mdb-who")!.dir).toBe("rtl");
    it.now({ uiLang: "en", translation: false });
    expect(it.container.querySelector<HTMLElement>(".mdb-who")!.dir).toBe("ltr");
  });
});

describe("from the last line to all of it", () => {
  /** A key, and whether the box took it. */
  const press = (key: string, on: Element = document.body) => !fireEvent.keyDown(on, { key });
  function focus(more: Partial<CaptionBoxProps> = {}) {
    const onWholeLine = vi.fn();
    const it = open({ layout: "focus", onWholeLine, ...more }, talk);
    return { ...it, onWholeLine, line: () => it.container.querySelector<HTMLElement>(".mdw-line")!, box: () => it.container.querySelector<HTMLElement>(".mdb-box")! };
  }
  /** Whose lines have the keys now. */
  const reading = () => document.activeElement!.closest<HTMLElement>("[data-list]")?.dataset.list;

  it.each<[string, "split" | "column", string, (it: ReturnType<typeof focus>) => void]>([
    ["a click on it", "column", "all", (it) => fireEvent.click(it.line())],
    ["the Up key", "column", "all", () => expect(press("ArrowUp")).toBe(true)],
    ["the Up key in the box", "split", "them", (it) => { it.box().focus(); expect(press("ArrowUp", it.box())).toBe(true); }],
  ])("%s asks for the normal view, which opens at this line and has the keys for reading on", (_, layout, list, ask) => {
    const it = focus();
    ask(it);
    expect(it.onWholeLine).toHaveBeenCalledTimes(1);
    it.now({ layout, onWholeLine: it.onWholeLine });
    expect(reading()).toBe(list);
  });

  it("only once its words will not change any more", () => {
    const it = focus();
    it.lines(moving("them-5", "The price", "السعر"));
    fireEvent.click(it.line());
    expect([it.line().dataset.opens, press("ArrowUp"), it.onWholeLine.mock.calls.length]).toEqual([undefined, false, 0]);
    it.lines(finished("them-5", "The price.", "السعر."));
    fireEvent.click(it.line());
    expect([it.line().dataset.opens, it.onWholeLine.mock.calls.length]).toEqual(["", 1]);
  });

  it("the button under it only asks for the line again, and a press on a word only opens the line", () => {
    const [ask, onWholeLine] = [vi.fn(), vi.fn()];
    // jsdom draws nothing: every word is where the press is.
    Object.defineProperty(Range.prototype, "getClientRects", { value: () => [{ left: 0, right: 100, top: 0, bottom: 20 }], configurable: true });
    const it = open({ layout: "focus", onWholeLine }, talk, { ...call, state: "live", checks: "on" }, { ask, right: vi.fn(), now: () => 10_000 });
    fireEvent.click(it.getByRole("button"));
    expect([ask.mock.calls, onWholeLine.mock.calls.length]).toEqual([[["them-4", undefined]], 0]);
    act(() => void vi.advanceTimersByTime(PRESS_AGAIN_MS));
    for (const row of [".mdw-small", ".mdw-big"]) fireEvent.click(it.container.querySelector(row)!, { clientX: 5, clientY: 5 });
    expect([ask.mock.calls.length, onWholeLine.mock.calls.length]).toEqual([1, 2]);
    Reflect.deleteProperty(Range.prototype, "getClientRects");
  });

  it("no other key, and none that somebody types elsewhere in the window", () => {
    const it = focus();
    const field = document.body.appendChild(document.createElement("input"));
    expect([press("ArrowUp", field), press("ArrowDown"), press("Enter"), it.onWholeLine.mock.calls.length]).toEqual([false, false, false, 0]);
    field.remove();
  });

  it("a layout that the user chose from the bar takes no keys and begins at the end", () => {
    const it = focus();
    it.now({ layout: "column", onWholeLine: it.onWholeLine });
    expect(reading()).toBeUndefined();
    // Not even when they came from a line once before.
    it.now({ layout: "focus", onWholeLine: it.onWholeLine });
    fireEvent.click(it.line());
    it.now({ layout: "column", onWholeLine: it.onWholeLine });
    expect(reading()).toBe("all");
    (document.activeElement as HTMLElement).blur();
    it.now({ layout: "split", onWholeLine: it.onWholeLine });
    expect(reading()).toBeUndefined();
  });

  it.each<[string, boolean, (string | null | undefined)[]]>([
    ["says what it is and which key there is", true, ["ArrowUp", "0", ""]],
    ["offers no key and no click where the window has no other view", false, [null, null, undefined]],
  ])("%s", (_, hasOther, offers) => {
    const it = focus(hasOther ? {} : { onWholeLine: undefined });
    const of = (name: string) => it.box().getAttribute(name);
    expect([of("role"), of("aria-label"), of("aria-keyshortcuts"), of("tabindex"), it.line().dataset.opens]).toEqual(["region", word("bar.3", "ar"), ...offers]);
    expect(press("ArrowUp")).toBe(hasOther);
  });
});

describe("what the user has chosen", () => {
  it("only what was said, or only the translation: one row, and that one big", () => {
    const it = open({ translation: false }, talk);
    expect([it.big("[data-list=them]"), it.container.querySelector(".mdw-small")]).toEqual([["I can pay first.", "See you. *"], null]);
    it.now({ translation: true, original: false });
    expect([it.big("[data-list=them]"), it.container.querySelector("[data-list=them] .mdw-small")]).toEqual([["أستطيع الدفع أولًا.", "أراك. *"], null]);
  });

  it("the look can change in the middle of the call without losing a line", () => {
    const it = open({}, talk);
    for (const layout of ["column", "focus", "split"] as const) {
      it.now({ layout });
      expect(it.container.querySelector(".mdb")!.getAttribute("data-layout")).toBe(layout);
    }
    expect(it.big("[data-list=me]")).toEqual(["بعد المغرب.", "ممتاز. *"]);
  });
});

describe("a long and fast call", () => {
  it("draws only the line that got a new word, and no other", () => {
    const it = open({ layout: "column" }, [...talk, moving("them-5", "The price", "السعر")]);
    const lines = [...it.container.querySelectorAll(".mdb-row")];
    const watch = new MutationObserver(() => {});
    watch.observe(it.container, { childList: true, characterData: true, attributes: true, subtree: true });
    it.lines(moving("them-5", "The price is", "السعر هو", 2));
    const touched = new Set(watch.takeRecords().map(({ target }) => lines.findIndex((line) => line.contains(target))));
    expect([...touched]).toEqual([4]);
  });

  it("holds 60 lines of a side in the page, however many were spoken", () => {
    const it = open({});
    it.messages(fastCall({ minutes: 12, linesOnly: true }).slice(1).map((event, i) => ({ ...event, seq: i + 2 })));
    expect(it.store.lists.me.ids().length).toBeGreaterThan(300);
    expect(it.container.querySelectorAll("[data-list=me] .mdw-line").length).toBe(PAGE_LINES);
  });

  it("offers the way back to the newest words only while the reader looks further up", async () => {
    vi.spyOn(HTMLElement.prototype, "scrollHeight", "get").mockReturnValue(2000);
    vi.spyOn(HTMLElement.prototype, "clientHeight", "get").mockReturnValue(500);
    const it = open({ layout: "column" }, talk);
    const box = it.getByRole("region");
    // The page is put in its place right after it was drawn.
    await act(async () => {});
    expect(it.queryByRole("button")).toBeNull();
    fireEvent.wheel(box, { deltaY: -100 });
    box.scrollTop = 700;
    fireEvent.scroll(box);
    it.lines(finished("me-9", "نعم.", "Yes."));
    // The line that was the newest when the reader left is still the big one: nothing they read gets smaller.
    expect(it.big().filter((words) => words.endsWith("*"))).toEqual(["أراك. *"]);
    fireEvent.click(it.getByRole("button", { name: "الأحدث" }));
    expect(it.queryByRole("button")).toBeNull();
    expect(it.big().filter((words) => words.endsWith("*"))).toEqual(["نعم. *"]);
  });
});

describe("people who listen to the screen", () => {
  it("hear each line once, when its words will not change any more, and not what was said before the window opened", () => {
    const it = open({}, talk);
    expect(it.told()).toEqual([]);
    it.lines(moving("them-5", "It costs", "يكلف"));
    it.lines(moving("them-5", "It costs 50%", "يكلف 50%", 2));
    expect(it.told()).toEqual([]);
    it.lines(finished("them-5", "It costs 50%.", "يكلف 50%."));
    it.lines(finished("them-5", "It costs 50%.", "يكلف 50%.", { rev: 6 }));
    expect(it.told()).toEqual(["يكلف 50%."]);
    const [said] = it.container.querySelectorAll<HTMLElement>("[role=log] p");
    expect([said.lang, said.dir]).toEqual(["ar", "rtl"]);
  });

  /** A line with a price in doubt that costs 15%, and the same line when it is clear that it costs 50%. */
  const priced = (id: string, value: number, more: Partial<FinishedLine> = {}): FinishedLine => {
    const isMine = id.startsWith("me");
    const [ar, en] = [`يكلف ${value}%.`, `It costs ${value}%.`];
    const at = { ar: [5, 8] as [number, number], en: [9, 12] as [number, number] };
    const [said, meant] = isMine ? [ar, en] : [en, ar];
    const isRight = value === 50;
    return finished(id, said, meant, {
      state: isRight ? "clear" : "checking", rev: isRight ? 9 : 5, shown: { text: said, from: "ear1", ...(isRight && { corrected: true }) },
      facts: [{ id: `${id}/f1`, kind: "percent", value, state: isRight ? "clear" : "checking", ears: 2, tries: 1, in_heard: at[isMine ? "ar" : "en"], in_shown: at[isMine ? "ar" : "en"], in_translation: at[isMine ? "en" : "ar"], sound: [0, 1], readings: [] }],
      ...more,
    });
  };

  it("hear the whole sentence again when a price in it was corrected, and who said it: once", () => {
    const it = open({}, talk);
    it.lines(moving("them-5", "It costs 15%", "يكلف 15%"));
    it.lines(priced("them-5", 15));
    it.corrected(priced("them-5", 50));
    it.lines(priced("them-5", 50, { rev: 10 }));
    expect(it.told()).toEqual(["يكلف 15%.", "تصحيح، James: يكلف 50%."]);
    const again = it.container.querySelector<HTMLElement>("[role=log] p:last-child span")!;
    expect([again.textContent, again.lang, again.dir]).toEqual(["يكلف 50%.", "ar", "rtl"]);
  });

  it("hear a correction in the window's language, and none of their names before their own words", () => {
    const it = open({ uiLang: "en" }, talk);
    it.lines(moving("me-5", "يكلف 15%", "It costs 15%"));
    it.lines(priced("me-5", 15));
    it.corrected(priced("me-5", 50));
    expect(it.told()).toEqual(["يكلف 15%.", "Correction: يكلف 50%."]);
  });

  it.each(["split", "column", "focus"] as const)("hear a correction of a line that left the page long ago (%s)", (layout) => {
    const it = open({ layout });
    it.lines(moving("them-1", "It costs 15%", "يكلف 15%"));
    it.lines(priced("them-1", 15));
    it.messages(fastCall({ minutes: 12, linesOnly: true }).filter(({ type }) => type !== "call.state").map((event, i) => ({ ...event, seq: it.store.last() + 1 + i })));
    const before = it.told().length;
    expect([it.big().some((words) => words.includes("%")), before > 0]).toEqual([false, true]);
    it.correctedAs(it.store.last() + 1, priced("them-1", 50));
    expect(it.told()[it.told().length - 1]).toBe("تصحيح، James: يكلف 50%.");
  });

  it("hear a correction only when its translation is there, too, and never the old number", () => {
    const it = open({}, talk);
    it.lines(moving("them-5", "It costs 15%", "يكلف 15%"));
    it.lines(priced("them-5", 15));
    const late = priced("them-5", 50);
    it.corrected({ ...late, translation: { lang: "ar", text: "يكلف 15%.", state: "moving", stable: 5 } });
    expect(it.told()).toEqual(["يكلف 15%."]);
    it.lines({ ...late, rev: 10 });
    expect(it.told()).toEqual(["يكلف 15%.", "تصحيح، James: يكلف 50%."]);
    // No right translation came: then it is what was said.
    it.lines(moving("them-6", "It costs 15%", "يكلف 15%"));
    it.lines(priced("them-6", 15));
    it.corrected(priced("them-6", 50, { translation: { lang: "ar", text: "يكلف 15%.", state: "settled", doubt: [{ at: [5, 8], fact_id: "them-6/f1" }] } }));
    expect(it.told()[3]).toBe("تصحيح، James: It costs 50%.");
  });

  it("hear a line once, with the right price, when it was corrected before it was told", () => {
    const it = open({}, talk);
    it.lines(moving("them-5", "It costs 15%", "يكلف 15%"));
    it.lines(priced("them-5", 15, { translation: { lang: "ar", text: "يكلف", state: "moving", stable: 0 } }));
    it.corrected(priced("them-5", 50));
    expect(it.told()).toEqual(["يكلف 50%."]);
  });

  it("hear a short line that comes finished, and only the correction of one that was said before the window opened", () => {
    const it = open({}, [...talk, priced("them-5", 15)]);
    it.lines(finished("me-6", "نعم.", "Yes."));
    expect(it.told()).toEqual(["نعم."]);
    it.corrected(priced("them-5", 50));
    expect(it.told()).toEqual(["نعم.", "تصحيح، James: يكلف 50%."]);
  });

  it("hear the next call from its first words, and nothing of the last one stays in the page", () => {
    const it = open({}, talk);
    it.lines(moving("them-5", "It costs 15%", "يكلف 15%"));
    it.lines(priced("them-5", 15));
    expect(it.told()).toEqual(["يكلف 15%."]);
    const next = (seq: number, type: string, data: unknown) => ({ v: 1, seq, type, call: "call-2", at_ms: seq, data }) as CallEvent;
    it.messages([next(1, "call.state", call)]);
    expect([it.told(), it.container.textContent!.includes("يكلف")]).toEqual([[], false]);
    // The same ids, earlier than the last line of the call before.
    it.messages([next(2, "line.words", { line: moving("me-1", "أهلًا", "Hello") })]);
    it.messages([next(3, "line.settled", { line: finished("me-1", "أهلًا.", "Hello."), changed: false }), next(4, "line.settled", { line: finished("them-2", "Hello.", "مرحبًا."), changed: false })]);
    expect(it.told()).toEqual(["أهلًا.", "مرحبًا."]);
  });

  it("hear nothing of the last call when the next one begins with the same ids in the same moment", () => {
    const it = open({}, talk);
    it.lines(moving("them-5", "It costs 15%", "يكلف 15%"));
    it.lines(priced("them-5", 15));
    expect(it.told()).toEqual(["يكلف 15%."]);
    const next = (seq: number, type: string, data: unknown) => ({ v: 1, seq, type, call: "call-2", at_ms: seq, data }) as CallEvent;
    // Nobody says that the old line went: a new one stands in its place already.
    it.messages([next(1, "call.state", call), next(2, "line.words", { line: moving("them-5", "Hello", "مرحبًا") })]);
    expect(it.told()).toEqual([]);
  });

  it("hear nothing of a line that was taken back", () => {
    const it = open({}, talk);
    it.lines(moving("me-5", "صدى", "Echo"));
    it.gone("me-5");
    expect(it.told()).toEqual([]);
    // One that was told already does not stay in the page either, nor its correction.
    it.lines(moving("them-6", "It costs 15%", "يكلف 15%"));
    it.lines(priced("them-6", 15));
    it.corrected(priced("them-6", 50));
    it.lines(finished("me-7", "نعم.", "Yes."));
    expect(it.told()).toEqual(["يكلف 15%.", "تصحيح، James: يكلف 50%.", "نعم."]);
    it.gone("them-6");
    expect(it.told()).toEqual(["نعم."]);
  });
});

describe("who and when", () => {
  it("the letter is the first one of the name, with its marks, and big where the script has big ones", () => {
    const of = (name?: string) => nameOf(moving("them-1", ""), { ...call, sides: { ...call.sides, them: { lang: "en", name } } }, "en");
    expect([of("james"), of("آمنہ"), of(" مُحمد "), of()]).toEqual([{ name: "james", letter: "J" }, { name: "آمنہ", letter: "آ" }, { name: " مُحمد ", letter: "مُ" }, { name: undefined, letter: undefined }]);
  });

  it("you are You in the window's language, with the letter of your own name when it is known", () => {
    expect(nameOf(moving("me-1", ""), call, "ur")).toEqual({ name: "آپ", letter: "R" });
    expect(nameOf(moving("me-1", ""), callState, "en")).toEqual({ name: "You", letter: "Y" });
    // A call does not carry it, the window knows it.
    expect(nameOf(moving("me-1", ""), callState, "en", "Khalid")).toEqual({ name: "You", letter: "K" });
    const it = open({ layout: "column", myName: "خالد" }, [finished("me-1", "نعم.", "Yes.")], callState);
    expect(it.container.querySelector(".mdb-face")!.textContent).toBe("خ");
  });

  it("the time says how far into the recording, with hours only after the first one", () => {
    expect([0, 65_900, 256_000, 3_856_000].map((ms) => clockTime(ms, { uiLang: "en" }))).toEqual(["0:00", "1:05", "4:16", "1:04:16"]);
    expect([clockTime(256_000, { uiLang: "ar", localDigits: true }), clockTime(256_000, { uiLang: "ur", localDigits: true })]).toEqual(["٤:١٦", "۴:۱۶"]);
  });
});

describe("a name that is being written (MX-44)", () => {
  const live: CallState = { ...call, state: "live", checks: "on" };
  const field = () => document.querySelector<HTMLInputElement>(".mdg-card input");
  const write = (text: string) => fireEvent.change(field()!, { target: { value: text } });
  it.each(["focus", "column", "split"] as const)("keeps its card and every letter while the next lines come, and the captions go on: %s", async (layout) => {
    const name = vi.fn((said: string) => Promise.resolve({ name: said, in_call: true }));
    const it = open({ layout, onWholeLine: vi.fn() }, [talk[1]], live, { ask: vi.fn(), right: vi.fn(), now: () => 5000, add: { to: "p_1", name } });
    fireEvent.click(it.container.querySelector(".mdg-name")!);
    write("Zentr");
    it.lines(finished("them-4", "See you.", "أراك."), finished("them-5", "And one more.", "وواحد آخر."), finished("them-6", "And the last.", "والأخير."), finished("them-7", "Really.", "حقا."));
    expect(it.big().at(-1)).toBe("حقا. *");
    expect(field()?.value).toBe("Zentr");
    write("Zentrix");
    await act(async () => void fireEvent.submit(field()!.form!));
    expect(name.mock.calls).toEqual([["Zentrix"]]);
    expect(document.querySelector(".mdg-card [data-known]")?.textContent).toContain("Zentrix");
  });

  it("goes with the captions: the page after the call has its first Escape for itself", () => {
    const it = open({ layout: "column" }, [talk[1]], live, { ask: vi.fn(), right: vi.fn(), now: () => 5000, add: { to: "p_1", name: vi.fn() } });
    fireEvent.click(it.container.querySelector(".mdg-name")!);
    expect(field()).not.toBeNull();
    it.after();
    expect(fireEvent.keyDown(document.body, { key: "Escape" })).toBe(true);
  });
});
