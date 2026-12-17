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

  it("forgets the pulled edge when the window loses the press: blur, lost capture or the next press", () => {
    const { container } = render(<ResizeHandles onResize={() => undefined} />);
    const pull = (edge: string) => {
      fireEvent.pointerDown(container.querySelector(`[data-edge='${edge}']`)!, { button: 0 });
      expect(document.documentElement.dataset.resizing, "the press itself keeps it").toBe(edge);
    };
    pull("n");
    const button = document.body.appendChild(document.createElement("button"));
    fireEvent.blur(button);
    expect(document.documentElement.dataset.resizing, "a button inside losing focus is not the window's").toBe("n");
    button.remove();
    fireEvent.blur(window);
    expect(document.documentElement.dataset.resizing).toBeUndefined();
    pull("se");
    fireEvent(container.querySelector("[data-edge='se']")!, new Event("lostpointercapture", { bubbles: false }));
    expect(document.documentElement.dataset.resizing).toBeUndefined();
    pull("w");
    fireEvent.pointerDown(document.body, { button: 0 });
    expect(document.documentElement.dataset.resizing).toBeUndefined();
    pull("ne");
    pull("sw");
    fireEvent.pointerUp(window);
    expect(document.documentElement.dataset.resizing, "a second press's end ends both").toBeUndefined();
  });

  it("are wide enough to find on every side", () => {
    // Corners of 12 px stay inside the cards' side padding (captions 16 px, the card 12 px), clear of the × in its
    // corner (top-right in English, top-left in Urdu); the edges no deeper than the top padding (captions 10, card 8).
    expect(css).toContain(".resize-handle--n, .resize-handle--s { left: 12px; right: 12px; height: 8px; cursor: ns-resize; }");
    expect(css).toContain(".resize-handle--e, .resize-handle--w { top: 12px; bottom: 12px; width: 8px; cursor: ew-resize; }");
    expect(css).toContain(".resize-handle--ne, .resize-handle--nw, .resize-handle--se, .resize-handle--sw { width: 12px; height: 12px; }");
  });
});
