// The recording's time. It counts by itself between two messages of the core, so a second that passes draws only this.
import { useEffect, useState } from "react";

export interface CallTime {
  /** The recording's length when this came from the core. */
  ms: number;
  /** False while paused, before and after: the time stands still. */
  running: boolean;
}

/** 4:16, 1:02:16. */
export function timeText(ms: number): string {
  const s = Math.max(0, Math.floor(ms / 1000));
  const two = (n: number) => String(n).padStart(2, "0");
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  return h > 0 ? `${h}:${two(m)}:${two(s % 60)}` : `${m}:${two(s % 60)}`;
}

export function CallClock({ time }: { time: CallTime }) {
  const [now, setNow] = useState(time.ms);
  const { ms, running } = time;
  useEffect(() => {
    setNow(ms);
    if (!running) return;
    const from = performance.now();
    let timer = 0;
    // Next tick when the shown second ends, counted from the steady clock: a late timer never adds up.
    const tick = () => {
      const at = ms + (performance.now() - from);
      setNow(at);
      timer = window.setTimeout(tick, 1000 - (at % 1000));
    };
    timer = window.setTimeout(tick, 1000 - (ms % 1000));
    return () => window.clearTimeout(timer);
  }, [ms, running]);
  return <bdi dir="ltr" className="mdf-time">{timeText(now)}</bdi>;
}
