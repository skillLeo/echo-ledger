// A setting's description wraps onto a second line instead of ending in "…" (BA-04): the words that say what the
// setting does are often its last ones ("…asks whether to record it", "…for 30 seconds").
import { afterEach, describe, expect, it } from "vitest";
import { cleanup, render } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { LinkSetting, SelectSetting, SwitchSetting } from "./rows";

afterEach(cleanup);

const rowOf = (container: HTMLElement) => container.querySelector(".el-row") as HTMLElement;

describe("setting rows", () => {
  it("a switch's description takes up to two lines", () => {
    const { container } = render(<ul><SwitchSetting id="calls.ask_unknown" on onChange={() => {}} /></ul>);
    expect(rowOf(container)).toHaveClass("el-row--meta-2");
    expect(container.querySelector(".el-row__meta-text")?.textContent).toMatch(/record it/);
  });

  it("a page may still keep one line where it asks for it", () => {
    const { container } = render(<ul><SwitchSetting id="calls.ask_unknown" on onChange={() => {}} metaLines={1} /></ul>);
    expect(rowOf(container)).not.toHaveClass("el-row--meta-2");
  });

  it("a choice's and a link's descriptions take up to two lines too", () => {
    const select = render(<ul><SelectSetting id="calls.after" value="ask" onChange={() => {}} /></ul>);
    expect(rowOf(select.container)).toHaveClass("el-row--meta-2");
    cleanup();
    const link = render(<ul><LinkSetting id="mic.far_side_warning" onOpen={() => {}} /></ul>);
    expect(rowOf(link.container)).toHaveClass("el-row--meta-2");
  });
});

describe("Call Assistant type cards", () => {
  it("break their line evenly, so no word is left alone on the last line", () => {
    const css = readFileSync(resolve(__dirname, "../../assistant/assistant.css"), "utf8");
    expect(css).toMatch(/\.el-hub-choice__line\s*\{[^}]*text-wrap:\s*pretty/);
  });
});
