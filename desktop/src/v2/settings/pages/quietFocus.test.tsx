// Going to a part of Settings puts the keyboard on its title. After a click (or with no key pressed yet) that focus
// draws no ring: the ring is for the keyboard. After a key it draws the ring as usual.
import { afterEach, describe, expect, it } from "vitest";
import { focusForReading } from "./rows";

afterEach(() => {
  document.body.innerHTML = "";
});

function title(): HTMLElement {
  const h = document.createElement("h2");
  h.tabIndex = -1;
  h.className = "el-settings-part__title";
  document.body.append(h);
  return h;
}

describe("focus that a page moves", () => {
  it("draws no ring after a click, and drops the mark when focus leaves", () => {
    window.dispatchEvent(new PointerEvent("pointerdown"));
    const h = title();
    focusForReading(h);
    expect(document.activeElement).toBe(h);
    expect(h.dataset.focus).toBe("quiet");
    h.blur();
    expect(h.dataset.focus).toBeUndefined();
  });

  it("draws the ring after a key", () => {
    window.dispatchEvent(new KeyboardEvent("keydown", { key: "Enter" }));
    const h = title();
    focusForReading(h);
    expect(document.activeElement).toBe(h);
    expect(h.dataset.focus).toBeUndefined();
  });

  it("the stylesheet keeps the ring off a quiet focus", async () => {
    const { readFileSync } = await import("node:fs");
    const { join } = await import("node:path");
    const css = readFileSync(join(process.cwd(), "src", "v2", "styles", "v2.css"), "utf8");
    expect(css).toMatch(/\[data-focus="quiet"\]:focus-visible\s*\{\s*outline:\s*none;/);
  });
});
