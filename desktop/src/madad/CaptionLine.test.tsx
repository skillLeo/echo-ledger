import { fireEvent, render } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { CaptionLine, type PaintedLine } from "./CaptionLine";

const draw = (line: PaintedLine) => render(<CaptionLine line={line} />).container.querySelector<HTMLElement>(".mdw-line")!;
const theirs: PaintedLine = {
  side: "them",
  uiLang: "ar",
  small: { lang: "en", segments: [{ text: "I can pay " }, { text: "fifteen", look: "checking" }, { text: " percent first." }] },
  big: { lang: "ar", segments: [{ text: "أستطيع دفع " }, { text: "15%", look: "checking" }, { text: " أولًا." }] },
  note: { kind: "listening" },
};

afterEach(() => void vi.restoreAllMocks());

describe("a caption line", () => {
  it("draws theirs with their words above and your language below", () => {
    const rows = [...draw(theirs).children].map((el) => el.className.split(" ")[0]);
    expect(rows).toEqual(["mdw-small", "mdw-big", "mdw-note"]);
  });

  it("draws yours the other way round, with who hears the small words", () => {
    const line = draw({ side: "me", uiLang: "ar", hearsName: "James", big: { lang: "ar", segments: [{ text: "بعد المغرب." }] }, small: { lang: "en", segments: [{ text: "After 5:20 PM." }] } });
    expect([...line.children].map((el) => el.className)).toEqual(["mdw-big", "mdw-small"]);
    const small = line.querySelector<HTMLElement>(".mdw-small")!;
    expect(small.dir).toBe("rtl");
    expect(small.querySelector(".mdw-hears")!.textContent).toContain("James");
    // The words' own letters decide how high the row is, not the name's.
    expect([small.dataset.face, small.dataset.words]).toEqual(["ar", "latin"]);
    const heard = small.querySelector<HTMLElement>("bdi[lang=en]")!;
    expect([heard.dir, heard.textContent]).toEqual(["ltr", "After 5:20 PM."]);
  });

  it("says who hears it only with the first word that is translated, in the row that kept its place for it", () => {
    const mine: PaintedLine = { side: "me", uiLang: "ur", hearsName: "James", smallFirst: true, big: { lang: "ar", segments: [{ text: "اتفقنا" }] }, small: { lang: "en", segments: [] } };
    const [before, after] = [mine, { ...mine, small: { lang: "en", segments: [{ text: "We agreed" }] } }].map((line) => draw(line).querySelector<HTMLElement>(".mdw-small")!);
    expect([before.textContent, before.querySelector(".mdw-hears")]).toEqual(["", null]);
    expect(after.textContent).toMatch(/James.* We agreed$/);
    // What decides how high the row is stays the same.
    expect({ ...before.dataset }).toEqual({ ...after.dataset });
    expect([before.dir, before.lang]).toEqual([after.dir, after.lang]);
  });

  it("keeps each row in its own language's direction, so English under Arabic keeps its full stop at the end", () => {
    const line = draw(theirs);
    expect(line.querySelector<HTMLElement>(".mdw-small")!.dir).toBe("ltr");
    expect(line.querySelector<HTMLElement>(".mdw-big")!.dir).toBe("rtl");
    expect(line.dataset.bigDir).toBe("rtl");
  });

  it("puts a number inside Arabic in its own bdi and changes no letter of the text", () => {
    const big = draw(theirs).querySelector<HTMLElement>(".mdw-big")!;
    expect(big.querySelector("bdi")!.textContent).toBe("15%");
    expect(big.textContent).toBe("أستطيع دفع 15% أولًا.");
  });

  it("keeps the order of a Latin name when only one of its words wears a look", () => {
    const line = draw({ ...theirs, note: undefined, uiLang: "ur", big: { lang: "ur", segments: [{ text: "معاہدہ Harbor " }, { text: "Foods", look: "unsure" }, { text: " کے ساتھ ہے" }] } });
    const name = line.querySelector<HTMLElement>(".mdw-big bdi")!;
    expect([name.textContent, name.querySelector("[data-look=unsure]")!.textContent, name.querySelectorAll("bdi").length]).toEqual(["Harbor Foods", "Foods", 0]);
    expect(line.querySelector(".mdw-big")!.textContent).toBe("معاہدہ Harbor Foods کے ساتھ ہے");
  });

  it("writes ٠-٩ in an Arabic row and in the note when the user wants them, and never in an English one", () => {
    const line = draw({ ...theirs, localDigits: true, note: { kind: "clear", value: "50%" }, small: { lang: "en", segments: [{ text: "I can pay 15% first." }] } });
    expect([...line.children].map((el) => el.textContent)).toEqual(["I can pay 15% first.", "أستطيع دفع ١٥٪ أولًا.", "واضح. صارت ٥٠٪."]);
  });

  it("puts the small row above on both sides when everybody stands in one column", () => {
    const line = draw({ side: "me", uiLang: "ar", smallFirst: true, big: { lang: "ar", segments: [{ text: "بعد المغرب." }] }, small: { lang: "en", segments: [{ text: "After 5:20 PM." }] } });
    expect([...line.children].map((el) => el.className)).toEqual(["mdw-small", "mdw-big"]);
  });

  it("lets one number carry its look itself, so the box around a corrected one is drawn in one piece", () => {
    const line = draw({ ...theirs, note: { kind: "clear", value: "50%" }, big: { lang: "ar", segments: [{ text: "أستطيع دفع " }, { text: "50%", corrected: true }, { text: " أولًا." }] } });
    const changed = line.querySelector<HTMLElement>(".mdw-big [data-corrected]")!;
    expect([changed.tagName, changed.children.length, changed.textContent]).toEqual(["BDI", 0, "50%"]);
    expect(line.querySelector(".mdw-big")!.textContent).toBe("أستطيع دفع 50% أولًا.");
  });

  it("says each look with a shape or a word as well as its colour", () => {
    expect(draw(theirs).querySelector("[data-look=checking]")).not.toBeNull();
    expect(draw(theirs).querySelector(".mdw-note")!.textContent).toBe("أستمع مرة أخرى");
    const agreed = draw({ ...theirs, note: undefined, big: { lang: "ar", segments: [{ text: "50%", mark: "agreed" }] } });
    expect(agreed.querySelector(".mdw-big [data-mark=agreed] svg.mdw-tick")).not.toBeNull();
  });

  it("says what is wrong with a price only one engine heard, and with a translation, in words", () => {
    expect(draw({ ...theirs, note: { kind: "notChecked" } }).querySelector(".mdw-note")!.textContent).toBe("لم يتم التأكد منه");
    expect(draw({ ...theirs, uiLang: "en", note: { kind: "translation", value: "nine thousand" } }).querySelector(".mdw-note")!.textContent).toBe("Translation may be wrong. Original: nine thousand");
    expect(draw({ ...theirs, uiLang: "en", note: { kind: "translation" } }).querySelector(".mdw-note")!.textContent).toBe("Translation may be wrong");
  });

  it("keeps the place of a row that has no words yet, and of a line that was taken back", () => {
    const early = draw({ ...theirs, note: undefined, big: { lang: "ar", segments: [] } });
    expect(early.querySelector(".mdw-big")!.textContent).toBe("");
    const gone = draw({ ...theirs, gone: true });
    expect([...gone.children].map((el) => el.className)).toEqual(["mdw-small", "mdw-big"]);
    expect(gone.dataset.gone).toBe("");
    expect(gone.getAttribute("aria-hidden")).toBe("true");
  });

  it("shows the end of a long line in smaller letters: … before each row, for the eye only", () => {
    const mine: PaintedLine = { side: "me", uiLang: "ar", letters: 0.75, big: { lang: "ar", isEnd: true, segments: [{ text: "بعد المغرب." }] }, small: { lang: "en", isEnd: true, segments: [{ text: "After 5:20 PM." }] } };
    const line = draw(mine);
    expect([...line.querySelectorAll(".mdw-cut")].map((el) => [el.textContent, el.getAttribute("aria-hidden"), el.closest("bdi")])).toEqual([["…", "true", null], ["…", "true", null]]);
    // On the row that is drawn with it, not on the line: a line hands nothing down (captions/handedDown.test.ts).
    expect([line, line.querySelector<HTMLElement>(".mdw-big")!].map((el) => el.style.getPropertyValue("--mdw-letters"))).toEqual(["", "0.75"]);
    expect([draw(theirs).querySelector(".mdw-cut"), draw(theirs).getAttribute("style"), draw(theirs).querySelector(".mdw-big")!.getAttribute("style")]).toEqual([null, null, null]);
  });

  it("opens with a click where it can, but not with the one that ends the marking of its words", () => {
    const onOpen = vi.fn();
    const line = render(<CaptionLine line={theirs} onOpen={onOpen} />).container.querySelector<HTMLElement>(".mdw-line")!;
    const marked = vi.spyOn(window, "getSelection").mockReturnValue({ isCollapsed: false } as Selection);
    fireEvent.click(line);
    expect(onOpen).not.toHaveBeenCalled();
    marked.mockReturnValue({ isCollapsed: true } as Selection);
    fireEvent.click(line);
    expect([onOpen.mock.calls.length, line.dataset.opens, draw(theirs).dataset.opens]).toEqual([1, "", undefined]);
  });

  it("draws Urdu in Latin letters from left to right, never in the Urdu face", () => {
    const big = draw({ ...theirs, big: { lang: "ur-Latn", segments: [{ text: "Kiraya 7,000 hai." }] } }).querySelector<HTMLElement>(".mdw-big")!;
    expect([big.dir, big.dataset.face]).toEqual(["ltr", "latin"]);
  });

  it("shows the new value when a word was corrected, and only the word when nothing changed", () => {
    expect(draw({ ...theirs, note: { kind: "clear", value: "9,000" } }).querySelector(".mdw-note")!.textContent).toBe("واضح. صارت 9,000.");
    expect(draw({ ...theirs, note: { kind: "clear" } }).querySelector(".mdw-note")!.textContent).toBe("واضح");
  });
});
