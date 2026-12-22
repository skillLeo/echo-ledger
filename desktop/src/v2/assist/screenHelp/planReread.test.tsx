// See plans on the card: the card's window never takes focus, so the plan is read again on a timer and as the pointer
// comes onto the card or presses on it, never on a `focus` that doesn't come.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, renderHook } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { REREAD_EVERY_MS, REREAD_FOR_MS, REREAD_POINTER_GAP_MS, usePlanReread } from "./planReread";

describe("the plan read again after See plans", () => {
  beforeEach(() => {
    vi.useFakeTimers();
  });
  afterEach(() => {
    cleanup();
    vi.useRealTimers();
  });

  it("reads every 10 s for 5 minutes and as the pointer comes onto the card or presses on it, never on focus", () => {
    const read = vi.fn();
    const { result, unmount } = renderHook(() => usePlanReread(read));
    // Nothing before See plans.
    act(() => void vi.advanceTimersByTime(REREAD_EVERY_MS * 3));
    fireEvent.pointerEnter(document.documentElement);
    expect(read).not.toHaveBeenCalled();

    act(() => result.current.start());
    // The card's window never becomes key: a focus says nothing.
    window.dispatchEvent(new Event("focus"));
    expect(read).not.toHaveBeenCalled();
    act(() => void vi.advanceTimersByTime(REREAD_EVERY_MS));
    expect(read).toHaveBeenCalledTimes(1);
    // The pointer comes back onto the card: read at once, but not again for every move in and out.
    act(() => void vi.advanceTimersByTime(REREAD_POINTER_GAP_MS));
    fireEvent.pointerEnter(document.documentElement);
    expect(read).toHaveBeenCalledTimes(2);
    fireEvent.pointerDown(document.body);
    expect(read).toHaveBeenCalledTimes(2);
    act(() => void vi.advanceTimersByTime(REREAD_POINTER_GAP_MS));
    fireEvent.pointerDown(document.body);
    expect(read).toHaveBeenCalledTimes(3);

    // 5 minutes after the press: no more reads, on the timer or the pointer.
    act(() => void vi.advanceTimersByTime(REREAD_FOR_MS));
    const reads = read.mock.calls.length;
    expect(reads).toBeGreaterThanOrEqual(30);
    act(() => void vi.advanceTimersByTime(REREAD_EVERY_MS * 3));
    fireEvent.pointerEnter(document.documentElement);
    expect(read).toHaveBeenCalledTimes(reads);

    // A second press starts it over; the plan changing stops it.
    act(() => result.current.start());
    act(() => void vi.advanceTimersByTime(REREAD_EVERY_MS));
    expect(read).toHaveBeenCalledTimes(reads + 1);
    act(() => result.current.stop());
    act(() => void vi.advanceTimersByTime(REREAD_EVERY_MS * 3));
    fireEvent.pointerDown(document.body);
    expect(read).toHaveBeenCalledTimes(reads + 1);

    // The card closes mid-run: nothing is left behind.
    act(() => result.current.start());
    unmount();
    act(() => void vi.advanceTimersByTime(REREAD_EVERY_MS * 3));
    fireEvent.pointerEnter(document.documentElement);
    expect(read).toHaveBeenCalledTimes(reads + 1);
  });

  it("the card's screen help reads the plan through it, with no focus listener", () => {
    const hook = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "useScreenHelp.tsx"), "utf8");
    expect(hook).toContain("usePlanReread(refreshEntitlements)");
    expect(hook).toMatch(/onPlans: \(\) => \{\s*rereadPlan\(\);/);
    expect(hook).toMatch(/setLifted\(true\);\s*stopRereads\(\);/);
    expect(hook).not.toMatch(/addEventListener\("focus"/);
  });
});
