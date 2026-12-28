// A better translation takes the place of the one that a person has read, and a number, a date, a name or a "not" is another one now:
// the line says "Corrected" and what stood there before, and it goes on saying so until that person has put it away.
import { act, fireEvent, render, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { CallEvent, CallState, FinishedLine, LineRecord, Side } from "../store/events";
import { LineStoreProvider } from "../store/hooks";
import { createLineStore } from "../store/lineStore";
import { CALL, callState } from "../store/testCall";
import { word, type WindowLang } from "../words";
import { CaptionBox, type CaptionBoxProps } from "./CaptionBox";

const OLD: Record<WindowLang, string> = { en: "Amir will pay 500 riyals.", ar: "أمير سيدفع 500 ريال.", ur: "عامر 500 ریال دیں گے۔" };
const NEW: Record<WindowLang, string> = { en: "Omar will pay 500 riyals.", ar: "عمر سيدفع 500 ريال.", ur: "عمر 500 ریال دیں گے۔" };
const callIn = (lang: WindowLang): CallState => ({ ...callState, sides: { me: { lang }, them: { lang: lang === "en" ? "ar" : "en", name: "James" } } });

function line(id: string, text: string, more: { rev?: number; was?: string; lang?: WindowLang } = {}): FinishedLine {
  const [side, n] = [id.split("-")[0] as Side, Number(id.split("-")[1])];
  const { rev = 5, was, lang = "en" } = more;
  const said = "نعم، هذا ما قلناه.";
  return { id, side, n, rev, state: "clear", start_ms: n * 2000, end_ms: n * 2000 + 900, lang: "ar", ears: 2, heard: { text: said }, shown: { text: said, from: "ear1" }, translation: { lang, text, state: "settled", ...(was === undefined ? {} : { was }) }, facts: [] };
}

function open(props: Partial<CaptionBoxProps> = {}, before: LineRecord[] = [], state = callIn("en")) {
  const store = createLineStore();
  let seq = 0;
  const send = (type: CallEvent["type"], data: unknown, call = CALL) => store.push({ v: 1, seq: ++seq, type, call, at_ms: seq, data } as CallEvent);
  const paint = (run: () => void) => act(() => { run(); vi.advanceTimersByTime(200); });
  const push = (records: LineRecord[]) => records.forEach((record) => send("line.translation", { line: record }));
  paint(() => { send("call.state", state); push(before); });
  const { container } = render(<LineStoreProvider value={store}><CaptionBox layout="split" uiLang="en" {...props} /></LineStoreProvider>);
  return {
    container, store,
    lines: (...records: LineRecord[]) => paint(() => push(records)),
    gone: (line_id: string) => paint(() => send("line.gone", { line_id, reason: "echo" })),
    nextCall: (...records: LineRecord[]) => paint(() => { seq = 0; send("call.state", state, "call-2"); records.forEach((record) => send("line.translation", { line: record }, "call-2")); }),
    marks: () => [...container.querySelectorAll<HTMLElement>(".mdw-was")],
    texts: () => [...container.querySelectorAll(".mdw-was bdi[lang]")].map((el) => el.textContent),
    press: (n = 0) => act(() => { fireEvent.click(container.querySelectorAll(".mdw-was-seen")[n]); vi.advanceTimersByTime(200); }),
    told: () => [...container.querySelectorAll("[role=log] p")].map((p) => p.textContent),
  };
}

beforeEach(() => void vi.useFakeTimers());
afterEach(() => void vi.useRealTimers());

describe("the mark", () => {
  it.each(["en", "ar", "ur"] as const)("says it in %s, with all of the old words in their own direction", (lang) => {
    const it = open({ uiLang: lang }, [line("them-1", NEW[lang], { was: OLD[lang], lang })], callIn(lang));
    const [mark] = it.marks();
    expect(mark.textContent).toContain(word("line.changed", lang));
    expect(mark.textContent).toContain(word("line.before", lang));
    expect(it.texts()).toEqual([OLD[lang]]);
    expect(mark.querySelector("bdi[lang]")!.getAttribute("dir")).toBe(lang === "en" ? "ltr" : "rtl");
    expect(it.container.querySelector(".mdw-big")!.textContent).toBe(NEW[lang]);
  });

  it("is not the one for a doubt: nothing of it is red, wavy or a question", () => {
    const it = open({}, [line("them-1", NEW.en, { was: OLD.en })]);
    expect(it.container.querySelector(".mdw-note, [data-look=unsure], [data-look=checking], [data-look=ask]")).toBeNull();
  });

  it("is not there when only other words came", () => {
    const it = open({}, [line("them-1", OLD.en)]);
    it.lines(line("them-1", "Amir is going to pay 500 riyals.", { rev: 6 }));
    expect(it.marks()).toEqual([]);
  });

  it("stands under every line that has one, also when the talk went on for a long time", () => {
    const it = open({}, [line("them-1", OLD.en), line("them-2", "Good.")]);
    it.lines(line("them-1", NEW.en, { rev: 6, was: OLD.en }));
    it.lines(...Array.from({ length: 20 }, (_, n) => line(`them-${n + 3}`, `Line ${n + 3}.`)));
    act(() => void vi.advanceTimersByTime(3 * 3_600_000));
    expect(it.texts()).toEqual([OLD.en]);
    expect(it.marks()[0].closest(".mdw-line")!.querySelector(".mdw-big")!.textContent).toBe(NEW.en);
  });

  it("is there on our user's own lines too, in what the others hear", () => {
    const it = open({}, [line("me-1", NEW.en, { was: OLD.en })], callIn("ar"));
    expect(it.texts()).toEqual([OLD.en]);
  });

  it("is not there where nobody sees a translation", () => {
    const it = open({ translation: false }, [line("them-1", NEW.en, { was: OLD.en })]);
    expect(it.marks()).toEqual([]);
  });
});

describe("putting it away", () => {
  it("only a press does it, and the next message of the line does not bring it back", () => {
    const it = open({}, [line("them-1", NEW.en, { was: OLD.en }), line("them-2", NEW.en, { was: "Hassan will pay." })]);
    expect(within(it.marks()[0]).getByRole("button").textContent).toBe("OK");
    it.press(0);
    expect(it.texts()).toEqual(["Hassan will pay."]);
    it.lines(line("them-1", NEW.en, { rev: 7, was: OLD.en }));
    expect(it.texts()).toEqual(["Hassan will pay."]);
  });

  it("another change of the same line is told again", () => {
    const it = open({}, [line("them-1", NEW.en, { was: OLD.en })]);
    it.press();
    it.lines(line("them-1", "Omar will pay 900 riyals.", { rev: 6, was: NEW.en }));
    expect(it.texts()).toEqual([NEW.en]);
  });

  it("the same line of the next call has its own", () => {
    const it = open({}, [line("them-1", NEW.en, { was: OLD.en })]);
    it.press();
    it.nextCall(line("them-1", NEW.en, { was: OLD.en }));
    expect(it.texts()).toEqual([OLD.en]);
  });

  it("goes with a line that was taken back", () => {
    const it = open({}, [line("them-1", NEW.en, { was: OLD.en }), line("them-2", "Good.")]);
    it.gone("them-1");
    expect([it.marks().length, it.store.unseen()]).toEqual([0, []]);
  });
});

describe("where only the last line is seen", () => {
  it("a line that is not seen any more says it below, until it is put away; then the one before it", () => {
    const it = open({ layout: "focus" }, [line("them-1", OLD.en), line("them-2", OLD.en), line("them-3", "Good.")]);
    expect(it.marks()).toEqual([]);
    it.lines(line("them-1", NEW.en, { rev: 6, was: OLD.en }));
    it.lines(line("them-2", NEW.en, { rev: 6, was: "Hassan will pay." }));
    const earlier = () => it.container.querySelector(".mdb-earlier");
    expect([earlier()!.querySelector(".mdw-big")!.textContent, it.texts()]).toEqual([NEW.en, ["Hassan will pay."]]);
    it.press();
    expect(it.texts()).toEqual([OLD.en]);
    it.press();
    expect(earlier()).toBeNull();
    expect(it.container.querySelector(".mdb-last .mdw-big")!.textContent).toBe("Good.");
  });

  it("the last line says it itself, and an earlier one waits until that is put away", () => {
    const it = open({ layout: "focus" }, [line("them-1", NEW.en, { was: "Hassan will pay." }), line("them-2", NEW.en, { was: OLD.en })]);
    expect([it.texts(), it.container.querySelector(".mdb-earlier")]).toEqual([[OLD.en], null]);
    it.press();
    expect([it.texts(), it.container.querySelector(".mdb-earlier") !== null]).toEqual([["Hassan will pay."], true]);
  });
});

describe("where only the last line is seen, and only what people read", () => {
  const props = { layout: "focus", original: false } as const;
  const earlier = (it: ReturnType<typeof open>) => it.container.querySelector(".mdb-earlier .mdw-big")?.textContent;

  it("our user's own line, which shows no translation there, keeps no change of another line away", () => {
    const it = open(props, [line("them-1", OLD.en), line("me-2", OLD.en)]);
    it.lines(line("them-1", NEW.en, { rev: 6, was: OLD.en }));
    expect([earlier(it), it.texts()]).toEqual([NEW.en, [OLD.en]]);
    // The newest change, and nobody sees it.
    it.lines(line("me-2", NEW.en, { rev: 6, was: "Hassan will pay." }));
    expect([earlier(it), it.texts()]).toEqual([NEW.en, [OLD.en]]);
    // Also when it is not the last line any more.
    it.lines(line("them-3", "Good."));
    expect([earlier(it), it.texts()]).toEqual([NEW.en, [OLD.en]]);
    it.press();
    expect([earlier(it), it.texts()]).toEqual([undefined, []]);
  });

  it("with both rows our own line says it itself, and then the other one has its turn", () => {
    const it = open({ layout: "focus" }, [line("them-1", OLD.en), line("me-2", OLD.en)]);
    it.lines(line("them-1", NEW.en, { rev: 6, was: OLD.en }), line("me-2", NEW.en, { rev: 6, was: "Hassan will pay." }));
    expect([earlier(it), it.texts()]).toEqual([undefined, ["Hassan will pay."]]);
    it.press();
    expect([earlier(it), it.texts()]).toEqual([NEW.en, [OLD.en]]);
  });
});

describe("people who listen to the screen", () => {
  it("hear the new sentence once more, and only once", () => {
    const it = open({}, [line("them-0", "Hello.")]);
    it.lines(line("them-1", OLD.en));
    it.lines(line("them-1", NEW.en, { rev: 6, was: OLD.en }));
    it.lines(line("them-1", NEW.en, { rev: 7, was: OLD.en }));
    it.press();
    expect(it.told()).toEqual([OLD.en, `Correction, James: ${NEW.en}`]);
  });

  it("hear nothing twice when only other words came, or when the words they read were said and not translated", () => {
    const it = open({}, [line("them-0", "Hello.")]);
    it.lines(line("them-1", OLD.en), line("me-2", OLD.en));
    const before = it.told();
    expect(before).toHaveLength(2);
    it.lines(line("them-1", "Amir is going to pay 500 riyals.", { rev: 6 }), line("me-2", NEW.en, { rev: 6, was: OLD.en }));
    expect(it.told()).toEqual(before);
  });

  it("do not hear an old correction when the window opens late", () => {
    expect(open({}, [line("them-1", NEW.en, { was: OLD.en })]).told()).toEqual([]);
  });
});
