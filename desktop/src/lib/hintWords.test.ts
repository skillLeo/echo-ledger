import { afterEach, describe, expect, it } from "vitest";
import { setLanguage } from "../i18n";
import { carriesNumber, hintLine, withoutNumbers } from "./hintWords";

const NOTHING = "Numbers are never suggested to the engine. This is saved, but not used for listening.";
const heard = (name: string) => `We listen for “${name}”. Numbers are never suggested to the engine.`;

afterEach(() => setLanguage("en", { root: false }));

describe("what is listened for when a name carries a number", () => {
  // The same rows as the web's HintLineTest.php and the phone's HintWordsTest.kt.
  it.each<[string, string | null]>([
    ["Studio 54", "Studio"], ["Omar 0500000000", "Omar"], ["Khalid (2)", "Khalid"], ["Al Noor ٥", "Al Noor"],
    ["10Pearls", ""], ["5,000", ""], ["٥٠٠٠", ""], ["Farah Khan", null], ["Khalid Three", null],
  ])("%s", (typed, name) => {
    expect(hintLine(typed)).toBe(name === null ? null : name === "" ? NOTHING : heard(name));
  });

  it("takes the number out with the signs that touch it, as the server does", () => {
    expect(["INV-2041", "Omar 0500, Ali", "24/7 Fitness", "$500", "Rate 15%", "Café ½ Société", "A 5"].map(withoutNumbers))
      .toEqual(["INV", "Omar Ali", "Fitness", "", "Rate", "Café Société", ""]);
  });

  it("says nothing without a number, or for a name no engine takes with or without it", () => {
    expect(["", "   ", "Farah", "Al Noor Al Sharqi Real Estate 7", `${"a".repeat(60)} 7`].map(hintLine)).toEqual([null, null, null, null, null]);
    expect(carriesNumber("Khalid Three")).toBe(false);
  });

  it("says it in Urdu, the name kept apart from the sentence", async () => {
    await setLanguage("ur", { root: false });
    expect(hintLine("Studio 54")).toMatch(/^ہم “\u2068Studio\u2069”/u);
    expect(hintLine("5,000")).toMatch(/^نمبر انجن کو/u);
  });
});
