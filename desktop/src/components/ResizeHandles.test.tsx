import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render } from "@testing-library/react";
import { EDGES, ResizeHandles } from "./ResizeHandles";

const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles.css"), "utf8");
const CURSORS = { n: "ns-resize", s: "ns-resize", e: "ew-resize", w: "ew-resize", ne: "nesw-resize", sw: "nesw-resize", nw: "nwse-resize", se: "nwse-resize" } as const;

describe("ResizeHandles", () => {
  afterEach(() => {
    delete document.documentElement.dataset.resizing;
  });

  it("puts a handle on every edge and corner, each with its own resize cursor", () => {
    const onResize = vi.fn();
    const { container } = render(<ResizeHandles onResize={onResize} />);
    expect(Array.from(container.querySelectorAll<HTMLElement>(".resize-handle")).map((h) => h.dataset.edge)).toEqual([...EDGES]);
    for (const edge of EDGES) {
      fireEvent.pointerDown(container.querySelector(`[data-edge='${edge}']`)!, { button: 0 });
      expect(onResize).toHaveBeenLastCalledWith(edge);
      // Its own arrows on the handle, and on everything while it is pulled (the window moves under the pointer).
      expect(css, edge).toMatch(new RegExp(`\\.resize-handle--${edge}[^{]*\\{[^}]*cursor: ${CURSORS[edge]}`));
      expect(css, edge).toContain(`html[data-resizing="${edge}"] * { cursor: ${CURSORS[edge]} !important; }`);
      fireEvent.pointerUp(window);
    }
  });

  it("keeps the pulled edge's cursor everywhere until the press ends", () => {
    const { container } = render(<ResizeHandles onResize={() => undefined} />);
    fireEvent.pointerDown(container.querySelector("[data-edge='nw']")!, { button: 0 });
    expect(document.documentElement.dataset.resizing).toBe("nw");
    fireEvent.pointerUp(window);
    expect(document.documentElement.dataset.resizing).toBeUndefined();
    fireEvent.pointerDown(container.querySelector("[data-edge='s']")!, { button: 0 });
    fireEvent.pointerCancel(window);
    expect(document.documentElement.dataset.resizing).toBeUndefined();
    fireEvent.pointerDown(container.querySelector("[data-edge='e']")!, { button: 2 });
    expect(document.documentElement.dataset.resizing, "a right-click resizes nothing").toBeUndefined();
  });

  it("are wide enough to find on every side", () => {
    expect(css).toContain(".resize-handle--n, .resize-handle--s { left: 16px; right: 16px; height: 8px; cursor: ns-resize; }");
    expect(css).toContain(".resize-handle--e, .resize-handle--w { top: 16px; bottom: 16px; width: 8px; cursor: ew-resize; }");
    expect(css).toContain(".resize-handle--ne, .resize-handle--nw, .resize-handle--se, .resize-handle--sw { width: 16px; height: 16px; }");
  });
});
