// One clock for a recording's time in the main window: the side bar's Record button and status line, Home's strip and
// the Assistant page's call row all read it, so they always show the same second. It is the core's elapsed time as the
// status read brings it (every 1.5 s), kept going a second at a time between reads; a read a little behind never steps
// it back (as the pill's timer), and it stands still while paused.
//
// It is a small store, not state of the window: only the few lines that show the time draw again when its second
// turns, never the whole window, and it doesn't tick at all while the window is hidden (it reads the time again as the
// window shows). Whether the window shows is the core's word (main:visibility, lib/visibility), given by setShown:
// WebView2 isn't told when the window hides, so the page's own visibility can't say.
import { createContext, useContext, useSyncExternalStore } from "react";
import { elapsedAt, nextAnchor, type TimerAnchor } from "./controls";
import { timestamp } from "./format";

/** How often a running clock looks whether its second turned (it tells its readers only then). */
const LOOK_MS = 250;

/** What the clock is fed from the core's status. */
export interface RecordedState {
  active: boolean;
  paused: boolean;
  elapsedMs: number;
}

export interface RecordedClock {
  /** A status read (or any change of the recording): where the clock stands now. */
  feed(state: RecordedState): void;
  /** Whether the window is on screen (the core's main:visibility): hidden, it doesn't tick. */
  setShown(shown: boolean): void;
  /** The recording's time in whole seconds (as ms); 0 with nothing recording. */
  read(): number;
  subscribe(listener: () => void): () => void;
}

/** A recording clock for one window, shown until it is told otherwise. */
export function createRecordedClock(): RecordedClock {
  let anchor: TimerAnchor | null = null;
  let time = 0;
  let onScreen = true;
  let timer: ReturnType<typeof setInterval> | null = null;
  const listeners = new Set<() => void>();
  const look = () => {
    const next = wholeSeconds(elapsedAt(anchor, Date.now()));
    if (next === time) return;
    time = next;
    listeners.forEach((l) => l());
  };
  // It ticks only while someone shows the time, the recording runs and the window can be seen.
  const sync = () => {
    const run = listeners.size > 0 && !!anchor?.running && onScreen;
    if (run && timer === null) timer = setInterval(look, LOOK_MS);
    if (!run && timer !== null) {
      clearInterval(timer);
      timer = null;
    }
  };
  return {
    feed(state) {
      anchor = nextAnchor(anchor, state, Date.now());
      // Hidden: the anchor keeps the time; the readers hear of it when the window shows.
      if (onScreen || !state.active) look();
      sync();
    },
    setShown(next) {
      if (next === onScreen) return;
      onScreen = next;
      // Shown again: the time it is now, at once.
      if (onScreen) look();
      sync();
    },
    read: () => time,
    subscribe(listener) {
      listeners.add(listener);
      sync();
      return () => {
        listeners.delete(listener);
        sync();
      };
    },
  };
}

const wholeSeconds = (ms: number): number => Math.floor(Math.max(0, ms) / 1000) * 1000;

/** The main window's clock; none in the gallery and in a page's own tests (they show the time they are given). */
export const RecordedClockContext = createContext<RecordedClock | null>(null);

const noClock = () => () => undefined;

/**
 * The recording's time (ms, whole seconds) from the window's clock; `given` (the core's time as the caller has it)
 * where there is no clock.
 */
export function useRecordedMs<T extends number | null | undefined>(given: T): number | T {
  const clock = useContext(RecordedClockContext);
  return useSyncExternalStore(clock ? clock.subscribe : noClock, () => (clock ? clock.read() : given));
}

/**
 * A recording's time as a line shows it ("1:40") from the window's clock, for a line that has one (`given`, the time
 * as the caller worked it out); none stays none.
 */
export function useRecordedTime(given: string | undefined): string | undefined {
  const clock = useContext(RecordedClockContext);
  const ms = useSyncExternalStore(clock ? clock.subscribe : noClock, () => (clock ? clock.read() : null));
  return given === undefined || ms === null ? given : timestamp(ms);
}
