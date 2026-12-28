import { describe, expect, it } from "vitest";
import shared from "../../../../web/tests/Unit/Madad/Agreed/Support/private_calls.json";
import { whatNow, type Spoken } from "./best";
import { privateIn } from "./private";

const best = (lines: Spoken[]) => whatNow({ lines, price: { value: 5000, unit: "SAR" }, date: true, about: privateIn(lines) }).best;

describe("a call about health, a court case or bank codes", () => {
  it("never gets a summary marked, and hardly any other call is held back", () => {
    const calls = shared.calls as { id: string; private: boolean; lines: Spoken[] }[];
    expect(calls.length).toBe(300);
    expect(calls.filter((call) => call.private && best(call.lines) !== "keep").map(({ id }) => id)).toEqual([]);
    expect(calls.filter((call) => !call.private && best(call.lines) === "keep").length).toBeLessThanOrEqual(3);
  });

  it.each(shared.lines.map((row) => [row.id, row] as const))("is judged as the server judges it: %s", (_, { text, lang, about }) => {
    expect(privateIn([text].flat().map((one) => ({ text: one, lang })))).toBe(about);
  });

  it("is found in a call of three hours in a moment, also when it changes with every line", () => {
    const lines = Array.from({ length: 5000 }, (_, n) => ({ text: `The website is ${n} riyals and you get the first draft on Thursday`, lang: "en" }));
    const from = performance.now();
    expect(privateIn(lines)).toBeNull();
    const first = performance.now();
    for (let n = 0; n < 20; n++) privateIn(lines);
    expect(first - from).toBeLessThan(1500);
    expect((performance.now() - first) / 20).toBeLessThan(60);
  });
});
