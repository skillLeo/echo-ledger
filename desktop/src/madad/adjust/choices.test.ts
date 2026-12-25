import { beforeEach, describe, expect, it, vi } from "vitest";
import { asChoices, changed, KEPT_KEY, keepChoices, NORMAL, normalLetters, readChoices, splitWithin } from "./choices";

beforeEach(() => localStorage.clear());

describe("the call window's choices", () => {
  it("are the normal ones at first, and are there again after a restart", () => {
    expect(readChoices()).toEqual(NORMAL);
    const mine = changed(NORMAL, { layout: "focus", letters: 38, split: 0.5, digits: "local", theme: "light", panel: false });
    keepChoices(mine);
    expect(readChoices()).toEqual(mine);
  });

  it("lose only the field that is broken", () => {
    localStorage.setItem(KEPT_KEY, JSON.stringify({ layout: "circle", letters: "big", split: 0.4, digits: "local", theme: 7, check: "yes", say: false, later: true }));
    expect(readChoices()).toEqual({ ...NORMAL, split: 0.4, digits: "local", say: false });
    localStorage.setItem(KEPT_KEY, "{not json");
    expect(readChoices()).toEqual(NORMAL);
    for (const odd of [null, 3, "text", []]) expect(asChoices(odd)).toEqual(NORMAL);
  });

  it("bring every number back into its limits", () => {
    expect([10, 23, 31, 99].map((letters) => asChoices({ letters }).letters)).toEqual([22, 24, 32, 44]);
    expect([-1, 0.25, 0.41, 2].map((split) => asChoices({ split }).split)).toEqual([0.25, 0.25, 0.41, 0.6]);
    expect([asChoices({ letters: Number.NaN }).letters, asChoices({ split: Number.NaN }).split]).toEqual([null, NORMAL.split]);
  });

  it("give no side less than 240 px, whatever share was kept", () => {
    expect([splitWithin(0.25, 1116), splitWithin(0.25, 800), splitWithin(0.6, 560), splitWithin(0.36, 400), splitWithin(0.36, 0)]).toEqual([0.25, 0.3, 1 - 240 / 560, 0.5, 0.36]);
  });

  it("always leave the original or the translation on", () => {
    const onlyOriginal = changed(NORMAL, { translation: false });
    expect([onlyOriginal.original, onlyOriginal.translation]).toEqual([true, false]);
    expect(changed(onlyOriginal, { original: false })).toMatchObject({ original: false, translation: true });
    const onlyTranslation = changed(NORMAL, { original: false });
    expect(changed(onlyTranslation, { translation: false })).toMatchObject({ original: true, translation: false });
    expect(asChoices({ original: false, translation: false })).toMatchObject({ original: false, translation: true });
  });

  it("know the size of a line before anybody moves the slider", () => {
    expect([normalLetters("ar"), normalLetters("en"), normalLetters("ur")]).toEqual([30, 30, 26]);
  });

  it("still hold when this computer keeps nothing", () => {
    const full = vi.spyOn(Storage.prototype, "setItem").mockImplementation(() => { throw new Error("full"); });
    expect(() => keepChoices(NORMAL)).not.toThrow();
    full.mockRestore();
  });
});
