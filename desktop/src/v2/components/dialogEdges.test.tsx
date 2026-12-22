// A dialog whose body scrolls shows where it is cut: a hairline under the title while more is above, over the buttons
// while more is below (the plan dialog's feature box was cut mid-line with no edge).
import { afterEach, describe, expect, it } from "vitest";
import { act, fireEvent, render, screen } from "@testing-library/react";
import { Dialog } from "./Dialog";
import { scrollEdges } from "./scrollEdges";
import { Button } from "./Button";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
const sizes = { scrollHeight: 0, clientHeight: 0 };
const own = (name: "scrollHeight" | "clientHeight") => Object.getOwnPropertyDescriptor(HTMLElement.prototype, name);
const saved = { scrollHeight: own("scrollHeight"), clientHeight: own("clientHeight") };
const measure = (scrollHeight: number, clientHeight: number) => {
  sizes.scrollHeight = scrollHeight;
  sizes.clientHeight = clientHeight;
  for (const name of ["scrollHeight", "clientHeight"] as const) {
    Object.defineProperty(HTMLElement.prototype, name, { configurable: true, get(this: HTMLElement) { return this.classList.contains("el-dialog__body") ? sizes[name] : 0; } });
  }
};

// The sizes are the element's own (jsdom has them on Element): the override goes, so other tests read them as before.
afterEach(() => {
  for (const name of ["scrollHeight", "clientHeight"] as const) {
    if (saved[name]) Object.defineProperty(HTMLElement.prototype, name, saved[name]!);
    else delete (HTMLElement.prototype as Partial<Record<typeof name, number>>)[name];
  }
});

describe("a dialog's scroll edges", () => {
  it("says which edges have more beyond them, with a pixel's slack", () => {
    expect(scrollEdges({ scrollTop: 0, scrollHeight: 300, clientHeight: 300 })).toEqual({ above: false, below: false });
    expect(scrollEdges({ scrollTop: 0, scrollHeight: 600, clientHeight: 300 })).toEqual({ above: false, below: true });
    expect(scrollEdges({ scrollTop: 120, scrollHeight: 600, clientHeight: 300 })).toEqual({ above: true, below: true });
    expect(scrollEdges({ scrollTop: 299.5, scrollHeight: 600, clientHeight: 300 })).toEqual({ above: true, below: false });
  });

  it("marks the dialog while its body scrolls, and not when everything shows", () => {
    measure(600, 300);
    render(<Dialog open title="Change plan" onClose={() => undefined} actions={<Button>Done</Button>}><p>Rows</p></Dialog>);
    const dialog = screen.getByRole("dialog", { name: "Change plan" });
    expect(dialog).toHaveClass("el-dialog--below");
    expect(dialog).not.toHaveClass("el-dialog--above");
    const body = dialog.querySelector<HTMLElement>(".el-dialog__body")!;
    act(() => {
      body.scrollTop = 300;
      fireEvent.scroll(body);
    });
    expect(dialog).toHaveClass("el-dialog--above");
    expect(dialog).not.toHaveClass("el-dialog--below");
  });

  it("a body that fits has no edge at all", () => {
    measure(200, 200);
    render(<Dialog open title="Delete?" onClose={() => undefined}><p>Short</p></Dialog>);
    const dialog = screen.getByRole("dialog", { name: "Delete?" });
    expect(dialog.className).not.toMatch(/el-dialog--(above|below)/);
  });

  it("fades a line cut at an edge, without a gradient: the window's colour as the title's or the buttons' soft shadow", () => {
    const rule = (selector: string) => css.split("\n").find((l) => l.startsWith(selector) && l.includes("box-shadow")) ?? "";
    expect(rule(".el-dialog--above > .el-dialog__head {")).toContain("var(--el-role-bg-overlay)");
    expect(rule(".el-dialog--below > .el-dialog__body + .el-dialog__actions {")).toContain("var(--el-role-bg-overlay)");
    // Over the words, only while that edge has more beyond it.
    expect(css).toContain(".el-dialog--above > .el-dialog__head, .el-dialog--below > .el-dialog__body + .el-dialog__actions { position: relative; z-index: var(--el-layer-sticky); }");
    expect(css).not.toMatch(/^\.el-dialog__head \{[^}]*box-shadow/m);
  });
});
