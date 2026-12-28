// The card that the relay gives for a typed sentence, in the words of the page.
import { describe, expect, it } from "vitest";
import type { CheckCard, Proof } from "../../madad/store/events";
import { PeopleError } from "./data";
import { triedFrom, type About } from "./tried";
import { wordsOf } from "./words";

const sar = (value: number) => ({ kind: "amount" as const, value, unit: "SAR" });
const typed: Proof = { kind: "this_call", line_id: "them-1", start_ms: 1_000, end_ms: 2_000, said_by: "them", quote: "The website is 4,000 riyals.", quote_lang: "en" };
const call: Proof = { kind: "call", recording_id: "rec_1", at: "2026-12-01T15:12:00+03:00", playable: true, start_ms: 872_000, end_ms: 875_000, said_by: "them", quote: "Okay, five thousand.", quote_lang: "en" };
const rule: Proof = { kind: "rule", rule_id: "r2", text: "Never below 4,500 SAR" };
const base = { id: "card-them-1-1", why: { line_id: "them-1" }, since_ms: 0, proof: [call, typed] };
const price: CheckCard = { ...base, check: 1, level: "amber", title_key: "check.price_changed", vars: { agreed: sar(5000), now: sar(4000), difference: sar(1000) } };
const ofRule: CheckCard = { ...base, proof: [rule, typed], check: 6, level: "amber", title_key: "check.your_rule", vars: { op: "at_least", limit: sar(4500), now: sar(4000) } };
const dayOff: CheckCard = {
  ...base, proof: [{ kind: "calendar", country: "SA", date: "2027-01-01", source: "Calendar" }, typed], check: 4, level: "amber", title_key: "check.day_off",
  vars: { date: "2027-01-01", country: "SA", reason: "weekend", better: "2027-01-03", days: [{ date: "2027-01-01", off: true }, { date: "2027-01-03", off: false }] },
};
const clock: CheckCard = { ...base, proof: [typed], check: 8, level: "teal", title_key: "check.other_words", vars: { said: "six o'clock", clock: { me: { city: "Riyadh", time: "21:00" }, them: { city: "London", time: "18:00" } } } };
const JAMES: About = { name: "James", rules: ["r1", "r2"] };
const tried = (card: CheckCard, lang: "en" | "ar" | "ur" = "en", about = JAMES) => triedFrom({ answer: "card", card }, about, wordsOf(lang));
const whyOf = (run: () => unknown) => { try { run(); } catch (e) { return (e as PeopleError).why; } return null; };

describe("a sentence that was tried", () => {
  it("keeps the word of a card that is only tried, in the language of the page", () => {
    expect((["en", "ar", "ur"] as const).map((lang) => tried({ ...price, trial: true }, lang).trial)).toEqual(["test", "تجريبي", "ٹیسٹ"]);
    expect(tried(price).trial).toBeUndefined();
  });

  it("tells what was agreed, what it would be now, what that means, and where it stands", () => {
    const answer = tried(price);
    expect(answer.title).toBe("Careful: the price changed");
    expect(answer.text.split("\n")).toEqual(["It was 5,000 SAR, now it is 4,000 SAR.", "If you say yes: 1,000 SAR less."]);
    expect(answer).toMatchObject({ kind: "changed", check: 1, private: false, ruleNumber: null, proof: { kind: "call", recordingId: "rec_1", ms: 872_000 } });
  });

  it("says one thing once", () => {
    expect(tried({ ...price, vars: { agreed: sar(5000), now: sar(4000) } }).text).toBe("It was 5,000 SAR, now it is 4,000 SAR.");
  });

  it("keeps what breaks a rule behind one press, with the rule's number on the page", () => {
    expect(tried(ofRule)).toMatchObject({ kind: "rule", private: true, ruleNumber: 2, proof: null, text: "Your rule: not below 4,500 SAR." });
    expect(tried(ofRule, "en", { rules: [] }).ruleNumber).toBeNull();
    // Whatever the check: a card that stands on a rule tells of it.
    expect(tried({ ...price, proof: [call, rule] }).private).toBe(true);
    expect(tried({ ...price, private: true }).private).toBe(true);
  });

  it("names the better day in words, as there is no week here", () => {
    const [off, better] = tried(dayOff).text.split("\n");
    expect(off).toContain("weekend");
    expect(better).toMatch(/^Better: .*3/);
  });

  it("is a note when it only makes something clear", () => {
    expect(tried(clock)).toMatchObject({ kind: "note", private: false, proof: null });
    expect(tried(clock).title).toContain("James");
  });

  it.each(["en", "ar", "ur"] as const)("leaves no hole in any card (%s)", (lang) => {
    for (const card of [price, ofRule, dayOff, clock]) {
      const { title, text } = tried(card, lang);
      expect(title).not.toBe("");
      expect(text).not.toBe("");
      expect(`${title} ${text}`).not.toMatch(/undefined|NaN|[{}]/);
    }
  });

  it("never calls it quiet when nobody could look, or when the card cannot be read here", () => {
    const words = wordsOf("en");
    expect(triedFrom({ answer: "quiet", card: null }, JAMES, words)).toMatchObject({ kind: "quiet", proof: null });
    expect(whyOf(() => triedFrom({ answer: "not_checked", card: null }, JAMES, words))).toBe("not_checked");
    expect(whyOf(() => triedFrom({ answer: "later" } as never, JAMES, words))).toBe("not_checked");
    expect(whyOf(() => triedFrom({ answer: "off", card: null }, JAMES, words))).toBe("kind_off");
    expect(whyOf(() => tried({ ...price, title_key: "check.something_new" } as never))).toBe("failed");
  });
});
