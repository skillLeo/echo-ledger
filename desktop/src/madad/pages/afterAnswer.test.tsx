import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { onDay } from "../../test/day";
import { After } from "./After";
import { afterFrom, type AfterAnswer } from "./afterAnswer";

const all = (en: string, ar: string, ur: string) => ({ en, ar, ur });
const said = (quote: string, start_ms: number) => ({ kind: "call", recording_id: "r_1", start_ms, end_ms: start_ms + 3_000, said_by: "them", quote, quote_lang: "en", at: "2026-12-25T10:14:32+03:00", playable: true }) as const;
const contract = { names: all("Contract", "العقد", "معاہدہ") };
const website = { names: all("Website", "الموقع", "ویب سائٹ") };
const app = { names: all("Mobile app", "التطبيق", "موبائل ایپ") };
const sar = (value: number) => ({ kind: "amount", value, unit: "SAR" }) as const;
/** The example of docs/MADAD_API.md, MM-04a. */
const answer: AfterAnswer = {
  kept: true, state: "ready", file: { id: "01", name: "James · Harbor Foods", kind: "client" },
  steps: [{ what: "promise", id: "s1", topic: contract, by: "me", due: "2026-12-28", late: false, times: 1, proof: [said("I will send the contract.", 60_000)] }],
  open: [
    { what: "promise", id: "o1", topic: app, by: "them", due: "2026-12-27", late: false, times: 2, proof: [said("The logo comes on Sunday.", 90_000)] },
    { what: "offer", id: "o2", topic: website, by: "me", value: { kind: "percent", value: 50 }, proof: [said("Half of it first?", 120_000)] },
  ],
  learned: [
    { id: "l1", topic: website, by: "me", value: sar(5000), tax: "plus", status: "accepted", yes_by: "them", proof: [said("Five thousand is fine.", 872_000), said("Yes.", 874_000)] },
    { id: "l2", topic: app, by: "them", value: sar(2000), status: "accepted", yes_by: "me", answer: "fixed", proof: [said("Two thousand.", 900_000)], now: { id: "l3", topic: app, by: "them", value: sar(1800), proof: [said("Eighteen hundred.", 910_000)] } },
  ],
};
const [yes, corrected] = answer.learned;
const learned = (...entries: AfterAnswer["learned"]) => afterFrom({ ...answer, learned: entries }, "en").learned;

describe("the server's answer about a call that ended", () => {
  onDay(new Date(2026, 11, 18, 12));

  it("becomes what the page shows", () => {
    const page = afterFrom(answer, "en");
    expect([page.them, page.reading, page.keptNothing]).toEqual([{ id: "01", name: "James" }, false, undefined]);
    expect(page.steps).toEqual([{ id: "s1", text: "Contract: you promised it, by Monday 28 December", from: expect.stringContaining("minute 1:00"), done: false }]);
    expect(page.open.map(({ text }) => text)).toEqual(["Mobile app: James promised it, 2 times, by Sunday 27 December", "Website: you offered 50%. No answer yet"]);
    expect(page.learned.map(({ id, topic, text, answer: says }) => [id, topic, text, says])).toEqual([["l1", "Website: James said yes. Is that right?", "5,000 SAR plus VAT", undefined], ["l2", "Mobile app", "1,800 SAR", "fixed"]]);
    expect(page.learned[1].from).toContain("minute 15:10");
    expect(page.learned.map(({ now }) => now)).toEqual([undefined, "l3"]);
  });

  it("says \"said yes\" only for the one who said it, and only while our user has not answered", () => {
    expect(learned({ ...yes, by: "them", yes_by: "me" }, { ...yes, yes_by: undefined }, { ...yes, status: "agreed" }, { ...yes, status: "said" }, { ...yes, answer: "right" }).map(({ topic }) => topic)).toEqual(Array(5).fill("Website"));
  });

  it("shows the words for what has no value, and leaves out what it cannot read", () => {
    expect(learned({ ...yes, value: undefined, status: "said" })[0].text).toContain("Five thousand is fine.");
    expect(learned({ ...yes, value: { kind: "amount", value: null } as never }, { ...yes, value: undefined, proof: [] })).toEqual([]);
    expect(learned({ ...corrected, now: undefined }, { ...yes, answer: "later" }).map(({ text, answer: says }) => [text, says])).toEqual([["2,000 SAR", "fixed"], ["5,000 SAR plus VAT", undefined]]);
    expect(afterFrom({ ...answer, open: [{ ...answer.open[0], what: "threat" }] }, "en").open).toEqual([]);
  });

  it("is still being read, has no file, or was only read", () => {
    const none = { steps: [], open: [], learned: [], file: null };
    expect(afterFrom({ ...answer, state: "reading" }, "en").reading).toBe(true);
    expect(afterFrom({ ...answer, ...none }, "en")).toMatchObject({ them: null, reading: false, steps: [] });
    expect(afterFrom({ ...none, kept: false, state: "ready" }, "en").keptNothing).toBe(true);
  });

  it("was not read because its language is not open, and is not a call that kept nothing", () => {
    const of = (more: Partial<AfterAnswer>) => { const page = afterFrom({ ...answer, ...more }, "en"); return [page.notReady, page.keptNothing, page.reading]; };
    expect(of({ reason: "language" })).toEqual([true, undefined, false]);
    expect(of({ kept: false, reason: "keep_nothing" })).toEqual([undefined, true, false]);
    expect(of({})).toEqual([undefined, undefined, false]);
  });

  it.each(["en", "ar", "ur"] as const)("leaves no place empty in %s", (lang) => {
    const page = afterFrom(answer, lang);
    for (const { text, from, ...more } of [...page.steps, ...page.open, ...page.learned]) expect(`${"topic" in more ? more.topic : ""}|${text}|${from}`).not.toMatch(/\{|undefined|before\.|after\./);
  });

  it("stands on the page without a box while a step cannot be ticked off", () => {
    render(<After lang="en" assistant="Madad" data={{ ...afterFrom(answer, "en"), card: { state: "none", sides: [] }, message: null }} goal="" onStep={null} onRemind={null} onWhatsApp={null} onCopy={null} onEdit={null} learned={{ onAnswer: () => {} }} />);
    expect(screen.queryByRole("checkbox")).toBeNull();
    expect(screen.getByText(/you promised it/)).toBeTruthy();
    expect(screen.getByRole("button", { name: "Right: Website: James said yes. Is that right?: 5,000 SAR plus VAT" })).toBeTruthy();
  });
});
