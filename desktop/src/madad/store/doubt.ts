// What is still open in a line. While any line of the call has something open, no part of the window says that nothing is to fix.
import type { FactState, LineRecord } from "./events";

/** The one to say first comes first: what goes on now, then what our user can look at. */
export const DOUBTS = ["listening", "unclear", "translation", "notChecked"] as const;
export type Doubt = (typeof DOUBTS)[number];

/** A line that still moves, or is `held` for a moment, is not open: every line passes through both, and nobody sees the quiet check. */
export function doubtOf({ state, facts, translation, ...line }: LineRecord): Doubt | undefined {
  // Never said after all: such a fact is not painted either. A line without facts says its own state.
  const seen: string[] = facts.length ? (facts as { state: FactState; value?: unknown }[]).filter((fact) => fact.value !== null).map((fact) => fact.state) : [state];
  if (seen.includes("checking")) return "listening";
  if (seen.includes("ask") || seen.includes("unsure")) return "unclear";
  if (translation?.doubt?.length) return "translation";
  return seen.includes("not_checked") || ("cut" in line && line.cut) ? "notChecked" : undefined;
}
