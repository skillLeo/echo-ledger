import { describe, expect, it } from "vitest";
import shared from "../../../../services/madad-core/data/agreed_page.json";
import web from "../../../../web/tests/Unit/Madad/Agreed/Support/draft_cases.json";
import words from "../../../../tokens/words/now.json";
import { word } from "../words";
import { whatNow, type Spoken, type Why } from "./best";
import { say, type NowKey } from "./words";

interface Case {
  id: string;
  call: { lines: Spoken[]; price?: [number, string]; date?: boolean; task?: boolean; private?: boolean; about?: string; office?: boolean; country?: string };
  choice: string;
  reason: string;
}
const WHY: Record<string, Why> = {
  "private call": "private", "private subject": "private", "no price, date or task": "nothing", "only one side was recorded": "oneSide", "needs an official office to sign": "office",
  "you talked about signing": "signing", "big amount": "big", "price or date": "price", "a task": "task",
};
const CASES = [...shared.recommend, ...web.recommend] as unknown as Case[];

describe("the best way after a call", () => {
  it.each(CASES.map((one) => [one.id, one] as const))("is the one of the web's page: %s", (_, { call: { price, lines, ...call }, choice, reason }) => {
    // The "not" of a line comes with its facts, from the shared reader; here only this one has it.
    const said = lines.map((line) => ({ ...line, not: / don't /.test(line.text) }));
    expect(whatNow({ ...call, lines: said, price: price && { value: price[0] / 100, unit: price[1] } })).toEqual({ best: choice, why: WHY[reason] });
  });
  it("has all the cases of both files", () => expect(CASES.length).toBeGreaterThanOrEqual(21));

  it("knows the money of the country also when nobody named the country with it", () => {
    const lines = [{ side: "me", lang: "en", text: "a" }, { side: "them", lang: "en", text: "b" }];
    expect(whatNow({ lines, price: { value: 60000, unit: "dirham" }, country: "AE" }).why).toBe("big");
    expect(whatNow({ lines, price: { value: 100000, unit: "riyal" }, country: "SA" }).why).toBe("big");
    expect(whatNow({ lines, price: { value: 100000, unit: "riyal" }, country: "QA" }).why).toBe("price");
  });
});

describe("the words of What now?", () => {
  it("stand in three languages, and the assistant's name in none of them", () => {
    for (const [key, texts] of Object.entries(words.words)) {
      for (const lang of ["en", "ar", "ur"] as const) {
        expect(texts[lang].trim(), `${key}.${lang}`).not.toBe("");
        expect(texts[lang], `${key}.${lang}`).not.toContain(word("brand.assistant", lang));
        expect(say(key as NowKey, lang, { name: "N", value: "V", time: "T", what: "W" }), `${key}.${lang}`).not.toMatch(/[{}]/);
      }
    }
  });
});
