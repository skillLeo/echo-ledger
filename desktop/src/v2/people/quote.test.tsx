// "What Madad knows" shows the sentence a point was said with. It is cut after two lines, so its box hides what stands
// outside of it, and Urdu letters do: a first ک climbs 13.5 px over the box, a last م falls 9.5 px under it (measured in
// WebKit and Chromium, in an English and in an Urdu window). A third line's strokes reach into the second one.
import { afterEach, describe, expect, it, vi } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { act, render } from "@testing-library/react";
import { Quote } from "./parts";

const here = dirname(fileURLToPath(import.meta.url));
const css = readFileSync(join(here, "people.css"), "utf8");
const tokens = readFileSync(join(here, "..", "..", "tokens.css"), "utf8");
const px = (name: string) => Number(new RegExp(`${name}:\\s*(-?[\\d.]+)px;`).exec(tokens)![1]);
/** The styles of a rule, its tokens as numbers. */
const rule = (selector: string) => {
  const at = css.indexOf(`\n${selector} {`);
  expect(at, selector).toBeGreaterThan(-1);
  return css.slice(css.indexOf("{", at) + 1, css.indexOf("}", at)).replace(/var\((--[\w-]+)\)/g, (_, name: string) => String(px(name)));
};
const QUOTE = ".el-people-fact__quote";

describe("the room of an Urdu sentence", () => {
  it("nothing of a letter is cut: over the first line, under the last one, and before the first letter", () => {
    const [above, side, below] = /padding: ([\d.]+) ([\d.]+) ([\d.]+);/.exec(rule(`${QUOTE}:lang(ur)`))!.slice(1).map(Number);
    expect(above).toBeGreaterThanOrEqual(13.5);
    expect(below).toBeGreaterThanOrEqual(9.5);
    expect(side).toBeGreaterThanOrEqual(6);
  });

  it("it is two lines still, and what follows them is sent out of the box", () => {
    expect(rule(QUOTE)).toContain("-webkit-line-clamp: 2; overflow: hidden;");
    const line = px("--el-text-urdu-body-line");
    expect(rule(`${QUOTE}[data-more]:lang(ur)`)).toContain(`block-size: calc(2 * ${line})`);
    const shape = rule(`${QUOTE}[data-more]:lang(ur) > .el-people-said::before`);
    expect(shape).toContain(`shape-outside: inset(calc(2 * ${line}) 0 0)`);
    // Its foot is the third line's head: the tallest stroke stays under the room below the second line.
    const foot = Number(/block-size: calc\((\d+) \* /.exec(shape)![1]) * line;
    expect(foot - 13.5).toBeGreaterThan(2 * line + 12);
  });

  it("English and Arabic sentences keep the box they had", () => {
    expect(rule(QUOTE)).not.toMatch(/padding|margin/);
    const others = css.split("\n").filter((l) => l.startsWith(QUOTE) && !l.startsWith(`${QUOTE} {`));
    expect(others).toHaveLength(3);
    for (const l of others) expect(l.split("{")[0]).toContain(":lang(ur)");
  });
});

describe("a sentence of more than two lines", () => {
  afterEach(() => { vi.unstubAllGlobals(); Reflect.deleteProperty(Range.prototype, "getBoundingClientRect"); });

  it("says so, and no longer when a wider window has room for all of it", () => {
    let wordsEnd = 120;
    let resized = () => {};
    vi.stubGlobal("ResizeObserver", class { constructor(fire: () => void) { resized = fire; } observe() {} disconnect() {} });
    Range.prototype.getBoundingClientRect = function (this: Range) {
      // The words are asked, never the box round them: that is as high as what is out of sight.
      expect((this.startContainer as Element).className).toContain("el-people-said");
      return { bottom: wordsEnd } as DOMRect;
    };
    vi.spyOn(HTMLParagraphElement.prototype, "getBoundingClientRect").mockReturnValue({ bottom: 72 } as DOMRect);
    const { container } = render(<Quote text="“جی بالکل، پانچ ہزار ریال۔”" lang="ur" />);
    const quote = container.querySelector("p")!;
    expect(quote).toHaveAttribute("lang", "ur");
    expect(quote).toHaveAttribute("title", "“جی بالکل، پانچ ہزار ریال۔”");
    expect(quote).toHaveAttribute("data-more");
    wordsEnd = 65;
    act(() => resized());
    expect(quote).not.toHaveAttribute("data-more");
    wordsEnd = 95;
    act(() => resized());
    expect(quote).toHaveAttribute("data-more");
    vi.restoreAllMocks();
  });
});
