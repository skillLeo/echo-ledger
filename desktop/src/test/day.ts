// What a page says of a day depends on today: a day of another year has its year with it. Tests that read days have a day of
// their own, so none turns red as the year changes.
import { afterEach, beforeEach, vi } from "vitest";

/** In this block of tests it is `now`; only the calendar stands still, the timers run. */
export function onDay(now: Date): void {
  beforeEach(() => void vi.useFakeTimers({ toFake: ["Date"], now }));
  afterEach(() => void vi.useRealTimers());
}
