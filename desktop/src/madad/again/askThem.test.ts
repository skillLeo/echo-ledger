import { describe, expect, it } from "vitest";
import shared from "../../../../tokens/words/ask_again.json";
import type { CallState, FinishedLine, LineRecord } from "../store/events";
import type { StoredLine } from "../store/lineStore";
import { paintLine } from "../store/paintLine";
import { callState } from "../store/testCall";
import { askThem } from "./askThem";

const live = { ...callState, state: "live", checks: "on" } as CallState;
const TEXT = "I can pay this first.";
const lineOf = ({ lang, kind, state, readings }: Pick<(typeof shared.cases)[number], "lang" | "kind" | "state" | "readings">, change: Partial<FinishedLine> = {}) => ({
  record: {
    id: "them-1", side: "them", n: 1, rev: 1, start_ms: 0, end_ms: 900, lang, ears: 2, state, heard: { text: TEXT }, shown: { text: TEXT, from: "ear1" },
    facts: [{ id: "f", kind, value: readings.find(({ value }) => value !== null)?.value, state, ears: 1, tries: 3, in_heard: [10, 14], in_shown: [10, 14], sound: [0, 1], readings }], ...change,
  } as unknown as LineRecord,
}) as StoredLine;
const pair = shared.cases[0];
const word = shared.cases.find(({ name }) => name === "an unclear word")!;

describe("the sentence that asks the other side again", () => {
  it("is right in every case of the shared table", () => {
    expect(shared.cases.length).toBeGreaterThan(20);
    for (const one of shared.cases) expect(askThem(lineOf(one), live, one.newest, "en")?.text ?? null, one.name).toBe(one.says);
  });

  it("asks for what the note beside it asks, when a line has more than one thing that is unclear", () => {
    expect(shared.lines_with_more.length).toBeGreaterThan(5);
    for (const { name, lang, newest, facts, says } of shared.lines_with_more) {
      const made = facts.map(({ question, ...fact }: { question?: string } & (typeof facts)[number], n) => ({ ...fact, id: `f${n}`, value: fact.readings[0].value, ears: 1, tries: 3, in_heard: [n, n + 1], in_shown: [n, n + 1], sound: [0, 1], ...(question && { question: { lang, text: question } }) }));
      const line = lineOf(pair, { state: "ask", facts: made } as never);
      expect(askThem(line, live, newest, "en")?.text ?? null, name).toBe(says);
      const note = paintLine(line, { uiLang: "en", call: live, old: !newest })?.note;
      expect(note?.kind === "ask" ? note.question : undefined, `${name}: the note`).toBe(newest ? facts.find(({ state }) => state === "ask")?.question : undefined);
    }
  });

  it("says its meaning in our user's language, with the same words, and none when it is their language too", () => {
    expect(askThem(lineOf(pair), live, true, "ur")).toMatchObject({ lang: "en", meaning: { lang: "ur", text: "معذرت، آپ نے 15% کہا یا 50%؟" } });
    expect(askThem(lineOf(word), live, true, "ar")?.meaning).toEqual({ lang: "ar", text: shared.sentences.last.ar });
    expect(askThem(lineOf(pair), live, true, "en")?.meaning).toBeUndefined();
  });

  it("is only for what the other side said, while the call goes on", () => {
    expect(askThem(lineOf(pair, { side: "me" }), live, true, "en")).toBeUndefined();
    expect(askThem(lineOf(pair, { side: "both" } as never), live, true, "en"), "one microphone for everybody").toBeUndefined();
    expect(askThem(lineOf(pair), { ...live, state: "after" }, true, "en")).toBeUndefined();
    expect(askThem(lineOf(pair), { ...live, state: "ended" }, true, "en")).toBeUndefined();
    expect(askThem(lineOf(pair), undefined, true, "en")).toBeUndefined();
    expect(askThem(lineOf(pair), { ...live, state: "paused" }, true, "en"), "in a pause they still talk").toBeDefined();
  });

  it("is not there for a line that was taken back or still moves, and not for a value that is painted as settled", () => {
    expect(askThem({ ...lineOf(pair), gone: true }, live, true, "en")).toBeUndefined();
    expect(askThem(lineOf(pair, { state: "moving" } as never), live, true, "en")).toBeUndefined();
    const price = shared.cases.find(({ state }) => state === "not_checked")!;
    expect(askThem(lineOf(price), { ...live, checks: "off" }, true, "en"), "nobody checks: it is white").toBeUndefined();
    expect(askThem(lineOf(price, { cut: true }), { ...live, checks: "off" }, true, "en"), "half a sentence").toBeDefined();
  });

  it("asks for a half sentence without a single value in it", () => {
    expect(askThem(lineOf(word, { facts: [], cut: true, state: "not_checked" }), live, true, "en")?.text).toBe(shared.sentences.last.en);
    expect(askThem(lineOf(word, { facts: [], state: "clear" }), live, true, "en")).toBeUndefined();
  });

  it("knows the language of the side when the line does not say its own", () => {
    const line = lineOf(word, { lang: undefined, side_lang: undefined } as never);
    expect(askThem(line, { ...live, sides: { ...live.sides, them: { ...live.sides.them, lang: "ar" } } }, true, "en")?.lang).toBe("ar");
  });

  it("never tells the other side that somebody listens, checks or is not sure", () => {
    const all = Object.values(shared.sentences).flatMap(({ en, ar, ur }) => [en, ar, ur]).join(" ");
    expect(all).not.toMatch(/sure|unclear|check|heard|record|madad|assistant|EchoLedger|متأكد|سمع|تسجيل|یقین|ریکارڈ|سنا/i);
  });
});
