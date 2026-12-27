import { act, render } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { CaptionLine, type PaintedLine, type Row } from "../CaptionLine";
import * as example from "./contractExamples";
import type { CallEvent, Fact, FactState, FinishedLine, MovingLine, TextRange, Translation } from "./events";
import { LineStoreProvider, useCall, useLine, useLineIds } from "./hooks";
import { createLineStore, type Moment, type StoredLine } from "./lineStore";
import { bigWords, paintLine } from "./paintLine";
import { callState, fastCall } from "./testCall";

type Percent = Extract<Fact, { kind: "percent" }>;

const EN = "The rent is 9,000 dirhams.";
const AR = "الإيجار 9,000 درهم.";
const range = (text: string, part: string): TextRange => [text.indexOf(part), text.indexOf(part) + part.length];
const fact = (state: FactState, more: Partial<Percent> = {}): Fact => ({
  id: "them-1/f1", kind: "percent", value: 9000, state, ears: 1, tries: 0, in_heard: [0, 1], in_shown: range(EN, "9,000"), in_translation: range(AR, "9,000"), sound: [0, 1], readings: [], ...more,
});
const settled = (text: string, more: Partial<Translation> = {}): Translation => ({ lang: "ar", text, state: "settled", ...more });
/** Their line in English with an Arabic translation, unless it is said otherwise. */
const theirs = (record: Partial<FinishedLine> = {}, beside: Omit<StoredLine, "record"> = {}): StoredLine => ({
  record: { id: "them-1", side: "them", n: 1, rev: 1, state: "clear", start_ms: 0, end_ms: 1, lang: "en", ears: 2, heard: { text: EN }, shown: { text: EN, from: "ear1" }, translation: settled(AR), facts: [], ...record },
  ...beside,
});
const priced = (state: FactState, more: Partial<Percent> = {}, beside: Omit<StoredLine, "record"> = {}, record: Partial<FinishedLine> = {}) => theirs({ state, facts: [fact(state, more)], ...record }, beside);
const ar = { uiLang: "ar" } as const;

const textOf = (row?: Row) => row?.segments.map((s) => s.text).join("");
/** The pieces of a row with what each wears, without the plain ones. */
const worn = (row?: Row) => row?.segments.filter((s) => s.look || s.mark || s.corrected || s.soft).map(({ text, ...wears }) => [text, wears]);

describe("the contract's own examples as they are painted", () => {
  it("section 4: the line while the person still speaks is grey after `stable`, in both rows", () => {
    const painted = paintLine({ record: example.movingLine }, { uiLang: "en" });
    expect(painted).toEqual({
      side: "them", uiLang: "en",
      small: { lang: "ar", segments: [{ text: "إذن " }, { text: "سبعة آلاف", look: "moving" }] },
      big: { lang: "en", segments: [{ text: "So it's " }, { text: "seven", look: "moving" }] },
    });
  });

  it("section 4: the finished line is white, and its fact a piece of its own in both rows", () => {
    const { small, big, note } = paintLine({ record: example.finishedLine }, { uiLang: "en" });
    expect(small?.segments).toEqual([{ text: "إذن " }, { text: "تسعة آلاف ريال", look: "clear" }, { text: " لكل شيء" }]);
    expect(big.segments).toEqual([{ text: "So it's " }, { text: "nine thousand riyals", look: "clear" }, { text: " for everything" }]);
    expect(note).toBeUndefined();
  });

  it("section 4.3: a lost 'not' is red on the word it would change; when it was never said, nothing is painted", () => {
    const text = "we can do it by Friday";
    const line = (lostNot: Fact): StoredLine => ({ record: { ...theirs().record, id: "them-7", facts: [lostNot], shown: { text, from: "ear1" }, translation: undefined } as FinishedLine });
    const red = paintLine(line(example.lostNot), ar);
    expect([worn(red.big), red.note]).toEqual([[["can", { look: "checking" }]], { kind: "listening" }]);
    const clear = paintLine({ ...line({ ...example.lostNot, state: "clear", value: null } as Fact), moments: [{ kind: "cleared", fact_id: "them-7/f1", changed: true }, { kind: "corrected", fact_id: "them-7/f1" }] }, ar);
    expect([clear.big.segments, clear.note]).toEqual([[{ text }], undefined]);
  });
});

describe("the rows the user wants", () => {
  it("only the translation: theirs has no small row, yours neither", () => {
    const painted = paintLine(theirs(), { ...ar, rows: "yours" });
    expect([painted.small, textOf(painted.big)]).toEqual([undefined, AR]);
  });

  it("only the original: the words that were said are big on both sides", () => {
    const painted = paintLine(theirs(), { ...ar, rows: "spoken" });
    expect([painted.small, textOf(painted.big)]).toEqual([undefined, EN]);
    const yours = paintLine(theirs({ side: "me" }), { ...ar, rows: "spoken", hearsName: "James" });
    expect([yours.small, textOf(yours.big), yours.hearsName]).toEqual([undefined, EN, undefined]);
  });

  it("an older line in the reader's own language keeps no empty row, the newest one does", () => {
    const own = theirs({ translation: settled("") });
    expect(paintLine(own, ar).small).toEqual({ lang: "ar", segments: [] });
    expect(paintLine(own, { ...ar, old: true }).small).toBeUndefined();
  });
});

describe("the two rows", () => {
  it("theirs: their words small, the translation big; what one microphone heard from everybody is painted the same", () => {
    for (const side of ["them", "both"] as const) {
      const painted = paintLine(theirs({ side }), ar);
      expect([painted.side, textOf(painted.small), textOf(painted.big)]).toEqual(["them", EN, AR]);
    }
  });

  it("yours: your words big, what they hear small, with their name on the newest line", () => {
    const mine = theirs({ side: "me", lang: "ar", shown: { text: AR, from: "ear1" }, translation: { lang: "en", text: EN, state: "settled" } });
    const painted = paintLine(mine, { ...ar, hearsName: "James" });
    expect([painted.side, textOf(painted.big), textOf(painted.small), painted.hearsName]).toEqual(["me", AR, EN, "James"]);
    expect(paintLine(mine, { ...ar, hearsName: "James", old: true }).hearsName).toBeUndefined();
    expect(paintLine(theirs(), { ...ar, hearsName: "James" }).hearsName).toBeUndefined();
  });

  it("one row without a translation", () => {
    const painted = paintLine(theirs({ translation: undefined }), ar);
    expect([painted.small, textOf(painted.big)]).toEqual([undefined, EN]);
  });

  it("the row of a translation that has no words yet is there, empty", () => {
    const { small, big } = paintLine(theirs({ translation: { lang: "ar", text: "", state: "moving", stable: 0 } }), ar);
    expect([textOf(small), big]).toEqual([EN, { lang: "ar", segments: [] }]);
  });

  it("a line in the reader's own language: the spoken words are big, and the second row keeps its place", () => {
    const view = { ...ar, hearsName: "James" };
    const them = paintLine(theirs({ lang: "ar", shown: { text: AR, from: "ear1" }, translation: settled("") }), view);
    expect([textOf(them.big), them.small]).toEqual([AR, { lang: "ar", segments: [] }]);
    const me = paintLine(theirs({ side: "me", translation: { lang: "en", text: "", state: "settled" } }), view);
    expect([textOf(me.big), me.small, me.hearsName]).toEqual([EN, { lang: "en", segments: [] }, undefined]);
  });

  it("a line that does not say its language is in the language of its side", () => {
    const call = { ...callState, sides: { me: { lang: "ar" }, them: { lang: "ur" } } };
    const langOf = (side: "me" | "both") => paintLine(theirs({ side, lang: undefined, translation: undefined }), { ...ar, call }).big.lang;
    expect([langOf("me"), langOf("both")]).toEqual(["ar", "ur"]);
  });

  it("a line from before a change of language stays in the one its side spoke then", () => {
    const call = { ...callState, sides: { me: { lang: "ar" }, them: { lang: "ur" } } };
    const line = theirs({ lang: undefined, side_lang: "en", translation: undefined });
    expect(paintLine(line, { ...ar, call }).big.lang).toBe("en");
    expect(bigWords(line.record, { call }).lang).toBe("en");
    expect(paintLine(theirs({ lang: "ar", side_lang: undefined, translation: undefined }), { ...ar, call }).big.lang).toBe("ar");
  });

  it("counts places in UTF-16: a sign outside the first plane before an Arabic word is two units", () => {
    const text = "👍🏽 السعر سبعة آلاف ريال";
    const from = text.indexOf("سبعة");
    expect(from).toBe(11); // 8 when characters are counted
    const { big } = paintLine(theirs({ shown: { text, from: "ear1" }, translation: undefined, facts: [fact("checking", { in_shown: [from, from + 9] })] }), ar);
    expect(big.segments).toEqual([{ text: "👍🏽 السعر " }, { text: "سبعة آلاف", look: "checking" }, { text: " ريال" }]);
  });

  it("a line taken back is painted invisible, and an old one as old", () => {
    expect(paintLine(theirs({}, { gone: true }), ar).gone).toBe(true);
    expect(paintLine(theirs(), { ...ar, old: true }).old).toBe(true);
  });

  it("an older line keeps a number and its words in one row; in the newest line no number moves because its unit came", () => {
    const said = "Pay 5,000 riyals now, 50% of it before 5:10 PM on Thursday, January 14.";
    const meant = "ادفع 5,000 ريال الآن قبل 5:10 م يوم الخميس 14 يناير.";
    const facts = [["5,000 riyals", "5,000 ريال"], ["50%", "الآن"], ["5:10 PM", "5:10 م"], ["Thursday, January 14", "الخميس 14 يناير"]].map(([shown, translated], k) =>
      fact("clear", { id: `them-1/f${k}`, in_shown: range(said, shown), in_translation: range(meant, translated) }));
    const line = theirs({ shown: { text: said, from: "ear1" }, translation: settled(meant), facts });
    const older = paintLine(line, { ...ar, old: true });
    expect(textOf(older.small)).toBe("Pay 5,000\u00A0riyals now, 50% of it before 5:10\u00A0PM on Thursday, January\u00A014.");
    expect(textOf(older.big)).toBe("ادفع 5,000\u00A0ريال الآن قبل 5:10\u00A0م يوم الخميس\u00A014\u00A0يناير.");
    expect(worn(older.big)?.map(([text]) => text)).toEqual(["5,000\u00A0ريال", "الآن", "5:10\u00A0م", "الخميس\u00A014\u00A0يناير"]);
    const newest = paintLine(line, ar);
    expect([textOf(newest.small), textOf(newest.big)]).toEqual([said, meant]);
  });
});

describe("how the words look", () => {
  it("a fact of a moving line is grey also before `stable`", () => {
    const record: MovingLine = {
      id: "them-1", side: "them", n: 1, rev: 3, state: "moving", start_ms: 0, lang: "en", ears: 1, shown: { text: EN, from: "ear1", stable: 17 },
      translation: { lang: "ar", text: AR, state: "moving", stable: 13 }, facts: [{ id: "them-1/f1", kind: "amount", state: "held", in_shown: range(EN, "9,000"), in_translation: range(AR, "9,000") }],
    };
    const { small, big } = paintLine({ record }, ar);
    expect(small?.segments).toEqual([{ text: "The rent is " }, { text: "9,000", look: "held" }, { text: " " }, { text: "dirhams.", look: "moving" }]);
    expect(big.segments).toEqual([{ text: "الإيجار " }, { text: "9,000", look: "held" }, { text: " " }, { text: "درهم.", look: "moving" }]);
    expect(worn(paintLine({ record: { ...record, facts: [], shown: { text: EN, from: "ear1" } } }, ar).small)).toEqual([[EN, { look: "moving" }]]);
  });

  // In Inter ". " and ", " are narrower in one piece than in two: cut there, the word behind them would move by a pixel.
  it("the grey begins with a word, never with the space before it, wherever `stable` ends", () => {
    const piecesAt = (stable: number, text = "Okay. Let us talk") => {
      const { segments } = paintLine({ record: { id: "me-1", side: "me", n: 1, rev: 1, state: "moving", start_ms: 0, lang: "en", ears: 1, shown: { text, from: "ear1", stable }, facts: [] } }, ar).big;
      return segments.map((segment) => (segment.look === "moving" ? [segment.text] : segment.text));
    };
    expect([5, 6, 4, 0].map((stable) => piecesAt(stable))).toEqual([["Okay. ", ["Let us talk"]], ["Okay. ", ["Let us talk"]], ["Okay", [". Let us talk"]], [["Okay. Let us talk"]]]);
    // Nothing is behind it yet, and a text that got shorter than `stable` says.
    expect([piecesAt(5, "Okay. "), piecesAt(5, "Okay."), piecesAt(9, "Okay.")]).toEqual([["Okay. "], ["Okay."], ["Okay."]]);
  });

  it("of a finished line only the facts wear their state, in both rows; an unknown state looks held", () => {
    for (const state of ["held", "clear", "checking", "ask", "unsure", "not_checked"] as const) {
      const { small, big } = paintLine(priced(state), ar);
      expect([small?.segments, worn(big)]).toEqual([[{ text: "The rent is " }, { text: "9,000", look: state }, { text: " dirhams." }], [["9,000", { look: state }]]]);
    }
    expect(worn(paintLine(priced("thinking" as FactState), ar).big)).toEqual([["9,000", { look: "held" }]]);
  });

  it("a fact that no engine could read yet wears its state like the others", () => {
    expect(worn(paintLine(priced("unsure", { value: undefined }), ar).big)).toEqual([["9,000", { look: "unsure" }]]);
  });

  it("'Not checked' is grey with a note, but white and without one while checks are paused or off", () => {
    const seen = (checks: "on" | "paused" | "off") => {
      const { big, note } = paintLine(priced("not_checked"), { ...ar, call: { ...callState, checks } });
      return [worn(big)?.[0][1], note];
    };
    expect(seen("on")).toEqual([{ look: "not_checked" }, { kind: "notChecked" }]);
    for (const checks of ["paused", "off"] as const) expect(seen(checks)).toEqual([{ look: "clear" }, undefined]);
  });

  it("half a sentence says that it is not checked also while nobody checks", () => {
    const { record, ...rest } = priced("not_checked");
    for (const checks of ["on", "paused", "off"] as const) {
      const { big, note } = paintLine({ ...rest, record: { ...record, cut: true } as FinishedLine }, { ...ar, call: { ...callState, checks } });
      expect([worn(big)?.[0][1], note], checks).toEqual([{ look: "not_checked" }, { kind: "notChecked" }]);
      // "The price works for us" has no value to be grey, and may have gone on all the same.
      const bare = { ...record, facts: [], cut: true } as FinishedLine;
      expect(paintLine({ ...rest, record: bare }, { ...ar, call: { ...callState, checks } }).note, checks).toEqual({ kind: "notChecked" });
    }
  });

  it("a mark and the soft background of a corrected word stand in both rows", () => {
    const { small, big } = paintLine(priced("clear", {}, { marks: { "them-1/f1": "diff" }, moments: [{ kind: "corrected", fact_id: "them-1/f1" }] }), ar);
    for (const row of [small, big]) expect(worn(row)).toEqual([["9,000", { look: "clear", mark: "diff", corrected: true }]]);
  });

  it("a red fact wears no mark, and a corrected one that is red again no background", () => {
    const { big } = paintLine(priced("checking", {}, { marks: { "them-1/f1": "diff" }, moments: [{ kind: "corrected", fact_id: "them-1/f1" }] }), ar);
    expect(worn(big)).toEqual([["9,000", { look: "checking" }]]);
  });

  it("the old value in a translation that is made again is grey, without the marks of the new one", () => {
    const again = priced("clear", {}, { marks: { "them-1/f1": "diff" }, moments: [{ kind: "corrected", fact_id: "them-1/f1" }] }, { translation: { lang: "ar", text: AR, state: "moving", stable: 8 } });
    const { small, big } = paintLine(again, ar);
    expect(worn(small)).toEqual([["9,000", { look: "clear", mark: "diff", corrected: true }]]);
    expect(big.segments).toEqual([{ text: "الإيجار " }, { text: "9,000 درهم.", look: "moving" }]);
    // A doubt stays red there.
    expect(worn(paintLine(theirs({ facts: [fact("checking")], translation: { lang: "ar", text: AR, state: "moving", stable: 0 } }), ar).big)?.[1]).toEqual(["9,000", { look: "checking" }]);
  });

  it("better words are soft in the spoken row, and a fact among them as one piece", () => {
    const { small, big } = paintLine(priced("clear", {}, { moments: [{ kind: "soft", at: [[4, 8], [12, 25]] }] }), ar);
    expect(small?.segments).toEqual([{ text: "The " }, { text: "rent", soft: true }, { text: " is " }, { text: "9,000", look: "clear", soft: true }, { text: " dirhams", soft: true }, { text: "." }]);
    expect(worn(big)).toEqual([["9,000", { look: "clear" }]]);
  });

  it("where places meet, a doubt is seen first and no letter is lost; places past the end stop there", () => {
    const facts = [fact("clear", { in_shown: [12, 17] }), fact("checking", { id: "b", in_shown: [4, 14] }), fact("held", { id: "c", in_shown: [18, 900] }), fact("clear", { id: "d", in_shown: [900, 901] })];
    const { small } = paintLine(theirs({ facts }), ar);
    expect(small?.segments).toEqual([{ text: "The " }, { text: "rent is 9,", look: "checking" }, { text: "000", look: "clear" }, { text: " " }, { text: "dirhams.", look: "held" }]);
  });

  it("a wrong translation is red and wavy at its place, over the whole text too", () => {
    const at = range(AR, "9,000");
    expect(worn(paintLine(priced("clear", {}, {}, { translation: settled(AR, { doubt: [{ at, fact_id: "them-1/f1" }] }) }), ar).big)).toEqual([["9,000", { look: "unsure" }]]);
    const whole = paintLine(priced("clear", {}, {}, { translation: settled(AR, { doubt: [{ at: [0, AR.length] }] }) }), ar);
    expect([whole.big.segments, worn(whole.small)]).toEqual([[{ text: AR, look: "unsure" }], [["9,000", { look: "clear" }]]]);
  });
});

describe("the small note", () => {
  const noteOf = (line: StoredLine, view = {}) => paintLine(line, { ...ar, ...view }).note;
  const cleared = (changed: boolean): { moments: Moment[] } => ({ moments: [{ kind: "cleared", fact_id: "them-1/f1", changed }] });
  const doubt = { translation: settled(AR, { doubt: [{ at: [8, 13], fact_id: "them-1/f1" }] }) };

  it("an open question at the end of a sentence has one mark, in both rows, and every place stays where it is", () => {
    const [en, ar] = ["Let us meet at 4:15 or 4:50?. Bye.", "لنلتقِ الساعة 4:15 أو 4:50؟."];
    const open = (state: FactState) => priced(state, { in_shown: range(en, "4:15 or 4:50?"), in_translation: range(ar, "4:15 أو 4:50؟") }, {}, { shown: { text: en, from: "ear1" }, translation: settled(ar) });
    const painted = paintLine(open("ask"), { uiLang: "en" });
    expect(painted.small?.segments).toEqual([{ text: "Let us meet at " }, { text: "4:15 or 4:50?", look: "ask" }, { text: ".", unseen: true }, { text: " Bye." }]);
    expect([painted.small, painted.big].map(textOf).sort()).toEqual([en, ar].sort());
    const { container } = render(<CaptionLine line={painted} />);
    expect([...container.querySelectorAll("[hidden]")].map((one) => one.textContent)).toEqual([".", "."]);
    // A sentence that ends without a doubt keeps its full stop.
    expect(render(<CaptionLine line={paintLine(priced("clear"), { uiLang: "en" })} />).container.querySelector("[hidden]")).toBeNull();
  });

  it("asks in the reader's language when the question has it, else as it is said", () => {
    const question = { lang: "en", text: "Seven or nine?", meaning: { lang: "ar", text: "سبعة أو تسعة؟" } };
    expect(noteOf(priced("ask", { question }))).toEqual({ kind: "ask", question: "سبعة أو تسعة؟" });
    expect(noteOf(priced("ask", { question }), { uiLang: "ur" })).toEqual({ kind: "ask", question: "Seven or nine?" });
  });

  it("is the first of: ask, listening, a wrong translation, not checked, clear", () => {
    const question = { lang: "ar", text: "سبعة أو تسعة؟" };
    const facts = [fact("ask", { id: "a", question }), fact("checking", { id: "b" }), fact("not_checked", { id: "c" }), fact("clear")];
    const kinds = [0, 1, 2, 3].map((from) => noteOf(theirs({ facts: facts.slice(from), ...(from < 3 ? doubt : {}) }, cleared(false)))?.kind);
    expect(kinds).toEqual(["ask", "listening", "translation", "clear"]);
    expect(noteOf(theirs({ facts: facts.slice(2) }, cleared(false)))?.kind).toBe("notChecked");
  });

  it("stands only under the newest line", () => {
    for (const state of ["ask", "checking", "not_checked", "unsure"] as const) expect(noteOf(priced(state), { old: true, pointed: true })).toBeUndefined();
    expect(noteOf(priced("clear", {}, cleared(false)), { old: true })).toBeUndefined();
  });

  it("says 'Not heard clearly' only when pointed at", () => {
    expect(noteOf(priced("unsure"))).toBeUndefined();
    expect(noteOf(priced("unsure"), { pointed: true })).toEqual({ kind: "notHeard" });
  });

  it("puts the original beside a wrong translation: the words of the fact, or the whole line when it is short", () => {
    expect(noteOf(priced("clear", {}, {}, doubt))).toEqual({ kind: "translation", value: "9,000" });
    const nobodySaidIt = { translation: settled(AR, { doubt: [{ at: [0, AR.length] as TextRange }] }) };
    expect(noteOf(theirs(nobodySaidIt))).toEqual({ kind: "translation", value: EN });
    // A long line has no single value to name: only that the translation may be wrong.
    expect(noteOf(theirs({ ...nobodySaidIt, shown: { text: `${EN} ${EN}`, from: "ear1" } }))).toEqual({ kind: "translation", value: undefined });
    // Who sees no translation is not warned about it.
    expect(noteOf(theirs(nobodySaidIt), { rows: "spoken" })).toBeUndefined();
  });

  it("'Clear. Now 9,000' says the new words of the big row, and only once they stand there", () => {
    expect(noteOf(priced("clear", {}, cleared(false)))).toEqual({ kind: "clear" });
    expect(noteOf(priced("clear", { in_shown: [0, 3] }, cleared(true)))).toEqual({ kind: "clear", value: "9,000" });
    expect(noteOf(priced("clear", { in_translation: [0, 7] }, cleared(true), { side: "me" }))).toEqual({ kind: "clear", value: "9,000" });
    expect(noteOf(priced("clear", { in_translation: undefined }, cleared(true), { translation: undefined }))).toEqual({ kind: "clear", value: "9,000" });
    expect(noteOf(priced("clear", {}, cleared(true), { translation: { lang: "ar", text: AR, state: "moving", stable: 8 } }))).toBeUndefined();
    expect(noteOf(priced("clear", { missing: ["translation"] }, cleared(true)))).toBeUndefined();
    expect(noteOf(priced("clear", { in_translation: undefined }, cleared(true)))).toBeUndefined();
  });
});

describe("the same object", () => {
  it("comes back until the line, or what this line shows of the view, changes", () => {
    const stored = priced("held");
    const first = paintLine(stored, { ...ar, call: callState });
    // Another state of the call, another name and a pointer say nothing about this line.
    expect(paintLine(stored, { ...ar, call: { ...callState, state: "paused", checks: "paused" }, old: false, hearsName: "James", pointed: true })).toBe(first);
    expect(paintLine(stored, { ...ar, old: true })).not.toBe(first);
    expect(paintLine({ ...stored }, ar)).not.toBe(first);
    const open = priced("not_checked");
    expect(paintLine(open, { ...ar, call: { ...callState, checks: "off" } })).not.toBe(paintLine(open, { ...ar, call: callState }));
  });
});

describe("the store in React", () => {
  beforeEach(() => void vi.useFakeTimers());
  afterEach(() => void vi.useRealTimers());

  /** The hooks and the real painter, counting what is drawn. */
  function open(events: CallEvent[]) {
    const store = createLineStore();
    const drawn: Record<string, number> = {};
    const painted = new Map<string, PaintedLine>();
    function Line({ id }: { id: string }) {
      const stored = useLine(id);
      const { state } = useCall();
      drawn[id] = (drawn[id] ?? 0) + 1;
      if (!stored) return null;
      painted.set(id, paintLine(stored, { uiLang: "en", call: state }));
      return <CaptionLine line={painted.get(id)!} />;
    }
    function List() {
      const ids = useLineIds();
      drawn.list = (drawn.list ?? 0) + 1;
      return ids.map((id) => <Line key={id} id={id} />);
    }
    const push = (more: CallEvent[]) => act(() => {
      more.forEach(store.push);
      vi.advanceTimersByTime(300);
    });
    push(events);
    const view = render(<LineStoreProvider value={store}><List /></LineStoreProvider>);
    return { store, drawn, painted, push, view };
  }

  it("draws one line again for each new word, and neither the others nor the list", () => {
    const events = fastCall({ minutes: 1 });
    const now = events.findIndex((e) => e.type === "line.words" && e.data.line.id === "me-5" && e.data.line.rev === 5) + 1;
    const { drawn, push } = open(events.slice(0, now));
    const before = { ...drawn };
    expect(before.list).toBe(1);
    const last = events[now - 1] as Extract<CallEvent, { type: "line.words" }>;
    const { line } = last.data;
    for (let i = 1; i <= 20; i++) push([{ ...last, seq: last.seq + i, data: { line: { ...line, rev: line.rev + i, shown: { ...line.shown, text: `${line.shown.text} word${i}` } } } }]);
    expect(Object.fromEntries(Object.keys(drawn).map((id) => [id, drawn[id] - before[id]]).filter(([, more]) => more))).toEqual({ "me-5": 20 });
  });

  it("paints every line of a whole call with exactly the text of its record", () => {
    const { store, painted, view } = open(fastCall({ minutes: 2, facts: true }));
    const ids = store.lists.all.ids();
    // 119 lines were spoken and 3 of them taken back.
    expect(ids).toHaveLength(116);
    for (const id of ids) {
      const { side, big, small } = painted.get(id)!;
      const { shown, translation } = store.line(id)!.record;
      expect([textOf(side === "me" ? big : small), textOf(side === "me" ? small : big)]).toEqual([shown.text, translation?.text]);
    }
    expect(view.container.querySelectorAll(".mdw-line")).toHaveLength(116);
  });

  it("takes a line away that is no longer part of the call", () => {
    const { push, view } = open(fastCall({ minutes: 1 }).slice(0, 5));
    expect(view.container.querySelectorAll(".mdw-line")).toHaveLength(1);
    push([{ v: 1, seq: 1, type: "call.state", call: "call-2", at_ms: 0, data: callState }]);
    expect(view.container.querySelectorAll(".mdw-line")).toHaveLength(0);
  });
});
