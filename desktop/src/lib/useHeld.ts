import { useState } from "react";

/**
 * `now`, and while `held` the value it had before: a better version of a text waits until the person has left the line they
 * are typing in. What belongs to something else (`of`, another recording) never waits.
 */
export function useHeld<T>(now: T, held: boolean, of: string | null): T {
  const [shown, setShown] = useState({ now, of });
  if (shown.of === of && (shown.now === now || held)) return shown.now;
  setShown({ now, of });
  return now;
}
