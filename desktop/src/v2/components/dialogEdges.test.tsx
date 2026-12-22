// A dialog whose body scrolls shows where it is cut (the body's edges and their hairlines: layers.test.tsx), and a line
// cut at that edge fades out rather than looking sliced (the plan rows' Urdu at 800 px high).
import { describe, expect, it } from "vitest";
import { scrollEdges } from "./scrollEdges";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");

describe("a dialog's scroll edges", () => {
  it("says which edges have more beyond them, with a pixel's slack (the one helper's measure)", () => {
    expect(scrollEdges({ scrollTop: 0, scrollHeight: 300, clientHeight: 300 })).toEqual({ above: false, below: false });
    expect(scrollEdges({ scrollTop: 0, scrollHeight: 600, clientHeight: 300 })).toEqual({ above: false, below: true });
    expect(scrollEdges({ scrollTop: 120, scrollHeight: 600, clientHeight: 300 })).toEqual({ above: true, below: true });
    expect(scrollEdges({ scrollTop: 299.5, scrollHeight: 600, clientHeight: 300 })).toEqual({ above: true, below: false });
  });

  it("fades a line cut at an edge, without a gradient: the window's colour as the title's or the buttons' soft shadow", () => {
    const rule = (selector: string) => css.split("\n").find((l) => l.startsWith(selector) && l.includes("box-shadow")) ?? "";
    expect(rule(".el-dialog__head:has(+ .el-dialog__body[data-more-above]) {")).toContain("var(--el-role-bg-overlay)");
    expect(rule(".el-dialog__body[data-more-below] + .el-dialog__actions {")).toContain("var(--el-role-bg-overlay)");
    // Over the words, only while that edge has more beyond it (the body's own edge attributes, no second helper).
    expect(css).toContain(".el-dialog__head:has(+ .el-dialog__body[data-more-above]), .el-dialog__body[data-more-below] + .el-dialog__actions { position: relative; z-index: var(--el-layer-sticky); }");
    expect(css).not.toMatch(/^\.el-dialog__head \{[^}]*box-shadow/m);
    expect(css).not.toMatch(/el-dialog--(above|below)/);
  });
});
