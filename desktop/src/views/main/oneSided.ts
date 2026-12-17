// "Only your voice was recorded" is about one recording: dismissed, it never shows again for that recording (a page
// visit or a restart brings the same notice back from nowhere), and the next recording or a later call heard on both
// sides ends it.
import type { OneSided } from "../../lib/ipc";

const KEY = "echoledger.oneSided.dismissed";
/** The recordings remembered: the latest ones are enough, a notice is about a call just ended. */
const KEEP = 50;

function dismissed(): string[] {
  try {
    const saved = JSON.parse(localStorage.getItem(KEY) ?? "[]");
    return Array.isArray(saved) ? saved.filter((r): r is string => typeof r === "string") : [];
  } catch {
    return [];
  }
}

/** Whether the notice shows: not for a recording it was dismissed for. One without its recording (an older core) shows. */
export function oneSidedShown(said: OneSided): boolean {
  return !said.clientRef || !dismissed().includes(said.clientRef);
}

/** Dismissed for this recording, kept across restarts. */
export function rememberOneSidedDismissed(clientRef: string | null | undefined): void {
  if (!clientRef) return;
  const kept = [...dismissed().filter((r) => r !== clientRef), clientRef].slice(-KEEP);
  try {
    localStorage.setItem(KEY, JSON.stringify(kept));
  } catch {
    // Storage full or off: this run still hides it.
  }
}

/** A recording `startedRef` has started: the notice about another (an earlier call) is over. */
export function oneSidedAfterStart(said: OneSided | null, startedRef: string): OneSided | null {
  return said && said.clientRef !== startedRef ? null : said;
}

export function resetOneSidedForTests(): void {
  localStorage.removeItem(KEY);
}
