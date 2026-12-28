import { render } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { CaptionLine, type PaintedLine, type Row } from "../CaptionLine";
import { word } from "../words";
import { firstRow, fitted, screenRows, shorter, WHOLE, type Fit } from "./fitLine";

/** So many letters have room beside each other. */
const WIDE = 20;
const HIGH = { small: 20, big: 40 };
/** Above the words of a big row. */
const PAD = 10;

const isBig = (row: Element) => row.classList.contains("mdw-big");
const highOf = (row: Element) => (isBig(row) ? HIGH.big : HIGH.small);

/** The row on the screen that each letter stands in. jsdom does not lay out words. */
function placed(row: Element) {
  const letters: { node: Text; at: number }[] = [];
  const texts = document.createTreeWalker(row, NodeFilter.SHOW_TEXT);
  for (let node = texts.nextNode() as Text | null; node; node = texts.nextNode() as Text | null) {
    // It hangs before the first row and takes no room.
    if (!node.parentElement!.closest(".mdw-cut")) for (let at = 0; at < node.data.length; at++) letters.push({ node, at });
  }
  const text = letters.map(({ node, at }) => node.data[at]).join("");
  const rows: number[] = [];
  let [y, x] = [0, 0];
  for (const [word] of text.matchAll(/\S+\s*|\s+/g)) {
    if (x && x + word.trimEnd().length > WIDE) [y, x] = [y + 1, 0];
    for (let i = 0; i < word.length; i++) {
      if (x === WIDE && word[i].trim()) [y, x] = [y + 1, 0];
      rows.push(y);
      x = Math.min(WIDE, x + 1);
    }
  }
  return { letters, rows, count: y + 1 };
}

class FakeRange {
  private node!: Text;
  private from = 0;
  private to = 0;
  setStart(node: Text, at: number) { [this.node, this.from] = [node, at]; }
  setEnd(_: Text, at: number) { this.to = at; }
  getClientRects() {
    const row = this.node.parentElement!.closest(".mdw-small, .mdw-big")!;
    const { letters, rows } = placed(row);
    const wide = new Map<number, number>();
    letters.forEach(({ node, at }, i) => { if (node === this.node && at >= this.from && at < this.to) wide.set(rows[i], (wide.get(rows[i]) ?? 0) + 10); });
    // An empty one at the end of a row, as WebKit gives for a number in its own box.
    return [{ width: 0, top: 0, bottom: 0 }, ...Array.from(wide, ([y, width]) => ({ width, top: y * highOf(row), bottom: (y + 1) * highOf(row) }))];
  }
}

const row = (text: string, lang = "en"): Row => ({ lang, segments: [{ text }] });
const theirs = (big: string, small = "", more: Partial<PaintedLine> = {}): PaintedLine => ({ side: "them", uiLang: "en", big: row(big), ...(small && { small: row(small, "ar") }), ...more });

/** The line on the screen, drawn like that. */
function drawn(line: PaintedLine, fit: Fit = WHOLE) {
  const el = render(<CaptionLine line={fitted(line, fit)} />).container.querySelector<HTMLElement>(".mdw-line")!;
  for (const part of el.querySelectorAll<HTMLElement>(".mdw-small, .mdw-big")) {
    part.style.lineHeight = `${highOf(part)}px`;
    if (isBig(part)) part.style.paddingTop = `${PAD}px`;
    part.getBoundingClientRect = () => ({ height: placed(part).count * highOf(part) + (isBig(part) ? PAD : 0) }) as DOMRect;
  }
  const of = (name: "small" | "big") => el.querySelector<HTMLElement>(`.mdw-${name}`)!;
  /** The words of a row as they stand on the screen, one text for each row. */
  const reads = (name: "small" | "big") => {
    const { letters, rows, count } = placed(of(name));
    return Array.from({ length: count }, (_, y) => letters.filter((_, i) => rows[i] === y).map(({ node, at }) => node.data[at]).join("").trim());
  };
  return { el, of, reads };
}
/** The same line, drawn the next smaller way. */
function next(line: PaintedLine, fit: Fit, over: number, pushed = 1000) {
  const { el, of } = drawn(line, fit);
  const smaller = shorter(el, line, fit, over, pushed);
  return smaller && { fit: smaller.fit, up: [smaller.up.get(of("small")) ?? 0, smaller.up.get(of("big")) ?? 0], ...drawn(line, smaller.fit) };
}
const SMALLEST: Fit = { ...WHOLE, letters: 0.75 };

beforeEach(() => void vi.spyOn(document, "createRange").mockImplementation(() => new FakeRange() as unknown as Range));
afterEach(() => void vi.restoreAllMocks());

describe("where the rows on the screen begin", () => {
  const begins = (line: PaintedLine, name: "small" | "big" = "big", fit = WHOLE) => {
    const it = drawn(line, fit);
    const words = fitted(line, fit)[name]!.segments.map(({ text }) => text).join("");
    return screenRows(it.of(name), HIGH[name]).map(({ at, y }) => [words.slice(at, at + 6), y]);
  };

  it("with a word each, also when it is a number in its own box", () => {
    const line = theirs("", "", { big: { lang: "ar", segments: [{ text: "سأدفع لك مقدمًا كله " }, { text: "15%", look: "checking" }, { text: " من المبلغ أولًا." }] } });
    expect(begins(line)).toEqual([["سأدفع ", 20], ["15% من", 60]]);
  });

  it("inside a word that is longer than a row", () => {
    expect(begins(theirs("See www.harbor-foods-riyadh.example now"))).toEqual([["See ww", 20], ["www.ha", 60], ["adh.ex", 100]]);
  });

  it("the … before them is none of them", () => {
    expect(begins(theirs("one two three four five six seven"), "big", { ...SMALLEST, big: "one two " })).toEqual([["three ", 20], ["seven", 60]]);
  });

  it("no more of them than have room, and always the last one", () => {
    const rows = [20, 60, 100, 140].map((y, at) => ({ at, y }));
    expect([200, 160, 159, 80, 41, 5, -30].map((most) => firstRow(rows, 40, most)!.at)).toEqual([0, 0, 1, 2, 3, 3, 3]);
    expect(firstRow([], 40, 100)).toBeUndefined();
  });
});

describe("a line that has no room", () => {
  const long = "aaaa bbbb cccc dddd eeee ffff gggg hhhh iiii jjjj kkkk llll mmmm nnnn oooo pppp";

  it("gets smaller letters first, in two steps, with all its words", () => {
    const one = next(theirs(long), WHOLE, 10)!;
    expect([one.fit, one.up, one.el.querySelector<HTMLElement>(".mdw-big")!.style.getPropertyValue("--mdw-letters")]).toEqual([{ ...WHOLE, letters: 0.87 }, [0, 0], "0.87"]);
    const two = next(theirs(long), one.fit, 10)!;
    expect([two.fit, two.up, two.reads("big").length]).toEqual([SMALLEST, [0, 0], 4]);
  });

  it("then it shows its end, from the beginning of a row on: it goes up by as many rows as there are too many", () => {
    const it = next(theirs(long), SMALLEST, 50)!;
    expect([it.up, it.reads("big")]).toEqual([[0, 80], ["iiii jjjj kkkk llll", "mmmm nnnn oooo pppp"]]);
    expect(it.of("big").querySelector(".mdw-cut")!.textContent).toBe("…");
    // The next words need a row more.
    const more = next(theirs(`${long} qqqq`), it.fit, 1)!;
    expect([more.up, more.reads("big")]).toEqual([[0, 40], ["mmmm nnnn oooo pppp", "qqqq"]]);
  });

  it("never loses its last row, and says when nothing more can go", () => {
    const it = next(theirs(long), SMALLEST, 1000)!;
    expect(it.reads("big")).toEqual(["mmmm nnnn oooo pppp"]);
    expect(next(theirs(long), it.fit, 1000)).toBeUndefined();
  });

  it("the small words above it keep two rows, and only one when the big ones would have less than two", () => {
    const small = "سسسس عععع صصصص قققق كككك لللل مممم نننن هههه وووو يييي ررر";
    // One of their three rows gives 20 px of the 40, so a big one has to go as well.
    const roomy = next(theirs(long, small), SMALLEST, 40)!;
    expect([roomy.reads("small").length, roomy.reads("big").length, roomy.up]).toEqual([2, 3, [20, 40]]);
    const tight = next(theirs(long, small), SMALLEST, 110)!;
    expect([tight.reads("small").length, tight.reads("big").length]).toEqual([1, 2]);
  });

  it("a third small row takes the place of the first one, and no big row goes for it, not even when there are only two", () => {
    const it = next(theirs("aaaa bbbb cccc dddd eeee ffff gggg hhhh", "سسسس عععع صصصص قققق كككك لللل مممم نننن هههه"), SMALLEST, 20)!;
    expect([it.reads("small"), it.reads("big").length, it.up]).toEqual([["كككك لللل مممم نننن", "هههه"], 2, [20, 0]]);
  });

  it("the big words give up nothing for small ones that have no room even where the big ones began", () => {
    const small = "سسسس عععع صصصص قققق كككك لللل";
    const it = next(theirs(long, small), SMALLEST, 15, 0)!;
    expect([it.reads("small"), it.reads("big").length, it.up]).toEqual([["كككك لللل"], 4, [20, 0]]);
    // They have pushed the line up by less than it is too high: neither is enough alone.
    expect(next(theirs(long, small), SMALLEST, 45, 30)!.up).toEqual([20, 40]);
    expect(next(theirs(long, "سسسس"), SMALLEST, 15, 0)).toBeUndefined();
  });

  it("the big words leave the small ones the room of the second row, which they may still get", () => {
    // One row of 40 would do for the 30 px, but not when 20 px of it are for the small words.
    expect(next(theirs(long, "سسسس"), SMALLEST, 30)!.reads("big").length).toBe(2);
    expect(next(theirs(long, "سسسس عععع صصصص قققق كككك"), SMALLEST, 30)!.reads("big").length).toBe(3);
  });

  it("when words that have gone are corrected, the ones that are read stay in their rows", () => {
    const { fit } = next(theirs(long), SMALLEST, 50)!;
    const corrected = theirs(long.replace("aaaa", "aaab"));
    // The words left out are no longer its beginning: the whole line is there again, and too high.
    expect(drawn(corrected, fit).reads("big").length).toBe(4);
    const again = next(corrected, fit, 50)!;
    expect([again.reads("big"), again.up]).toEqual([["iiii jjjj kkkk llll", "mmmm nnnn oooo pppp"], [0, 0]]);
  });

  it("with less to say after a correction it does not go down again: no row that has gone comes back", () => {
    const { fit } = next(theirs(long), SMALLEST, 50)!;
    expect(next(theirs(long.replace("aaaa", "aaab")), fit, 1)!.reads("big")).toEqual(["iiii jjjj kkkk llll", "mmmm nnnn oooo pppp"]);
  });
});

describe("the words that are drawn", () => {
  const line = theirs("", "", { big: { lang: "en", segments: [{ text: "We said " }, { text: "nine thousand", look: "checking" }, { text: " a month." }] } });
  const segments = (big: string) => fitted(line, { ...SMALLEST, big }).big;

  it("the whole line is the same one, so it is not drawn again", () => {
    expect(fitted(line, WHOLE)).toBe(line);
  });

  // A long name before the small words would take their rows.
  it("who hears it is not said any more as soon as there is no room", () => {
    const mine: PaintedLine = { ...line, side: "me", hearsName: "James", small: row("بعد المغرب.", "ar") };
    const hears = (fit: Fit) => drawn(mine, fit).of("small").querySelector(".mdw-hears")?.textContent?.trim();
    expect([hears(WHOLE), hears({ ...WHOLE, letters: 0.87 }), hears(SMALLEST)]).toEqual([word("L.hears", "en", { name: "James" }), undefined, undefined]);
  });

  it("a number that begins on the row above keeps its look on what is still there", () => {
    expect(segments("We said nine ")).toEqual({ lang: "en", isEnd: true, segments: [{ text: "thousand", look: "checking" }, { text: " a month." }] });
    expect(segments("We said ")).toEqual({ lang: "en", isEnd: true, segments: [{ text: "nine thousand", look: "checking" }, { text: " a month." }] });
  });

  it("nothing is left out when it does not begin with those words any more", () => {
    expect([segments("They said "), segments("")]).toEqual([line.big, line.big]);
  });
});
