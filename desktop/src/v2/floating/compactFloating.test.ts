import { act, renderHook } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import {
  defaultPlaces,
  draggedBox,
  EDGE_MARGIN,
  floatBox,
  IDLE_DIM_AFTER_MS,
  IDLE_OPACITY,
  PILL_OPEN_WIDTH,
  PILL_REST,
  resized,
  sizeForKey,
  sizeOf,
  snapped,
  STACK_GAP,
  TAB_GAP,
  TAB_HEIGHT,
  toggledSize,
  useIdleDim,
  type Rect,
} from "./compactFloating";

// A 1440 x 900 display whose work area starts under a 25 px menu bar.
const work: Rect = { x: 0, y: 25, width: 1440, height: 875 };
const tab = TAB_HEIGHT + TAB_GAP;

describe("sizes", () => {
  it("gives each window its three bodies, small by default", () => {
    expect(floatBox("captions", "S")).toEqual({ width: 420, height: 76 });
    expect(floatBox("captions", "M")).toEqual({ width: 520, height: 120 });
    expect(floatBox("captions", "L")).toEqual({ width: 640, height: 260 });
    expect(floatBox("assist", "S")).toEqual({ width: 320, height: 120 });
    expect(floatBox("assist", "M")).toEqual({ width: 380, height: 260 });
    expect(floatBox("assist", "L")).toEqual({ width: 440, height: 440 });
  });

  it("makes Urdu captions tall enough for whole Nastaliq lines, at the same width", () => {
    const line = 18 * 1.9;
    expect(floatBox("captions", "S", { urdu: true })).toEqual({ width: 420, height: 92 });
    expect(floatBox("captions", "S", { urdu: true }).height).toBeGreaterThanOrEqual(Math.ceil(2 * line) + 2 * 8);
    expect(floatBox("captions", "M", { urdu: true }).height).toBeGreaterThanOrEqual(Math.ceil(3 * line) + 2 * 8);
    expect(floatBox("captions", "L", { urdu: true })).toEqual(floatBox("captions", "L"));
    // The card's text is not Nastaliq-sized: its boxes stay.
    expect(floatBox("assist", "S", { urdu: true })).toEqual(floatBox("assist", "S"));
  });

  it("names the size a body has, and none for a dragged one", () => {
    expect(sizeOf("captions", { width: 520, height: 120 })).toBe("M");
    expect(sizeOf("captions", { width: 420, height: 92 }, { urdu: true })).toBe("S");
    expect(sizeOf("captions", { width: 420, height: 92 })).toBeNull();
    expect(sizeOf("assist", { width: 500, height: 300 })).toBeNull();
  });

  it("switches between S and M on a double-click, and back to S from L or a dragged size", () => {
    expect(toggledSize("S")).toBe("M");
    expect(toggledSize("M")).toBe("S");
    expect(toggledSize("L")).toBe("S");
    expect(toggledSize(null)).toBe("S");
  });

  it("picks S, M and L with 1, 2 and 3, and nothing with other keys", () => {
    expect(["1", "2", "3"].map(sizeForKey)).toEqual(["S", "M", "L"]);
    expect(sizeForKey("4")).toBeNull();
    expect(sizeForKey("0")).toBeNull();
  });

  it("keeps the pill 36 tall at rest and open, only wider with its buttons", () => {
    expect(PILL_REST).toEqual({ width: 168, height: 36 });
    expect(PILL_OPEN_WIDTH).toBe(240);
  });
});

describe("places", () => {
  it("starts at the top right, 24 px in, the card 18 px under the captions with room for its tab", () => {
    const { captions, assist } = defaultPlaces(work, floatBox("captions", "S"), floatBox("assist", "S"));
    expect(captions).toEqual({ x: 1440 - 24 - 420, y: 25 + 24 + tab, width: 420, height: 76 });
    expect(assist.x + assist.width).toBe(1440 - EDGE_MARGIN);
    expect(assist.y).toBe(captions.y + captions.height + STACK_GAP + tab);
  });

  it("puts the card beside the captions when there is no room under them", () => {
    const short: Rect = { x: 0, y: 25, width: 1366, height: 700 };
    const { captions, assist } = defaultPlaces(short, floatBox("captions", "L"), floatBox("assist", "L"));
    expect(assist.y).toBe(captions.y);
    expect(assist.x + assist.width).toBe(captions.x - STACK_GAP);
    expect(assist.y + assist.height).toBeLessThanOrEqual(short.y + short.height);
  });

  it("snaps an edge dropped within 16 px of the margin line onto it, both edges near a corner", () => {
    const near = snapped({ x: 1440 - 420 - 24 - 12, y: 25 + tab + 24 + 10, width: 420, height: 76 }, work);
    expect(near.x).toBe(1440 - 24 - 420);
    expect(near.y).toBe(25 + tab + 24);
    const bottomLeft = snapped({ x: 3, y: 900 - 76 - 30, width: 420, height: 76 }, work);
    expect(bottomLeft).toEqual({ x: 24, y: 900 - 24 - 76, width: 420, height: 76 });
  });

  it("leaves a drop in the open where it is, and pulls one that left the display back onto it", () => {
    const open = { x: 600, y: 400, width: 420, height: 76 };
    expect(snapped(open, work)).toEqual(open);
    const off = snapped({ x: 1400, y: -50, width: 420, height: 76 }, work);
    expect(off).toEqual({ x: 1440 - 24 - 420, y: 25 + tab + 24, width: 420, height: 76 });
  });

  it("grows a window from the corner it sits nearest to, and keeps it on the display", () => {
    const topRight = { x: 1440 - 24 - 420, y: 25 + tab + 24, width: 420, height: 76 };
    const l = resized(topRight, floatBox("captions", "L"), work);
    expect(l.x + l.width).toBe(topRight.x + topRight.width);
    expect(l.y).toBe(topRight.y);
    const bottomLeft = { x: 24, y: 900 - 24 - 120, width: 380, height: 120 };
    const m = resized(bottomLeft, floatBox("assist", "M"), work);
    expect(m.x).toBe(24);
    expect(m.y + m.height).toBe(900 - 24);
  });

  it("never lets a dragged corner make a window smaller than S or larger than the display", () => {
    expect(draggedBox("assist", { width: 100, height: 40 }, work)).toEqual(floatBox("assist", "S"));
    expect(draggedBox("captions", { width: 300, height: 50 }, work, { urdu: true })).toEqual({ width: 420, height: 92 });
    const huge = draggedBox("captions", { width: 5000, height: 5000 }, work);
    expect(huge.width).toBe(1440 - 2 * EDGE_MARGIN);
    expect(huge.height).toBe(875 - 2 * EDGE_MARGIN - tab);
    expect(draggedBox("assist", { width: 500.4, height: 300.6 }, work)).toEqual({ width: 500, height: 301 });
  });
});

describe("dimming", () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());

  it("dims 4 seconds after the pointer leaves and comes back at once when it returns", () => {
    const { result, rerender } = renderHook(({ active }) => useIdleDim(active), { initialProps: { active: false } });
    expect(result.current).toBe(false);
    act(() => vi.advanceTimersByTime(IDLE_DIM_AFTER_MS - 1));
    expect(result.current).toBe(false);
    act(() => vi.advanceTimersByTime(1));
    expect(result.current).toBe(true);
    rerender({ active: true });
    expect(result.current).toBe(false);
    act(() => vi.advanceTimersByTime(IDLE_DIM_AFTER_MS * 3));
    expect(result.current).toBe(false);
  });

  it("wakes for a new answer and waits the 4 seconds again", () => {
    const { result, rerender } = renderHook(({ wake }) => useIdleDim(false, wake), { initialProps: { wake: 1 } });
    act(() => vi.advanceTimersByTime(IDLE_DIM_AFTER_MS));
    expect(result.current).toBe(true);
    rerender({ wake: 2 });
    expect(result.current).toBe(false);
    act(() => vi.advanceTimersByTime(IDLE_DIM_AFTER_MS));
    expect(result.current).toBe(true);
  });
});

describe("tokens", () => {
  it("has the tab, the pill and the dimming as the shared design values give them", () => {
    const json = JSON.parse(readFileSync(resolve(__dirname, "../../../../tokens/component/desktop.json"), "utf8"));
    const f = json.desktop.floating;
    const px = (t: { $value: string }) => Number.parseFloat(t.$value);
    expect(px(f.tab.height)).toBe(TAB_HEIGHT);
    expect(px(f.tab.gap)).toBe(TAB_GAP);
    expect(px(f.pill.height)).toBe(PILL_REST.height);
    expect(px(f.pill["width-rest"])).toBe(PILL_REST.width);
    expect(px(f.pill["width-open"])).toBe(PILL_OPEN_WIDTH);
    expect(f.idle.opacity.$value).toBe(IDLE_OPACITY);
    expect(px(f.idle.after)).toBe(IDLE_DIM_AFTER_MS);
  });
});
