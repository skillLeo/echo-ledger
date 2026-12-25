import { describe, expect, it } from "vitest";
import { bidiRuns, isRtl, langProps } from "./bidi";

const isolated = (text: string) => bidiRuns(text, true).filter((r) => r.isolate).map((r) => r.text);

describe("bidiRuns", () => {
  it("puts each number and price of an Arabic row in its own run", () => {
    expect(isolated("الإيجار 7,000 درهم في الشهر.")).toEqual(["7,000"]);
    expect(isolated("الإيجار 7,000 أو 9,000؟ درهم.")).toEqual(["7,000", "9,000"]);
    expect(isolated("هل كانت 15% أم 50%؟")).toEqual(["15%", "50%"]);
    expect(isolated("من 5–10 أيام")).toEqual(["5–10"]);
  });

  it("keeps a sign and a currency with their number", () => {
    expect(isolated("السعر $5,000 فقط")).toEqual(["$5,000"]);
    expect(isolated("السعر 5,000€ فقط")).toEqual(["5,000€"]);
    expect(isolated("رقمي +971 55 123 4567 اتصل")).toEqual(["+971 55 123 4567"]);
  });

  it("keeps letters and digits of one word together", () => {
    expect(isolated("النسخة v2 جاهزة")).toEqual(["v2"]);
    expect(isolated("شركة B2B بعد COVID-19 مباشرة")).toEqual(["B2B", "COVID-19"]);
    expect(isolated("أرسل إلى info@harbor.com اليوم")).toEqual(["info@harbor.com"]);
  });

  it("keeps a Latin name of several words in one run, and a time with its colon", () => {
    expect(isolated("اتفقنا مع Harbor Foods الساعة 3:12")).toEqual(["Harbor Foods", "3:12"]);
    expect(isolated("نتكلم 5:20 PM في الرياض")).toEqual(["5:20 PM"]);
  });

  it("reads a list of numbers from the right: each is its own run", () => {
    expect(isolated("إما 15%، 50% أو 60%")).toEqual(["15%", "50%", "60%"]);
  });

  it("treats Eastern Arabic-Indic digits and their separators as one number", () => {
    expect(isolated("کل خرچہ ۷٬۰۰۰ روپے")).toEqual(["۷٬۰۰۰"]);
    expect(isolated("الإيجار ٩٬٠٠٠ درهم")).toEqual(["٩٬٠٠٠"]);
  });

  it("loses no character: the runs join back into the text", () => {
    for (const text of ["کل خرچہ 7,000 یا 60,000؟ روپے ہوگا۔", "السعر $5,000 (v2) - مع Harbor Foods."]) {
      expect(bidiRuns(text, true).map((r) => r.text).join("")).toBe(text);
    }
  });

  it("leaves a left-to-right row whole", () => {
    expect(bidiRuns("I can pay 15% first.", false)).toEqual([{ text: "I can pay 15% first.", isolate: false }]);
    expect(bidiRuns("", true)).toEqual([]);
  });
});

describe("langProps", () => {
  it("gives a row its direction and its face together", () => {
    expect(langProps("ar-SA")).toEqual({ lang: "ar-SA", dir: "rtl", "data-face": "ar" });
    expect(langProps("ur")).toEqual({ lang: "ur", dir: "rtl", "data-face": "ur" });
    expect(langProps("en-GB")).toEqual({ lang: "en-GB", dir: "ltr", "data-face": "latin" });
    expect(langProps("hi")).toMatchObject({ dir: "ltr", "data-face": "latin" });
    expect(langProps("fa")).toMatchObject({ dir: "rtl", "data-face": "ar" });
  });

  it("draws Urdu in Latin letters as Latin, never in the Urdu face", () => {
    expect(langProps("ur-Latn")).toEqual({ lang: "ur-Latn", dir: "ltr", "data-face": "latin" });
    expect(isRtl("ur-Latn")).toBe(false);
  });
});
