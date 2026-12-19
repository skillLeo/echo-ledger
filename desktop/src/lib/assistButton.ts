// The Live Assist button on a call's pill and on the captions (the core's `assist_open`): one click shows the running
// session's card, or starts Live Assist on this call and opens its card. What a failed click says, the same in both.
import { errorMessage } from "./ipc";

/** The line for a click that started nothing for a reason other than the plan: a press again may help. */
export const ASSIST_DIDNT_START = "Live Assist didn't start";

/**
 * What the button says after a failed click (pure): the plan's or the month's own sentence when they don't give Live
 * Assist (`assist_plan`: which plan has it, nothing to retry); nothing when the card asks about a session already running
 * on another device (`session_active`: the card is on the screen with the question); else "Live Assist didn't start",
 * with Retry.
 */
export function assistButtonFailure(e: unknown): { line: string; retry: boolean } | null {
  const code = (e as { code?: unknown } | null)?.code;
  if (code === "session_active" || (typeof e === "string" && /session_active/.test(e))) return null;
  if (code === "assist_plan") return { line: errorMessage(e), retry: false };
  return { line: ASSIST_DIDNT_START, retry: true };
}
