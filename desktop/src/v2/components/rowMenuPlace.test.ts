// The row menu's place (ROW_MENU.md 4): under the chevron or at the pointer, always 8 px inside the window, flipping
// up and towards the start, and its sub-menus flipping the same way.
import { describe, expect, it } from "vitest";
import { placeRowMenu, placeSubMenu, ROW_MENU_EDGE } from "./rowMenuPlace";

const view = { width: 1280, height: 800 };
const size = { width: 240, height: 320 };
/** A 24 × 24 chevron whose top-left corner is at x, y. */
const chevron = (x: number, y: number) => ({ anchor: { left: x, top: y, right: x + 24, bottom: y + 24 } });
const at = (x: number, y: number) => ({ point: { x, y } });

/** The menu's box from its place. */
const box = (p: { left: number; top: number; room?: number }) => ({ left: p.left, top: p.top, right: p.left + size.width, bottom: p.top + (p.room ?? size.height) });
const insideWindow = (b: { left: number; top: number; right: number; bottom: number }, v = view) =>
  b.left >= ROW_MENU_EDGE && b.top >= ROW_MENU_EDGE && b.right <= v.width - ROW_MENU_EDGE && b.bottom <= v.height - ROW_MENU_EDGE;

describe("placeRowMenu from the chevron", () => {
  it("opens just under it, 4 px below, its right edge with the chevron's", () => {
    expect(placeRowMenu({ from: chevron(900, 200), size, view, rtl: false })).toEqual({ left: 924 - 240, top: 228, up: false, flipped: false });
  });

  it("opens upwards over it when the row is at the bottom of the list", () => {
    const p = placeRowMenu({ from: chevron(900, 700), size, view, rtl: false });
    expect(p).toEqual({ left: 684, top: 700 - 4 - 320, up: true, flipped: false });
  });

  it("in right to left its left edge lines up with the chevron's", () => {
    expect(placeRowMenu({ from: chevron(300, 200), size, view, rtl: true })).toEqual({ left: 300, top: 228, up: false, flipped: false });
  });

  it("a chevron near the start edge opens towards the end instead (a narrow window)", () => {
    const p = placeRowMenu({ from: chevron(100, 200), size, view, rtl: false });
    expect(p.flipped).toBe(true);
    expect(p.left).toBe(100);
    expect(insideWindow(box(p))).toBe(true);
  });
});

describe("placeRowMenu from the pointer", () => {
  it("opens at the pointer on its end side", () => {
    expect(placeRowMenu({ from: at(400, 300), size, view, rtl: false })).toEqual({ left: 400, top: 300, up: false, flipped: false });
    expect(placeRowMenu({ from: at(400, 300), size, view, rtl: true })).toEqual({ left: 160, top: 300, up: false, flipped: false });
  });

  it("opens to the left near the window's right edge, upwards near its foot, both in the corner", () => {
    expect(placeRowMenu({ from: at(1200, 300), size, view, rtl: false })).toEqual({ left: 960, top: 300, up: false, flipped: true });
    expect(placeRowMenu({ from: at(400, 700), size, view, rtl: false })).toEqual({ left: 400, top: 380, up: true, flipped: false });
    expect(placeRowMenu({ from: at(1270, 795), size, view, rtl: false })).toEqual({ left: 1030, top: 472, up: true, flipped: true });
    // Right to left near the left edge: towards the right.
    expect(placeRowMenu({ from: at(60, 300), size, view, rtl: true })).toEqual({ left: 60, top: 300, up: false, flipped: true });
  });

  it("stays 8 px inside every edge, wherever the pointer is", () => {
    for (let x = -20; x <= 1300; x += 37) {
      for (let y = -20; y <= 820; y += 41) {
        for (const rtl of [false, true]) {
          const p = placeRowMenu({ from: at(x, y), size, view, rtl });
          expect(insideWindow(box(p)), `${x},${y},${rtl}: ${JSON.stringify(p)}`).toBe(true);
        }
      }
    }
  });

  it("a window shorter than the menu: the bigger side, scrolling in it, still inside", () => {
    const short = { width: 1280, height: 300 };
    const p = placeRowMenu({ from: at(400, 100), size, view: short, rtl: false });
    expect(p.up).toBe(false);
    expect(p.room).toBe(300 - 8 - 100);
    expect(insideWindow(box(p), short)).toBe(true);
    const low = placeRowMenu({ from: at(400, 250), size, view: short, rtl: false });
    expect(low.up).toBe(true);
    expect(low.room).toBe(250 - 8);
    expect(insideWindow(box(low), short)).toBe(true);
  });

  it("a menu wider than the window starts at the edge; a point that is not a number starts at the corner", () => {
    expect(placeRowMenu({ from: at(100, 100), size, view: { width: 200, height: 800 }, rtl: false }).left).toBe(ROW_MENU_EDGE);
    const p = placeRowMenu({ from: at(Number.NaN, Number.POSITIVE_INFINITY), size, view, rtl: false });
    expect([p.left, p.top]).toEqual([ROW_MENU_EDGE, ROW_MENU_EDGE]);
  });
});

// The whole menu of a recording is 451 px high in English and 529 in Urdu: in the smallest window (620), on a small
// laptop (566) and in the size the app opens in (740) many rows have less than that under and over them.
describe("a menu that fits whole neither under nor over its row", () => {
  it.each([[620, 451], [620, 529], [566, 451], [566, 529], [740, 451], [740, 529]])("in a window %i high a menu of %i shows every line, at every row", (height, menu) => {
    const window = { width: 1100, height };
    for (let y = 0; y <= height; y += 7) {
      for (const rtl of [false, true]) {
        const pointer = placeRowMenu({ from: at(500, y), size: { width: 240, height: menu }, view: window, rtl });
        const arrow = placeRowMenu({ from: chevron(500, y), size: { width: 240, height: menu }, view: window, rtl });
        for (const p of [pointer, arrow]) {
          expect(p.room, `${y}, ${rtl}`).toBeUndefined();
          expect(p.top).toBeGreaterThanOrEqual(ROW_MENU_EDGE);
          expect(p.top + menu).toBeLessThanOrEqual(height - ROW_MENU_EDGE);
        }
      }
    }
  });

  it("from the arrow it stands beside it, so a second press of a double click meets the arrow and no line", () => {
    const size = { width: 240, height: 451 };
    const small = { width: 1100, height: 620 };
    expect(placeRowMenu({ from: chevron(500, 300), size, view: small, rtl: false })).toEqual({ left: 500 - 4 - 240, top: 620 - 8 - 451, up: false, flipped: false });
    expect(placeRowMenu({ from: chevron(300, 300), size, view: small, rtl: true })).toEqual({ left: 324 + 4, top: 161, up: false, flipped: false });
    // No room on that side: the other one.
    expect(placeRowMenu({ from: chevron(100, 300), size, view: small, rtl: false }).left).toBe(124 + 4);
  });
});

describe("placeSubMenu", () => {
  const item = { left: 700, top: 300, right: 940, bottom: 332 };
  const sub = { width: 220, height: 200 };

  it("opens on the end side when there is room, the start side when not", () => {
    expect(placeSubMenu({ item, size: sub, view, rtl: false })).toEqual({ side: "end", shift: 0 });
    expect(placeSubMenu({ item: { ...item, left: 900, right: 1140 }, size: sub, view, rtl: false }).side).toBe("start");
    // Right to left: the end side is the left.
    expect(placeSubMenu({ item: { ...item, left: 100, right: 340 }, size: sub, view, rtl: true }).side).toBe("start");
    expect(placeSubMenu({ item, size: sub, view, rtl: true }).side).toBe("end");
  });

  it("follows its menu: a menu that opened towards the start opens its sub-menus that way too", () => {
    expect(placeSubMenu({ item, size: sub, view, rtl: false, flipped: true }).side).toBe("start");
    // Unless there is no room there.
    expect(placeSubMenu({ item: { ...item, left: 100, right: 340 }, size: sub, view, rtl: false, flipped: true }).side).toBe("end");
  });

  it("moves up to stay 8 px from the bottom, never past the top, and scrolls when taller than the window", () => {
    expect(placeSubMenu({ item: { ...item, top: 700, bottom: 732 }, size: sub, view, rtl: false }).shift).toBe(700 + 200 - 792);
    expect(placeSubMenu({ item: { ...item, top: 20, bottom: 52 }, size: { width: 220, height: 2000 }, view, rtl: false })).toEqual({ side: "end", shift: 12, room: 784 });
  });
});
