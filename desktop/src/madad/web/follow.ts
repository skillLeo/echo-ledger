// Follows one call from a source: keeps its lines in a store, says how the line to the call stands, and gets what is
// missing. It lives outside React, so a page that draws again never opens a second stream. It only listens.
import { browserClock, createLineStore, type Clock, type LineStore } from "../store/lineStore";
import type { CallEvent, CheckCard, HiddenCard } from "../store/events";
import type { CallSource } from "./source";

/** `refused`: this page may not see the call, or not any more. Then nothing of the call is kept. */
export type FollowStatus = "opening" | "following" | "lost" | "over" | "refused";

export interface CallTime {
  ms: number;
  running: boolean;
}
export interface Following {
  status: FollowStatus;
  time: CallTime;
}

/** So long after the last opening a message that was left out opens the stream again. When only the rest of a long answer is
 *  late, it is opened again after so long without anything. Each try waits longer, so a slow line can bring it in one go. */
export const WAIT_MS = { first: 2_000, most: 30_000 } as const;
/** The shown time may be this far from the call's own before it is set again. A call that catches up brings hundreds of
 *  messages at once: the page is told the time this often at most. */
const DRIFT_MS = 1_000;
const TELL_TIME_MS = 100;

/** A card with something of the person's own rules in it: on a web page only its title may be known. The way to this page
 *  takes the rest out (contract 6.1); if it ever does not, it ends here, before anything keeps it. */
export function cutCard(card: CheckCard | HiddenCard): CheckCard | HiddenCard {
  const isPrivate = card.private === true || card.check === 6 || (Array.isArray(card.proof) && card.proof.some((proof) => proof?.kind === "rule"));
  if (!isPrivate) return card;
  const { id, check, level, title_key } = card;
  return { id, check, level, title_key, private: true };
}

function cut(message: CallEvent): CallEvent {
  if (message.type === "check.card") return { ...message, data: { card: cutCard(message.data.card) } };
  if (message.type === "call.snapshot" && message.data.card) return { ...message, data: { ...message.data, card: cutCard(message.data.card) } };
  return message;
}

export interface Follower {
  /** Another one after the page lost its right: whoever draws takes it from here each time. */
  store(): LineStore;
  now(): Following;
  subscribe(run: () => void): () => void;
  /** Closing the page changes nothing for the call. */
  stop(): void;
}

export function follow(source: CallSource, clock: Clock = browserClock): Follower {
  const listeners = new Set<() => void>();
  let now: Following = { status: "opening", time: { ms: 0, running: false } };
  let timeSet = clock.now();
  let close: (() => void) | undefined;
  /** The stream that counts. What an older one still brings is not heard. */
  let current: object | undefined;
  let heard = -Infinity;
  let opened = -Infinity;
  let wait: number = WAIT_MS.first;
  /** A message is given to the store right now. What it misses then was left out for sure, and is not just late. */
  let giving = false;
  /** The stream goes on without the message that is missing. */
  let leftOut = false;
  let timeWaits = false;
  let store = make();

  function make(): LineStore {
    return createLineStore({ needsCatchUp: catchUp, clock });
  }

  const tell = () => listeners.forEach((run) => run());
  function status(next: FollowStatus) {
    if (now.status === next) return;
    now = { ...now, status: next };
    tell();
  }

  /** The store asks at once, and again every 2 s as long as something is missing. */
  function catchUp(from?: number) {
    leftOut ||= giving;
    if (current === undefined || clock.now() - (leftOut ? opened : Math.max(heard, opened)) < wait) return;
    wait = Math.min(wait * 2, WAIT_MS.most);
    open(from);
  }

  function open(from?: number) {
    close?.();
    opened = clock.now();
    leftOut = false;
    const mine = (current = {});
    const mineOnly = (run: () => void) => () => {
      if (current === mine) run();
    };
    close = source.open(from, {
      message: (message) => {
        if (current !== mine) return;
        // While a long answer comes, only its parts count: new messages go on also when one of them was lost.
        if (message.type === "call.snapshot" || store.askFrom() !== undefined) heard = clock.now();
        take(cut(message));
      },
      found: mineOnly(() => now.status === "lost" && status("following")),
      lost: mineOnly(() => status("lost")),
      over: mineOnly(() => end("over")),
      refused: mineOnly(() => {
        store = make();
        setTime(0, false);
        end("refused");
      }),
    });
  }

  function end(how: "over" | "refused") {
    current = undefined;
    close?.();
    setTime(shownTime(), false);
    status(how);
  }

  function take(message: CallEvent) {
    const before = store.last();
    giving = true;
    store.push(message);
    giving = false;
    if (store.askFrom() !== undefined) {
      leftOut = message.type !== "call.snapshot" && message.seq > store.last();
      // Something came that fits: the next time is a short wait again.
      if (store.last() > before) wait = WAIT_MS.first;
    }
    status("following");
    setTime(message.at_ms, store.call().state?.state === "live");
  }

  const shownTime = () => now.time.ms + (now.time.running ? clock.now() - timeSet : 0);
  function setTime(ms: number, running: boolean) {
    if (!Number.isFinite(ms) || (running === now.time.running && Math.abs(ms - shownTime()) < DRIFT_MS)) return;
    timeSet = clock.now();
    now = { ...now, time: { ms, running } };
    if (timeWaits) return;
    timeWaits = true;
    clock.later(() => {
      timeWaits = false;
      tell();
    }, TELL_TIME_MS);
  }

  open();
  return {
    store: () => store,
    now: () => now,
    subscribe(run) {
      listeners.add(run);
      return () => void listeners.delete(run);
    },
    stop() {
      current = undefined;
      close?.();
      listeners.clear();
    },
  };
}
