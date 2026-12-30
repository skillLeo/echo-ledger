// A row's menu as it is used: it takes the keyboard only when it can be seen (nothing hidden takes focus in a browser,
// so arrows and Esc did nothing), and in a window lower than the menu its sub-menus open under their line, where the
// scrolling list does not cut them off.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, within } from "@testing-library/react";
import { RowMenu, type MenuItem } from "./Menu";

const picked = vi.fn();
const ITEMS: MenuItem[] = [
  { label: "Open", onPick: () => picked("Open") },
  { label: "Labels", items: [{ label: "Client", onPick: () => picked("Client") }, { label: "Urgent", onPick: () => picked("Urgent") }] },
  { label: "Move to Trash", onPick: () => picked("Move to Trash") },
];
/** The list's height as a browser would lay it out (jsdom has none). */
let height = 400;
const show = (onClose = vi.fn()) => {
  render(<RowMenu label="Recording actions" items={ITEMS} from={{ point: { x: 100, y: 300 } }} onClose={onClose} />);
  return { menu: screen.getByRole("menu", { name: "Recording actions" }), onClose };
};

describe("a row's menu", () => {
  beforeEach(() => {
    height = 400;
    Object.assign(window, { innerWidth: 1100, innerHeight: 620 });
    vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      const h = this.getAttribute("role") === "menu" ? height : 32;
      return { left: 0, top: 0, right: 240, bottom: h, width: 240, height: h, x: 0, y: 0, toJSON: () => ({}) } as DOMRect;
    });
  });
  afterEach(() => {
    vi.restoreAllMocks();
    picked.mockReset();
  });

  it("asks for the keyboard when it is in its place and visible, never before", () => {
    const seen: string[] = [];
    const focus = HTMLElement.prototype.focus;
    vi.spyOn(HTMLElement.prototype, "focus").mockImplementation(function (this: HTMLElement) {
      seen.push(this.closest<HTMLElement>(".el-menu--row")?.style.visibility ?? "outside");
      focus.call(this);
    });
    const { menu, onClose } = show();
    expect(seen).toEqual([""]);
    expect(document.activeElement).toBe(within(menu).getByRole("menuitem", { name: "Open" }));
    fireEvent.keyDown(document.activeElement!, { key: "ArrowDown" });
    expect(document.activeElement).toBe(within(menu).getByRole("menuitem", { name: "Labels" }));
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });
    expect(onClose).toHaveBeenCalledOnce();
  });

  it("whole in the window: every line shows, and a sub-menu stands beside its line", () => {
    const { menu } = show();
    expect(menu.style.overflowY).toBe("");
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Labels" }));
    expect(screen.getByRole("menu", { name: "Labels" }).classList.contains("el-menu--inline")).toBe(false);
  });

  it("higher than the window: it scrolls in its room, and a sub-menu opens under its line and closes on a second press", () => {
    height = 900;
    const { menu } = show();
    expect(menu.style.overflowY).toBe("auto");
    expect(menu.style.maxBlockSize).toBe("312px");
    const labels = within(menu).getByRole("menuitem", { name: "Labels" });
    fireEvent.mouseEnter(labels);
    expect(screen.queryByRole("menu", { name: "Labels" })).toBeNull();
    fireEvent.click(labels);
    const sub = screen.getByRole("menu", { name: "Labels" });
    expect(sub.classList.contains("el-menu--inline")).toBe(true);
    fireEvent.click(labels);
    expect(screen.queryByRole("menu", { name: "Labels" })).toBeNull();
    fireEvent.click(labels);
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Urgent" }));
    expect(picked).toHaveBeenCalledWith("Urgent");
  });
});
