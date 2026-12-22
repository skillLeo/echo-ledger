// The main window's one recording clock: the side bar, Home and the Assistant page's call row read it, so they never
// differ by a second; only they draw again as it ticks, and it doesn't tick while the window is hidden.
import { act, render, renderHook } from "@testing-library/react";
import { createElement, type ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import mainApp from "../views/main/MainApp.tsx?raw";
import { createRecordedClock, RecordedClockContext, useRecordedMs, useRecordedTime, type RecordedClock } from "./recordedClock";

describe("the recording clock", () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date("2026-12-22T10:00:00.400Z"));
  });
  afterEach(() => vi.useRealTimers());

  it("goes on a second at a time between status reads, never back by less than a second, and stands still paused", () => {
    const clock = createRecordedClock();
    const heard = vi.fn();
    clock.subscribe(heard);
    clock.feed({ active: true, paused: false, elapsedMs: 135_400 });
    expect(clock.read()).toBe(135_000);
    // It looks every quarter second: the second turns within that, and its readers hear of it once.
    heard.mockClear();
    vi.advanceTimersByTime(1_000);
    expect(clock.read(), "its second turned").toBe(136_000);
    expect(heard).toHaveBeenCalledTimes(1);
    // A status read a little behind what shows: it keeps its own time.
    clock.feed({ active: true, paused: false, elapsedMs: 135_900 });
    expect(clock.read()).toBe(136_000);
    vi.advanceTimersByTime(1_000);
    expect(clock.read()).toBe(137_000);
    // A read far off (a gap the core knows of): the core's.
    clock.feed({ active: true, paused: false, elapsedMs: 200_000 });
    expect(clock.read()).toBe(200_000);
    // Paused: it stands still, and nothing ticks.
    clock.feed({ active: true, paused: true, elapsedMs: 201_200 });
    expect(vi.getTimerCount()).toBe(0);
    vi.advanceTimersByTime(5_000);
    expect(clock.read()).toBe(201_000);
    // Nothing recording: 0.
    clock.feed({ active: false, paused: false, elapsedMs: 0 });
    expect(clock.read()).toBe(0);
  });

  it("doesn't tick while the window is off screen (the core's word) or nobody shows the time, and reads the time again as it shows", () => {
    const clock = createRecordedClock();
    clock.feed({ active: true, paused: false, elapsedMs: 10_000 });
    // Nobody reads it: no timer.
    expect(vi.getTimerCount()).toBe(0);
    const heard = vi.fn();
    const stop = clock.subscribe(heard);
    expect(vi.getTimerCount()).toBe(1);
    // Off screen: no timer, no reader told, status reads included.
    clock.setShown(false);
    expect(vi.getTimerCount()).toBe(0);
    heard.mockClear();
    vi.advanceTimersByTime(30_000);
    clock.feed({ active: true, paused: false, elapsedMs: 40_000 });
    expect(heard).not.toHaveBeenCalled();
    expect(clock.read()).toBe(10_000);
    // Shown again: the time it is now, at once, and ticking again.
    clock.setShown(true);
    expect(clock.read()).toBe(40_000);
    expect(heard).toHaveBeenCalledTimes(1);
    expect(vi.getTimerCount()).toBe(1);
    vi.advanceTimersByTime(1_000);
    expect(clock.read()).toBe(41_000);
    // The last reader goes: the timer goes too.
    stop();
    expect(vi.getTimerCount()).toBe(0);
  });

  it("draws again only the lines that show the time; without a clock they show the time they are given", () => {
    const clock = createRecordedClock();
    clock.feed({ active: true, paused: false, elapsedMs: 75_000 });
    let pageDraws = 0;
    let lineDraws = 0;
    const Line = () => {
      lineDraws += 1;
      return createElement("span", { "data-testid": "time" }, useRecordedTime("1:14"));
    };
    const Page = () => {
      pageDraws += 1;
      return createElement(Line);
    };
    const { getByTestId } = render(createElement(RecordedClockContext.Provider, { value: clock }, createElement(Page)));
    expect(getByTestId("time")).toHaveTextContent("1:15");
    const [page, line] = [pageDraws, lineDraws];
    for (let s = 0; s < 3; s += 1) act(() => { vi.advanceTimersByTime(1_000); });
    expect(getByTestId("time")).toHaveTextContent("1:18");
    expect(pageDraws, "the page around it never draws again").toBe(page);
    expect(lineDraws).toBe(line + 3);
    // No clock (the gallery, a page's own tests): the given time; none stays none.
    expect(renderHook(() => useRecordedTime("2:15")).result.current).toBe("2:15");
    expect(renderHook(() => useRecordedTime(undefined)).result.current).toBeUndefined();
    expect(renderHook(() => useRecordedMs(135_000)).result.current).toBe(135_000);
    // With a clock, the clock's, whatever the caller had.
    const withClock = ({ children }: { children: ReactNode }) => createElement(RecordedClockContext.Provider, { value: clock as RecordedClock }, children);
    expect(renderHook(() => useRecordedMs(undefined), { wrapper: withClock }).result.current).toBe(78_000);
    expect(renderHook(() => useRecordedTime(undefined), { wrapper: withClock }).result.current).toBeUndefined();
  });

  it("is the main window's one clock, fed by the status and never state of the window", () => {
    expect(mainApp).toContain("const [recordedClock] = useState(createRecordedClock);");
    expect(mainApp).toContain("recordedClock.feed({ active: !!status?.recording, paused: !!status?.paused, elapsedMs: status?.elapsedMs ?? 0 })");
    expect(mainApp).toContain("<RecordedClockContext.Provider value={recordedClock}>");
    // Whether the window shows is the core's main:visibility (WebView2 isn't told when it hides).
    expect(mainApp).toContain("useLayoutEffect(() => recordedClock.setShown(shown), [recordedClock, shown]);");
    expect(mainApp.indexOf("const shown = useWindowShown();")).toBeLessThan(mainApp.indexOf("recordedClock.setShown(shown)"));
    expect(mainApp).not.toContain("useRecordedClock");
    expect(mainApp).not.toContain("recordedMs");
  });
});
