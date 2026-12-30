// How a recording's lines stand on the page, read from the style file (a browser draws them; here only the rules are
// checked): a long name never covers the words, name and words share a base line, and nothing adds an empty page.
import { readFileSync } from "node:fs";
import { describe, expect, it } from "vitest";

const css = readFileSync("src/v2/styles/v2.css", "utf8");
const rules = (selector: string) => css.split("\n").filter((line) => line.startsWith(`${selector} {`)).join(" ");

describe("the lines of a recording", () => {
  it("the name's column holds a full name, a longer one ends in … there; name and words stand on one base line", () => {
    expect(rules(".el-segment")).toMatch(/grid-template-columns: calc\(var\(--el-space-64\) \* 2\.5\) 1fr;/);
    expect(rules(".el-segment")).toMatch(/align-items: baseline;/);
    expect(rules(".el-segment__name")).toMatch(/min-inline-size: 0; max-inline-size: 100%;/);
  });

  it("what is only for screen readers in a line stays in that line, so a short recording has no empty page under it", () => {
    expect(rules(".el-segment")).toMatch(/position: relative;/);
  });

  it("a line being edited is as wide as the words, and every place Find finds is marked clearly", () => {
    expect(rules(".el-line-edit")).toMatch(/inline-size: 100%;/);
    expect(rules("mark.el-find")).toMatch(/--el-role-label-yellow-dot\) 45%/);
    expect(rules(".el-findbar__count")).toMatch(/white-space: nowrap;/);
  });
});
