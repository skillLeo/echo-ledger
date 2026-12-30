import { cleanup, render } from "@testing-library/react";
import { afterEach, describe, expect, it } from "vitest";
import { useDesignMark } from "./designMark";

function Window({ on }: { on: boolean }) {
  useDesignMark(on);
  return null;
}

afterEach(cleanup);

describe("the new design's mark on the page's root", () => {
  it("is there only while the new design is on, and goes with the window", () => {
    const root = document.documentElement;
    const { rerender, unmount } = render(<Window on={false} />);
    expect(root.dataset.design).toBeUndefined();
    rerender(<Window on />);
    expect(root.dataset.design).toBe("v2");
    rerender(<Window on={false} />);
    expect(root.dataset.design).toBeUndefined();
    rerender(<Window on />);
    unmount();
    expect(root.dataset.design).toBeUndefined();
  });
});
