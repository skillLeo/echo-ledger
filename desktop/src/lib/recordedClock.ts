// One clock for a recording's time in the main window: the side bar's Record button, its status line and the Assistant
// page's call row all read it, so they always show the same second. It is the core's elapsed time as the status read
// brings it (every 1.5 s), kept going a second at a time between reads; a read a little behind never steps it back (as
// the pill's timer), and it stands still while paused.
import { useEffect, useRef, useState } from "react";
import { elapsedAt, nextAnchor, type TimerAnchor } from "./controls";

/** How often the clock looks whether its second turned (it changes what it gives only then). */
const LOOK_MS = 250;

/** The recording's time in whole seconds (as ms); 0 with nothing recording. */
export function useRecordedClock(active: boolean, paused: boolean, elapsedMs: number): number {
  const anchor = useRef<TimerAnchor | null>(null);
  const [shown, setShown] = useState(() => wholeSeconds(active ? elapsedMs : 0));
  useEffect(() => {
    anchor.current = nextAnchor(anchor.current, { active, paused, elapsedMs }, Date.now());
    const read = () => setShown(wholeSeconds(elapsedAt(anchor.current, Date.now())));
    read();
    if (!active || paused) return;
    const look = setInterval(read, LOOK_MS);
    return () => clearInterval(look);
  }, [active, paused, elapsedMs]);
  return shown;
}

const wholeSeconds = (ms: number): number => Math.floor(Math.max(0, ms) / 1000) * 1000;
