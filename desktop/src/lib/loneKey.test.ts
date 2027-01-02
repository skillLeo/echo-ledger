import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { SAME_WORD_MS, createLoneKey } from "./loneKey";

beforeEach(() => vi.useFakeTimers());
afterEach(() => vi.useRealTimers());

/** Types a text as a person does, 150 ms a letter; how often its ? counted as the shortcut. */
function type(text: string, keys = createLoneKey()) {
  let done = 0;
  for (const key of text) {
    if (keys.press(key, false) && key === "?") done++;
    vi.advanceTimersByTime(150);
  }
  return done;
}

describe("a one-letter shortcut", () => {
  it("counts alone, at once; pressed twice at once it is one press", () => {
    expect([type("?"), type("??")]).toEqual([1, 1]);
  });

  it.each(["Northwind?", "What did we agree with Northwind?", "no?"])("never counts at the end of typed words: %s", (words) => {
    expect(type(words)).toBe(0);
  });

  it("counts again once the words are over", () => {
    const keys = createLoneKey();
    expect(type("Northwind?", keys)).toBe(0);
    vi.advanceTimersByTime(SAME_WORD_MS);
    expect(type("?", keys)).toBe(1);
  });

  it("after a field's letters it counts at once; the arrows, Enter and Esc are no letters", () => {
    const keys = createLoneKey();
    keys.press("o", true);
    keys.press("ArrowDown", false);
    expect(keys.press("?", false)).toBe(true);
  });
});
