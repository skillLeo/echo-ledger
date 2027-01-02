// How long a deleted recording can be restored: the server's setting (contract 2.0.0-b), read by the core
// (`trash_keep_hours`). Until the core answers (an older core has no such command), the sentences say the server's own
// default, 7 days. Only the number comes from the server; every sentence keeps its words.
import { api } from "./ipc";
import { useEffect, useState } from "react";
import { tc } from "../i18n";

/** The server's default (`trash.keep_hours`, 168 hours) and the fallback while the core cannot say. */
export const TRASH_KEEP_HOURS_FALLBACK = 168;

let known: number | null = null;

const valid = (h: unknown): h is number => typeof h === "number" && Number.isInteger(h) && h > 0;

/** The hours from the core, or null when it cannot say (no command yet, or a bad answer). Read once per run. */
export async function trashKeepHours(): Promise<number | null> {
  if (known !== null) return known;
  try {
    const h: unknown = await api.trashKeepHours();
    if (valid(h)) known = h;
  } catch {
    // An older core: the fallback stands.
  }
  return known;
}

/** The hours in a view: null until (and unless) the core says. */
export function useTrashKeepHours(): number | null {
  const [hours, setHours] = useState<number | null>(known);
  useEffect(() => {
    let live = true;
    void trashKeepHours().then((h) => live && h !== null && setHours(h));
    return () => {
      live = false;
    };
  }, []);
  return hours;
}

/**
 * The hours in the window's language, as the web's CaptureSession::binWords() says them: whole days as days ("1 day",
 * "7 days"), else hours ("1 hour", "36 hours").
 */
export function hoursWords(hours: number | null | undefined): string {
  const h = hours ?? TRASH_KEEP_HOURS_FALLBACK;
  if (h % 24 === 0) return tc(":count day|:count days", h / 24);
  return tc(":count hour|:count hours", h);
}

/**
 * How long until something in the Trash is erased: in hours, and from two days on in days (nobody counts 165 hours), as a calendar counts
 * them, so that they name the day on which it really goes. Null in its last minutes.
 */
export function timeLeft(eraseAt: string, now: number = Date.now()): { hours: number } | { days: number } | null {
  const at = Date.parse(eraseAt);
  const hours = Math.floor((at - now) / 3_600_000);
  if (!(hours >= 48)) return hours >= 1 ? { hours } : null;
  const midnight = (time: number) => new Date(time).setHours(0, 0, 0, 0);
  return { days: Math.round((midnight(at) - midnight(now)) / 86_400_000) };
}

/** For tests: forget what the core said. */
export function resetTrashKeepHoursForTests(): void {
  known = null;
}
