import { describe, expect, it } from "vitest";
import { reach } from "./reach";

describe("how far a word reaches under the line", () => {
  it("is deepest in Arabic where a last ي has its two dots, and no deeper than the word needs", () => {
    expect(["فريقي", "علي،", "إلى", "شيء", "جارٍ"].map((w) => reach(w, "ar"))).toEqual([0.45, 0.45, 0.38, 0.52, 0.63]);
    // The tooth of these letters pushes the ي behind it down.
    expect(["الأساسي", "شخصي", "ماضي", "سياسي،"].map((w) => reach(w, "ar"))).toEqual([0.52, 0.52, 0.52, 0.52]);
    expect(["المبلغ", "صحيح", "اليوم", "يناير", "7,000 أو 9,000؟"].map((w) => reach(w, "ar"))).toEqual([0.31, 0.31, 0.31, 0.31, 0.31]);
  });

  it("looks at every word of what is in doubt, not only at the last one", () => {
    expect(reach("فريقي الجديد", "ar")).toBe(0.45);
    expect(reach("کام ہوگا", "ur")).toBe(0.66);
  });

  it("is deeper in Urdu, most of all under م and ے", () => {
    expect(["ٹیم", "کام", "پیچھے", "چاہیے", "قابلِ"].map((w) => reach(w, "ur"))).toEqual([0.66, 0.66, 0.66, 0.66, 0.69]);
    expect(["لڑکی", "صحیح", "مکان"].map((w) => reach(w, "ur"))).toEqual([0.56, 0.56, 0.56]);
  });

  it("is nothing under numbers and Latin words, in every row", () => {
    for (const face of ["ar", "ur", "latin"] as const) expect(["15%", "7,000", "٥٬٠٠٠", "۵٬۰۰۰", "Harbor Foods"].map((w) => reach(w, face))).toEqual([0, 0, 0, 0, 0]);
  });

  it("knows an Arabic name in an English row, which is drawn in the Arabic face", () => {
    expect(reach("علي", "latin")).toBe(0.45);
  });
});
