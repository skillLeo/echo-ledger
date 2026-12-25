// What our user wants from this call, as the core keeps it. The core writes a file each time, so it hears of it when the typing pauses,
// when the field is left and before the call starts, and never of a text it has already.
import { useCallback, useEffect, useRef, useState } from "react";

/** So long nobody typed: the sentence stands for now. */
export const GOAL_PAUSE_MS = 700;

export interface GoalCore {
  read: () => Promise<string>;
  write: (goal: string) => Promise<unknown>;
}

export function useGoal(core: GoalCore) {
  const [goal, setGoal] = useState("");
  /** `kept` is null for as long as nobody knows what the core has. */
  const now = useRef<{ core: GoalCore; text: string; kept: string | null; typed: boolean }>({ core, text: "", kept: null, typed: false });
  now.current.core = core;
  const pause = useRef<ReturnType<typeof setTimeout>>(undefined);
  /** Before the call starts, so that it goes with it. A text that could not be kept is tried again the next time. */
  const keep = useCallback(async () => {
    clearTimeout(pause.current);
    const { core: at, text, kept, typed } = now.current;
    if (!typed || text === kept) return;
    now.current.kept = text;
    try {
      await at.write(text);
    } catch {
      if (now.current.kept === text) now.current.kept = kept;
    }
  }, []);
  useEffect(() => {
    let here = true;
    now.current.core.read().then((text) => {
      // Somebody who types already is not interrupted by what stood there before, and what they typed is newer than this answer.
      if (!here || now.current.typed) return;
      now.current.kept = text;
      now.current.text = text;
      setGoal(text);
    }, () => undefined);
    return () => { here = false; void keep(); };
  }, [keep]);
  const onGoal = useCallback((text: string) => {
    now.current.text = text;
    now.current.typed = true;
    setGoal(text);
    clearTimeout(pause.current);
    pause.current = setTimeout(() => void keep(), GOAL_PAUSE_MS);
  }, [keep]);
  return { goal, onGoal, keep };
}
