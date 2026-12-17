// The first day (PR-H06), kept on this computer: what EchoLedger is for (asked once; "skipped" for Not now), and the
// Get started steps only the app itself can tell are done (the sample recording opened, a practice interview started).
import { useSyncExternalStore } from "react";

export type UseCase = "calls" | "meetings" | "interviews";
export type FirstDay = { useCase: UseCase | "skipped" | null; sample: boolean; practice: boolean };

const KEY = "echoledger-first-day";
const USE_CASES: readonly UseCase[] = ["calls", "meetings", "interviews"];
const EMPTY: FirstDay = { useCase: null, sample: false, practice: false };

let current: FirstDay | null = null;
const listeners = new Set<() => void>();

function load(): FirstDay {
  try {
    const kept = JSON.parse(window.localStorage.getItem(KEY) ?? "null") as Partial<FirstDay> | null;
    const useCase = kept?.useCase === "skipped" || USE_CASES.includes(kept?.useCase as UseCase) ? (kept!.useCase as FirstDay["useCase"]) : null;
    return { useCase, sample: kept?.sample === true, practice: kept?.practice === true };
  } catch {
    return EMPTY;
  }
}

/** What is kept now. */
export function firstDay(): FirstDay {
  current ??= load();
  return current;
}

function save(next: FirstDay) {
  current = next;
  try {
    window.localStorage.setItem(KEY, JSON.stringify(next));
  } catch {
    // Nowhere to keep it: this run still remembers.
  }
  listeners.forEach((l) => l());
}

/** The question's answer, or "skipped" for Not now: either way it isn't asked again. */
export function setUseCase(useCase: UseCase | "skipped") {
  save({ ...firstDay(), useCase });
}

/** A step only the app can see done: the sample recording opened, a practice interview started. */
export function markFirstDay(step: "sample" | "practice") {
  if (firstDay()[step]) return;
  save({ ...firstDay(), [step]: true });
}

const subscribe = (l: () => void) => {
  listeners.add(l);
  return () => listeners.delete(l);
};
export function useFirstDay(): FirstDay {
  return useSyncExternalStore(subscribe, firstDay, firstDay);
}

export function resetFirstDayForTests() {
  current = null;
  try {
    window.localStorage.removeItem(KEY);
  } catch {
    // Nothing kept.
  }
  listeners.forEach((l) => l());
}
