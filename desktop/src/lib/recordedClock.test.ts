// The main window's one recording clock: the side bar, Home and the Assistant page's call row read it, so they never
// differ by a second.
import { act, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import mainApp from "../views/main/MainApp.tsx?raw";
import { useRecordedClock } from "./recordedClock";

describe("useRecordedClock", () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date("2026-12-22T10:00:00.400Z"));
  });
  afterEach(() => vi.useRealTimers());

  it("goes on a second at a time between status reads, never back by less than a second, and stands still paused", () => {
    const { result, rerender } = renderHook(({ active, paused, ms }) => useRecordedClock(active, paused, ms), { initialProps: { active: true, paused: false, ms: 135_400 } });
    expect(result.current).toBe(135_000);
    // It looks every quarter second: the second turns within that.
    act(() => { vi.advanceTimersByTime(1_000); });
    expect(result.current, "its second turned").toBe(136_000);
    // A status read a little behind what shows: it keeps its own time.
    rerender({ active: true, paused: false, ms: 135_900 });
    expect(result.current).toBe(136_000);
    act(() => { vi.advanceTimersByTime(1_000); });
    expect(result.current).toBe(137_000);
    // A read far off (a gap the core knows of): the core's.
    rerender({ active: true, paused: false, ms: 200_000 });
    expect(result.current).toBe(200_000);
    // Paused: it stands still.
    rerender({ active: true, paused: true, ms: 201_200 });
    act(() => { vi.advanceTimersByTime(5_000); });
    expect(result.current).toBe(201_000);
    // Nothing recording: 0.
    rerender({ active: false, paused: false, ms: 0 });
    expect(result.current).toBe(0);
  });

  it("is the one time the main window gives the side bar, Home and the call row", () => {
    expect(mainApp).toContain("const recordedMs = useRecordedClock(!!status?.recording, !!status?.paused, status?.elapsedMs ?? 0);");
    expect(mainApp).toContain("shellChip({ ...status, elapsedMs: recordedMs, canRecord }");
    expect(mainApp).toContain("<HomeV2 status={{ ...status, elapsedMs: recordedMs }}");
    expect(mainApp).toContain("{ ...status.recording, elapsedMs: recordedMs, paused: status.paused }");
    expect(mainApp).not.toMatch(/elapsedMs: status\\.elapsedMs/);
  });
});
