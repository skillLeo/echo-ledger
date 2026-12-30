// How a recording's lines stand on the page, read from the style file (a browser draws them; here only the rules are
// checked): a long name never covers the words, name and words share a base line, and nothing adds an empty page.
import { readFileSync } from "node:fs";
import { describe, expect, it } from "vitest";

const css = readFileSync("src/v2/styles/v2.css", "utf8");
const rules = (selector: string) => css.split("\n").filter((line) => line.startsWith(`${selector} {`)).join(" ");
/** The first rule of a selector, also one written over several lines. */
const block = (selector: string) => css.split(`\n${selector} {`)[1].split("}")[0].replace(/\s+/g, " ");

describe("the lines of a recording", () => {
  it("the name's column holds a full name, a longer one ends in … there; name and words stand on one base line", () => {
    expect(rules(".el-segment")).toMatch(/grid-template-columns: calc\(var\(--el-space-64\) \* 2\.5\) 1fr;/);
    expect(rules(".el-segment")).toMatch(/align-items: baseline;/);
    expect(rules(".el-segment__name")).toMatch(/min-inline-size: 0; max-inline-size: 100%;/);
  });

  it("what is only for screen readers in a line stays in that line, so a short recording has no empty page under it", () => {
    expect(rules(".el-segment")).toMatch(/position: relative;/);
  });

  it("a line begins on the side of its own language, in every engine: Urdu and Arabic at the right, English at the left", () => {
    expect(rules(".el-segment__text")).toMatch(/text-align: start;/);
    expect(rules(".el-line-waiting__words")).toMatch(/text-align: start;/);
    // The window's side for every row of a line (a Mac's lists hand it down) is what it must not have.
    for (const rule of css.match(/[^{}]*\{[^{}]*match-parent[^{}]*\}/g) ?? []) expect(rule.split("{")[0]).not.toMatch(/el-segment|el-line-/);
    // A short English line in an Urdu window stays beside the name; a longer one fills the column. A line's box keeps its width.
    expect(css).toContain(".el-segment:dir(rtl) > .el-segment__text:dir(ltr):not(:has(> :is(.el-line-edit, .el-line-editing))),\n.el-segment:dir(rtl) .el-line-waiting__words:dir(ltr) { justify-self: start; }");
  });

  it("a line being edited is as wide as the words, and every place Find finds is marked clearly", () => {
    expect(rules(".el-line-edit")).toMatch(/inline-size: 100%;/);
    expect(rules("mark.el-find")).toMatch(/--el-role-label-yellow-dot\) 45%/);
    expect(rules(".el-findbar__count")).toMatch(/white-space: nowrap;/);
  });
});

describe("the Library's rows, its search and its filters", () => {
  it("in Urdu a row is high enough for its two lines of Nastaliq, so a length is not read as the next recording's", () => {
    // 72 points: 30 for the name (Nastaliq's own line) and 24 for the line under it, with air above and below.
    expect(block(":lang(ur) .el-rec")).toContain("block-size: calc(var(--el-space-64) + var(--el-space-8));");
    expect(block(":lang(ur) .el-rec--compact")).toContain("block-size: var(--el-space-64);");
  });

  it("the title row's search keeps room for the typed words: the chip with the place gives way, never the field", () => {
    expect(rules(".el-titlerow__field")).toMatch(/flex: 1 0 calc\(var\(--el-space-64\) \+ var\(--el-space-32\)\);/);
    expect(block(".el-titlerow__scope")).toContain("flex: 0 1 auto; min-inline-size: 0;");
  });

  it("on Windows the filters over the list begin under the title row, so their × is not behind the window's own buttons", () => {
    expect(css).toMatch(/\[data-titlebar="win"\] :is\(\.el-filter--drawer, \.el-filter-scrim\) \{\s*inset-block-start: calc\(var\(--el-desktop-titlerow-height-windows\) \/ var\(--el-zoom, 1\)\);/);
  });
});
