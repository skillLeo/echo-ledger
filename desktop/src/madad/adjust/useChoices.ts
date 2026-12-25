// The choices in React: one reader and one way to change them. Another page of the same computer (a second window) that
// changes them is heard too.
import { useCallback, useEffect, useState } from "react";
import { changed, keepChoices, KEPT_KEY, readChoices, type CallChoices } from "./choices";

export type ChangeChoices = (change: Partial<CallChoices>) => void;

export function useChoices(): [CallChoices, ChangeChoices] {
  const [choices, setChoices] = useState(readChoices);
  const change = useCallback<ChangeChoices>((next) => {
    setChoices((now) => {
      const after = changed(now, next);
      keepChoices(after);
      return after;
    });
  }, []);
  useEffect(() => {
    const heard = (e: StorageEvent) => {
      if (e.key === KEPT_KEY || e.key === null) setChoices(readChoices());
    };
    window.addEventListener("storage", heard);
    return () => window.removeEventListener("storage", heard);
  }, []);
  return [choices, change];
}
