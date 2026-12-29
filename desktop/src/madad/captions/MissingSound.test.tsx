// A place where the computer lost the other side's sound stands between the lines with its length, in every layout and language,
// and never where somebody was only quiet: that says the core, and without `missing` there is none.
import { act, render } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import sample from "../../../../docs/madad-samples/call.state-missing-sound.json";
import type { CallEvent, CallState, FinishedLine, MissingSound, Side } from "../store/events";
import { LineStoreProvider } from "../store/hooks";
import { PAGE_LINES } from "../store/lineList";
import { createLineStore } from "../store/lineStore";
import { CALL, callState } from "../store/testCall";
import { word, type WindowLang } from "../words";
import { CaptionBox, type CaptionBoxProps } from "./CaptionBox";
import { missingWords } from "./MissingSound";

/** `them-3`: the third line, by the other side, six seconds into the call. */
const line = (id: string): FinishedLine => {
  const [side, n] = [id.split("-")[0] as Side, Number(id.split("-")[1])];
  return { id, side, n, start_ms: n * 2000, end_ms: n * 2000 + 900, lang: "en", ears: 2, rev: 5, state: "clear", heard: { text: id }, shown: { text: id, from: "ear1" }, facts: [] };
};
const gap = (from: number, seconds: number, side: Side = "them"): MissingSound => ({ side, start_ms: from * 1000, end_ms: (from + seconds) * 1000 });

function open(ids: string[], missing?: MissingSound[], props: Partial<CaptionBoxProps> = {}) {
  const store = createLineStore();
  let seq = 0;
  const send = (type: CallEvent["type"], data: unknown, call = CALL) => store.push({ v: 1, seq: ++seq, type, call, at_ms: seq, data } as CallEvent);
  const paint = (run: () => void) => act(() => { run(); vi.advanceTimersByTime(200); });
  const state = (now?: MissingSound[]): CallState => ({ ...callState, missing: now });
  paint(() => {
    send("call.state", state(missing));
    ids.forEach((id) => send("line.settled", { line: line(id), changed: false }));
  });
  const { container } = render(<LineStoreProvider value={store}><CaptionBox layout="column" uiLang="en" {...props} /></LineStoreProvider>);
  return {
    container,
    lines: (...more: string[]) => paint(() => more.forEach((id) => send("line.settled", { line: line(id), changed: false }))),
    wait: (ms: number) => act(() => vi.advanceTimersByTime(ms)),
    missing: (now?: MissingSound[]) => paint(() => send("call.state", state(now))),
    next: (now?: MissingSound[]) => { seq = 0; paint(() => send("call.state", state(now), "c_next")); },
    /** The lines and the places between them, from the top down. */
    seen: (within = "") => [...container.querySelectorAll(`${within} :is(.mdw-big, .mdb-missing)`)].map((el) => (el.matches(".mdb-missing") ? `(${el.textContent!.match(/\d+/)![0]})` : el.textContent)),
    told: () => [...container.querySelectorAll("[role=log] p")].map((p) => p.textContent),
  };
}

beforeEach(() => void vi.useFakeTimers());
afterEach(() => void vi.useRealTimers());

describe("a place where the sound was missing", () => {
  it("stands between the line before it and the one after it, in the column of that side and in the one of everybody", () => {
    const ids = ["me-1", "them-2", "me-5", "them-9"];
    expect(open(ids, [gap(5, 8)]).seen()).toEqual(["me-1", "them-2", "(8)", "me-5", "them-9"]);
    const split = open(ids, [gap(5, 8)], { layout: "split" });
    expect([split.seen("[data-list=me]"), split.seen("[data-list=them]")]).toEqual([["me-1", "me-5"], ["them-2", "(8)", "them-9"]]);
  });

  it("comes under the last line as soon as it is known, and stays where it is when the talk goes on", () => {
    const it = open(["them-1", "them-2"]);
    expect(it.seen()).toEqual(["them-1", "them-2"]);
    it.missing([gap(6, 3)]);
    expect(it.seen()).toEqual(["them-1", "them-2", "(3)"]);
    it.lines("them-5", "them-6");
    expect(it.seen()).toEqual(["them-1", "them-2", "(3)", "them-5", "them-6"]);
    it.missing([gap(6, 3), gap(13, 2)]);
    expect(it.seen()).toEqual(["them-1", "them-2", "(3)", "them-5", "them-6", "(2)"]);
  });

  it("is there before the first line too, and when nobody has said a word yet", () => {
    expect(open([], [gap(1, 4)]).seen()).toEqual(["(4)"]);
    expect(open(["them-9"], [gap(1, 4)]).seen()).toEqual(["(4)", "them-9"]);
  });

  it("shows two of them under one line in their order", () => {
    expect(open(["them-1", "them-20"], [gap(5, 2), gap(12, 9)]).seen()).toEqual(["them-1", "(2)", "(9)", "them-20"]);
  });

  it("is drawn only with the lines around it: a long call does not pile them up", () => {
    const ids = Array.from({ length: 300 }, (_, i) => `them-${i + 1}`);
    const missing = Array.from({ length: 30 }, (_, i) => gap(i * 20 + 3, 1));
    const seen = open(ids, missing).seen();
    expect(seen.filter((one) => one!.startsWith("them"))).toHaveLength(PAGE_LINES);
    // The last 60 lines are the last two minutes: six of them.
    expect(seen.filter((one) => one!.startsWith("("))).toHaveLength(6);
  });

  it("leaves a call without one as it was", () => {
    for (const missing of [undefined, []]) {
      const it = open(["them-1", "them-9"], missing);
      expect(it.container.querySelector(".mdb-missing")).toBeNull();
      expect(it.told()).toEqual([]);
    }
  });

  it("is seen beside the only line until they speak again", () => {
    const it = open(["them-1", "them-2"], undefined, { layout: "focus" });
    it.missing([gap(6, 3)]);
    expect(it.seen()).toEqual(["them-2", "(3)"]);
    it.lines("me-5");
    expect(it.seen(), "our user spoke, and what they said is still missing").toEqual(["me-5", "(3)"]);
    it.wait(60_000);
    expect(it.seen(), "however long that takes").toEqual(["me-5", "(3)"]);
    it.lines("them-6");
    expect(it.seen()).toEqual(["them-6"]);
  });

  it("is seen beside the only line for ten seconds when it is known only after their next words", () => {
    // The core tells of a hole when it is over, and then their next line is there already.
    const it = open(["them-1", "them-2"], [gap(3, 1)], { layout: "focus" });
    it.lines("them-7");
    expect(it.seen(), "an old one").toEqual(["them-7"]);
    it.missing([gap(3, 1), gap(6, 8)]);
    expect(it.seen()).toEqual(["them-7", "(8)"]);
    it.wait(5_000);
    it.lines("me-8", "them-9");
    it.missing([gap(3, 1), gap(6, 8)]);
    expect(it.seen(), "the talk goes on").toEqual(["them-9", "(8)"]);
    it.wait(5_000);
    expect(it.seen()).toEqual(["them-9"]);
    it.missing([gap(3, 1), gap(6, 8), gap(17, 2)]);
    it.wait(9_000);
    it.missing([gap(3, 1), gap(6, 8), gap(17, 2), gap(30, 5)]);
    it.lines("them-20");
    it.wait(9_000);
    expect(it.seen(), "each one has its own ten seconds").toEqual(["them-20", "(5)"]);
    it.wait(1_000);
    expect(it.seen()).toEqual(["them-20"]);
    it.next([gap(1, 5)]);
    expect(it.seen(), "another call").toEqual(["(5)"]);
  });

  it("is not seen beside the only line when the window opens long after it", () => {
    expect(open(["them-1", "them-9"], [gap(3, 8)], { layout: "focus" }).seen()).toEqual(["them-9"]);
  });

  it("is told once to people who listen to the screen, and not again to who opens the window later", () => {
    const it = open(["them-1"], [gap(3, 2)]);
    expect(it.told()).toEqual([]);
    it.missing([gap(3, 2), gap(9, 8)]);
    it.missing([gap(3, 2), gap(9, 8)]);
    expect(it.told()).toEqual(["The computer’s sound was missing for 8 seconds"]);
    it.next([gap(1, 5)]);
    expect(it.told(), "another call: only its own").toEqual(["The computer’s sound was missing for 5 seconds"]);
  });

  it.each<[WindowLang, string, string]>([
    ["en", "The computer’s sound was missing for 1 second", "The computer’s sound was missing for 8 seconds"],
    ["ar", "غاب صوت الكمبيوتر لمدة ثانية واحدة", "غاب صوت الكمبيوتر. عدد الثواني: 8"],
    ["ur", "کمپیوٹر کی آواز 1 سیکنڈ تک غائب رہی", "کمپیوٹر کی آواز 8 سیکنڈ تک غائب رہی"],
  ])("says its length in whole seconds (%s)", (lang, one, eight) => {
    expect([1.0, 1.49, 7.5, 8.2].map((seconds) => missingWords(gap(0, seconds), lang))).toEqual([one, one, eight, eight]);
    expect(missingWords(sample.data.missing[0] as MissingSound, lang), "the contract's own example").toBe(eight);
    const { container } = open(["them-1"], [gap(3, 8)], { uiLang: lang });
    expect(container.querySelector(".mdb-missing")!.getAttribute("dir")).toBe(lang === "en" ? "ltr" : "rtl");
  });

  it.each<[WindowLang, string, string]>([
    ["en", "The computer’s sound may be missing for up to 2 seconds", "The computer’s sound may be missing for up to 7 seconds"],
    ["ar", "ربما غاب صوت الكمبيوتر. أقصى عدد للثواني: 2", "ربما غاب صوت الكمبيوتر. أقصى عدد للثواني: 7"],
    ["ur", "شاید کمپیوٹر کی آواز 2 سیکنڈ تک غائب رہی", "شاید کمپیوٹر کی آواز 7 سیکنڈ تک غائب رہی"],
  ])("says that it may be missing when nobody knows for sure how much, and never too short a length (%s)", (lang, two, seven) => {
    expect([1.0, 1.4, 2.0, 6.1].map((seconds) => missingWords({ ...gap(0, seconds), maybe: true }, lang))).toEqual([two, two, two, seven]);
    expect(missingWords(sample.data.missing[1] as MissingSound, lang), "the contract's own example").toBe(seven);
    const { container } = open(["them-1"], [{ ...gap(3, 6.3), maybe: true }], { uiLang: lang });
    expect(container.querySelector(".mdb-missing")!.textContent).toBe(seven);
  });

  it("gives its place to a longer one that says more about it, on the screen and for people who listen to it", () => {
    const it = open(["them-1", "them-2"]);
    it.missing([gap(9, 2)]);
    it.missing([{ ...gap(6, 12), maybe: true }]);
    expect(it.seen()).toEqual(["them-1", "them-2", "(12)"]);
    expect(it.told()).toEqual(["The computer’s sound was missing for 2 seconds", "The computer’s sound may be missing for up to 12 seconds"]);
  });

  it("has the digits our user picked", () => {
    expect([missingWords(gap(0, 12), "ar", true), missingWords(gap(0, 12), "ur", true), missingWords(gap(0, 12), "en", true)].map((text) => text.match(/[\d٠-٩۰-۹]+/)![0])).toEqual(["١٢", "۱۲", "12"]);
  });
});

describe("the place from which a simpler translator goes on", () => {
  /** A call whose translator is used up at this second, or not. */
  function talk(ids: string[], from?: number, props: Partial<CaptionBoxProps> = {}) {
    const store = createLineStore();
    let seq = 0;
    const send = (type: CallEvent["type"], data: unknown, call: string) => act(() => {
      store.push({ v: 1, seq: ++seq, type, call, at_ms: seq, data } as CallEvent);
      vi.advanceTimersByTime(200);
    });
    const is = (from?: number, missing?: MissingSound[], call = CALL) => send("call.state", { ...callState, missing, ...(from !== undefined && { translator_used_up_ms: from * 1000 }) }, call);
    const says = (...ids: string[]) => ids.forEach((id) => send("line.settled", { line: line(id), changed: false }, CALL));
    is(from);
    says(...ids);
    const { container } = render(<LineStoreProvider value={store}><CaptionBox layout="column" uiLang="en" {...props} /></LineStoreProvider>);
    return {
      container, is, says,
      next: () => { seq = 0; is(undefined, undefined, "c_next"); },
      wait: (ms: number) => act(() => vi.advanceTimersByTime(ms)),
      seen: (within = "") => [...container.querySelectorAll(`${within} :is(.mdw-big, .mdb-missing)`)].map((el) => (el.matches(".mdb-simpler") ? "simpler" : el.matches(".mdb-missing") ? "sound" : el.textContent)),
      told: () => [...container.querySelectorAll("[role=log] p")].map((p) => p.textContent),
    };
  }

  it("stands once between the lines and goes up with them, in the column that has translations", () => {
    const it = talk(["me-1", "them-2"]);
    expect(it.seen()).toEqual(["me-1", "them-2"]);
    it.is(5);
    expect(it.seen()).toEqual(["me-1", "them-2", "simpler"]);
    it.is(5, [gap(4.5, 2)]);
    it.says("me-5", "them-9");
    expect(it.seen(), "beside a place without sound, each where it was").toEqual(["me-1", "them-2", "sound", "simpler", "me-5", "them-9"]);
    const split = talk(["me-1", "them-2", "me-5"], 5, { layout: "split" });
    expect([split.seen("[data-list=me]"), split.seen("[data-list=them]")]).toEqual([["me-1", "me-5"], ["them-2", "simpler"]]);
  });

  it("is said once to people who listen to the screen, and not to who opens the window later", () => {
    const it = talk(["them-1"]);
    it.is(5);
    it.is(5);
    it.is(5, [gap(9, 8)]);
    expect(it.told()).toEqual([word("line.simpler", "en"), "The computer’s sound was missing for 8 seconds"]);
    expect(talk(["them-1"], 5).told()).toEqual([]);
    it.next();
    expect(it.seen(), "the next call has its own translator").toEqual([]);
  });

  it("goes away when the better one is there again, and stands and is said anew where that one ends", () => {
    const sentence = word("line.simpler", "en");
    const it = talk(["them-1", "me-2"]);
    it.is(5);
    it.says("them-4");
    expect(it.seen()).toEqual(["them-1", "me-2", "simpler", "them-4"]);
    it.is();
    // The same log reads out the lines, each where it came.
    expect([it.seen(), it.told()]).toEqual([["them-1", "me-2", "them-4"], [sentence, "them-4"]]);
    it.is(9);
    it.says("them-6");
    expect([it.seen(), it.told()]).toEqual([["them-1", "me-2", "them-4", "simpler", "them-6"], [sentence, "them-4", sentence, "them-6"]]);
    it.is(9);
    expect(it.told(), "once for each place").toEqual([sentence, "them-4", sentence, "them-6"]);
    const alone = talk(["them-1"], undefined, { layout: "focus" });
    alone.is(5);
    expect(alone.seen()).toEqual(["them-1", "simpler"]);
    alone.is();
    expect(alone.seen()).toEqual(["them-1"]);
    alone.is(9);
    expect(alone.seen()).toEqual(["them-1", "simpler"]);
  });

  it("is seen beside the only line for ten seconds, and never in the place of sound that is missing", () => {
    const it = talk(["them-1", "them-7"], undefined, { layout: "focus" });
    it.is(13);
    it.says("them-9");
    expect(it.seen()).toEqual(["them-9", "simpler"]);
    it.wait(10_000);
    expect(it.seen()).toEqual(["them-9"]);
    const both = talk(["them-1"], undefined, { layout: "focus" });
    both.is(5, [gap(3, 2)]);
    expect(both.seen()).toEqual(["them-1", "sound"]);
  });

  it("says nothing of a translator to who reads only what was said, and nothing in a call that has the best one to its end", () => {
    expect(talk(["them-1"], 5, { translation: false }).seen()).toEqual(["them-1"]);
    const it = talk(["them-1", "them-9"]);
    expect([it.seen(), it.told()]).toEqual([["them-1", "them-9"], []]);
  });

  it.each<WindowLang>(["en", "ar", "ur"])("is one sentence without a number, a price or an offer (%s)", (uiLang) => {
    const row = talk(["them-1"], 5, { uiLang }).container.querySelector(".mdb-simpler")!;
    expect([row.textContent, row.getAttribute("dir")]).toEqual([word("line.simpler", uiLang), uiLang === "en" ? "ltr" : "rtl"]);
    expect(row.textContent).not.toMatch(/[\d$%.۔]/);
    expect(row.querySelector("a, button")).toBeNull();
  });
});
