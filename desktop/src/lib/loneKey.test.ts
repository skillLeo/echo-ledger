import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ALONE_MS, SAME_WORD_MS, createLoneKey } from "./loneKey";

beforeEach(() => vi.useFakeTimers());
afterEach(() => vi.useRealTimers());

/** Types a text as a person does, 150 ms a letter; N is the shortcut that starts something, ? one that acts at once. */
function type(text: string, keys = createLoneKey(), inField = false) {
  const done: string[] = [];
  for (const key of text) {
    const alone = keys.press(key, inField);
    if (alone && !inField && key.toLowerCase() === "n") keys.whenAlone(key, () => done.push("N"));
    if (alone && !inField && key === "?") done.push("?");
    vi.advanceTimersByTime(150);
  }
  vi.advanceTimersByTime(ALONE_MS);
  return done;
}

describe("a one-letter shortcut", () => {
  it("counts alone, a moment after its press; pressed twice at once it is one press", () => {
    expect(type("n")).toEqual(["N"]);
    expect(type("N")).toEqual(["N"]);
    expect(type("nn")).toEqual(["N"]);
    expect(type("?")).toEqual(["?"]);
  });

  it.each(["Northwind", "Client wants a new site", "What did we agree with Northwind?", "no", "in"])("never counts as a letter of typed words: %s", (words) => {
    expect(type(words)).toEqual([]);
  });

  it("counts again once the words are over", () => {
    const keys = createLoneKey();
    expect(type("Northwind", keys)).toEqual([]);
    vi.advanceTimersByTime(SAME_WORD_MS);
    expect(type("n", keys)).toEqual(["N"]);
  });

  it("a letter that goes on in a field makes the one before it a word too; after a field's letters a shortcut counts at once", () => {
    const keys = createLoneKey();
    const started = vi.fn();
    keys.press("N", false);
    keys.whenAlone("N", started);
    keys.press("o", true);
    vi.advanceTimersByTime(ALONE_MS);
    expect(started).not.toHaveBeenCalled();
    vi.advanceTimersByTime(SAME_WORD_MS);
    keys.press("o", true);
    expect(keys.press("n", false)).toBe(true);
  });

  it("the arrows, Enter and Esc are no letters", () => {
    const keys = createLoneKey();
    keys.press("ArrowDown", false);
    expect(keys.press("n", false)).toBe(true);
  });
});
