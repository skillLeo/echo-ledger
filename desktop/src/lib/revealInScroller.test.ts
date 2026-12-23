import { afterEach, describe, expect, it, vi } from "vitest";
import { revealInScroller, revealOffset } from "./revealInScroller";

const rect = (top: number, height: number) => ({ top, bottom: top + height, height } as DOMRect);

describe("revealOffset", () => {
  const area = rect(100, 400);
  it("puts the row in the middle, its start at the top or its end at the bottom", () => {
    expect(revealOffset(rect(700, 40), area, "center")).toBe(700 - 100 - (400 - 40) / 2);
    expect(revealOffset(rect(700, 40), area, "start")).toBe(600);
    expect(revealOffset(rect(700, 40), area, "end")).toBe(740 - 500);
  });
  it("keeps the area's scroll padding, as scrollIntoView does", () => {
    expect(revealOffset(rect(700, 40), area, "start", 48)).toBe(552);
    expect(revealOffset(rect(700, 40), area, "center", 48, 0)).toBe(700 - 148 - (352 - 40) / 2);
  });
  it("moves only as far as needed for nearest, and not at all when the row shows", () => {
    expect(revealOffset(rect(200, 40), area, "nearest")).toBe(0);
    expect(revealOffset(rect(60, 40), area, "nearest")).toBe(-40);
    expect(revealOffset(rect(520, 40), area, "nearest")).toBe(60);
  });
});

describe("revealInScroller", () => {
  afterEach(() => { document.body.innerHTML = ""; vi.restoreAllMocks(); });

  it("moves only the box a person can scroll, never a clipped one above it", () => {
    document.body.innerHTML = `<main id="clip" style="overflow:hidden"><div id="area" style="overflow-y:auto"><p id="row">row</p></div></main>`;
    const [clip, area, row] = ["clip", "area", "row"].map((id) => document.getElementById(id) as HTMLElement);
    Object.defineProperty(area, "scrollHeight", { value: 2000 });
    Object.defineProperty(area, "clientHeight", { value: 400 });
    Object.defineProperty(clip, "scrollHeight", { value: 430 });
    Object.defineProperty(clip, "clientHeight", { value: 400 });
    area.getBoundingClientRect = () => rect(100, 400);
    row.getBoundingClientRect = () => rect(900, 40);
    const scrollTo = vi.fn();
    area.scrollTo = scrollTo as unknown as typeof area.scrollTo;
    row.scrollIntoView = vi.fn();
    revealInScroller(row, "center", "smooth");
    expect(scrollTo).toHaveBeenCalledWith({ top: 900 - 100 - (400 - 40) / 2, behavior: "smooth" });
    expect(row.scrollIntoView).not.toHaveBeenCalled();
    expect(clip.scrollTop).toBe(0);
  });

  it("falls back to scrollIntoView where nothing scrolls", () => {
    document.body.innerHTML = `<div><p id="row">row</p></div>`;
    const row = document.getElementById("row") as HTMLElement;
    row.scrollIntoView = vi.fn();
    revealInScroller(row, "start");
    expect(row.scrollIntoView).toHaveBeenCalledWith({ block: "start", behavior: "auto" });
  });
});
