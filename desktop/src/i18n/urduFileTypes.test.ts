// BW-80: in Urdu a file type after Urdu words read backwards, "(docx.)" for "(.docx)". In a right-to-left line the
// brackets and the dot take the direction of the Urdu word before them, so the dot lands after the extension. The Urdu
// catalogue keeps each such word in a left-to-right isolate (U+2066 … U+2069), as the web's does, so every place that
// shows it reads "(.docx)": the Library's Export menus, a recording's Export, the meeting packs and classic's lists.
import { describe, expect, it } from "vitest";
import ur from "./ur.json";

const LRI = "\u2066";
const PDI = "\u2069";
const OPENERS = new Set([LRI, "\u2067", "\u2068"]);

/** A character's strong direction: "L" for a letter of a left-to-right script, "R" for an Arabic or Hebrew one, else none. */
const strong = (char: string) => (/\p{L}/u.test(char) ? (/[\p{Script=Arabic}\p{Script=Hebrew}]/u.test(char) ? "R" : "L") : null);

/**
 * The words led by a dot in an Urdu line (a file type, "(.docx)", or an address ending, ".edu.pk") that a right-to-left
 * line draws with the dot at the far end. The bidi algorithm gives the dot the direction of the strong letter before it:
 * a Latin letter keeps it in front ("Word (.docx)"); an Urdu one turns it ("(docx.)"), and so does none (the line starts
 * right to left). A word inside a left-to-right isolate keeps its dot; outside it, the isolate counts as one neutral
 * character, as the bidi algorithm reads it.
 */
const turnedDots = (line: string) => {
  const outside = line.replace(/[\u2066-\u2068][^\u2069]*\u2069/gu, " ");
  const turned: string[] = [];
  for (const word of outside.matchAll(/(?<![A-Za-z0-9_./@])\.:?[A-Za-z][A-Za-z0-9.]*/gu)) {
    const before = [...outside.slice(0, word.index)].reverse().map(strong).find((direction) => direction !== null) ?? null;
    if (before !== "L") turned.push(word[0].replace(/\.+$/, ""));
  }
  return turned;
};

const catalogue = Object.entries(ur as Record<string, string>);

describe("Urdu file types read the right way round", () => {
  it("tells a dot that a right-to-left line turns from one it keeps", () => {
    expect(turnedDots("ورڈ (.docx)")).toEqual([".docx"]);
    expect(turnedDots(`ورڈ ${LRI}(.docx)${PDI}`)).toEqual([]);
    expect(turnedDots("آڈیو (.:extension)")).toEqual([".:extension"]);
    // A Latin word before it keeps the dot in front; a file name or an address has no dot of its own to turn.
    expect(turnedDots("صرف PDF، Word (.docx)، ٹیکسٹ")).toEqual([]);
    expect(turnedDots("ZIP میں transcript.md اور name@university.edu")).toEqual([]);
    // At the start of the line, and after an Urdu word in a list.
    expect(turnedDots(".edu، .edu.pk اور")).toEqual([".edu"]);
    expect(turnedDots("جیسے name@university.edu، .edu.pk یا .ac.uk۔")).toEqual([".ac.uk"]);
  });

  it("keeps every dot-led word in the Urdu catalogue in front of its word", () => {
    expect(catalogue.filter(([, value]) => turnedDots(value).length > 0).map(([key]) => key)).toEqual([]);
  });

  it("gives each Export format and meeting pack named in Urdu its file type in one left-to-right isolate", () => {
    const types = catalogue.filter(([key, value]) => /\(\.[a-z]+\)$/.test(key) && /^\p{Script=Arabic}/u.test(value));
    expect(types.map(([key]) => key).sort()).toEqual([
      "Markdown (.md)", "Meeting pack (.zip)", "Meeting pack with audio (.zip)", "Subtitles (.srt)", "Text (.txt)", "Web subtitles (.vtt)", "Word (.docx)",
    ]);
    for (const [key, value] of types) {
      const type = /\(\.[a-z]+\)$/.exec(key)![0];
      expect(value, key).toMatch(new RegExp(`^\\p{Script=Arabic}[^${LRI}]* ${LRI}${type.replace(/[().]/g, "\\$&")}${PDI}$`, "u"));
    }
  });

  it("closes every isolate a line opens, and never one it didn't", () => {
    const unclosed = catalogue.filter(([, value]) => {
      let open = 0;
      for (const char of value) {
        if (OPENERS.has(char)) open++;
        if (char === PDI && --open < 0) return true;
      }
      return open !== 0;
    }).map(([key]) => key);
    expect(unclosed).toEqual([]);
  });
});
