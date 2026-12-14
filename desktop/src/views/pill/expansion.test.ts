import { describe, expect, it } from "vitest";
import { CLOSED, COLLAPSE_MS, HOVER_OPEN_MS, LEAVE_CLOSE_MS, expansion, shrinkDelay, timerFor, type Expansion } from "./expansion";

const run = (...events: Parameters<typeof expansion>[1][]) => events.reduce(expansion, CLOSED);

describe("when the pill opens and closes", () => {
  it("a hover opens it after 300 ms; a pointer that leaves first never opens it", () => {
    expect(HOVER_OPEN_MS).toBe(300);
    const hovering = run({ type: "enter" });
    expect(hovering.open).toBe(false);
    expect(timerFor(hovering)).toEqual({ after: HOVER_OPEN_MS, event: { type: "hovered" } });
    expect(run({ type: "enter" }, { type: "hovered" }).open).toBe(true);
    const passed = run({ type: "enter" }, { type: "leave" });
    expect(timerFor(passed), "nothing pending once it left").toBeNull();
    expect(run({ type: "enter" }, { type: "leave" }, { type: "hovered" }).open, "a late timer after it left").toBe(false);
  });

  it("closes 1.5 s after the pointer leaves, and stays when it comes back in time", () => {
    expect(LEAVE_CLOSE_MS).toBe(1500);
    const left = run({ type: "enter" }, { type: "hovered" }, { type: "leave" });
    expect(left.open, "not at once").toBe(true);
    expect(timerFor(left)).toEqual({ after: LEAVE_CLOSE_MS, event: { type: "left" } });
    expect(expansion(left, { type: "left" }).open).toBe(false);
    const back = expansion(left, { type: "enter" });
    expect(timerFor(back), "back in: nothing closes it").toBeNull();
    expect(expansion(back, { type: "left" }).open, "a late timer after it came back").toBe(true);
  });

  it("answers the same state when nothing changed, so the page draws nothing again and no timer starts over", () => {
    const inside = run({ type: "enter" });
    expect(expansion(inside, { type: "enter" }), "the page's pointer and the core's say the same").toBe(inside);
    expect(expansion(CLOSED, { type: "leave" })).toBe(CLOSED);
    expect(expansion(CLOSED, { type: "outside" })).toBe(CLOSED);
    expect(expansion(CLOSED, { type: "escape" })).toBe(CLOSED);
    expect(expansion(CLOSED, { type: "focus", inside: false })).toBe(CLOSED);
    const open = run({ type: "click" });
    expect(expansion(open, { type: "menu", open: false })).toBe(open);
  });

  it("a click opens its controls and closes them; a click outside or Esc closes it at once", () => {
    const clicked = run({ type: "click" });
    expect(clicked, "the menu waits for More").toMatchObject({ open: true, menu: false });
    expect(expansion(clicked, { type: "click" })).toMatchObject({ open: false, menu: false });
    const withMenu = expansion(clicked, { type: "menu", open: true });
    expect(expansion(withMenu, { type: "click" }), "a click on the pill closes its menu with it").toMatchObject({ open: false, menu: false });
    for (const now of [{ type: "outside" } as const, { type: "escape" } as const]) {
      expect(expansion(withMenu, now), now.type).toMatchObject({ open: false, menu: false });
      expect(expansion(clicked, now), now.type).toMatchObject({ open: false, menu: false });
      expect(expansion(run({ type: "enter" }, { type: "hovered" }), now).open, now.type).toBe(false);
    }
  });

  it("a click on controls a hover opened keeps them open rather than closing them; the next click closes them", () => {
    const hovered = run({ type: "enter" }, { type: "hovered" });
    expect(hovered).toMatchObject({ open: true, menu: false });
    const clicked = expansion(hovered, { type: "click" });
    expect(clicked).toMatchObject({ open: true, menu: false });
    expect(expansion(clicked, { type: "click" })).toMatchObject({ open: false, menu: false });
  });

  it("stays open while its menu is open or the keyboard is inside it, whatever the pointer does", () => {
    const menu = run({ type: "click" }, { type: "menu", open: true }, { type: "leave" });
    expect(timerFor(menu), "the menu keeps it open").toBeNull();
    expect(expansion(menu, { type: "left" }).open).toBe(true);
    const focused = run({ type: "enter" }, { type: "hovered" }, { type: "focus", inside: true }, { type: "leave" });
    expect(timerFor(focused)).toBeNull();
    expect(expansion(focused, { type: "left" }).open).toBe(true);
    const unfocused = expansion(focused, { type: "focus", inside: false });
    expect(timerFor(unfocused), "the keyboard left with the pointer outside: it closes in 1.5 s").toEqual({ after: LEAVE_CLOSE_MS, event: { type: "left" } });
    const closedMenu = expansion(menu, { type: "menu", open: false });
    expect(closedMenu.open, "closing the menu leaves the controls").toBe(true);
    expect(timerFor(closedMenu)).toEqual({ after: LEAVE_CLOSE_MS, event: { type: "left" } });
  });

  it("an open menu closes on a click outside, never leaving the pill half open", () => {
    const state: Expansion = run({ type: "click" }, { type: "menu", open: true });
    expect(expansion(state, { type: "outside" })).toEqual({ ...CLOSED, inside: false });
  });

  it("shrinks the window after the collapse animation, at once under Reduce motion", () => {
    expect(COLLAPSE_MS).toBeGreaterThan(0);
    expect(COLLAPSE_MS).toBeLessThanOrEqual(200);
    expect(shrinkDelay(false)).toBe(COLLAPSE_MS);
    expect(shrinkDelay(true)).toBe(0);
  });
});
