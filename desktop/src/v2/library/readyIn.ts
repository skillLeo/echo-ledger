// When a recording on its way will be ready: "Ready in about 6 min", in one place from the first measured percent of its
// upload to the end. It is what is left of the upload at the speed measured here, and then what transcribing and improving
// take: by the server's own word, and by what the person's newest recordings really needed for a minute of sound
// (lib/took.ts). While one of the numbers isn't known nothing stands there. It is rounded up, and what stands there changes
// once a minute at most, and never for a moment only. One that takes much longer than that says so instead.
import { useCallback, useEffect, useRef, useSyncExternalStore } from "react";
import { api, listenTo, type LibraryItem, type ViewsSummary } from "../../lib/ipc";
import { isSent, soundOf, useImporting } from "../../lib/importing";
import { defaultViewOf } from "../../lib/progress";
import { learnTook, perMinute, tookNow, type Took } from "../../lib/took";
import { hearUploads, openPageNow, uploadOf } from "../../lib/uploadsNow";
import { t, tc } from "../../i18n";
import { needsReason } from "./facets";
import { useFrontRefresh } from "./liveLibrary";
import { rowState, wayOf } from "./model";
import { syncedNow, syncLibrary } from "./syncClock";

/** What is known of a recording on its way: its step, and of that step. */
export type Known = {
  /** It goes up, or all of it is there; its words are made; its view is. */
  step: "upload" | "words" | "views";
  /** Seconds left of its upload, 0 once all of it is there; null while nobody has measured it. */
  upload: number | null;
  /** How long its sound is, in minutes. */
  sound: number | null;
  /** What the server said is left of its words, less the seconds since. */
  eta: number | null;
  /** How much of the step is done (0 to 1), and for how many seconds it has been so far. */
  done: number;
  since: number;
  /** Its language needs no view. */
  plain?: boolean;
  /** How long the step has run at the server, and how long it was to take by the server's first word. */
  ran?: number;
  usual?: number | null;
};

/** Over its time by more than this, nobody knows when it will be ready. */
const OVER_S = 60;
/** `left` seconds, or none left for a moment; null once it is long over. */
const overdue = (left: number): number | null => (left < -OVER_S ? null : Math.max(0, left));

/** Seconds until it is ready (pure); null while one of the numbers isn't known. */
export function secondsToReady(k: Known, took: readonly Took[]): number | null {
  const each = k.sound === null ? null : perMinute(took, k.sound);
  if (k.sound === null || !each) return null;
  const views = k.plain ? 0 : each.views * k.sound;
  if (k.step === "views") return each.views > 0 ? overdue(each.views * k.sound * (1 - k.done) - k.since) : null;
  const words = overdue(k.step === "words" && k.eta !== null ? k.eta : each.words * k.sound * (1 - k.done) - k.since);
  if (words === null || (k.step === "upload" && k.upload === null)) return null;
  return (k.step === "upload" ? k.upload! : 0) + words + views;
}

/** Whether it takes much longer than usual at the server (pure): half as long again, and a minute. Never where nobody knows what is usual. */
export function isLong(k: Known, took: readonly Took[]): boolean {
  if (k.ran === undefined) return false;
  const each = k.sound === null ? null : perMinute(took, k.sound);
  const usual = k.usual ?? (each && (k.step === "views" ? each.views : each.words) * k.sound!);
  return !!usual && k.ran > 1.5 * usual + OVER_S;
}

/** The minutes that stand there, since when, and where the numbers have leaned to since. */
export type Said = { minutes: number; at: number; lean: { up: boolean; since: number; to: number } | null };
const MINUTE = 60_000;
/** So long the numbers must say something else before it stands there… */
const HOLDS_MS = 30_000;
/** …and where it is far off, the longer the more minutes are left: a part that was slow or fast is soon made up for. */
const FAR_HOLDS_MS = 10_000;
const LONGEST_HOLD_MS = 180_000;
/** Over an hour a minute more or less says nothing. */
const rounded = (minutes: number) => (minutes > 60 ? Math.ceil(minutes / 10) * 10 : Math.max(1, minutes));

/**
 * What stands there when the numbers say `seconds` at `now` (pure). Another number comes a minute after the last one at
 * the earliest, and only once they have said so for a while: on the way down the most of that while, on the way up the
 * least. A little later than it says it stays, as a slow part makes up for itself.
 */
export function nextSaid(said: Said | null, seconds: number, now: number): Said {
  const minutes = rounded(Math.ceil(seconds / 60));
  if (!said) return { minutes, at: now, lean: null };
  const up = minutes > said.minutes;
  const far = Math.max(2, said.minutes / 4);
  if (minutes === said.minutes || (up && minutes < said.minutes + far)) return said.lean ? { ...said, lean: null } : said;
  const lean = said.lean?.up === up ? { ...said.lean, to: up ? Math.min(said.lean.to, minutes) : Math.max(said.lean.to, minutes) } : { up, since: now, to: minutes };
  const holds = Math.abs(lean.to - said.minutes) >= far ? Math.min(LONGEST_HOLD_MS, Math.max(HOLDS_MS, said.minutes * FAR_HOLDS_MS)) : HOLDS_MS;
  return now - lean.since < holds || now - said.at < MINUTE ? { ...said, lean } : { minutes: lean.to, at: now, lean: null };
}

/** "Ready in about 6 min", "… 1 h 20 min". */
export function soonWords(minutes: number): string {
  const [h, m] = [Math.floor(minutes / 60), minutes % 60];
  return t("Ready in about :time", { time: h === 0 ? tc(":count min", m) : m ? tc(":count h :m min", h, { m }) : tc(":count hour|:count hours", h) });
}

/** One step of a recording at the server, as the lists told it. */
type Step = {
  step: "words" | "views";
  done: number;
  /** Since when it has been so far, by this computer's clock; and how long the step had run by then, by the server's. */
  since: number;
  ran: number;
  /** When the step was first seen; and the seconds it was to take, by the server's first word. */
  began: number;
  usual: number | null;
  /** The server's own seconds left, and when they came: a list keeps its old word until there is another. */
  eta: { left: number; at: number; of: string } | null;
  sound: number | null;
  plain: boolean;
  /** For a day now: nothing goes on there, and Needs you has it. */
  stuck: boolean;
};
const steps = new Map<string, Step>();
/** This computer's files that are sent, and of which the list has an old word. */
let arrived: ReadonlySet<string> = new Set();
/** The files that went up under these eyes and that the lists say nothing of yet: since when all of each is there (null: it still goes up). */
const sent = new Map<string, number | null>();
const said = new Map<string, Said>();

/** Only an Urdu recording opens in another writing than it was heard in, and one whose language nobody chose may be one. */
const isPlain = (language: string | null | undefined) => !!language && language !== "ur";
const share = (p: { done: number; total: number } | null | undefined, from = 1) => (p && p.total >= from ? Math.min(1, Math.max(0, p.done / p.total)) : 0);

/** The recordings as the list has them now, all of them; true while one of them is transcribed or improved. */
export function noteRecordings(items: readonly LibraryItem[], viewsOf: (item: LibraryItem) => ViewsSummary | null | undefined = (i) => i.transcript?.views, now: number = Date.now()): boolean {
  let going = false;
  const gone = new Set(steps.keys());
  const old = new Set<string>();
  for (const item of items) {
    const views = viewsOf(item);
    const way = item.deleted ? null : wayOf(item, rowState(item), views);
    gone.delete(item.id);
    if (way?.step === "upload" && isSent(item.id)) old.add(item.id);
    if (!way || way.step === "upload") {
      // Ready, or stopped: another try is another matter.
      if (steps.delete(item.id) || !way) said.delete(item.id);
      if (!way) sent.delete(item.id);
      continue;
    }
    going = true;
    sent.delete(item.id);
    const step = way.step === "improve" ? "views" : "words";
    const before = steps.get(item.id);
    const was = before?.step === step ? before : null;
    const parts = item.transcript?.final_progress;
    const view = defaultViewOf(views);
    const done = step === "words" ? share(parts, 2) : share(view && views?.progress?.[view]);
    const left = step === "words" ? parts?.eta_seconds ?? null : null;
    // Before its words are begun the server says since when it goes up.
    const ran = was ? was.ran : step === "words" && item.transcript?.final_status ? Math.max(0, (Date.parse(item.updated_at) - Date.parse(item.processing_since ?? "")) / 1000) || 0 : 0;
    steps.set(item.id, {
      step, done, ran,
      since: was?.done === done ? was.since : now,
      began: was ? was.began : now,
      usual: was?.usual ?? (left === null ? null : ran + left),
      eta: left === null ? null : was?.eta?.left === left && was.eta.of === item.updated_at ? was.eta : { left, at: now, of: item.updated_at },
      sound: (item.duration_ms || soundOf(item.id) || 0) / MINUTE || null,
      plain: isPlain(item.language),
      stuck: needsReason(item, now) === "stuck",
    });
  }
  for (const id of gone) steps.delete(id);
  arrived = old;
  refresh(now);
  count();
  return going;
}

/** The list says nothing new for so long, or couldn't be asked: what it said of a recording is old. */
const NEWS_MS = 150_000;
/** A file that was sent shows in the list within moments; after this long its news doesn't come. */
const SENT_MS = 90_000;

function known(key: string, now: number): Known | null {
  const upload = uploadOf(key);
  if (upload && upload.now.state !== "sent") {
    sent.set(key, null);
    const { state, percent, left } = upload.now;
    const there = state === "verifying" || percent === 100;
    if (!there && state !== "uploading") return null;
    return { step: "upload", upload: there ? 0 : left, sound: (upload.item?.durationMs ?? 0) / MINUTE || null, eta: null, done: 0, since: 0 };
  }
  const at = steps.get(key);
  if (at) {
    const { at: synced, error } = syncedNow();
    if (error || (synced !== null && now - synced > NEWS_MS)) return null;
    const so = (now - at.since) / 1000;
    return {
      step: at.step, upload: 0, sound: at.sound, eta: at.eta && at.eta.left - (now - at.eta.at) / 1000, done: at.done, since: at.done === 0 ? at.ran + so : so, plain: at.plain,
      ran: at.ran + (now - at.began) / 1000, usual: at.usual,
    };
  }
  const since = sent.get(key);
  if (!upload || since === undefined) return null;
  if (since === null) sent.set(key, now);
  const ago = now - (since ?? now);
  return ago > SENT_MS ? null : { step: "upload", upload: 0, sound: (soundOf(key) ?? 0) / MINUTE || null, eta: null, done: 0, since: ago / 1000 };
}

/** The minutes that stand there, or that it takes longer than usual. */
const lines = new Map<string, number | "long">();
const watched = new Map<string, number>();
const listeners = new Set<() => void>();
let timer = 0;
/** How often what stands there is looked at again. */
const LOOK_MS = 5_000;

/** Works out again what stands at the rows in sight. */
function refresh(now: number = Date.now()): void {
  let changed = false;
  for (const key of watched.keys()) {
    const k = known(key, now);
    const long = !!k && isLong(k, tookNow());
    const seconds = k && !long ? secondsToReady(k, tookNow()) : null;
    if (seconds !== null) said.set(key, nextSaid(said.get(key) ?? null, seconds, now));
    // What it says next is another matter: its view has a time of its own.
    if (long) said.delete(key);
    const line = long ? "long" : seconds === null ? undefined : said.get(key)!.minutes;
    if (lines.get(key) === line) continue;
    changed = true;
    if (line === undefined) lines.delete(key);
    else lines.set(key, line);
  }
  if (changed) listeners.forEach((l) => l());
}
let stop = () => undefined as void;
function watch(key: string, listener: () => void): () => void {
  listeners.add(listener);
  watched.set(key, (watched.get(key) ?? 0) + 1);
  if (watched.size === 1 && !timer) {
    timer = window.setInterval(refresh, LOOK_MS);
    stop = hearUploads(refresh);
  }
  refresh();
  return () => {
    listeners.delete(listener);
    const left = watched.get(key)! - 1;
    if (left > 0) watched.set(key, left);
    else watched.delete(key);
    if (watched.size > 0) return;
    window.clearInterval(timer);
    timer = 0;
    stop();
  };
}

/**
 * When it will be ready, in words, or that it takes longer than usual: of a recording by its id on the server, of a file
 * that has none yet by its id in the queue; null while nobody knows.
 */
export function useReadyIn(key: string | null | undefined): string | null {
  const subscribe = useCallback((listener: () => void) => (key ? watch(key, listener) : () => undefined), [key]);
  const read = () => (key ? lines.get(key) ?? null : null);
  const line = useSyncExternalStore(subscribe, read, read);
  return line === null ? null : line === "long" ? t("Taking longer than usual") : soonWords(line);
}

/** What is transcribed or improved for this person: how many, and how many of the open page, which says it itself (0 or 1). */
export type AtWork = { count: number; apart: number };
const NOBODY: AtWork = { count: 0, apart: 0 };
let atWork = NOBODY;
const hearsWork = new Set<() => void>();
function count(): void {
  const open = openPageNow();
  const ids = [...[...steps].filter(([, s]) => !s.stuck).map(([id]) => id), ...arrived];
  const apart = ids.filter((id) => id === open).length;
  if (ids.length - apart === atWork.count && apart === atWork.apart) return;
  atWork = { count: ids.length - apart, apart };
  hearsWork.forEach((l) => l());
}

/** The pages that tell it, now. */
let pages = 0;
/** The first page of the app opens with the window: a list is read for the status line only where none of them shows one. */
const PAGES_FIRST_MS = 1_000;
const ASK_MS = 15_000;
/**
 * The same for the window's status line, on every page: with no list open it reads the saved one when it changed, and
 * while something goes on it asks the server for the end of it.
 */
export function useAtWork(): AtWork {
  const live = useRef(true);
  useEffect(() => {
    live.current = true;
    const look = () => {
      if (pages === 0) void api.library().then((items) => live.current && pages === 0 && Array.isArray(items) && noteRecordings(items), () => undefined);
    };
    const first = window.setTimeout(look, PAGES_FIRST_MS);
    const un = listenTo("library:updated", look);
    return () => {
      live.current = false;
      window.clearTimeout(first);
      void un.then((f) => f()).catch(() => undefined);
    };
  }, []);
  useFrontRefresh(() => {
    if (pages === 0 && steps.size + arrived.size > 0) void syncLibrary({ quiet: true }).then((items) => pages === 0 && noteRecordings(items), () => undefined);
  }, ASK_MS, false);
  const subscribe = useCallback((listener: () => void) => {
    hearsWork.add(listener);
    const unhear = hearUploads(count);
    // A page may have opened before this line was there to hear it.
    count();
    return () => {
      hearsWork.delete(listener);
      unhear();
    };
  }, []);
  const read = () => atWork;
  return useSyncExternalStore(subscribe, read, read);
}

/**
 * A page that shows recordings tells here what it has of them, and while one is on its way what the newest took is learned.
 * `one`: the page of a window of its own has a single one to tell of, and nothing to learn from.
 */
export function useReadyTimes(items: readonly LibraryItem[] | null, viewsOf?: (item: LibraryItem) => ViewsSummary | null | undefined, { one = false } = {}): void {
  const importing = useImporting().length > 0;
  useEffect(() => {
    pages++;
    return () => void pages--;
  }, []);
  useEffect(() => {
    if (!items) return;
    const going = noteRecordings(items, viewsOf);
    if (!one && (going || importing)) void learnTook(items).then(() => refresh());
  }, [items, viewsOf, importing, one]);
}

/** For tests: nothing is on its way, and nobody looks. */
export function resetReadyIn(): void {
  steps.clear();
  arrived = new Set();
  atWork = NOBODY;
  sent.clear();
  said.clear();
  lines.clear();
}
