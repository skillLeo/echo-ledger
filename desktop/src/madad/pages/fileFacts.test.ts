import { describe, expect, it, vi } from "vitest";
import { onDay } from "../../test/day";
import type { WindowLang } from "../words";
import type { BeforeAnswer } from "./beforeAnswer";
import { factsFrom } from "./fileFacts";

const all = (en: string, ar: string, ur: string) => ({ en, ar, ur });
const call = { kind: "call", recording_id: "r_1", start_ms: 872_000, end_ms: 878_000, said_by: "them", quote: "Five thousand is fine.", quote_lang: "en", at: "2026-12-01T15:12:00+03:00", playable: true } as const;
const paper = { kind: "document", file_id: "f", name: "Quotation.pdf", page: 2, quote: "x", quote_lang: "en" } as const;
const topic = (id: string, names = all(id, id, id)) => ({ id, names });
const sar = (value: number) => ({ kind: "amount", value, unit: "SAR" }) as const;
/** The example of docs/MADAD_API.md. */
const answer: BeforeAnswer = {
  file: { id: "01", name: "James · Harbor Foods", kind: "client" }, where: null, where_guess: null, where_ask: false, read: { done: 5, of: 5 },
  counts: { calls: 6, voice_notes: 1, documents: 3 },
  last_agreed: { id: "d1", topic: topic("website", all("Website", "الموقع", "ویب سائٹ")), by: "them", value: sar(5000), proof: [call] },
  open: [
    { what: "promise", id: "p1", topic: topic("logo", all("Logo payment", "دفعة الشعار", "لوگو کی ادائیگی")), by: "them", times: 2, proof: [call] },
    { what: "yes_waits", id: "y1", topic: topic("first"), by: "me", yes_by: "them", value: { kind: "percent", value: 50 }, proof: [call] },
    { what: "offer", id: "o1", topic: topic("hosting"), by: "me", value: sar(900), proof: [call] },
    { what: "offer", id: "o2", topic: topic("app"), value: sar(3000), proof: [paper] },
  ],
};
const plain = (text?: string) => text?.replace(/[\u2068\u2069]/g, "");
const rows = (more: Partial<BeforeAnswer> = {}, lang: WindowLang = "en") => factsFrom({ ...answer, ...more }, lang).facts.map(({ about, value, state }) => [about, value, state].map(plain).join(" · "));
const [promise] = answer.open;

describe("what the window shows of the picked file beside the page", () => {
  onDay(new Date(2026, 11, 18, 12));

  it("says who it is, how much there is of it, the last deal and what is still open", () => {
    const { name, about, counts, pack } = factsFrom(answer, "en");
    expect([name, about, counts, pack]).toEqual(["James", "Client · 6 calls · 1 voice note · 3 documents", { calls: 7, documents: 3 }, undefined]);
    expect(rows()).toEqual(["Website · 5,000 SAR · Agreed 1 Dec", "Logo payment · Promised 2 times · Still open", "first · 50% · Waiting", "hosting · 900 SAR · You said", "app · 3,000 SAR · From a document"]);
  });

  it("puts no name on an offer when nobody is known to have made it", () => {
    expect(rows({ last_agreed: null, open: [{ ...answer.open[2], by: undefined }] })).toEqual(["hosting · 900 SAR · Waiting"]);
  });

  it("says who promised and by when, and that the day is over", () => {
    const one = (more: object) => rows({ last_agreed: null, open: [{ ...promise, times: 1, ...more }] })[0];
    expect(one({ due: "2026-12-27" })).toBe("Logo payment · James promised it, by 27 Dec · Still open");
    expect(one({ by: "me", due: "2026-12-20", late: true })).toBe("Logo payment · You promised it, it was due 20 Dec · Still open");
    expect(one({ by: undefined })).toBe("Logo payment · Promised · Still open");
    vi.setSystemTime(new Date(2027, 0, 2, 12));
    expect(one({ by: "me", due: "2026-12-20", late: true })).toBe("Logo payment · You promised it, it was due 20 Dec 2026 · Still open");
  });

  it("keeps the tax beside the price, and leaves out what it cannot read", () => {
    expect(rows({ last_agreed: { ...answer.last_agreed!, tax: "plus" }, open: [{ ...answer.open[1], value: undefined }, { ...promise, what: "something new" }] })).toEqual(["Website · 5,000 SAR plus VAT · Agreed 1 Dec"]);
  });

  it("speaks Arabic and Urdu, and says how far it has read", () => {
    expect(plain(factsFrom(answer, "ar").about)).toBe("عميل · 6 مكالمات · رسالة صوتية واحدة · 3 مستندات");
    expect(rows({}, "ur").slice(0, 2)).toEqual(["ویب سائٹ · 5,000 ریال · طے شدہ 1 دسمبر", "لوگو کی ادائیگی · 2 بار وعدہ · ابھی باقی ہے"]);
    expect(factsFrom({ ...answer, read: { done: 4, of: 5 } }, "en").pack).toEqual({ state: "reading", read: 4, of: 5 });
  });

  it("without the counts of an older server nothing is counted", () => {
    const { about, counts } = factsFrom({ ...answer, counts: undefined }, "en");
    expect([about, counts]).toEqual([undefined, {}]);
  });
});
