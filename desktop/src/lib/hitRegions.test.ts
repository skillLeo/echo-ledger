import { afterEach, describe, expect, it, vi } from "vitest";
import { renderHook } from "@testing-library/react";
import { collectRegions, useHitRegions } from "./hitRegions";
import { callsOf, resetTauriMock, respond } from "../test/tauri";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);

const box = (left: number, top: number, width: number, height: number) =>
  ({ left, top, width, height, right: left + width, bottom: top + height, x: left, y: top, toJSON: () => ({}) }) as DOMRect;
const settle = () => new Promise((resolve) => setTimeout(resolve, 80));

describe("collectRegions", () => {
  afterEach(() => {
    document.body.innerHTML = "";
  });

  it("reports [data-hit] rects scaled by the device pixel ratio", () => {
    const el = document.createElement("div");
    el.setAttribute("data-hit", "");
    el.getBoundingClientRect = () => ({ left: 10, top: 20, width: 30, height: 40, right: 40, bottom: 60, x: 10, y: 20, toJSON: () => ({}) });
    document.body.appendChild(el);

    expect(collectRegions(document, 2)).toEqual([{ x: 20, y: 40, w: 60, h: 80 }]);
  });

  it("sends a resize handle as it is, named by its edge, the rest padded", () => {
    const handle = document.createElement("span");
    handle.setAttribute("data-hit", "");
    handle.setAttribute("data-edge", "ne");
    handle.getBoundingClientRect = () => box(100, 6, 14, 14);
    const button = document.createElement("button");
    button.setAttribute("data-hit", "");
    button.getBoundingClientRect = () => box(10, 10, 20, 20);
    document.body.append(handle, button);

    expect(collectRegions(document, 2, 6)).toEqual([{ x: 200, y: 12, w: 28, h: 28, edge: "ne" }, { x: 8, y: 8, w: 64, h: 64 }]);
  });

  it("ignores zero-size regions and elements without the marker", () => {
    const hidden = document.createElement("div");
    hidden.setAttribute("data-hit", "");
    hidden.getBoundingClientRect = () => ({ left: 0, top: 0, width: 0, height: 0, right: 0, bottom: 0, x: 0, y: 0, toJSON: () => ({}) });
    const plain = document.createElement("div");
    plain.getBoundingClientRect = () => ({ left: 1, top: 1, width: 5, height: 5, right: 6, bottom: 6, x: 1, y: 1, toJSON: () => ({}) });
    document.body.append(hidden, plain);

    expect(collectRegions(document, 1)).toEqual([]);
  });
});

describe("a window that faded out", () => {
  afterEach(() => {
    document.body.innerHTML = "";
  });

  it("has no hit region left, whatever its parts say, until it is back", () => {
    const captions = document.createElement("div");
    const toggle = document.createElement("button");
    toggle.setAttribute("data-hit", "");
    toggle.getBoundingClientRect = () => box(10, 10, 20, 20);
    captions.append(toggle);
    document.body.append(captions);
    expect(collectRegions(document, 1)).toEqual([{ x: 10, y: 10, w: 20, h: 20 }]);
    captions.setAttribute("data-faded", "true");
    expect(collectRegions(document, 1)).toEqual([]);
    captions.removeAttribute("data-faded");
    expect(collectRegions(document, 1)).toHaveLength(1);
  });
});

describe("useHitRegions", () => {
  afterEach(() => {
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
  });

  it("re-measures within a frame after any scroll area scrolls, and stops after unmount", async () => {
    resetTauriMock();
    respond("overlay_set_hit_regions", undefined);
    vi.stubGlobal("ResizeObserver", class { observe() {} disconnect() {} });
    vi.stubGlobal("devicePixelRatio", 1);
    let rect = box(10, 10, 20, 20);
    const button = document.createElement("div");
    button.setAttribute("data-hit", "");
    button.getBoundingClientRect = () => rect;
    const scroller = document.createElement("div");
    document.body.append(button, scroller);

    const { unmount } = renderHook(() => useHitRegions([]));
    expect(callsOf("overlay_set_hit_regions")).toHaveLength(1);

    rect = box(10, 40, 20, 20);
    await settle();
    expect(callsOf("overlay_set_hit_regions")).toHaveLength(1);

    // `scroll` from an element does not bubble; the hook must still see it.
    scroller.dispatchEvent(new Event("scroll", { bubbles: false }));
    await settle();
    expect(callsOf("overlay_set_hit_regions")).toHaveLength(2);
    expect(callsOf("overlay_set_hit_regions")[1]).toEqual({ regions: [{ x: 4, y: 34, w: 32, h: 32 }], scale: 1 });

    unmount();
    rect = box(50, 50, 20, 20);
    scroller.dispatchEvent(new Event("scroll", { bubbles: false }));
    await settle();
    expect(callsOf("overlay_set_hit_regions")).toHaveLength(2);
  });

  it("says the scale it measured at, and reports again when the window moved to a monitor with another one", async () => {
    resetTauriMock();
    respond("overlay_set_hit_regions", undefined);
    vi.stubGlobal("ResizeObserver", class { observe() {} disconnect() {} });
    vi.stubGlobal("devicePixelRatio", 1);
    const button = document.createElement("div");
    button.setAttribute("data-hit", "");
    button.getBoundingClientRect = () => box(10, 10, 20, 20);
    document.body.append(button);

    const { unmount } = renderHook(() => useHitRegions([]));
    expect(callsOf("overlay_set_hit_regions")).toEqual([{ regions: [{ x: 4, y: 4, w: 32, h: 32 }], scale: 1 }]);
    // Dragged onto a 150 % monitor: the CSS layout is the same, the scale is not (the safety timer catches it).
    vi.stubGlobal("devicePixelRatio", 1.5);
    await new Promise((resolve) => setTimeout(resolve, 800));
    expect(callsOf("overlay_set_hit_regions").at(-1)).toEqual({ regions: [{ x: 6, y: 6, w: 48, h: 48 }], scale: 1.5 });
    unmount();
  });

  it("still reports regions where ResizeObserver does not exist", () => {
    resetTauriMock();
    respond("overlay_set_hit_regions", undefined);
    vi.stubGlobal("ResizeObserver", undefined);
    vi.stubGlobal("devicePixelRatio", 1);
    const button = document.createElement("div");
    button.setAttribute("data-hit", "");
    button.getBoundingClientRect = () => box(0, 0, 10, 10);
    document.body.append(button);

    const { unmount } = renderHook(() => useHitRegions([]));
    expect(callsOf("overlay_set_hit_regions")).toHaveLength(1);
    unmount();
    vi.unstubAllGlobals();
  });
});
