import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { cleanup, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { onDay } from "../../test/day";
import type { CheckCard, HiddenCard, Proof, Say } from "../store/events";
import { word, type WindowLang } from "../words";
import { CheckCardView, isHidden, SayCard, sentenceOf, titleKeyOf, titleOf, trialOf, type AnyCard, type Missed } from ".";
import { countryText, noteOf, proofText } from "./cardText";
import { Proofs } from "./Proofs";
import { Said } from "./Said";

afterEach(cleanup);
const LANGS: readonly WindowLang[] = ["en", "ar", "ur"];
const samples = Object.fromEntries(
  Object.entries(import.meta.glob<{ data: { card: AnyCard } }>("../../../../docs/madad-samples/cards/*.json", { eager: true, import: "default" })).map(([path, file]) => [path.replace(/^.*\/|\.json$/g, ""), file.data.card]),
);
const says = Object.values(import.meta.glob<{ data: Say }>("../../../../docs/madad-samples/say.text*.json", { eager: true, import: "default" })).map((file) => file.data);
const card = (name: string) => samples[name] as CheckCard;
/** Without the marks that keep a name's direction. */
const plain = (text: string | null | undefined) => text?.replace(/[\u2068\u2069]/g, "");
const said = (c: AnyCard, lang: WindowLang = "en", around?: Parameters<typeof sentenceOf>[2]) => plain(sentenceOf(c, lang, around));

describe("what a card says", () => {
  onDay(new Date(2026, 11, 18, 12));

  it("says one sentence for each of the contract's cards", () => {
    expect(Object.fromEntries(Object.entries(samples).map(([name, c]) => [name, [plain(titleOf(c, "en", "James")), said(c, "en", { name: "James" })]]))).toEqual({
      "1-deal-changed": ["Careful: the deal changed", "If you say yes: 4,000 SAR covers Website and Mobile app."],
      "1-deal-changed-on-trial": ["Careful: the deal changed", "If you say yes: 4,000 SAR covers Website and Mobile app."],
      "2-changed-in-call": ["This changed in the same call", "It was 50%, now it is 30%."],
      "3-extra-work": ["This was never agreed", "Mobile app is not in the deal. Its own price: 150 SAR per hour."],
      "4-day-off": ["That day is a day off", "Monday 22 February 2027 is Founding Day in Saudi Arabia."],
      "4-day-off-expected": ["That day may be a day off", "Eid al-Fitr in Saudi Arabia is expected on Wednesday 10 March 2027."],
      "5-promise": ["A promise is still open", "You promised “The new photos” by Sunday 20 December."],
      "6-your-rule": ["This is against your rule", "Your rule: not below 4,500 SAR."],
      "6-your-rule-and-the-agreed-price": ["This is against your rule", "Your rule: not below 4,500 SAR."],
      "6-your-rule-never": ["This is against your rule", "Your rule says never: 3 installments."],
      "6-your-rule-on-a-web-page": ["Check your rule", undefined],
      "7-not-sure": ["Not sure I heard this", "One important word was not clear."],
      "8-other-words": ["Made clear for James", "“one lakh” is 100,000."],
      "8-other-words-clock": ["Made clear for James", "“بعد المغرب” is 5:10 PM in Riyadh and 2:10 PM in London."],
      "9-both-yes": ["Agreed. Both said yes", undefined],
    });
  });

  it("says the same in Arabic and Urdu, with no place left open", () => {
    for (const [name, c] of Object.entries(samples)) {
      const inEnglish = said(c);
      for (const lang of ["ar", "ur"] as const) {
        expect(titleOf(c, lang), name).toMatch(/[\u0600-\u06FF]/);
        const text = said(c, lang);
        expect(Boolean(text), `${name} ${lang}`).toBe(Boolean(inEnglish));
        if (text) expect(text).not.toMatch(/undefined|NaN|[{}]|null/);
      }
    }
  });

  const amount = (value: number) => ({ kind: "amount", value, unit: "SAR" }) as const;
  const price = (agreed: number, now: number): CheckCard => ({ id: "c", check: 1, level: "amber", title_key: "check.price_changed", why: { line_id: "them-1" }, since_ms: 0, vars: { agreed: amount(agreed), now: amount(now), difference: amount(Math.abs(now - agreed)) } });

  it("says less or more, and never the wrong one", () => {
    expect(said(price(5000, 4000))).toBe("If you say yes: 1,000 SAR less.");
    expect(said(price(4000, 5000))).toBe("If you say yes: 1,000 SAR more.");
    expect(said(price(5000, 5000))).toBe("It was 5,000 SAR, now it is 5,000 SAR.");
    expect(said(price(5000, 4000), "ar")).toBe("إذا قلت نعم: ينقص 1,000 ريال.");
    expect(said(price(5000, 4000), "ur")).toBe("ہاں کہنے کا مطلب: 1,000 ریال کم۔");
  });

  it("calls a new day a day, not a deal", () => {
    const moved = { ...price(1, 2), title_key: "check.deal_changed", vars: { agreed: { kind: "date", value: { day: 14, month: 1 } }, now: { kind: "date", value: { day: 17, month: 1 } } } } as CheckCard;
    expect([titleOf(moved, "en"), said(moved)]).toEqual(["Careful: the day changed", "It was 14 January, now it is 17 January."]);
  });

  it("only expects a day that the moon decides", () => {
    const eid = { ...card("4-day-off"), vars: { date: "2027-03-10", country: "SA", reason: "holiday", holiday: { en: "Eid al-Fitr", ar: "عيد الفطر", ur: "عید الفطر" }, expected: true } } as CheckCard;
    expect([titleOf(eid, "en"), said(eid)]).toEqual(["That day may be a day off", "Eid al-Fitr in Saudi Arabia is expected on Wednesday 10 March 2027."]);
    for (const lang of ["ar", "ur"] as const) expect(titleOf(eid, lang)).not.toBe(titleOf(card("4-day-off"), lang));
  });

  it("asks between two readings, and only between two", () => {
    expect(said(card("7-not-sure"), "en", { readings: ["15%", "50%"] })).toBe("Was it 15% or 50%?");
    expect(said(card("7-not-sure"), "ur", { readings: ["15%", "50%"] })).toBe("15% تھا یا 50%؟");
    expect(said(card("7-not-sure"), "en", { readings: ["15%"] })).toBe("One important word was not clear.");
  });

  it("says that two readings sound almost the same only where it is true: such a pair, said in English", () => {
    const note = (a: string, b: string, spoken: string | undefined = "en", lang: WindowLang = "en") => noteOf(card("7-not-sure"), lang, { readings: [a, b], spoken });
    for (const [a, b] of [["15%", "50%"], ["50%", "15%"], ["4:13 PM", "4:30 PM"], ["118,000 SAR", "180,000 SAR"], ["13 January", "30 January"], ["215", "250"]]) expect([a, b, note(a, b)]).toEqual([a, b, "They sound almost the same."]);
    for (const [a, b] of [["15%", "40%"], ["150", "500"], ["1,500", "5,000"], ["1.15", "1.50"], ["12", "20"], ["15%", "50 SAR"], ["seven", "nine"], ["15", "15"]]) expect([a, b, note(a, b)]).toEqual([a, b, undefined]);
    for (const spoken of ["ar", "ur", ""]) expect(note("15%", "50%", spoken)).toBeUndefined();
    expect(noteOf(card("7-not-sure"), "en", { readings: ["15%", "50%"] })).toBeUndefined();
    for (const lang of ["ar", "ur"] as const) expect(note("15%", "50%", "en", lang)).toBe(word("card.soundAlike", lang));
  });

  it("says nothing with a hole in it", () => {
    const broken = { ...price(5000, 4000), vars: { agreed: { kind: "amount" }, now: amount(4000) } } as unknown as CheckCard;
    expect(said(broken)).toBeUndefined();
    const nowhere = { ...card("4-day-off"), vars: { date: "2027-02-30", country: "SA", reason: "weekend" } } as CheckCard;
    expect(said(nowhere)).toBeUndefined();
    expect([countryText("SA", "ar"), countryText("PK", "ur"), countryText("sa", "en"), countryText("ZZZ", "en")]).toEqual(["السعودية", "پاکستان", undefined, undefined]);
  });

  it("draws nothing for a check of a newer version", () => {
    for (const title_key of ["check.brand_new", "constructor"]) {
      const newer = { ...price(5000, 4000), check: 10, title_key } as unknown as CheckCard;
      expect(titleKeyOf(newer)).toBeUndefined();
      expect(render(<CheckCardView card={newer} lang="en" />).container).toBeEmptyDOMElement();
    }
  });
});

describe("a day of another year on a card", () => {
  onDay(new Date(2027, 0, 4, 12));

  it("a promise of last year says its year, and its new day too; one of this year does not", () => {
    const promise = card("5-promise") as Extract<CheckCard, { check: 5 }>;
    expect(said(promise)).toBe("You promised “The new photos” by Sunday 20 December 2026.");
    expect(plain(noteOf(promise, "en"))).toContain("Monday 28 December 2026");
    for (const lang of ["ar", "ur"] as const) expect([said(promise, lang), plain(noteOf(promise, lang))].every((text) => text?.includes("2026")), lang).toBe(true);
    const now = { ...promise, vars: { ...promise.vars, due: "2027-01-10", new_due: "2027-01-17" } };
    expect(said(now)).toBe("You promised “The new photos” by Sunday 10 January.");
    expect(plain(noteOf(now, "en"))).toMatch(/Sunday 17 January(?! 20)/);
  });

  it("so does a day off, and the day that is better", () => {
    expect(said(card("4-day-off"))).toBe("Monday 22 February is Founding Day in Saudi Arabia.");
    vi.setSystemTime(new Date(2026, 11, 18));
    const off = card("4-day-off") as Extract<CheckCard, { check: 4 }>;
    expect(said(off)).toContain("22 February 2027");
    const better = { ...off, vars: { ...off.vars, days: undefined, better: "2027-02-24" } };
    expect(plain(noteOf(better, "en"))).toContain("Wednesday 24 February 2027");
    vi.setSystemTime(new Date(2027, 0, 4));
    expect(plain(noteOf(better, "en"))).toMatch(/Wednesday 24 February(?! 20)/);
  });

  it("and the day of a calendar beside a card", () => {
    const calendar = (date: string) => proofText({ kind: "calendar", country: "SA", date, source: "Umm al-Qura", names: { en: "Founding Day", ar: "يوم التأسيس", ur: "یوم تاسیس" } } as Proof, "en")?.quote?.text;
    expect(calendar("2027-02-22")).toMatch(/Monday 22 February(?! 20)/);
    expect(calendar("2028-02-22")).toContain("Tuesday 22 February 2028");
  });
});

describe("a private card where others may see it", () => {
  const RULE = /4,?500|4,?000|rule-3|Never sell|not below|against/i;

  it("says on the card of a rule what the number was before, and only there", () => {
    const both = card("6-your-rule-and-the-agreed-price") as Extract<CheckCard, { check: 6 }>;
    const note = (c: AnyCard, lang: WindowLang = "en") => plain(noteOf(c, lang));
    expect(note(both)).toBe("It was 5,000 SAR, now it is 4,000 SAR.");
    for (const lang of ["ar", "ur"] as const) expect(note(both, lang)).toMatch(/[\u0600-\u06FF].*5,000.*4,000/);
    const { agreed, difference, ...vars } = both.vars;
    expect(note({ ...both, vars: { ...vars, before: agreed } })).toBe("It was 5,000 SAR, now it is 4,000 SAR.");
    expect(note({ ...both, vars })).toBeUndefined();
    expect(difference).toBeDefined();
    const { container } = render(<CheckCardView card={both} lang="en" />);
    expect(plain(container.querySelector(".mdc-note")?.textContent)).toBe("It was 5,000 SAR, now it is 4,000 SAR.");
    // On a page that others may see nothing of it is left.
    const cut: HiddenCard = { id: both.id, check: 6, level: "amber", title_key: "check.your_rule", private: true };
    expect(note(cut)).toBeUndefined();
  });

  it("says Check your rule, and nothing of the rule", () => {
    const whole = card("6-your-rule");
    const cut: HiddenCard = { id: whole.id, check: 6, level: "amber", title_key: "check.your_rule", private: true };
    expect([isHidden(whole), isHidden(cut)]).toEqual([false, true]);
    for (const row of [false, true]) {
      const { container, unmount } = render(<CheckCardView card={cut} lang="en" row={row} />);
      expect(container.textContent).toBe("Check your rule");
      expect(container.innerHTML).not.toMatch(RULE);
      unmount();
    }
    expect(render(<CheckCardView card={whole} lang="en" />).container.textContent).toMatch(RULE);
  });
});

describe("a card on the screen", () => {
  it.each(LANGS)("stands in its language and direction, with a name for every colour: %s", (lang) => {
    const { container } = render(<div className="mdw">{Object.entries(samples).map(([name, c]) => <CheckCardView key={name} card={c} lang={lang} name="James" />)}</div>);
    const cards = [...container.querySelectorAll<HTMLElement>(".mdc")];
    expect(cards).toHaveLength(Object.keys(samples).length);
    for (const c of cards) {
      expect(c.dir).toBe(lang === "en" ? "ltr" : "rtl");
      expect(c.querySelector(".mdc-head svg")).toHaveAttribute("aria-hidden", "true");
      expect(c.querySelector("strong")).not.toBeEmptyDOMElement();
    }
    // The system draws a tooltip as a window of its own, which screen shares do see.
    expect(container.querySelector("[title], button, a, input")).toBeNull();
  });

  it("puts what it is given in its places, and nothing where nothing is given", () => {
    const actions = { end: <button>Not important</button>, proof: (n: number) => <button>Hear {n}</button>, choices: <button>15%</button> };
    const { rerender, container } = render(<CheckCardView card={card("9-both-yes")} lang="en" deal={<p>the deal</p>} actions={actions} />);
    expect(screen.getAllByRole("button").map((b) => b.textContent)).toEqual(["Not important", "Hear 0", "Hear 1"]);
    expect(container).toHaveTextContent("the deal");
    rerender(<CheckCardView card={card("7-not-sure")} lang="en" deal={<p>the deal</p>} actions={actions} />);
    expect(screen.getAllByRole("button").map((b) => b.textContent)).toEqual(["Not important", "15%"]);
    expect(container).not.toHaveTextContent("the deal");
    rerender(<CheckCardView card={card("9-both-yes")} lang="en" actions={actions} row />);
    expect(screen.getAllByRole("button").map((b) => b.textContent)).toEqual(["Not important"]);
  });

  it("keeps its places when a proof is of a kind it does not know", () => {
    const [first] = card("9-both-yes").proof!;
    const proof = [{ kind: "smell" } as unknown as Proof, first];
    render(<CheckCardView card={{ ...card("9-both-yes"), proof }} lang="en" actions={{ proof: (n) => <button>Hear {n}</button> }} />);
    expect(screen.getByRole("button")).toHaveTextContent("Hear 1");
  });

  it("says how many more proofs there are than fit, and has them all for where it may grow", () => {
    const [a, b] = card("9-both-yes").proof!;
    render(<CheckCardView card={{ ...card("9-both-yes"), proof: [a, b, a, b] }} lang="en" />);
    expect(screen.getAllByRole("listitem")).toHaveLength(4);
    expect(screen.getByText("+2").closest("li")).toBe(screen.getAllByRole("listitem")[1]);
  });

  it("shows the seven days, which are off and which one is better", () => {
    render(<CheckCardView card={card("4-day-off")} lang="en" />);
    const days = within(screen.getAllByRole("list")[0]).getAllByRole("listitem");
    expect(days.map((d) => d.textContent?.trim())).toEqual(["Mon 22 day off", "Tue 23 good", "Wed 24", "Thu 25", "Fri 26 day off", "Sat 27 day off", "Sun 28 day off"]);
    expect(days.filter((d) => d.querySelector("[data-asked]"))).toEqual([days[0]]);
  });

  it("lets a working day be chosen where the window can, and never a day that is off", () => {
    const chosen: string[] = [];
    render(<CheckCardView card={card("4-day-off")} lang="en" actions={{ day: (date) => chosen.push(date) }} />);
    const buttons = screen.getAllByRole("button");
    expect(buttons.map((b) => b.getAttribute("aria-label"))).toEqual(["Tue 23 good, Choose Tuesday 23 February", "Wed 24, Choose Wednesday 24 February", "Thu 25, Choose Thursday 25 February"]);
    expect(buttons.map((b) => b.getAttribute("aria-pressed"))).toEqual(["true", "false", "false"]);
    for (const button of buttons) expect(button.getAttribute("aria-label")).toContain([...button.children].map((part) => part.textContent?.trim()).filter(Boolean).join(" "));
    buttons[2].click();
    expect(chosen).toEqual(["2027-02-25"]);
  });

  it("writes the row's own digits when the person wants them, but never inside a quote", () => {
    const { container } = render(<CheckCardView card={card("2-changed-in-call")} lang="ar" digits="local" />);
    expect([...container.querySelectorAll(".mdc-value")].map((v) => v.textContent)).toEqual(["٥٠٪", "٣٠٪"]);
    expect(container.querySelector(".mdc-quote")).toHaveTextContent("50%");
  });
});

describe("words of another language inside a sentence", () => {
  it("keeps words joined by a hyphen on one line, in both directions, but no endless chain", () => {
    const { container } = render(<><Said text="Just to be sure: fifteen, one-five, or fifty, five-zero?" lang="en" /><Said text="الموعد 2026-12-25 مناسب" lang="ar" /><Said text="a-very-long-chain-of-words-here" lang="en" /></>);
    expect([...container.querySelectorAll(".mdc-whole")].map((words) => words.textContent)).toEqual(["one-five", "five-zero", "2026-12-25"]);
    expect(container.textContent).toBe("Just to be sure: fifteen, one-five, or fifty, five-zero?الموعد 2026-12-25 مناسبa-very-long-chain-of-words-here");
  });

  it("sets what stays together apart, or on a Mac a price at the end of an Arabic or Urdu line leaves its card without the unit", () => {
    const read = (file: string) => readFileSync(join(dirname(fileURLToPath(import.meta.url)), file), "utf8");
    for (const [file, name] of [["cards.css", "mdc-whole"], ["../pages/pages.css", "mdp-whole"]]) expect(read(file), file).toMatch(new RegExp(`^\\.${name} \\{ unicode-bidi: isolate; white-space: nowrap; \\}`, "m"));
  });

  it("gives a quote in Urdu room above and below its letters: they are higher than their size says, and would stand on the edge of the row or on their source", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "cards.css"), "utf8");
    expect(css).toMatch(/^\.mdc-quote\[data-face="ur"\] \{ padding-block: var\(--el-space-4\);/m);
    expect(css).toMatch(/^\.mdc-proof:has\(\.mdc-quote\[data-face="ur"\]\) \{ min-block-size: calc\(var\(--el-space-48\) \+ var\(--el-space-2\)\); \}/m);
  });

  it("keeps every number whole, in Latin and in Eastern digits, so a shortened line never ends inside of one", () => {
    const whole = (text: string, lang: string, digits?: "local") => {
      const { container, unmount } = render(<Said text={text} lang={lang} digits={digits} />);
      const found = [...container.querySelectorAll(".mdc-whole")].map((words) => words.textContent);
      unmount();
      return found;
    };
    expect(whole("We agreed 5,000 riyals, not $5k. That is 15% at 5:10 PM.", "en")).toEqual(["5,000 riyals", "$5k", "15%", "5:10 PM"]);
    expect(whole("From 5,000–6,000 or 4,500.50.", "en")).toEqual(["5,000", "6,000", "4,500.50"]);
    expect(whole("کال · منگل 1 دسمبر 2026، 3:12 PM", "ur")).toEqual(["1", "2026", "3:12 PM"]);
    expect(whole("+2 more, −3 degrees", "en")).toEqual(["+2", "−3"]);
    expect(whole("ہاں کہنے کا مطلب: 4,000 ریال", "ur")).toEqual(["4,000 ریال"]);
    expect(whole("اتفقنا على 5,000 ريال", "ar", "local")).toEqual(["٥٬٠٠٠ ريال"]);
    expect(whole("Call · 3:12 PM · minute 14:32", "en")).toEqual(["3:12 PM", "minute 14:32"]);
    expect(whole("مكالمة · الدقيقة 14:32", "ar")).toEqual(["الدقيقة 14:32"]);
    expect(whole("کال · منٹ 14:32", "ur")).toEqual(["منٹ 14:32"]);
    expect(whole("کال · منٹ 14:32", "ur", "local")).toHaveLength(1);
    // A number alone at the end of a row could be anything; one that counts people may stand there.
    expect(whole("5,000 SAR at 5:10 م for 15 people", "en")).toEqual(["5,000 SAR", "5:10 م", "15"]);
    expect(whole("الساعة 2:10 م بتوقيت لندن", "ar")).toEqual(["2:10 م"]);
    // A unit is a whole word: this one only begins like it.
    expect(whole("5 PMs and 3 SARs", "en")).toEqual(["5", "3"]);
  });

  it("have the face of their own letters in a row of Latin ones", () => {
    const { container } = render(<><Said text="“بعد المغرب” is 5:10 PM" lang="en" /><Said text="“کل ملتے ہیں” is tomorrow" lang="en" /><Said text="Five thousand." lang="en" /></>);
    expect([...container.querySelectorAll("bdi")].map((words) => [words.textContent, words.dataset.face])).toEqual([["بعد المغرب", "ar"], ["کل ملتے ہیں", "ur"]]);
    expect(container.textContent).toBe("“بعد المغرب” is 5:10 PM“کل ملتے ہیں” is tomorrowFive thousand.");
  });
});

describe("the voice that reads a text aloud", () => {
  it("is that of its letters when nobody knows the language", () => {
    render(<><Said text="VAT in short" lang="" /><Said text="«موعد جديد»" lang="" /><Said text="کل ملتے ہیں" lang="" /></>);
    expect(["VAT in short", "«موعد جديد»", "کل ملتے ہیں"].map((text) => screen.getByText(text).lang)).toEqual(["en", "ar", "ur"]);
  });

  it("changes for a name or words in other letters inside a sentence, and not for a number", () => {
    const { container } = render(<><Said text="اتفقنا مع James على 5,000 ريال" lang="ar" /><Said text="“کل ملتے ہیں” is tomorrow" lang="en" /></>);
    const inside = [...container.querySelectorAll("bdi")].map((words) => [words.textContent, words.lang]);
    expect(inside).toContainEqual(["James", "en"]);
    expect(inside).toContainEqual(["کل ملتے ہیں", "ur"]);
    expect(inside.filter(([, lang]) => lang)).toHaveLength(2);
  });
});

describe("the two clocks", () => {
  const clocks = (change: object = {}) => {
    const sample = card("8-other-words-clock") as Extract<CheckCard, { check: 8 }>;
    const { me, them } = sample.vars.clock!;
    return { ...sample, vars: { ...sample.vars, clock: { me: { ...me, ...change }, them: { ...them, date: "2026-12-25" } } } } as CheckCard;
  };
  const tiles = (of: CheckCard, lang: WindowLang) => [...render(<CheckCardView card={of} lang={lang} />).container.querySelectorAll(".mdc-tile")].slice(1).map((tile) => tile.textContent);

  it("name both places in the window's language, and in English when the message has no other name", () => {
    expect(tiles(clocks(), "ur")).toEqual(["ریاض5:10 PM", "لندن2:10 PM"]);
    expect(tiles(clocks(), "ar").map((text) => text?.replace(/[\d:].*$/, ""))).toEqual(["الرياض", "لندن"]);
    expect(sentenceOf(clocks(), "ur")).toContain("ریاض");
    expect(tiles(clocks({ names: undefined }), "ur")).toEqual(["Riyadh5:10 PM", "لندن2:10 PM"]);
  });

  it("say the day when it is not the same in both places, and only then", () => {
    const late = clocks({ date: "2026-12-26", time: "00:30" });
    expect(tiles(late, "en")).toEqual(["Riyadh12:30 AM26 Dec", "London2:10 PM25 Dec"]);
    // The day stays in one piece at the end of a row.
    expect(sentenceOf(late, "en")?.replace(/[\u2068\u2069]/g, "")).toContain("12:30 AM (26\u00A0Dec) in Riyadh and 2:10 PM (25\u00A0Dec) in London");
    expect(sentenceOf(clocks(), "en")).not.toContain("Dec");
  });
});

describe("a name from outside", () => {
  it("can not end its own place and turn round what stands behind it", () => {
    const bad = "Ja\u2069\u202Emes";
    const names = { en: bad, ar: bad, ur: bad };
    const [changed, promise, clock] = ["2-changed-in-call", "5-promise", "8-other-words-clock"].map((name) => card(name) as unknown as { vars: object });
    const texts = [
      titleOf(card("8-other-words"), "en", bad),
      sentenceOf({ ...changed, topic: { key: "t", names } } as unknown as CheckCard, "en"),
      sentenceOf({ ...promise, vars: { ...promise.vars, by: "them", what: names } } as unknown as CheckCard, "en", { name: bad }),
      sentenceOf({ ...clock, vars: { ...clock.vars, said: bad } } as unknown as CheckCard, "en"),
      proofText({ kind: "document", file_id: "f", name: bad, page: 2, quote: "q", quote_lang: "en" }, "en")?.source,
      proofText({ kind: "document", file_id: "f", name: "n", page: 2, quote: bad, quote_lang: "en" }, "en")?.quote?.text,
    ];
    for (const text of texts) {
      expect(text).toContain("James");
      expect(text).not.toMatch(/[\u202A-\u202E]/);
      expect(text?.split("\u2069")).toHaveLength(text!.split("\u2068").length);
    }
  });
});

describe("an Urdu window", () => {
  const SPOKEN = ["mdc-say", "mdc-meaning", "mdc-quote", "mdc-tile-value", "mdc-point-says"];
  const faces = (within: Element) => new Set([...within.querySelectorAll<HTMLElement>("[data-face='ur']")].map((words) => words.className));

  it("writes its own words in the letters of its menus, and only what somebody says in Nastaliq", () => {
    const { container } = render(<>{Object.entries(samples).map(([name, card]) => <CheckCardView key={name} card={card} lang="ur" name="James" />)}{says.map((say) => <SayCard key={say.id} say={say} lang="ur" />)}</>);
    expect([...faces(container)].filter((name) => !SPOKEN.includes(name))).toEqual([]);
    expect([...faces(container)]).toContain("mdc-say");
    for (const box of container.querySelectorAll<HTMLElement>(".mdc, .mdc-title, .mdc-sentence")) expect([box.lang, box.dir, box.dataset.face]).toEqual(["ur", "rtl", "ar"]);
  });

  it("keeps its own digits in them", () => {
    const { container } = render(<Said own text="50%" lang="ur" digits="local" />);
    expect(container).toHaveTextContent("۵۰٪");
  });
});

describe("where it is from", () => {
  it("writes the day and the time as they stand in the date", () => {
    const call = { kind: "call", recording_id: "r", start_ms: 872000, end_ms: 875400, said_by: "them", quote: "Five thousand.", quote_lang: "en", at: "2026-12-01T15:12:00+03:00", playable: true } as const;
    expect(LANGS.map((lang) => proofText(call, lang)?.source)).toEqual(["Call · Tue 1 Dec 2026, 3:12 PM · minute 14:32", "مكالمة · الثلاثاء 1 ديسمبر 2026، 3:12 م · الدقيقة 14:32", "کال · منگل 1 دسمبر 2026، 3:12 PM · منٹ 14:32"]);
    expect(proofText({ ...call, at: "yesterday", start_ms: 3_725_000 }, "en")?.source).toBe("Call · minute 62:05");
  });

  it("keeps the day of a call in a piece of its own: in a narrow place the day and the minute stay, and nothing is cut in the middle", () => {
    vi.useFakeTimers({ now: new Date("2026-12-30T09:00:00Z"), toFake: ["Date"] });
    const call = { kind: "call", recording_id: "r", start_ms: 872000, end_ms: 875400, said_by: "them", quote: "Five thousand.", quote_lang: "en", at: "2026-12-01T15:12:00+03:00", playable: true } as const;
    const short = (proof: Proof, lang: WindowLang) => {
      const { container, unmount } = render(<Proofs proofs={[proof]} lang={lang} />);
      const source = container.querySelector(".mdc-proof-text > .mdc-small")!;
      const whole = plain(source.textContent);
      source.querySelectorAll(".mdc-source-more").forEach((piece) => piece.remove());
      unmount();
      return [whole === plain(proofText(proof, lang)!.source), plain(source.textContent)];
    };
    expect(LANGS.map((lang) => short(call, lang))).toEqual([[true, "1 Dec · minute 14:32"], [true, "1 ديسمبر · الدقيقة 14:32"], [true, "1 دسمبر · منٹ 14:32"]]);
    // Of another year the year stays, and a voice note says that it is one: its minute is no minute of a call.
    expect(short({ ...call, at: "2025-12-01T15:12:00+03:00" }, "en")).toEqual([true, "1 Dec 2025 · minute 14:32"]);
    // A day without a time is not told, so it is not looked for in the source either.
    expect(short({ ...call, at: "2026-12-01" }, "en")).toEqual([true, "Call · minute 14:32"]);
    expect(short({ ...call, kind: "voice_note" } as Proof, "en")[1]).toMatch(/^Voice note · /);
    vi.useRealTimers();
  });

  it("says what the list of weekend days is, and keeps the name of every other calendar", () => {
    const from = (source: string, lang: WindowLang) => plain(proofText({ kind: "calendar", country: "SA", date: "2027-01-15", source }, lang)?.source);
    expect(LANGS.map((lang) => from("Unicode CLDR, days of the weekend", lang))).toEqual(["Public list of weekend days · Unicode CLDR", "قائمة عامة بأيام العطلة الأسبوعية · Unicode CLDR", "ہفتہ وار چھٹیوں کی عام فہرست · Unicode CLDR"]);
    expect(from("Public holidays 2027", "en")).toBe("Public holidays 2027");
  });

  it("names the site and the title of a web page, and nothing else of its address", () => {
    const web = (url: string, title = "VAT guide, Article 33") => {
      const { quote, source } = proofText({ kind: "web", url, title, quote: "q", checked_at: "2026-12-25T11:09:41+03:00" }, "en") ?? {};
      return [quote?.text, plain(source)];
    };
    expect(web("https://www.zatca.gov.sa/vat?call=now")).toEqual(["zatca.gov.sa", "VAT guide, Article 33 · checked Fri 25 Dec 2026"]);
    expect(web("javascript:alert(1)", "")).toEqual([undefined, "checked Fri 25 Dec 2026"]);
  });

  it("says whose yes was given by hand, in its own words and not in quotes", () => {
    const yes = (said_by: "me" | "them" | undefined, lang: WindowLang = "en") => proofText({ kind: "user", text: "I said it", at: "2026-12-25T11:11:40+03:00", said_by }, lang);
    expect([yes("me")?.quote?.text, yes("them")?.quote?.text, yes(undefined)?.quote?.text]).toEqual(["You read it aloud", "You heard the yes", "“I said it”"]);
    expect(yes("me", "ur")?.quote).toEqual({ text: "آپ نے پڑھ کر سنایا", lang: "ur", own: true });
    expect(yes("them")?.source).toBe("Fri 25 Dec 2026, 11:11 AM");
  });

  it("keeps the minute and the page in a piece of their own, which is never cut off", () => {
    const quote = { quote: "Five thousand.", quote_lang: "en" } as const;
    const proof: Proof[] = [{ kind: "this_call", line_id: "them-4", start_ms: 320_000, end_ms: 322_000, said_by: "them", ...quote }, { kind: "document", file_id: "f", name: "Quotation-v2.pdf", page: 2, ...quote }, { kind: "document", file_id: "g", name: "Notes.docx", ...quote }];
    const { container } = render(<Proofs proofs={proof} lang="en" />);
    expect([...container.querySelectorAll(".mdc-proof-text > .mdc-small")].map((source) => [plain(source.textContent), source.querySelector(".mdc-source-place")?.textContent])).toEqual([["This call · minute 5:20", "minute 5:20"], ["Quotation-v2.pdf · page 2", "page 2"], ["Notes.docx", undefined]]);
    // The point goes with the name: where the name has no room, "page 2" stands alone and not "· page 2".
    expect([...container.querySelectorAll(".mdc-source-lead")].map((lead) => plain(lead.textContent))).toEqual(["This call · ", "Quotation-v2.pdf · "]);
  });

  it("lets a file's name run in its own direction, so that a narrow row cuts its end and never its beginning", () => {
    const file = (name: string, page?: number): Proof => ({ kind: "document", file_id: name, name, ...(page && { page }), quote: "q", quote_lang: "en" });
    const call: Proof = { kind: "this_call", line_id: "them-4", start_ms: 320_000, end_ms: 322_000, said_by: "them", quote: "q", quote_lang: "en" };
    const runs = (proofs: Proof[], lang: WindowLang) => {
      const { container, unmount } = render(<Proofs proofs={proofs} lang={lang} />);
      const found = [...container.querySelectorAll(".mdc-source-from, .mdc-name")].map((el) => el.getAttribute("dir"));
      unmount();
      return found;
    };
    expect(runs([file("Quotation-v2.pdf", 2), file("Notes.docx")], "ur")).toEqual(["ltr", "ltr"]);
    expect(runs([file("عقد الخدمات.pdf", 2), file("ملاحظات.docx")], "en")).toEqual(["rtl", "rtl"]);
    // So does the name of a list of holidays, but not our own words for the list of the weekend days.
    const days = (source: string): Proof => ({ kind: "calendar", country: "SA", date: "2027-02-22", source });
    expect(runs([days("Public holidays 2027")], "ar")).toEqual(["ltr"]);
    expect(runs([days("Unicode CLDR 48")], "ar")).toEqual([]);
    // Words of the window stay in the window's direction.
    expect([runs([call], "ur"), runs([call], "ar"), runs([call], "en")]).toEqual([["rtl"], ["rtl"], ["ltr"]]);
  });

  it("ends a file's name after any letter: kept whole, Quotation-v2 would leave nothing but the three points", () => {
    const quote = { quote: "Five thousand.", quote_lang: "en" } as const;
    const wholes = (lang: WindowLang, digits?: "local") => {
      const { container, unmount } = render(<Proofs lang={lang} digits={digits} proofs={[{ kind: "document", file_id: "f", name: "Quotation-v2 5,000.pdf", page: 2, ...quote }, { kind: "document", file_id: "g", name: "20261225_103000.pdf", ...quote }, { kind: "this_call", line_id: "them-4", start_ms: 320_000, end_ms: 322_000, said_by: "them", ...quote }]} />);
      const found = [...container.querySelectorAll(".mdc-source-from, .mdc-name")].map((el) => [plain(el.textContent), el.querySelectorAll(".mdc-whole").length]);
      const place = [...container.querySelectorAll(".mdc-source-place")].map((el) => el.querySelectorAll(".mdc-whole").length);
      unmount();
      return [found.slice(0, 2), place];
    };
    // The name keeps its own digits, also where the window writes others. A page and a minute stay whole.
    const names = [["Quotation-v2 5,000.pdf", 0], ["20261225_103000.pdf", 0]];
    expect([wholes("en"), wholes("ar", "local")]).toEqual([[names, [1, 1]], [names, [1, 1]]]);
  });

  it("writes a day of the calendar in the digits of the window, and what somebody said or wrote as it was", () => {
    const proofs: Proof[] = [{ kind: "calendar", country: "SA", date: "2027-02-22", source: "Public holidays 2027" }, { kind: "this_call", line_id: "them-4", start_ms: 320_000, end_ms: 322_000, said_by: "them", quote: "قبل ذلك 50%", quote_lang: "ar" }, { kind: "web", url: "https://3m.com/a", title: "VAT 15%", quote: "q", checked_at: "2026-12-25T11:09:41+03:00" }];
    const { container } = render(<Proofs lang="ar" digits="local" proofs={proofs} />);
    const [day, said, site] = [...container.querySelectorAll(".mdc-quote")].map((el) => plain(el.textContent));
    expect(day).toContain("٢٢");
    expect(day).not.toMatch(/[0-9]/);
    expect(said).toBe("“قبل ذلك 50%”");
    expect(site).toBe("3m.com");
  });

  it("names a document with its page", () => {
    expect(plain(proofText({ kind: "document", file_id: "f", name: "Quotation-v2.pdf", page: 2, quote: "q", quote_lang: "en" }, "ur")?.source)).toBe("Quotation-v2.pdf · صفحہ 2");
  });
});

describe("a sentence to say", () => {
  it.each(LANGS)("stands whole, in its own language, with its meaning and its sources: %s", (lang) => {
    const { container } = render(<div className="mdw">{says.map((say) => <SayCard key={say.id} say={say} lang={lang} digits="local" />)}</div>);
    for (const say of says) if (say.text) expect(container).toHaveTextContent(say.text);
    expect(container.querySelector(".mdc-say[lang='ur']")).toHaveAttribute("dir", "rtl");
    const sources = says.flatMap((say) => say.sources ?? []);
    expect(sources.length).toBeGreaterThan(1);
    expect(container.querySelectorAll(".mdc-proof")).toHaveLength(sources.length);
    expect(container.querySelector("[title], button, a")).toBeNull();
  });

  it("puts what it is given at the end of its title and of each source", () => {
    const answer = says.find((say) => say.sources?.length === 2)!;
    render(<SayCard say={answer} lang="en" actions={{ end: <button>Copy</button>, source: (n) => <button>Open {n}</button> }} />);
    expect(screen.getAllByRole("button").map((b) => b.textContent)).toEqual(["Copy", "Open 0", "Open 1"]);
  });
});

describe("what did I miss", () => {
  const missed = says.find((say): say is Missed => say.purpose === "missed")!;

  it("has the points of the last minute, each with whose line it is and when", () => {
    render(<SayCard say={missed} lang="ar" name="James" lineStart={(id) => (id === "them-233" ? 521_000 : undefined)} actions={{ source: (n) => <button>Open {n}</button> }} />);
    expect(screen.getByText(word("phone.missed", "ar"))).toBeInTheDocument();
    expect(screen.getAllByRole("listitem").map((point) => plain(point.textContent))).toEqual([
      "يسأل متى يبدأ العمل.قالها James · الدقيقة 8:41Open 0",
      "قلت إن فريقك جاهز يوم الأحد.قلتها أنتOpen 1",
      "يريد الشعار بلون أزرق.قالها JamesOpen 2",
    ]);
  });

  it("shows only its title where there is one line, never a point without who said it, and nothing when there is no point", () => {
    const { container, rerender } = render(<SayCard say={missed} lang="ar" name="James" row />);
    expect(plain(container.textContent)).toBe(word("phone.missed", "ar"));
    rerender(<SayCard say={{ ...missed, points: [] }} lang="ar" row />);
    expect(container).toBeEmptyDOMElement();
  });

  it("names the other side also while nobody knows their name", () => {
    for (const [lang, line_id, says] of [["ar", "them-236", "قالها الطرف الآخر"], ["en", "them-236", "The other side said"], ["ur", "me-128", "آپ نے کہا"]] as const) {
      const { container, unmount } = render(<SayCard say={{ ...missed, points: [{ line_id, text: "OK" }] }} lang={lang} />);
      expect(plain(container.querySelector(".mdc-point .mdc-small")?.textContent)).toBe(says);
      unmount();
    }
  });

  it("never shows more than three", () => {
    render(<SayCard say={{ ...missed, points: [...missed.points, ...missed.points] }} lang="en" />);
    expect(screen.getAllByRole("listitem")).toHaveLength(3);
  });

  it("has a calm sentence for a minute with nothing in it", () => {
    for (const lang of LANGS) expect(word("missed.nothing", lang)).not.toMatch(/error|wrong|sorry|خطأ|عذر|غلط|معذرت|!/i);
  });
});

describe("a card whose check is not good enough for customers yet", () => {
  const words = { en: "test", ar: "تجريبي", ur: "ٹیسٹ" } as const;

  it("says so behind its title, in the language of the window, also as one line, and is the same card otherwise", () => {
    const { trial, ...good } = card("1-deal-changed-on-trial");
    expect(trial).toBe(true);
    for (const lang of LANGS) {
      for (const row of [false, true]) {
        const shown = (c: AnyCard) => {
          const { container } = render(<CheckCardView card={c} lang={lang} row={row} />);
          const word = container.querySelector(".mdc-trial");
          const said = [word?.previousElementSibling?.className, word?.textContent];
          word?.remove();
          const rest = container.innerHTML;
          cleanup();
          return { said, rest };
        };
        const [tried, proven] = [shown(card("1-deal-changed-on-trial")), shown(good as CheckCard)];
        expect(tried.said).toEqual(["mdc-title", words[lang]]);
        expect(proven.said).toEqual([undefined, undefined]);
        expect(tried.rest).toBe(proven.rest);
      }
    }
  });

  it("stands on no other card of the contract", () => {
    for (const [name, c] of Object.entries(samples)) expect(trialOf(c, "en"), name).toBe(name === "1-deal-changed-on-trial" ? "test" : undefined);
  });
});
