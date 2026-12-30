// A failed connection as the core tells it (DP-B8): one calm sentence by what went wrong, in the window's language,
// known here by its words; never the transport's text ("Network error: error sending request for url …").
import { afterEach, describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import CORE_WORDS from "../i18n/coreWords.json";
import ur from "../i18n/ur.json";
import { resetLanguageForTests, setLanguage } from "../i18n";
import { CONNECTION_WORDS, isAnswerLost, isConnectionText } from "./connection";
import { improveRefusal } from "./improve";

const URDU = ur as Record<string, string>;

describe("a failed connection, in the core's calm words", () => {
  afterEach(() => resetLanguageForTests());

  it("each sentence is the core's, a line it says in the window's language, with its Urdu", () => {
    const core = readFileSync(resolve(__dirname, "../../src-tauri/src/error.rs"), "utf8");
    for (const sentence of CONNECTION_WORDS) {
      expect(core).toContain(`"${sentence}"`);
      expect(CORE_WORDS).toContain(sentence);
      expect(URDU[sentence], sentence).toMatch(/[\u0600-\u06FF]/);
    }
    expect(new Set(CONNECTION_WORDS).size).toBe(CONNECTION_WORDS.length);
    // People never read the transport's words: the core's error says no "Network error".
    expect(core).not.toContain('#[error("Network error');
  });

  it("knows each sentence in English, and in Urdu once the window is in Urdu", async () => {
    for (const sentence of CONNECTION_WORDS) expect(isConnectionText(sentence)).toBe(true);
    expect(isConnectionText(` ${CONNECTION_WORDS[0]}\n`)).toBe(true);
    expect(isConnectionText(URDU[CONNECTION_WORDS[0]])).toBe(false);
    await setLanguage("ur", { root: false });
    for (const sentence of CONNECTION_WORDS) {
      expect(isConnectionText(URDU[sentence])).toBe(true);
      // Before the core has the window's Urdu it still says its English.
      expect(isConnectionText(sentence)).toBe(true);
    }
  });

  it("after two of them the server may have done what was asked: it was reached, only its answer didn't come", async () => {
    const lost = CONNECTION_WORDS.filter((sentence) => isAnswerLost(sentence));
    expect(lost).toEqual(["The server took too long to answer. Try again in a moment.", "The connection to the server was lost. Try again."]);
    expect(isAnswerLost(URDU[lost[0]])).toBe(false);
    expect(isAnswerLost("The server is busy. Try again in 30 s.")).toBe(false);
    await setLanguage("ur", { root: false });
    expect(CONNECTION_WORDS.filter((sentence) => isAnswerLost(URDU[sentence]))).toEqual(lost);
    expect(CONNECTION_WORDS.filter((sentence) => isAnswerLost(sentence))).toEqual(lost);
  });

  it("no other failure is taken for one", () => {
    for (const text of ["", "Network error: dns error", "Server returned 502: Bad gateway", "The server is busy. Try again in 30 s.",
      "You're offline. Send it again when you're back online.", "EchoLedger couldn't reach the server. You can still start a new session."]) {
      expect(isConnectionText(text), text).toBe(false);
    }
  });

  it("Improve calls every such failure offline, in either language", async () => {
    expect(CONNECTION_WORDS.map(improveRefusal)).toEqual(CONNECTION_WORDS.map(() => "offline"));
    await setLanguage("ur", { root: false });
    expect(CONNECTION_WORDS.map((sentence) => improveRefusal(new Error(URDU[sentence])))).toEqual(CONNECTION_WORDS.map(() => "offline"));
  });
});
