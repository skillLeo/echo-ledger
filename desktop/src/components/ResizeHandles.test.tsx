import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, beforeAll, describe, expect, it, vi } from "vitest";
import { fireEvent, render } from "@testing-library/react";
import { EDGES, ResizeHandles } from "./ResizeHandles";

const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles.css"), "utf8");
const CURSORS = { n: "ns-resize", s: "ns-resize", e: "ew-resize", w: "ew-resize", ne: "nesw-resize", sw: "nesw-resize", nw: "nwse-resize", se: "nwse-resize" } as const;

describe("ResizeHandles", () => {
  // The app's own styles, applied as in the window: what is checked is what the handles compute to.
  beforeAll(() => {
    const sheet = document.head.appendChild(document.createElement("style"));
    sheet.textContent = css;
  });

  afterEach(() => {
    delete document.documentElement.dataset.resizing;
  });

  it("puts a handle on every edge and corner, each with its own resize cursor", () => {
    const onResize = vi.fn();
    const { container } = render(<ResizeHandles onResize={onResize} />);
    expect(Array.from(container.querySelectorAll<HTMLElement>(".resize-handle")).map((h) => h.dataset.edge)).toEqual([...EDGES]);
    const inside = document.body.appendChild(document.createElement("span"));
    for (const edge of EDGES) {
      const handle = container.querySelector<HTMLElement>(`[data-edge='${edge}']`)!;
      expect(getComputedStyle(handle).cursor, edge).toBe(CURSORS[edge]);
      fireEvent.pointerDown(handle, { button: 0 });
      expect(onResize).toHaveBeenLastCalledWith(edge);
      // Its arrows on everything while it is pulled (the window moves under the pointer), and none after.
      expect(getComputedStyle(inside).cursor, edge).toBe(CURSORS[edge]);
      fireEvent.pointerUp(window);
      expect(getComputedStyle(inside).cursor, edge).not.toBe(CURSORS[edge]);
    }
    inside.remove();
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

  it("are wide enough to find on every side, and the corners clear of the ×", () => {
    // Corners of 12 px stay inside the cards' side padding (captions 16 px, the card 12 px), clear of the × in its
    // corner (top-right in English, top-left in Urdu); the edges no deeper than the top padding (captions 10, card 8).
    const { container } = render(<ResizeHandles onResize={() => undefined} />);
    const style = (edge: string) => getComputedStyle(container.querySelector<HTMLElement>(`[data-edge='${edge}']`)!);
    for (const edge of ["n", "s"]) {
      expect(style(edge).height, edge).toBe("8px");
      expect([style(edge).left, style(edge).right], edge).toEqual(["12px", "12px"]);
    }
    for (const edge of ["e", "w"]) {
      expect(style(edge).width, edge).toBe("8px");
      expect([style(edge).top, style(edge).bottom], edge).toEqual(["12px", "12px"]);
    }
    for (const edge of ["ne", "nw", "se", "sw"]) expect([style(edge).width, style(edge).height], edge).toEqual(["12px", "12px"]);
  });
});
