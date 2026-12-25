import { fireEvent, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { CallFrame, SmallBar } from "./index";

const button = (name: string | RegExp) => screen.getByRole("button", { name });
afterEach(() => { delete document.documentElement.dataset.platform; });

describe("the parts that the call window's pages load", () => {
  it("close and small bar only close the window, and the middle button enlarges it", () => {
    const [onClose, onEnlarge] = [vi.fn(), vi.fn()];
    render(<CallFrame onClose={onClose} onEnlarge={onEnlarge} />);
    fireEvent.click(button("Close this window"));
    fireEvent.click(button("Small bar"));
    expect([onClose.mock.calls.length, onEnlarge.mock.calls.length]).toEqual([2, 0]);
    fireEvent.click(button("Make bigger"));
    expect([onClose.mock.calls.length, onEnlarge.mock.calls.length]).toEqual([2, 1]);
  });

  it("draws no window buttons on a Mac, where the system's own stand above the page", () => {
    document.documentElement.dataset.platform = "macos";
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    for (const name of [/^Close this window/, "Small bar", "Make bigger"]) expect(screen.queryByRole("button", { name })).toBeNull();
  });

  it("never says private before the core has proved it", () => {
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    expect(button("Not checked yet")).toBeTruthy();
    expect(screen.queryByText("Only you can see this")).toBeNull();
  });

  it("says on the small bar what the recording does, also after the window failed while paused", () => {
    const says = (paused: boolean, why: "closed" | "failed") => {
      const { unmount } = render(<SmallBar news={{ paused, why }} onOpen={() => {}} />);
      const text = screen.getByRole("status").textContent;
      unmount();
      return text;
    };
    expect(says(false, "closed")).toBe("Window closed. Recording continues.");
    expect(says(true, "closed")).toBe("Window closed. Recording is paused.");
    expect(says(false, "failed")).toBe("Recording continues. Open the window again to see the captions.");
    expect(says(true, "failed")).toBe("Window closed. Recording is paused.");
  });
});
