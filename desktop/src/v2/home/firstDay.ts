// The first day (PR-H06), kept on this computer for each account (its server and email): whether this account is on
// its first day at all (decided once, the first time the Library's Get started is known: nothing set up and no
// recording yet; an account that was already using the app never gets the question or the sample), what EchoLedger is
// for (asked once; "skipped" for Not now), and the Get started steps only the app itself can tell are done (the sample
// recording opened, a practice interview started).
import { useSyncExternalStore } from "react";

export type UseCase = "calls" | "meetings" | "interviews";
export type FirstDay = { eligible: boolean | null; useCase: UseCase | "skipped" | null; sample: boolean; practice: boolean };

/** One key per account under this prefix: `<prefix>:<server>|<email>`. */
export const FIRST_DAY_PREFIX = "echoledger-first-day";
const USE_CASES: readonly UseCase[] = ["calls", "meetings", "interviews"];
const EMPTY: FirstDay = { eligible: null, useCase: null, sample: false, practice: false };

/** The account's key part: its server and email (the same person on another server is another account). */
export function firstDayAccount(server: string | null | undefined, email: string | null | undefined): string | null {
  const s = server?.trim().replace(/\/+$/, "").toLowerCase();
  const e = email?.trim().toLowerCase();
  return s && e ? `${s}|${e}` : null;
}

/** The signed-in account the steps belong to (a practice started in Coach ticks its step). */
let active: string | null = null;
const cache = new Map<string, FirstDay>();
const listeners = new Set<() => void>();
const keyOf = (account: string) => `${FIRST_DAY_PREFIX}:${account}`;

function load(account: string): FirstDay {
  try {
    const kept = JSON.parse(window.localStorage.getItem(keyOf(account)) ?? "null") as Partial<FirstDay> | null;
    const useCase = kept?.useCase === "skipped" || USE_CASES.includes(kept?.useCase as UseCase) ? (kept!.useCase as FirstDay["useCase"]) : null;
    const eligible = typeof kept?.eligible === "boolean" ? kept.eligible : null;
    return { eligible, useCase, sample: kept?.sample === true, practice: kept?.practice === true };
  } catch {
    return EMPTY;
  }
}

/** What is kept for `account` (the active one when left out); nothing for no account. */
export function firstDay(account: string | null = active): FirstDay {
  if (!account) return EMPTY;
  let kept = cache.get(account);
  if (!kept) {
    kept = load(account);
    cache.set(account, kept);
  }
  return kept;
}

function save(account: string | null, change: Partial<FirstDay>) {
  if (!account) return;
  const next = { ...firstDay(account), ...change };
  cache.set(account, next);
  try {
    window.localStorage.setItem(keyOf(account), JSON.stringify(next));
  } catch {
    // Nowhere to keep it: this run still remembers.
  }
  listeners.forEach((l) => l());
}

/** Decided once for the account: on its first day (true) or already using the app (false). */
export function decideFirstDay(account: string | null, eligible: boolean) {
  if (account && firstDay(account).eligible === null) save(account, { eligible });
}

/** The question's answer, or "skipped" for Not now: either way it isn't asked again. */
export function setUseCase(account: string | null, useCase: UseCase | "skipped") {
  save(account, { useCase });
}

/** A step only the app can see done, for the active account: the sample recording opened, a practice started. */
export function markFirstDay(step: "sample" | "practice", account: string | null = active) {
  if (!account || firstDay(account)[step]) return;
  save(account, { [step]: true });
}

const LOGIN_KEY = "echoledger-ask-login";
/**
 * Whether the first day's list still asks if EchoLedger opens with the computer: only who pressed Skip setup before its last page, where the
 * setup asks it, and until one yes or one no. Nobody else has the mark, so nobody who finished the setup, now or long ago, is asked.
 */
export function askAboutLogin(ask: boolean) {
  try {
    if (ask) window.localStorage.setItem(LOGIN_KEY, "1");
    else window.localStorage.removeItem(LOGIN_KEY);
  } catch {
    // Nowhere to keep it: not asked.
  }
}
export function asksAboutLogin(): boolean {
  try {
    return window.localStorage.getItem(LOGIN_KEY) === "1";
  } catch {
    return false;
  }
}

const subscribe = (l: () => void) => {
  listeners.add(l);
  return () => listeners.delete(l);
};
/** The signed-in account (MainApp, once it is known): the one a practice started anywhere ticks. */
export function activateFirstDay(account: string | null) {
  if (account) active = account;
}

/** The account's first day; it becomes the active account. */
export function useFirstDay(account: string | null): FirstDay {
  if (account) active = account;
  return useSyncExternalStore(subscribe, () => firstDay(account), () => firstDay(account));
}

export function resetFirstDayForTests() {
  active = null;
  cache.clear();
  try {
    const store = window.localStorage;
    const stale: string[] = [];
    for (let i = 0; i < store.length; i++) {
      const key = store.key(i);
      if (key?.startsWith(FIRST_DAY_PREFIX)) stale.push(key);
    }
    stale.forEach((key) => store.removeItem(key));
  } catch {
    // Nothing kept.
  }
  listeners.forEach((l) => l());
}
