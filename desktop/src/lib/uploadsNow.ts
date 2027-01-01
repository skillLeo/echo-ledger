// How far each upload of this computer is, kept apart from the lists. The core sends its whole queue at every percent
// ("uploads:changed"); with the number in a list's own state the whole Library was drawn again a hundred times for one
// file. Here only what shows the number is drawn again. From the percents as they come it also works out the time left:
// measured, never guessed, and none before there is a measure.
import { useEffect, useSyncExternalStore } from "react";
import { api, listenTo, type LibraryItem, type UploadItem } from "./ipc";
import { keepFilms } from "./films";
import { importsSent, isSent, keepImporting } from "./importing";
import { median } from "./median";

export type UploadNow = Pick<UploadItem, "id" | "lastError" | "imported"> & {
  /** As the core says it; `sent`: a file this computer has sent as a whole, of which the list of recordings doesn't know that yet. */
  state: UploadItem["state"] | "sent";
  /** Percent of the file the server has; null before its first part is there, and always for a recording made here (see `percentOf`). */
  percent: number | null;
  /** Seconds left at the speed measured here; null without a measure. */
  left: number | null;
};

/** One step of an upload: so many percent more, in so many milliseconds. */
type Step = { gain: number; ms: number };
/**
 * What was measured of one upload: its newest percent and when it came (null: a gap lies there, so the next step can't be
 * timed), and the newest steps before it, all at about one speed.
 */
export type Pace = { percent: number; at: number | null; steps: readonly Step[] };

/** A time left needs this much of the file… */
const MEASURED_PERCENT = 10;
/** …over this long, in two steps or more: one fast part says nothing about the rest. */
const MEASURED_MS = 10_000;
/** The newest so much of the file says how fast it goes: less of it, and the time left would go up and down with each wave of the network. */
const NEWEST_PERCENT = 40;
/** A step this many times slower or faster than the usual one isn't at the same speed: a sleep, a pause or another network lies between. */
const APART = 3;
/** Nothing new for this many steps' time: the speed is not that speed any more, and the time goes. */
const QUIET_STEPS = 3;

const sum = (numbers: readonly number[]) => numbers.reduce((a, b) => a + b, 0);
/** Milliseconds for one percent. */
const speed = (step: Step) => step.ms / step.gain;
const measured = (steps: readonly Step[]) => steps.length >= 2 && sum(steps.map((s) => s.gain)) >= MEASURED_PERCENT && sum(steps.map((s) => s.ms)) >= MEASURED_MS;

/** Seconds left at the speed of its newest steps (pure); null while too little is measured. */
export function secondsLeft(pace: Pace): number | null {
  if (pace.percent >= 100) return 0;
  return measured(pace.steps) ? ((100 - pace.percent) * median(pace.steps.map(speed))) / 1000 : null;
}

/**
 * The pace with one more percent (pure). Only steps of about one speed are measured together: where a sleep, a pause or
 * another network lies between, it is measured anew from there. A lower percent is a file that starts again.
 */
export function nextPace(pace: Pace | null, percent: number | null, at: number): Pace | null {
  if (percent === null) return null;
  const anew: Pace = { percent, at, steps: [] };
  if (!pace || percent < pace.percent) return anew;
  if (percent === pace.percent) return pace;
  const step: Step = { gain: percent - pace.percent, ms: pace.at === null ? 0 : at - pace.at };
  if (step.ms <= 0) return anew;
  const usual = pace.steps.length ? median(pace.steps.map(speed)) : speed(step);
  if (speed(step) > usual * APART) return anew;
  let steps = speed(step) * APART < usual ? [step] : [...pace.steps, step];
  while (measured(steps.slice(1)) && sum(steps.slice(1).map((s) => s.gain)) >= NEWEST_PERCENT) steps = steps.slice(1);
  return { percent, at, steps };
}

type Held = { item: UploadItem; now: UploadNow; pace: Pace | null };
let held = new Map<string, Held>();
const listeners = new Set<() => void>();
const tell = () => listeners.forEach((l) => l());

/** Once nothing came for a while, the times left go (the percents stay: they are still true), until they are measured again. */
let quiet = 0;
function watchQuiet(at: number) {
  window.clearTimeout(quiet);
  const waits = [...held.values()].flatMap(({ now, pace }) => (now.left !== null && pace?.at != null ? [QUIET_STEPS * median(pace.steps.map((s) => s.ms)) - (at - pace.at)] : []));
  if (waits.length === 0) return;
  quiet = window.setTimeout(() => {
    for (const [id, h] of held) if (h.now.left !== null) held.set(id, { ...h, now: { ...h.now, left: null }, pace: h.pace && { ...h.pace, at: null, steps: [] } });
    tell();
  }, Math.max(0, ...waits));
}

/**
 * Imported files the server has whole, which the list of recordings doesn't have. Their rows stay until it does
 * (`landed`), however long that takes without internet, so none is gone in between.
 */
let landing: readonly UploadItem[] = [];
const land = (next: readonly UploadItem[]) => {
  if (next.length !== landing.length) landing = next;
};
/** Since when the lists that came have been without each. */
const missing = new Map<string, number>();
/** So long without it, and it was deleted there. One list alone says nothing: in maintenance the core gives the one it had. */
export const MISSING_MS = 3_600_000;
/** The list of recordings came. */
export function listCame(items: readonly Pick<LibraryItem, "id" | "deleted">[], at: number = Date.now()): void {
  const there = new Set(items.filter((i) => !i.deleted).map((i) => i.id));
  for (const u of landing) {
    if (there.has(u.sessionId!)) missing.delete(u.id);
    else if (!missing.has(u.id)) missing.set(u.id, at);
  }
  landed(new Set(landing.filter((u) => at - (missing.get(u.id) ?? at) >= MISSING_MS).map((u) => u.id)));
}
/**
 * Taken out by the person (Cancel, Discard, Delete), by their ids in the queue: they end there, and land nowhere. Null
 * while one still stands in the queue, then what it was when it left.
 */
const dropped = new Map<string, Held | null>();
/** Their recordings, by their ids on the server, which forgets them a moment later: until then no list shows one as waiting to upload. */
let gone: ReadonlySet<string> = new Set();
/**
 * The person takes one out. What this gives back takes the mark off again, for when the core refuses: one that came too
 * late has its recording at the server, and no list may be without it.
 */
export function dropUpload(id: string): () => void {
  if (dropped.has(id)) return () => undefined;
  const session = held.get(id)?.item.sessionId;
  dropped.set(id, null);
  if (session) gone = new Set([...gone, session]);
  tell();
  return () => {
    const left = dropped.get(id);
    dropped.delete(id);
    if (session) gone = new Set([...gone].filter((s) => s !== session));
    if (left && wentThrough(left)) arrive([left.item]);
    tell();
  };
}
/** The list of recordings has these now. */
export function landed(ids: ReadonlySet<string>) {
  const left = landing.filter((u) => !ids.has(u.id));
  if (left.length === landing.length) return;
  land(left);
  tell();
}

/** These are through: the server has all of each. */
function arrive(through: readonly UploadItem[]) {
  if (through.length === 0) return;
  land([...landing, ...through]);
  keepImporting(through);
  importsSent(through.map((u) => u.sessionId!));
}

/** Only this leaves the queue because the server has it: all of it was sent, nothing stopped it since, and it is this account's. */
const wentThrough = ({ item, now }: Held) => item.imported && !!item.sessionId && !item.heldFor && (now.state === "verifying" || (now.state === "uploading" && now.percent === 100));

/**
 * How much of an upload the server has. An imported file is one file. A recording made here can go up in three (the sound,
 * and each side of it alone), and the core counts the one that goes up now, without saying how many there are: no percent.
 */
const percentOf = (item: UploadItem): number | null => (item.imported ? item.progress : null);

/** The core's queue as it is now (each list and the window's status line say it; the same one twice changes nothing). */
export function noteUploads(items: readonly UploadItem[], at: number = Date.now()): void {
  const next = new Map<string, Held>();
  let changed = false;
  for (const item of items) {
    const before = held.get(item.id);
    const percent = percentOf(item);
    const pace = item.state === "uploading" ? nextPace(before?.pace ?? null, percent, at) : null;
    const now: UploadNow = { id: item.id, state: item.state, lastError: item.lastError, imported: item.imported, percent, left: pace ? secondsLeft(pace) : null };
    const same = before && before.now.state === now.state && before.now.lastError === now.lastError && before.now.percent === now.percent && before.now.left === now.left;
    if (!same || before.item.sessionId !== item.sessionId) changed = true;
    next.set(item.id, { item, now: same ? before.now : now, pace });
  }
  const through: UploadItem[] = [];
  for (const [id, was] of held) {
    if (next.has(id)) continue;
    changed = true;
    if (dropped.has(id)) dropped.set(id, was);
    else if (wentThrough(was)) through.push(was.item);
  }
  held = next;
  arrive(through);
  if (!changed) return;
  keepFilms(items);
  keepImporting(items);
  watchQuiet(at);
  tell();
}

/**
 * Somebody hears the core's queue and notes it here, until the call it gives back. With nobody left what was noted is
 * old, so it goes. Only the files that are through wait for the list of recordings, whoever looks.
 */
let watchers = 0;
export function watchUploads(): () => void {
  watchers++;
  return () => {
    if (--watchers > 0) return;
    window.clearTimeout(quiet);
    held = new Map();
    dropped.clear();
    tell();
  };
}

/** Whether two queues differ by nothing but how far their files are: no list changes then. */
export function sameButPercent(a: readonly UploadItem[], b: readonly UploadItem[]): boolean {
  return a.length === b.length && a.every((was, i) => {
    const is = b[i];
    return [...new Set([...Object.keys(was), ...Object.keys(is)])].every((key) => key === "progress" || was[key as keyof UploadItem] === is[key as keyof UploadItem]);
  });
}

const subscribe = (l: () => void) => {
  listeners.add(l);
  return () => {
    listeners.delete(l);
  };
};
/** All of it is at the server. */
const SENT: UploadNow = { id: "", state: "sent", lastError: null, imported: true, percent: 100, left: null };
const ofSession = (session: string | null | undefined): UploadNow | null => (session && uploadOf(session)?.now) || null;
/** An upload of this computer by its recording's id on the server, else by its own in the queue (`item`: what the core says of it, while it is there). */
export function uploadOf(key: string): { now: UploadNow; item: UploadItem | null } | null {
  for (const h of held.values()) if ((h.item.sessionId === key || h.item.id === key) && !h.item.heldFor) return h;
  return isSent(key) ? { now: SENT, item: null } : null;
}
/** Hears each change of the queue, until the call it gives back. */
export const hearUploads = subscribe;

/** The recording whose own page is open: that page says how far it is, and the window's status line doesn't say it again. */
let openPage: string | null = null;
export function useOpenPage(session: string): void {
  useEffect(() => {
    openPage = session;
    tell();
    return () => {
      if (openPage !== session) return;
      openPage = null;
      tell();
    };
  }, [session]);
}
const GOING: readonly UploadItem["state"][] = ["queued", "uploading", "verifying"];

/** The recording of the open page, by its id on the server; null on any other page. */
export const openPageNow = (): string | null => openPage;

/** What the window's status line says of the queue: the file that goes up now, else one that is checked, else one that waits for an answer. */
export type Sending = {
  percent: number | null;
  paused: boolean;
  why: string | null;
  /** How many of the queue an open page says already (0 or 1). */
  apart: number;
};
const NOTHING: Sending = { percent: null, paused: false, why: null, apart: 0 };
let sends = NOTHING;
const sending = (): Sending => {
  const going = [...held.values()].filter((h) => !h.item.heldFor && GOING.includes(h.item.state));
  const mine = going.filter((h) => !openPage || h.item.sessionId !== openPage).map((h) => h.now);
  const now = mine.find((u) => u.state === "uploading") ?? mine.find((u) => u.state === "verifying") ?? mine.find((u) => u.state === "queued" && u.lastError);
  const paused = now?.state === "queued";
  const next: Sending = { percent: !now ? null : now.state === "verifying" ? 100 : now.percent, paused, why: paused ? now.lastError : null, apart: going.length - mine.length };
  if (next.percent !== sends.percent || next.paused !== sends.paused || next.why !== sends.why || next.apart !== sends.apart) sends = next;
  return sends;
};

/** How far one upload is, by its id in the queue; null once it has left it. */
export function useUploadNow(id: string): UploadNow | null {
  const read = () => held.get(id)?.now ?? null;
  return useSyncExternalStore(subscribe, read, read);
}

/** How far a recording's upload from this computer is, by its id on the server; null when it has none here. */
export function useSessionUpload(session: string | null | undefined): UploadNow | null {
  const read = () => ofSession(session);
  return useSyncExternalStore(subscribe, read, read);
}

/** How far the queue is, for the window's status line, which shows in places without a list: while `on`, it reads the core's queue itself. */
export function useSending(on: boolean): Sending {
  useEffect(() => {
    if (!on) return;
    let here = true;
    const unwatch = watchUploads();
    const take = (items: unknown) => {
      if (here && Array.isArray(items)) noteUploads(items as UploadItem[]);
    };
    api.uploadList().then(take).catch(() => undefined);
    const un = listenTo("uploads:changed", take);
    return () => {
      here = false;
      unwatch();
      un.then((f) => f()).catch(() => undefined);
    };
  }, [on]);
  return useSyncExternalStore(subscribe, sending, sending);
}

/** The imported files that are through and not in the list of recordings yet. */
export function useLanding(): readonly UploadItem[] {
  const read = () => landing;
  return useSyncExternalStore(subscribe, read, read);
}

/** The recordings of the uploads the person took out, which the server is about to forget. */
export function useTakenOut(): ReadonlySet<string> {
  const read = () => gone;
  return useSyncExternalStore(subscribe, read, read);
}

/** At a sign-out: whoever signs in next reads no name of the account before. And for tests: nothing is on its way. */
export function resetUploadsNow() {
  window.clearTimeout(quiet);
  held = new Map();
  landing = [];
  missing.clear();
  dropped.clear();
  gone = new Set();
  openPage = null;
  tell();
}
