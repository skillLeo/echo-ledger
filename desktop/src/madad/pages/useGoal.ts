// What our user wants from this call, as the core keeps it. The core writes a file each time, so it hears of it when the typing pauses,
// when the field is left and before the call starts, and never of a text it has already.
import { useCallback, useEffect, useRef, useState } from "react";

/** So long nobody typed: the sentence stands for now. */
export const GOAL_PAUSE_MS = 700;

export interface GoalCore {
  read: () => Promise<string>;
  write: (goal: string) => Promise<unknown>;
}

/** The goal of one call. The next call has its own, so nothing typed for one can reach the other. */
interface Own {
  call: string | null;
  core: GoalCore;
  text: string;
  /** Null for as long as nobody knows what the core has. */
  kept: string | null;
  typed: boolean;
  pause?: ReturnType<typeof setTimeout>;
  writing: Promise<void> | null;
}

/** Done when the core has the newest text. A text that could not be kept is tried again the next time. */
function keepOf(own: Own): Promise<void> {
  clearTimeout(own.pause);
  // One write at a time: the newest text is also the last one to arrive.
  if (own.writing) return own.writing.then(() => keepOf(own));
  const { text } = own;
  if (!own.typed || text === own.kept) return Promise.resolve();
  own.writing = own.core.write(text).then(() => { own.kept = text; }, () => undefined).then(() => { own.writing = null; });
  return own.writing;
}

/** `call`: the call the goal is for, null for one that has no id yet; when it gets its id, the goal stays with it. For another call the
 *  field starts new, and what still waits goes out through the core it was typed for. */
export function useGoal(call: string | null, core: GoalCore) {
  const now = useRef<Own>(undefined);
  if (now.current?.call === null) now.current.call = call;
  if (now.current?.call !== call) now.current = { call, core, text: "", kept: null, typed: false, writing: null };
  const own = now.current!;
  own.core = core;
  const [shown, setShown] = useState({ own, goal: "" });
  useEffect(() => {
    let here = true;
    own.core.read().then((text) => {
      // Somebody who types already is not interrupted by what stood there before, and what they typed is newer than this answer.
      if (!here || own.typed) return;
      own.kept = text;
      own.text = text;
      setShown({ own, goal: text });
    }, () => undefined);
    return () => { here = false; void keepOf(own); };
  }, [own]);
  const onGoal = useCallback((text: string) => {
    own.text = text;
    own.typed = true;
    setShown({ own, goal: text });
    clearTimeout(own.pause);
    own.pause = setTimeout(() => void keepOf(own), GOAL_PAUSE_MS);
  }, [own]);
  /** Before the call starts, so that it goes with it. */
  const keep = useCallback(() => keepOf(own), [own]);
  return { goal: shown.own === own ? shown.goal : "", onGoal, keep };
}
