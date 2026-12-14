// Test helper for a sidebar group's "+" in its title (New view, New label): hidden until the group is hovered or the +
// has keyboard focus (v2.css). jsdom draws no style sheet of its own, so the test reads v2.css and its rules for
// the + are put in the page: the + has no opacity until it is focused, then full, and none again once it isn't.
import { act } from "@testing-library/react";
import { expect } from "vitest";

export function expectShownOnFocus(plus: HTMLElement, css: string) {
  const rules = css.split("\n").filter((line) => line.includes(".el-nav-section__add") && !line.startsWith("@media")).join("\n");
  expect(rules).toMatch(/:focus-within \.el-nav-section__add/);
  const style = document.head.appendChild(document.createElement("style"));
  style.textContent = rules;
  try {
    expect(plus.classList.contains("el-nav-section__add")).toBe(true);
    expect(getComputedStyle(plus).opacity).toBe("0");
    act(() => plus.focus());
    expect(document.activeElement).toBe(plus);
    expect(getComputedStyle(plus).opacity).toBe("1");
    act(() => plus.blur());
    expect(getComputedStyle(plus).opacity).toBe("0");
  } finally {
    style.remove();
  }
}
