import { describe, expect, it } from "vitest";
import { bidiRuns, isRtl, langProps, localDigits, rowPieces } from "./bidi";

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

describe("rowPieces", () => {
  /** The pieces of a row: a run over several segments in brackets, with "|" where the look changes. */
  const pieces = (texts: string[], rtl = true) => rowPieces(texts, rtl).map(({ isolate, pieces: p }) => (isolate ? `[${p.map(({ text }) => text).join("|")}]` : p[0].text));

  it("keeps a name of two words in one run when only one of them wears a look", () => {
    expect(pieces(["معاہدہ Harbor ", "Foods", " کے ساتھ ہے"])).toEqual(["معاہدہ ", "[Harbor |Foods]", " کے ساتھ ہے"]);
    expect(rowPieces(["معاہدہ Harbor ", "Foods", " کے ساتھ ہے"], true)[1].pieces.map(({ of }) => of)).toEqual([0, 1]);
    expect(pieces(["السعر ", "5", ",000", " ريال"])).toEqual(["السعر ", "[5|,000]", " ريال"]);
  });

  it("leaves every segment one piece when no run goes over its border", () => {
    const price = ["أستطيع دفع ", "15%", " أولًا."];
    expect(pieces(price)).toEqual(price);
    expect(pieces(["I can pay ", "15", "%"], false)).toEqual(["I can pay ", "15", "%"]);
    expect(pieces(["", "كلمة"])).toEqual(["كلمة"]);
    expect(rowPieces([], true)).toEqual([]);
  });

  it("loses no letter and mixes up no segment, wherever the borders are", () => {
    const text = "اتفقنا مع Harbor Foods على 5,000 ريال (v2) الساعة 3:12 PM.";
    for (let a = 0; a <= text.length; a++) {
      for (let b = a; b <= text.length; b += 3) {
        const texts = [text.slice(0, a), text.slice(a, b), text.slice(b)];
        const all = rowPieces(texts, true).flatMap((group) => group.pieces);
        expect(texts.map((_, of) => all.filter((piece) => piece.of === of).map((piece) => piece.text).join(""))).toEqual(texts);
        expect(all.map(({ text: part }) => part).join("")).toBe(text);
      }
    }
  });
});

describe("localDigits", () => {
  it("writes the digits and signs of the row's own letters, one for one", () => {
    expect(localDigits("السعر 5,000 ريال، أو 15.5%.", "ar")).toBe("السعر ٥٬٠٠٠ ريال، أو ١٥٫٥٪.");
    expect(localDigits("کرایہ 7,000 ہے، 3:12 بجے", "ur")).toBe("کرایہ ۷٬۰۰۰ ہے، ۳:۱۲ بجے");
    for (const text of ["5,000.", "10, 20 (v2)", "+971 55 123"]) expect(localDigits(text, "ar")).toHaveLength(text.length);
  });

  it("leaves the end of a sentence, and a row in Latin letters, as they are", () => {
    expect(localDigits("دفعنا 50.", "ar")).toBe("دفعنا ٥٠.");
    expect(localDigits("We paid 5,000 (50%).", "latin")).toBe("We paid 5,000 (50%).");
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
