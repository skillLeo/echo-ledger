// See plans was pressed on the card: the plan is read again until it changes, so a month's looks lifted by a new plan
// come back without a restart. The card never takes focus (its window doesn't become key), so its `focus` never
// fires: the plan is read every 10 s for 5 minutes, and at once when the pointer comes onto the card or presses on it.
import { useCallback, useEffect, useState } from "react";

export const REREAD_EVERY_MS = 10_000;
export const REREAD_FOR_MS = 5 * 60_000;
/** The pointer coming and going over the card reads the plan at most this often. */
export const REREAD_POINTER_GAP_MS = 2_000;

export type PlanReread = {
  /** See plans was pressed: read again for the next 5 minutes (a second press starts the 5 minutes over). */
  start: () => void;
  /** The plan changed (or the card closed): no more reads. */
  stop: () => void;
};

export function usePlanReread(read: () => void): PlanReread {
  // Each press is its own run: a new number restarts the timers.
  const [run, setRun] = useState(0);
  useEffect(() => {
    if (!run) return;
    let last = 0;
    const again = () => {
      last = Date.now();
      read();
    };
    const pointer = () => {
      if (Date.now() - last >= REREAD_POINTER_GAP_MS) again();
    };
    const every = window.setInterval(again, REREAD_EVERY_MS);
    const end = window.setTimeout(() => setRun(0), REREAD_FOR_MS);
    const root = document.documentElement;
    root.addEventListener("pointerenter", pointer);
    root.addEventListener("pointerdown", pointer, true);
    return () => {
      window.clearInterval(every);
      window.clearTimeout(end);
      root.removeEventListener("pointerenter", pointer);
      root.removeEventListener("pointerdown", pointer, true);
    };
  }, [run, read]);
  return {
    start: useCallback(() => setRun((n) => n + 1), []),
    stop: useCallback(() => setRun(0), []),
  };
}
