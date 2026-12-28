import { readFileSync } from "node:fs";
import { describe, expect, it } from "vitest";
import { devanagariToUrdu, hasDevanagari } from "./devanagari";

describe("Hindi letters in live captions", () => {
  it("writes common Urdu speech in Urdu script", () => {
    expect(devanagariToUrdu("आप कैसे हैं")).toBe("آپ کیسے ہیں");
    expect(devanagariToUrdu("मैं ठीक हूँ")).toBe("میں ٹھیک ہوں");
    expect(devanagariToUrdu("क्या बात है")).toBe("کیا بات ہے");
    expect(devanagariToUrdu("नहीं")).toBe("نہیں");
    expect(devanagariToUrdu("ज़रूर")).toBe("زرور");
  });

  it("keeps English words, Urdu script and digits, and turns the danda into an Urdu full stop", () => {
    expect(devanagariToUrdu("meeting कल है।")).toBe("meeting کل ہے۔");
    expect(devanagariToUrdu("آپ کیسے ہیں")).toBe("آپ کیسے ہیں");
    expect(devanagariToUrdu("१२३")).toBe("123");
    expect(hasDevanagari("hello")).toBe(false);
  });
});

// The phone and the Rust core write the same letters. The core reads this file's table itself (services/madad-ear/tests/heard.rs).
describe("the phone's copy of the table", () => {
  const here = readFileSync("src/lib/devanagari.ts", "utf8");
  const phone = readFileSync("../mobile/app/src/main/java/com/echoledger/mobile/core/Devanagari.kt", "utf8");
  const quoted = (text: string) => [...text.matchAll(/["']([^"']+)["']/g)].map((found) => found[1].normalize("NFC"));
  const table = (source: string, start: string, end: string) => {
    const from = source.indexOf(start);
    expect(from, start).toBeGreaterThan(-1);
    const words = quoted(source.slice(from, source.indexOf(end, from)));
    return new Map(words.flatMap((word, at) => (at % 2 === 0 ? [[word, words[at + 1]] as const] : [])));
  };

  it.each(["CONSONANTS", "VOWEL_START", "VOWEL_INSIDE"])("has the same letters: %s", (name) => {
    const [ours, theirs] = [table(here, `const ${name}`, "};"), table(phone, `val ${name}`, "\n    )")];
    expect(theirs.size).toBeGreaterThan(10);
    // A letter with a dot that has no line of its own is written as the one without it.
    const written = (letters: Map<string, string>, letter: string) => letters.get(letter) ?? letters.get(letter.replace("़", ""));
    for (const letter of new Set([...ours.keys(), ...theirs.keys()])) {
      expect(written(theirs, letter), letter).toBe(written(ours, letter));
    }
  });

  it("writes the vowel signs and marks in the same way", () => {
    const lines = (source: string, sign: RegExp) => source.split("\n").filter((line) => sign.test(line)).map((line) => quoted(line.replace(/\/\/.*/, "")).join(" "));
    const ours = lines(here, /^\s*case "/);
    expect(ours.length).toBeGreaterThan(9);
    expect(lines(phone, /^\s*ch == '/)).toEqual(ours);
  });
});
