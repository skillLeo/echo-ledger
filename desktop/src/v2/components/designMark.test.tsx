import { cleanup, render } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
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

  it("brings the styles that go with it: the sign-in page stands before v2.css is loaded", () => {
    expect(readFileSync(join(dirname(fileURLToPath(import.meta.url)), "designMark.ts"), "utf8")).toContain('import "../styles/classicForms.css";');
  });
});
