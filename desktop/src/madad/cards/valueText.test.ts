import { describe, expect, it } from "vitest";
import type { CardValue } from "../store/events";
import type { WindowLang } from "../words";
import { dayText, timeText, valueText } from "./valueText";

const LANGS = ["en", "ar", "ur"] as const;
const inAll = (value: CardValue) => LANGS.map((lang) => valueText(value, lang));

interface Sample {
  data: { line: { facts: CardValue[] } };
}
const samples = import.meta.glob<Sample>("../../../../docs/madad-samples/kinds/*.json", { eager: true, import: "default" });

/** Every value of the contract's samples, by file, as the card writes it. */
const SAID: Record<string, readonly (readonly (string | undefined)[])[]> = {
  amount: [["4,000 riyals", "4,000 ريال", "4,000 ریال"], ["5,000 riyals", "5,000 ريال", "5,000 ریال"]],
  code: [["A-0042", "A-0042", "A-0042"]],
  date: [["15 January 2027", "15 يناير 2027", "15 جنوری 2027"], ["20 Ramadan", "20 رمضان", "20 رمضان"]],
  day: [["yesterday or tomorrow", "أمس أو غدًا", "کل (گزرا ہوا یا آنے والا)"]],
  duration: [["2 weeks", "أسبوعان", "2 ہفتے"]],
  event: [["after Eid", "بعد العيد", "عید کے بعد"]],
  month: [["December", "ديسمبر", "دسمبر"]],
  name: [["Khalid", "Khalid", "Khalid"]],
  not: [["not", "لا", "نہیں"], ["Sunday", "الأحد", "اتوار"]],
  number: [["3 pages", "3 pages", "3 pages"], ["950", "950", "950"]],
  per: [["500 riyals per month", "500 ريال في الشهر", "500 ریال فی مہینہ"], ["every month", "كل شهر", "ہر مہینے"]],
  percent: [["15%", "15%", "15%"]],
  prayer: [["after Maghrib", "بعد المغرب", "مغرب کے بعد"]],
  time: [["3:30 PM", "3:30 م", "3:30 PM"]],
  weekday: [["Friday", "الجمعة", "جمعہ"]],
  // Heard, but no engine could read it yet.
  word: [[undefined, undefined, undefined]],
  yesno: [["yes", "نعم", "ہاں"]],
};

describe("a value in words", () => {
  it("writes every value of the contract's samples", () => {
    const read = Object.fromEntries(Object.entries(samples).map(([path, sample]) => [path.replace(/^.*\/|\.json$/g, ""), sample.data.line.facts.map(inAll)]));
    expect(read).toEqual(SAID);
  });

  it.each<[number, string, string, string, string]>([
    [5000, "SAR", "5,000 SAR", "5,000 ريال", "5,000 ریال"],
    [5, "SAR", "5 SAR", "5 ريالات", "5 ریال"],
    [15, "SAR", "15 SAR", "15 ريالًا", "15 ریال"],
    [2, "SAR", "2 SAR", "2 ريال", "2 ریال"],
    [1250.5, "SAR", "1,250.50 SAR", "1,250.50 ريال", "1,250.50 ریال"],
    [5000, "QAR", "5,000 QAR", "5,000 ريال قطري", "5,000 قطری ریال"],
    [5, "QAR", "5 QAR", "5 ريالات قطرية", "5 قطری ریال"],
    [15, "AED", "15 AED", "15 درهمًا إماراتيًا", "15 اماراتی درہم"],
    [100000, "PKR", "100,000 PKR", "100,000 روبية باكستانية", "100,000 پاکستانی روپے"],
    [15, "INR", "15 INR", "15 روبية هندية", "15 بھارتی روپے"],
    [1, "riyal", "1 riyal", "1 ريال", "1 ریال"],
    [1, "rupee", "1 rupee", "1 روبية", "1 روپیہ"],
    [700, "CHF", "700 CHF", "700 CHF", "700 CHF"],
  ])("writes %d %s", (value, unit, ...texts) => {
    expect(inAll({ kind: "amount", value, unit })).toEqual(texts);
  });

  it("never lets another country's money look like the Saudi riyal", () => {
    for (const lang of LANGS) {
      const saudi = valueText({ kind: "amount", value: 5000, unit: "SAR" }, lang);
      for (const unit of ["QAR", "OMR", "YER"]) expect(valueText({ kind: "amount", value: 5000, unit }, lang), `${unit} ${lang}`).not.toBe(saudi);
    }
  });

  it.each<[number, "day" | "week" | "month" | "installment", string, string, string]>([
    [1, "week", "1 week", "أسبوع واحد", "1 ہفتہ"],
    [3, "installment", "3 installments", "3 أقساط", "3 قسطیں"],
    [10, "day", "10 days", "10 أيام", "10 دن"],
    [14, "day", "14 days", "14 يومًا", "14 دن"],
    [100, "day", "100 days", "100 يوم", "100 دن"],
    [1.5, "month", "1.5 months", "1.5 شهر", "1.5 مہینے"],
  ])("writes %d %s", (value, unit, ...texts) => {
    expect(inAll({ kind: "duration", value, unit })).toEqual(texts);
  });

  it("writes times and days of the month", () => {
    const time = (min: number, half?: "am" | "pm") => valueText({ kind: "time", value: { min, half } }, "en");
    expect([time(0, "am"), time(0, "pm"), time(5), time(719, "pm")]).toEqual(["12:00 AM", "12:00 PM", "12:05", "11:59 PM"]);
    const day = (n: number) => valueText({ kind: "date", value: { day: n } }, "en");
    expect([1, 2, 3, 4, 11, 12, 13, 21, 22, 23, 30, 31].map(day)).toEqual(["1st", "2nd", "3rd", "4th", "11th", "12th", "13th", "21st", "22nd", "23rd", "30th", "31st"].map((n) => `the ${n}`));
    expect(inAll({ kind: "date", value: { day: 15 } }).slice(1)).toEqual(["يوم 15", "15 تاریخ"]);
  });

  it("writes words such as Separate price in the window's language", () => {
    expect(inAll({ kind: "text", names: { en: "Separate price", ar: "سعر منفصل", ur: "الگ قیمت" } })).toEqual(["Separate price", "سعر منفصل", "الگ قیمت"]);
  });

  it("says nothing of a value it cannot read", () => {
    const broken = [
      { kind: "amount" }, { kind: "amount", value: null }, { kind: "amount", value: "5000", unit: "SAR" }, { kind: "amount", value: Infinity }, { kind: "percent", value: NaN },
      { kind: "month", value: 13 }, { kind: "month", value: 0 }, { kind: "date", value: { day: 32 } }, { kind: "date", value: { day: 5, month: 13 } }, { kind: "time", value: { min: 720 } },
      { kind: "weekday", value: "someday" }, { kind: "day", value: "constructor" }, { kind: "prayer", value: "toString" }, { kind: "name", value: "  " }, { kind: "text" }, { kind: "newer", value: 1 },
    ] as unknown as CardValue[];
    for (const value of broken) expect(inAll(value), JSON.stringify(value)).toEqual([undefined, undefined, undefined]);
  });
});

describe("a day and a time of the calendar", () => {
  const days = (iso: string, how?: Parameters<typeof dayText>[2]) => LANGS.map((lang: WindowLang) => dayText(iso, lang, how));

  it("writes the day with its weekday", () => {
    expect(days("2027-01-15")).toEqual(["Friday 15 January", "الجمعة 15 يناير", "جمعہ 15 جنوری"]);
    expect(days("2027-01-14", { short: true })).toEqual(["Thu 14 Jan", "الخميس 14 يناير", "جمعرات 14 جنوری"]);
    expect(dayText("2026-12-01", "en", { short: true, year: true })).toBe("Tue 1 Dec 2026");
    expect(dayText("2028-02-29", "en")).toBe("Tuesday 29 February");
    expect(days("2026-12-01", { short: true, weekday: false })).toEqual(["1 Dec", "1 ديسمبر", "1 دسمبر"]);
  });

  it("knows no day that does not exist", () => {
    for (const iso of ["2027-02-29", "2027-13-01", "2027-00-10", "2027-1-5", "", "2027-01-15T00:00"]) expect(days(iso), iso).toEqual([undefined, undefined, undefined]);
  });

  it("writes the time as the clock shows it", () => {
    expect(LANGS.map((lang) => timeText("17:20", lang))).toEqual(["5:20 PM", "5:20 م", "5:20 PM"]);
    expect(["00:00", "11:59", "12:00", "24:00", "7:05"].map((t) => timeText(t, "en"))).toEqual(["12:00 AM", "11:59 AM", "12:00 PM", undefined, undefined]);
  });
});
