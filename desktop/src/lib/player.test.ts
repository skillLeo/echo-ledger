import { describe, expect, it } from "vitest";
import { PLAYER_HINT, PLAYER_KEYS, activeIndex, activeWord, continuesTurn, findMatches, hasUncertainWords, markParts, newTerms, playerKey, saidBy, skipTarget, snippetParts, speakerLabels, speakerName, suggestionSpan, timelinePercent, UNCERTAIN_BELOW, uncertainWord, waveformBars } from "./player";
import { setNumbersKept } from "./hintWords.ts";

const segments = [
  { speaker: "Me", start_ms: 0, end_ms: 4_000 },
  { speaker: "Me", start_ms: 4_000, end_ms: 5_000 },
  { speaker: "Client", start_ms: 10_000, end_ms: 12_000 },
  { speaker: "Me", start_ms: 12_500, end_ms: 13_000 },
];

describe("transcript player helpers (B6)", () => {
  it("finds the line being played", () => {
    expect([-1, 0, 4_000, 9_999, 10_000, 60_000].map((t) => activeIndex([{ start_ms: 1 }, ...segments.slice(1)], t))).toEqual([-1, -1, 1, 1, 2, 3]);
    expect(activeIndex([], 5)).toBe(-1);
  });

  it("finds the word being spoken", () => {
    const words = [{ start_ms: 0 }, { start_ms: 400 }, { start_ms: 900 }];
    expect([0, 399, 400, 2_000].map((t) => activeWord(words, t))).toEqual([0, 0, 1, 2]);
    expect(activeWord(undefined, 10)).toBe(-1);
  });

  it("skips only silences longer than 1.5 s, landing just before the next line", () => {
    expect(skipTarget(segments, 2_000)).toBeNull(); // in speech
    expect(skipTarget(segments, 5_500)).toBe(9_800);
    expect(skipTarget(segments, 12_100)).toBeNull(); // 0.4 s to the next line
    expect(skipTarget(segments, 20_000)).toBeNull(); // after the last line
  });

  it("uses renamed speakers and groups turns", () => {
    expect(speakerName({ Client: "Jane" }, "Client")).toBe("Jane");
    expect(speakerName({ Client: "  " }, "Client")).toBe("Client");
    expect(speakerName(undefined, "Me")).toBe("Me");
    expect(segments.map((_, i) => continuesTurn(segments, i))).toEqual([false, true, false, false]);
    expect(speakerLabels(segments)).toEqual(["Me", "Client"]);
  });

  it("maps keys to player actions and leaves fields and controls alone", () => {
    expect(playerKey(" ", "DIV")).toBe("toggle");
    // J and K move through the list since v1.6 (P4.4); the player keeps Space and the arrows.
    expect(playerKey("K", "DIV")).toBeNull();
    expect(playerKey("j", "BUTTON")).toBeNull();
    expect(playerKey("l", "DIV")).toBeNull();
    expect(playerKey("ArrowLeft", "DIV", false, true)).toBe("back10");
    expect(playerKey("ArrowRight", "DIV", false, true)).toBe("forward10");
    expect(playerKey("ArrowLeft", "DIV")).toBe("back5");
    expect(playerKey("ArrowRight", "DIV")).toBe("forward5");
    expect(playerKey(" ", "BUTTON")).toBeNull();
    expect(playerKey("ArrowLeft", "AUDIO")).toBeNull();
    expect(playerKey("k", "TEXTAREA")).toBeNull();
    expect(playerKey("k", "DIV", true)).toBeNull();
    expect(playerKey("Enter", "DIV")).toBeNull();
  });

  it("places positions on the timeline", () => {
    expect([timelinePercent(0, 100), timelinePercent(50, 100), timelinePercent(150, 100), timelinePercent(5, 0)]).toEqual([0, 50, 100, 0]);
  });

  it("splits a snippet into highlighted parts by character, never by HTML", () => {
    expect(snippetParts("The <b>invoice</b> is due", [[7, 7]])).toEqual([
      { text: "The <b>", hit: false }, { text: "invoice", hit: true }, { text: "</b> is due", hit: false },
    ]);
    expect(snippetParts("قیمت ٹھیک ہے", [[5, 4]]).find((p) => p.hit)?.text).toBe("ٹھیک");
    expect(snippetParts("abc", [[10, 2]])).toEqual([{ text: "abc", hit: false }]);
  });

  it("suggests the names an edit added for the vocabulary, never a number while numbers are kept from the engines", () => {
    setNumbersKept(true);
    expect(newTerms("hello acme limited", "Hello Acme Ltd, see Farah at Q3.")).toEqual(["Ltd", "Farah"]);
    expect(newTerms("the price is 4,000 for you", "the price is 5,000 for Farah")).toEqual(["Farah"]);
    expect(newTerms("قیمت ٤٠٠٠", "قیمت ٥٠٠٠")).toEqual([]);
    setNumbersKept(false);
  });

  it("suggests the names and numbers an edit added for the vocabulary", () => {
    expect(newTerms("hello acme limited", "Hello Acme Ltd, see Farah at Q3.")).toEqual(["Ltd", "Farah", "Q3"]);
    expect(newTerms("same words", "same words")).toEqual([]);
    expect(newTerms("x", "A B C D E")).toEqual([]); // single letters are not terms
  });
});

describe("uncertain words", () => {
  it("marks a word below the threshold, never one without a score", () => {
    expect(uncertainWord({ confidence: 0.31 })).toBe(true);
    expect(uncertainWord({ confidence: UNCERTAIN_BELOW })).toBe(false);
    expect(uncertainWord({ confidence: 0.98 })).toBe(false);
    expect(uncertainWord({ confidence: null })).toBe(false);
    expect(uncertainWord({})).toBe(false);
  });

  it("finds a line with an uncertain word", () => {
    expect(hasUncertainWords({ words: [{ text: "a", start_ms: 0, end_ms: 1, confidence: 0.9 }, { text: "b", start_ms: 1, end_ms: 2, confidence: 0.2 }] })).toBe(true);
    expect(hasUncertainWords({ words: [{ text: "a", start_ms: 0, end_ms: 1 }] })).toBe(false);
    expect(hasUncertainWords({})).toBe(false);
  });
});

describe("the docked player's waveform", () => {
  const lines = [
    { channel: 1, speaker: "Me", start_ms: 0, end_ms: 10_000, text: "one two three four" },
    { channel: 2, speaker: "Client", start_ms: 20_000, end_ms: 40_000, text: "five six" },
  ];

  it("draws speech high, silence low, and colours a bar by the side that talks", () => {
    const bars = waveformBars(lines, 40_000, 4);
    expect(bars.map((b) => b.channel)).toEqual([1, 1, 2, 2]);
    expect(bars[1].level).toBe(0.1);
    for (const i of [0, 2, 3]) expect(bars[i].level).toBeGreaterThan(0.5);
    expect(bars.every((b) => b.level > 0 && b.level <= 1)).toBe(true);
  });

  it("draws nothing for an unknown length and ignores lines outside the recording", () => {
    expect(waveformBars(lines, 0)).toEqual([]);
    expect(waveformBars([{ channel: 1, speaker: "Me", start_ms: 50_000, end_ms: 60_000, text: "late" }], 40_000, 4).every((b) => b.level === 0.1)).toBe(true);
  });
});

describe("Find in a transcript", () => {
  it("finds every literal match, ignoring case, in reading order", () => {
    expect(findMatches(["Launch is soon", "the LAUNCH party, launch day"], "launch")).toEqual([
      { seg: 0, start: 0, length: 6 }, { seg: 1, start: 4, length: 6 }, { seg: 1, start: 18, length: 6 },
    ]);
    expect(findMatches(["a.b"], ".")).toEqual([{ seg: 0, start: 1, length: 1 }]);
    expect(findMatches(["anything"], "   ")).toEqual([]);
  });

  it("splits a line around its matches", () => {
    expect(markParts("the launch party", [{ seg: 0, start: 4, length: 6, index: 3 }])).toEqual([
      { text: "the ", match: null }, { text: "launch", match: 3 }, { text: " party", match: null },
    ]);
  });

  it("finds where a suggested fix's words are, or says they are gone", () => {
    expect(suggestionSpan("We use La Ravel here", "la ravel")).toEqual([7, 15]);
    expect(suggestionSpan("We use Laravel here", "la ravel")).toBeNull();
  });
});

describe("playerLength (E1)", () => {
  it("is the longest of the recording, the last line and the audio file, whatever the view", async () => {
    const { playerLength } = await import("./player");
    expect(playerLength(18_000, [{ end_ms: 12_000 }], null)).toBe(18_000);
    expect(playerLength(null, [{ end_ms: 12_000 }], null)).toBe(12_000);
    expect(playerLength(null, [], 42.4)).toBe(42_400);
    expect(playerLength(undefined, undefined, Number.NaN)).toBe(0);
    expect(playerLength(null, null, Infinity)).toBe(0);
  });

  it("MX-219: the length the server has stands from the start; the web view only guesses a file's while it loads (2:50, then 2:01, for a call of 1:23)", async () => {
    const { playerLength } = await import("./player");
    for (const guess of [null, 170, 121, 83.2]) expect(playerLength(83_000, [], guess), String(guess)).toBe(83_000);
    for (const guess of [170, 121]) expect(playerLength(83_000, [{ end_ms: 82_000 }], guess), `with its text, ${guess}`).toBe(83_000);
    // Without one from the server the file's own is all there is, and its last word counts.
    for (const [guess, ms] of [[170, 170_000], [83, 83_000]]) expect(playerLength(null, [], guess)).toBe(ms);
    expect(playerLength(0, [{ end_ms: 12_000 }], 42)).toBe(42_000);
    // A file a little longer than what was measured: the clock never passes the length beside it.
    expect(playerLength(83_000, [], 84.5, 84_100)).toBe(84_100);
    expect(playerLength(83_000, [{ end_ms: 84_000 }], null, 10_000)).toBe(84_000);
  });
});

describe("the player's keys as people read them (D-047)", () => {
  it("names exactly the keys playerKey answers, so tooltips, the hint and Help tell the truth", () => {
    const pressed: Record<string, [string, boolean]> = { Space: [" ", false], "←": ["ArrowLeft", false], "→": ["ArrowRight", false], "Shift+←": ["ArrowLeft", true], "Shift+→": ["ArrowRight", true] };
    for (const [action, label] of Object.entries(PLAYER_KEYS)) {
      const [key, shift] = pressed[label];
      expect(playerKey(key, "DIV", false, shift), label).toBe(action);
    }
    expect(PLAYER_HINT).toBe("Space plays · ← / → 5 s · Shift+← / Shift+→ 10 s");
    // J, K and L belong to the list (or nothing), never the player.
    for (const key of ["j", "k", "l", "J", "K", "L"]) expect(playerKey(key, "DIV")).toBeNull();
  });
});

describe("something a voice says, to know it by", () => {
  const said = (...lines: [string, string][]) => lines.map(([speaker, text]) => ({ speaker, text }));

  it("is its first line of a few words: a short answer tells nobody who it is", () => {
    const lines = said(["Speaker 2", "Good morning to all of you."], ["Speaker 1", "Yes."], ["Speaker 1", "  The price is 4,000 for now.  "], ["Speaker 1", "And this is a much longer line that comes later."]);
    expect(saidBy(lines, "Speaker 1")).toBe("The price is 4,000 for now.");
    expect(saidBy(lines, "Speaker 2")).toBe("Good morning to all of you.");
  });

  it("is the longest of short ones, the first of two alike, and nothing of a voice without a word", () => {
    expect(saidBy(said(["A", "Yes."], ["A", "That is right."], ["A", "I think so."]), "A")).toBe("That is right.");
    expect(saidBy(said(["A", "Yes."], ["A", "No."]), "A")).toBe("Yes.");
    expect(saidBy(said(["A", "  "]), "A")).toBe("");
    expect(saidBy([], "A")).toBe("");
  });

  it("is cut when it is very long", () => {
    const long = saidBy(said(["A", "word ".repeat(200)]), "A");
    expect(long.length).toBeLessThanOrEqual(141);
    expect(long).toMatch(/word…$/);
  });
});
