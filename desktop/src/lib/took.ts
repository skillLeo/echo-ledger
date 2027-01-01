// What transcribing and improving really took: of the person's newest recordings, by the server's own times. When a
// recording will be ready is worked out from it (v2/library/readyIn.ts). Asked for once a day, and only while something is
// on its way; numbers only are kept, so it is there at once after a restart.
import { api, type LibraryItem } from "./ipc";
import { soundOf } from "./importing";
import { median } from "./median";

/**
 * Minutes of sound; the seconds until its words were there, and from then until its view was written (0: it needed none).
 * `plain`: of a language that has no view, so it says nothing of how long one takes.
 */
export type Took = { sound: number; words: number; views: number; plain?: true };
/** Only an Urdu recording opens in another writing than it was heard in, and one whose language nobody chose may be one. */
export const isPlain = (language: string | null | undefined) => !!language && language !== "ur";
type Kept = { at: number; took: readonly Took[] };

const KEY = "echoledger-took";
const AGAIN_MS = 24 * 3_600_000;
/** After an answer that didn't come, it isn't asked again at every look. */
const TRY_AGAIN_MS = 5 * 60_000;
/** Of so many of the newest, a few are asked about: those nearest to an hour, as a short one says little of a minute of sound and a long one is much to read for two numbers. */
const NEWEST = 30;
const ASKED = 4;
const nearAnHour = (minutes: number) => Math.min(minutes, 3_600 / minutes);
/** Of a shorter sound nearly all is waiting. */
const SHORTEST_MIN = 1 / 6;
/** One that took longer waited for something (its engine, the night): that says nothing of the next one. */
const LONGEST_S = 3_600;
/** What a recording took says something of one so many times as long, not more. */
const AS_LONG = 4;

let kept: Kept | null = null;
/** What is being asked now, for the account that is signed in: a sign-out ends it. */
let asking: object | null = null;
let failedAt: number | null = null;
const seen = new Set<string>();

const number = (n: unknown): n is number => typeof n === "number" && Number.isFinite(n);
const read = (): Kept => {
  if (kept) return kept;
  kept = { at: 0, took: [] };
  try {
    const saved = JSON.parse(window.localStorage.getItem(KEY) ?? "null") as Kept | null;
    if (number(saved?.at) && Array.isArray(saved.took)) kept = { at: saved.at, took: saved.took.filter((t) => number(t?.sound) && t.sound > 0 && number(t.words) && number(t.views)) };
  } catch {
    // A broken store is an empty one.
  }
  return kept;
};
/** What is known of it now. */
export const tookNow = (): readonly Took[] => read().took;

const minutesOf = (i: LibraryItem) => (i.duration_ms || soundOf(i.id) || 0) / 60_000;
/** Whether its words, and its view if it needs one, are all there: nothing of it is made any more. */
const finished = (i: LibraryItem): boolean => !i.deleted && i.transcript?.final_status === "completed" && !!i.transcript.final_transcript_id && !!i.processing_since
  && ["ready", "none", undefined].includes(i.transcript.views?.status) && minutesOf(i) >= SHORTEST_MIN;
const seconds = (from: string | null | undefined, to: string | null | undefined) => (Date.parse(to ?? "") - Date.parse(from ?? "")) / 1000;

/** What one took, as the server says; null for one that says nothing of the next: it waited, or was edited and made anew. */
async function ask(item: LibraryItem): Promise<Took | null> {
  const id = item.transcript!.final_transcript_id!;
  const words = await api.transcript(id);
  const until = seconds(item.processing_since, words.completed_at);
  if (words.edited_at || !(until > 0 && until <= LONGEST_S)) return null;
  const view = item.transcript!.views;
  if (view?.status !== "ready" || !view.default || view.default === "original") return { sound: minutesOf(item), words: until, views: 0, ...(isPlain(item.language) && { plain: true }) };
  const more = seconds(words.completed_at, (await api.transcriptViews(id)).made_at);
  return more >= 0 && more <= LONGEST_S ? { sound: minutesOf(item), words: until, views: more } : null;
}

/** Learns it from the recordings in the list, if it isn't known or is a day old. */
export async function learnTook(items: readonly LibraryItem[]): Promise<void> {
  const now = Date.now();
  const { at, took } = read();
  if (asking || (failedAt !== null && now - failedAt < TRY_AGAIN_MS) || (took.length > 0 && now - at < AGAIN_MS)) return;
  const of = items.filter(finished).slice(0, NEWEST).sort((a, b) => nearAnHour(minutesOf(b)) - nearAnHour(minutesOf(a))).slice(0, ASKED);
  // None of them said anything the last time: only another one can.
  if (took.length === 0 && of.every((i) => seen.has(i.id))) return;
  const mine = (asking = {});
  try {
    const found: Took[] = [];
    for (const item of of) {
      const one = await ask(item);
      // Somebody else is signed in by now, or nobody.
      if (asking !== mine) return;
      seen.add(item.id);
      if (one) found.push(one);
    }
    failedAt = null;
    kept = { at: now, took: found.length ? found : took };
    window.localStorage.setItem(KEY, JSON.stringify(kept));
  } catch {
    if (asking === mine) failedAt = now;
  } finally {
    if (asking === mine) asking = null;
  }
}

/**
 * Seconds for a minute of sound, as most like it needed: null while none of them is long enough to tell. `views` is null
 * while all of them are of languages that have none: nobody knows how long one takes then.
 */
export function perMinute(took: readonly Took[], sound: number): { words: number; views: number | null } | null {
  const like = took.filter((t) => t.sound * AS_LONG >= sound);
  if (like.length === 0) return null;
  return { words: median(like.map((t) => t.words / t.sound)), views: like.every((t) => t.plain) ? null : median(like.filter((t) => t.views > 0).map((t) => t.views / t.sound)) };
}

/** At a sign-out: the next account's recordings may take otherwise. For tests, `restart`: what is kept is read again. */
export function forgetTook({ restart = false } = {}): void {
  kept = null;
  failedAt = null;
  asking = null;
  seen.clear();
  if (!restart) window.localStorage.removeItem(KEY);
}
