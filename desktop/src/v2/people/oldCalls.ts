// Earlier calls of a person that nobody read for facts yet: what reading them costs, how far it is, and the recordings
// with one microphone that ask "Which one is you?". Nothing is read without a yes to the sum that stood on the button.
import { useCallback, useEffect, useRef, useState } from "react";
import { whyOf, type Said } from "./data";

export interface OldPrice { calls: number; minutes: number; usd: number }

/** Why calls were not read: the assistant's reader did not take the words, or anything that can be over the next time. */
export type OldWhy = "refused" | "try_again";
/** Why nothing can be read at all now; each has its words ("why.…"). */
export const OLD_OFFS = ["ai_notes_off", "ai_unavailable", "ai_budget_reached", "feature_not_in_plan", "turned_off"] as const;
export type OldOff = (typeof OLD_OFFS)[number];

/** One recording with both voices on one microphone, and a few short lines of each voice to know one's own by. */
export interface WhichVoice {
  callId: string;
  name: string;
  at: string | null;
  /** It was read already, and is read once more with the answer, for this. 0: it still waits, so the answer costs nothing. */
  usd: number;
  voices: { id: string; lines: Said[] }[];
}

/** All of it, as every answer of the server says it. */
export interface OldCalls {
  /** Every call that nobody read. */
  price: OldPrice;
  /** What one yes can be for now: the newest ones the month's credits still pay. Only this stands on the button. */
  offer: OldPrice | null;
  creditsLeft: number;
  /** Recordings that were uploaded: nobody knows their day, so they are not read. */
  leftOut: number;
  done: number;
  waiting: number;
  /** Whether somebody said yes to those that wait; left out: the server does not say. */
  asked?: boolean;
  failed: { why: OldWhy; calls: number }[];
  /** What those that wait are waiting for, when it is not simply their turn. */
  waitsFor: "credits" | "ai" | null;
  ask: WhichVoice[];
  off: OldOff | null;
}

/** The way to the earlier calls of one person. Left out of a source, nothing about them is drawn. */
export interface OldCallsWay {
  /** Null: this person has none to speak of (a shared file, or a server that does not know them yet). */
  look: () => Promise<OldCalls | null>;
  /** The yes to one offer. `dearer`: it costs more by now, nothing was read, and the new offer stands in `calls`. */
  read: (offer: OldPrice) => Promise<{ dearer: boolean; calls: OldCalls }>;
  /** What is read stays. */
  stop: () => Promise<OldCalls>;
  /** Whose voice is the person's own, for the sum beside the question; null: not sure. */
  iAm: (ask: WhichVoice, voice: string | null) => Promise<OldCalls>;
}

/** "$2.54": the same in every language. */
export const usd = (sum: number): string => `$${sum.toFixed(2)}`;

/** They are read now, for a yes that was given. A call that ended just now waits too, and nobody was asked about that one. */
export const isGoing = ({ waiting, offer, asked, price }: OldCalls): boolean => waiting > 0 && offer === null && !(asked === false && price.calls > 0);

/** While they are read the page looks again: often at first, later once a minute, and only as long as it is open. */
export const LOOK_MS = 10_000;
export const LOOK_LATER_MS = 60_000;
const OFTEN = 30;

export interface OldCallsNow {
  /** Null: not known (yet). */
  calls: OldCalls | null;
  /** What the last press led to, as long as it is still true. */
  note: "dearer" | "stopped" | null;
  /** They were read while this page was open. */
  followed: boolean;
  read: () => Promise<void>;
  stop: () => Promise<void>;
  iAm: (ask: WhichVoice, voice: string | null) => Promise<void>;
}

/** The earlier calls of one person while the page is open; `onRead` hears that there can be new facts. */
export function useOldCalls(way: OldCallsWay | undefined, onRead: () => void): OldCallsNow {
  const [calls, setCalls] = useState<OldCalls | null>(null);
  const [note, setNote] = useState<OldCallsNow["note"]>(null);
  const [followed, setFollowed] = useState(false);
  // Every answer of a look, also a failed one, sets the clock of the next.
  const [looked, setLooked] = useState(0);
  const latest = useRef({ way, onRead });
  latest.current = { way, onRead };
  /** Only the newest question counts: a slow look never puts back what a press has changed. */
  const newest = useRef(0);
  const pressing = useRef(false);
  const done = useRef<number | null>(null);

  const take = useCallback((next: OldCalls) => {
    const before = done.current;
    done.current = next.done;
    setCalls(next);
    if (isGoing(next)) setFollowed(true);
    // One more is read, or one is read again.
    if (before !== null && done.current !== before) latest.current.onRead();
  }, []);

  const look = useCallback(async () => {
    // The answer to a press says what is true; a look beside it would only be older.
    if (pressing.current) return true;
    const mine = ++newest.current;
    try {
      const next = await latest.current.way?.look();
      if (!next) return false;
      if (newest.current === mine) take(next);
      return true;
    } catch (e) {
      // Switched off, or not in the plan: there is nothing to look for. Anything else can be over the next time.
      return ["offline", "failed", "rate_limited"].includes(whyOf(e));
    }
  }, [take]);

  const there = way !== undefined;
  useEffect(() => {
    if (!there) return;
    void look().then((again) => { if (again) setLooked((n) => n + 1); });
    return () => { newest.current++; };
  }, [there, look]);

  const waits = there && looked > 0 && (calls === null || calls.waiting > 0);
  useEffect(() => {
    if (!waits) return;
    const timer = setTimeout(() => void look().then((again) => { if (again) setLooked((n) => n + 1); }), looked <= OFTEN ? LOOK_MS : LOOK_LATER_MS);
    return () => clearTimeout(timer);
  }, [waits, looked, look]);

  /** A press: its own answer is what stands there, and an older look that comes later is not. */
  const press = async (work: (way: OldCallsWay) => Promise<{ calls: OldCalls; note: OldCallsNow["note"] }>) => {
    if (!way) return;
    const mine = ++newest.current;
    pressing.current = true;
    try {
      const next = await work(way);
      if (newest.current !== mine) return;
      setNote(next.note);
      take(next.calls);
    } catch (e) {
      // It can have worked although no answer came, so the page looks what is true now.
      pressing.current = false;
      void look();
      throw e;
    } finally {
      pressing.current = false;
    }
  };
  return {
    calls,
    note,
    followed,
    read: async () => {
      const offer = calls?.offer;
      if (!offer) return;
      await press(async (to) => {
        const { dearer, calls: next } = await to.read(offer);
        return { calls: next, note: dearer ? "dearer" : null };
      });
      setLooked(1);
    },
    stop: () => press(async (to) => ({ calls: await to.stop(), note: "stopped" })),
    iAm: (ask, voice) => press(async (to) => ({ calls: await to.iAm(ask, voice), note })),
  };
}
