// The Live Assist button on a call's pill and on the captions (the core's `assist_open`): one click shows the running
// session's card, or starts Live Assist on this call and opens its card. What a failed click says, the same in both.
import { errorMessage } from "./ipc";

/** The line for a click that started nothing for a reason other than the plan: a press again may help. */
export const ASSIST_DIDNT_START = "Live Assist didn't start";

/**
 * What the button says after a failed click (pure): the plan's or the month's own sentence when they don't give Live
 * Assist (`assist_plan`: which plan has it, nothing to retry); nothing when the card asks about a session already running
 * (`session_active`: the card is on the screen with the question) or another click's start is under way
 * (`assist_starting`); else "Live Assist didn't start",
 * with Retry.
 */
export function assistButtonFailure(e: unknown): { line: string; retry: boolean } | null {
  const code = (e as { code?: unknown } | null)?.code;
  // Another click's start is under way (its card comes), or this one was stopped while it waited: nothing failed.
  if (code === "session_active" || quietStart(e) || (typeof e === "string" && /session_active/.test(e))) return null;
  if (code === "assist_plan") return { line: errorMessage(e), retry: false };
  return { line: ASSIST_DIDNT_START, retry: true };
}

/** A start refused only because another is under way (the pill's or the captions' Live Assist): its card comes. */
export function startingElsewhere(e: unknown): boolean {
  return (e as { code?: unknown } | null)?.code === "assist_starting";
}

/**
 * A start that ended with nothing to say (pure): another start under way (its card comes), or this one stopped while
 * it waited for the server's busy minute (Stop, End, Live Assist turned off; CA-A9).
 */
export function quietStart(e: unknown): boolean {
  const code = (e as { code?: unknown } | null)?.code;
  return code === "assist_starting" || code === "assist_start_stopped";
}

/** `start`, where a refusal because another start is under way, or a start stopped while it waited, is no failure. */
export async function unlessStarting<T>(start: () => Promise<T>): Promise<T | undefined> {
  try {
    return await start();
  } catch (e) {
    if (quietStart(e)) return undefined;
    throw e;
  }
}
