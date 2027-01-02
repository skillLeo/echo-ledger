import { describe, expect, it, vi } from "vitest";
import { onDay } from "../../test/day";
import type { WindowLang } from "../words";
import { beforeFrom, findPlaces, whereAnswer, type BeforeAnswer, type Choices } from "./beforeAnswer";

const all = (en: string, ar: string, ur: string) => ({ en, ar, ur });
const call = { kind: "call", recording_id: "r_1", start_ms: 872_000, end_ms: 878_000, said_by: "them", quote: "Five thousand is fine.", quote_lang: "en", at: "2026-12-01T15:12:00+03:00", playable: true } as const;
const logo = { names: all("Logo payment", "دفعة الشعار", "لوگو کی ادائیگی") };
const website = { names: all("Website", "الموقع", "ویب سائٹ") };
const london = { country: "GB", city: "london", tz: "Europe/London", country_names: all("United Kingdom", "المملكة المتحدة", "برطانیہ"), city_names: all("London", "لندن", "لندن") };
/** The example of docs/MADAD_API.md. */
const answer: BeforeAnswer = {
  file: { id: "01", name: "James · Harbor Foods", kind: "client" }, where: london, where_guess: null, where_ask: false, read: { done: 4, of: 5 },
  last_agreed: { id: "d1", topic: website, by: "them", value: { kind: "amount", value: 5000, unit: "SAR" }, tax: "plus", proof: [call] },
  open: [
    { what: "promise", id: "p1", topic: logo, by: "them", due: "2026-12-27", late: false, times: 2, proof: [call] },
    { what: "yes_waits", id: "y1", topic: website, by: "me", yes_by: "them", value: { kind: "percent", value: 50 }, proof: [call] },
    { what: "offer", id: "o1", topic: website, by: "me", value: { kind: "amount", value: 4500, unit: "SAR" }, proof: [call] },
  ],
};
const texts = (more: Partial<BeforeAnswer> = {}, lang: WindowLang = "en") => beforeFrom({ ...answer, ...more }, lang).open.map(({ text }) => text);
const [promise, yes, offer] = answer.open;

describe("the server's answer before a call", () => {
  onDay(new Date(2026, 11, 28, 12));

  it("has the sentences in the language of the calls, with their meaning in the window's own", () => {
    const item = { id: "s0", lang: "ar", text: "متى ستصل الدفعة؟", meaning: { en: "When will the payment come?", ur: "ادائیگی کب آئے گی؟" } } as const;
    const of = (sentences: BeforeAnswer["sentences"], lang: WindowLang = "en") => beforeFrom({ ...answer, sentences }, lang).sentences;
    expect(of({ state: "ready", items: [item] })).toEqual([{ id: "s0", text: { lang: "ar", text: item.text }, meaning: { lang: "en", text: item.meaning.en } }]);
    expect(of({ state: "ready", items: [item] }, "ur")).toEqual([{ id: "s0", text: { lang: "ar", text: item.text }, meaning: { lang: "ur", text: item.meaning.ur } }]);
    // The window speaks the language of the calls: the sentence means itself.
    expect(of({ state: "ready", items: [item] }, "ar")).toEqual([{ id: "s0", text: { lang: "ar", text: item.text }, meaning: undefined }]);
    // On their way, none good enough, nobody writes any, and a server that does not know them.
    expect([of({ state: "writing", items: [] }), of({ state: "ready", items: [] }), of({ state: "none", items: [] }), of(undefined)]).toEqual(["writing", [], null, null]);
  });

  it("becomes what the page shows", () => {
    const { them, file, where, lastAgreed, open, sentences } = beforeFrom(answer, "en");
    expect([them, file, where, sentences]).toEqual([{ id: "01", name: "James", initial: "J" }, { state: "reading", read: 4, of: 5 }, { state: "known", place: "London", tz: "Europe/London" }, null]);
    expect(lastAgreed!.text).toBe("Website: 5,000 SAR plus VAT");
    expect(lastAgreed!.from).toMatch(/1 Dec.*minute 14:32$/);
    expect(open.map(({ text }) => text)).toEqual(["Logo payment: James promised it, 2 times, by Sunday 27 December", "Website: 50%. James said yes. Right?", "Website: you offered 4,500 SAR. No answer yet"]);
    expect(open.every(({ from }) => from.includes("minute"))).toBe(true);
  });

  it("says who promised what, once or more often, and when its day is over", () => {
    expect(texts({ open: [{ ...promise, by: "me", times: 1, late: true }, { ...promise, times: undefined, due: undefined }, { ...promise, by: undefined, times: 1, due: undefined }] })).toEqual([
      "Logo payment: you promised it, it was due Sunday 27 December", "Logo payment: James promised it", "Logo payment: promised",
    ]);
    // A day of another year has its year.
    vi.setSystemTime(new Date(2027, 0, 2, 12));
    expect(texts({ open: [{ ...promise, by: "me", times: 1, late: true }] })).toEqual(["Logo payment: you promised it, it was due Sunday 27 December 2026"]);
  });

  it("never shows a yes or an offer without its value, nor a kind it does not know", () => {
    expect(texts({ open: [{ ...yes, value: undefined }, { ...offer, value: { kind: "amount", value: null } as never }, { ...offer, what: "threat" }] })).toEqual([]);
    expect(beforeFrom({ ...answer, last_agreed: { ...answer.last_agreed!, value: undefined } }, "en").lastAgreed).toBeNull();
    expect(beforeFrom({ ...answer, last_agreed: null }, "en").lastAgreed).toBeNull();
    // A document says neither who nor yes.
    expect(texts({ open: [{ ...offer, by: undefined }] })).toEqual(["Website: 4,500 SAR"]);
    // Who named the price is not who said yes to it.
    expect(texts({ open: [{ ...yes, by: "them", yes_by: "me" }, { ...yes, by: "them", yes_by: undefined }] })).toEqual(["Website: 50%. You said yes. Right?", "Website: 50%"]);
  });

  it("asks our user only about the other side's yes, with its value, under the id it has among what is open", () => {
    const asks = (open: BeforeAnswer["open"]) => beforeFrom({ ...answer, open }, "en").confirm;
    expect(asks(answer.open)).toEqual([{ id: "y1", topic: "Website: James said yes. Is that right?", text: "50%", from: expect.stringContaining("minute 14:32") }]);
    expect(asks([{ ...yes, by: "them", yes_by: "me" }, { ...yes, by: "them", yes_by: undefined }, { ...yes, value: undefined }, offer, promise])).toEqual([]);
  });

  it("asks which of two values is right, each with where it was said, and never with one of them alone", () => {
    const price = (id: string, value: number) => ({ id, topic: website, value: { kind: "amount", value, unit: "SAR" }, tax: "plus", proof: [call] }) as const;
    const asks = (kind: string, facts: NonNullable<BeforeAnswer["which"]>["facts"], lang: WindowLang = "en") => beforeFrom({ ...answer, which: { topic_id: "t1", topic: { ...website, kind }, facts } }, lang).which;
    const two = [price("f2", 4500), price("f1", 5000)];
    const from = expect.stringContaining("minute 14:32");
    expect(asks("price", two)).toEqual([{ id: "t1", topic: "Website", about: "price", options: [{ id: "f2", text: "4,500 SAR plus VAT", from }, { id: "f1", text: "5,000 SAR plus VAT", from }] }]);
    expect([asks("date", two), asks("payment", two)].map((one) => one![0].about)).toEqual(["date", "other"]);
    expect(asks("price", two, "ur")![0].topic).toBe("ویب سائٹ");
    expect(asks("price", [two[0], { ...two[1], value: undefined }])).toEqual([]);
    expect([beforeFrom(answer, "en").which, beforeFrom({ ...answer, which: null }, "en").which]).toEqual([[], []]);
  });

  it("calls a person by the part before the company, a project by its whole name", () => {
    const name = (name: string, kind: string | null) => beforeFrom({ ...answer, file: { id: "1", name, kind } }, "en").them;
    expect([name("Ahmed", null), name("Website · Phase 2", "project"), name("أحمد · Falcon", "supplier")]).toEqual([{ id: "1", name: "Ahmed", initial: "A" }, { id: "1", name: "Website · Phase 2", initial: "W" }, { id: "1", name: "أحمد", initial: "أ" }]);
  });

  it.each(["en", "ar", "ur"] as const)("leaves no place empty in %s", (lang) => {
    const { open, lastAgreed } = beforeFrom(answer, lang);
    for (const { text, from } of [...open, lastAgreed!]) expect(`${text}|${from}`).not.toMatch(/\{|undefined|before\.|:\s*[.۔]/);
  });
});

describe("where the other side is, as the server says it", () => {
  const where = (more: Partial<BeforeAnswer>, lang: WindowLang = "en") => beforeFrom({ ...answer, where: null, ...more }, lang).where;
  const karachi = { country: "PK", city: "karachi", tz: "Asia/Karachi", country_names: all("Pakistan", "باكستان", "پاکستان"), city_names: all("Karachi", "كراتشي", "کراچی") };

  it("is known only when our user said it; a guess is a question, and silence stays silence", () => {
    expect(where({ where_guess: karachi, where_ask: true })).toEqual({ state: "ask", guess: { id: "PK/karachi", name: "Karachi, Pakistan" } });
    expect(where({ where_guess: karachi, where_ask: true }, "ur")).toEqual({ state: "ask", guess: { id: "PK/karachi", name: "کراچی، پاکستان" } });
    expect(where({ where_guess: null, where_ask: true })).toEqual({ state: "ask", guess: undefined });
    expect(where({ where_guess: karachi, where_ask: false })).toBeUndefined();
    // Only a country with several clocks: its name, and no time.
    expect(where({ where: { country: "US", country_names: all("United States", "الولايات المتحدة", "امریکہ") } })).toEqual({ state: "known", place: "United States", tz: undefined });
  });

  it("goes back as the country and the city, or as 'do not ask again'", () => {
    expect([whereAnswer({ place: "PK/karachi" }), whereAnswer({ place: "PK" }), whereAnswer("skip")]).toEqual([{ country: "PK", city: "karachi" }, { country: "PK" }, { country: null }]);
  });

  it("is found by its name in any of the three languages, by what it begins with first, a city before its country", () => {
    const choices: Choices = {
      cities: [{ id: "karachi", country: "PK", names: karachi.city_names }, { id: "lahore", country: "PK", names: all("Lahore", "لاهور", "لاہور") }, { id: "london", country: "GB", names: london.city_names }],
      countries: [{ id: "PK", names: karachi.country_names }, { id: "GB", names: london.country_names }, { id: "OM", names: all("Oman", "عُمان", "عمان") }],
    };
    const found = (typed: string, lang: WindowLang = "en") => findPlaces(choices, lang)(typed).map(({ id }) => id);
    expect([found("kar"), found("كراتشي"), found("کراچی", "ur"), found("lon uni"), found("oman"), found("عمان")]).toEqual([["PK/karachi"], ["PK/karachi"], ["PK/karachi"], ["GB/london"], ["OM"], ["OM"]]);
    expect(found("pakistan")).toEqual(["PK", "PK/karachi", "PK/lahore"]);
    expect([found(""), found("  "), found("Atlantis")]).toEqual([[], [], []]);
    expect(findPlaces(choices, "ar")("lahore")).toEqual([{ id: "PK/lahore", name: "لاهور، باكستان" }]);
  });
});
