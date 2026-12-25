// Improve a transcript (RTX-01, contract 2.0.0-ab and -ac), the parts with no screen: which line the recording page shows
// over the transcript, and the job, the plan minutes and Speakers as the server sent them. The phone works the line out the same way
// (ImproveLines), so both say the same thing at the same moment.
import type { ImproveJob } from "./ipc";
import { isConnectionText } from "./connection";

/**
 * What the sheet offers before it starts (2.0.0-ac): the plan minutes an Improve would use, as the usage ledger bills
 * them (null when it bills nothing, the person's own key on Free: no "Uses about N min" then), and whether the Speakers
 * choice is used (not for Urdu or Arabic, nor a call's two channels: no Speakers then).
 */
export interface ImproveOffer {
  estimateMinutes: number | null;
  speakersSupported: boolean;
}

/**
 * The one line over the transcript: offer Improve, how far it is (with Cancel only when the run is not the recording's
 * only transcript, which the server cannot stop), that it is done, or that it failed and why: the job's error code, or
 * the words of a start the server refused.
 */
export type ImproveLine =
  | { kind: "quick" }
  | { kind: "running"; progress: number; cancellable: boolean }
  | { kind: "done" }
  | { kind: "failed"; code: string | null; refusal: string | null };

/** A job as the page holds it: the server's, or one the page made up for a start that was refused (no id, [refusal]:
 * why, as improveRefusal() names it). */
export type TrackedJob = ImproveJob & { refusal?: string | null };

/** How often the page asks how far an Improve is while it waits or runs. */
export const IMPROVE_POLL_MS = 3_000;
/** How long "Better transcript ready" stays after the job ended, when the page did not see it run. */
const DONE_SHOWN_MS = 10 * 60_000;
/** How long a failure stays, when the page did not see it run. */
const FAILED_SHOWN_MS = 24 * 60 * 60_000;

/** Waiting or running: one at a time, so Improve is not offered again meanwhile. */
export const improveActive = (job: ImproveJob | null | undefined): boolean => job?.status === "waiting" || job?.status === "running";

/**
 * Which line the page shows: while a job waits or runs, how far it is (never 100 before it is done); a failure, then
 * "Better transcript ready", while recent or seen by the page ([watched]); else Improve on a quick transcript (one a
 * backup engine wrote); else none. "Better transcript ready" is said only over the better transcript ([shownId], the
 * transcript on screen): over the one it replaced (Use this version, the previous version, or the moment before the page
 * reads the new one) there is no line while the end is recent. The phone's ImproveLines.of, case for case.
 */
export function improveLine(job: TrackedJob | null | undefined, quick: boolean, watched: boolean, shownId: string | null | undefined, now = Date.now()): ImproveLine | null {
  const ended = job?.finished_at ? Date.parse(job.finished_at) : Number.NaN;
  const within = (ms: number) => watched || (!Number.isNaN(ended) && now - ended >= 0 && now - ended <= ms);
  if (improveActive(job)) {
    return { kind: "running", progress: Math.max(0, Math.min(99, Math.round(job!.progress || 0))), cancellable: !!job!.previous_transcript_id };
  }
  if (job?.status === "failed" && within(FAILED_SHOWN_MS)) return { kind: "failed", code: job.error_code ?? null, refusal: job.refusal ?? null };
  if (job?.status === "done" && within(DONE_SHOWN_MS)) return !!job.transcript_id && job.transcript_id === shownId ? { kind: "done" } : null;
  return quick ? { kind: "quick" } : null;
}

/** [job] started after [than]: job ids are ULIDs, which sort by time; one the page made up (no id) is newer than none. */
export function newerJob(job: TrackedJob, than: TrackedJob | null | undefined): boolean {
  return !than || (!!job.id && !!than.id && job.id.toLowerCase() > than.id.toLowerCase());
}

/**
 * The job to hold after the server said [next] (RTX-01: late answers never win). [current]: the answer was asked for
 * after the page's last own change (Start, Try again, Cancel); one asked before is taken only when it names a newer job.
 * Never an older job than the one held; for the same job never back from an end to running, nor a lower percent. The
 * job held stays the same object when nothing that shows changed, so the page draws nothing again.
 */
export function takeJob(was: TrackedJob | null, next: TrackedJob | null, current: boolean): TrackedJob | null {
  if (!next) return was;
  if (!was) return next;
  if (!current && !newerJob(next, was)) return was;
  if (was.id && next.id && was.id !== next.id && !newerJob(next, was)) return was;
  if (was.id && was.id === next.id) {
    if (!improveActive(was) && improveActive(next)) return was;
    if (improveActive(was) && improveActive(next)) {
      const progress = Math.max(was.progress || 0, next.progress || 0);
      const status = was.status === "running" ? "running" : next.status;
      if (progress === was.progress && status === was.status) return was;
      return { ...next, progress, status };
    }
    if (sameJob(was, next)) return was;
  }
  return next;
}

/** Nothing the line or the page reads differs between [a] and [b]. */
function sameJob(a: TrackedJob, b: TrackedJob): boolean {
  return a.id === b.id && a.status === b.status && a.progress === b.progress && (a.error_code ?? null) === (b.error_code ?? null)
    && (a.transcript_id ?? null) === (b.transcript_id ?? null) && (a.previous_transcript_id ?? null) === (b.previous_transcript_id ?? null)
    && (a.finished_at ?? null) === (b.finished_at ?? null);
}

/** The same offer: the page keeps the one it has (nothing to draw again on a poll). */
export const sameOffer = (a: ImproveOffer | null, b: ImproveOffer): boolean =>
  !!a && a.estimateMinutes === b.estimateMinutes && a.speakersSupported === b.speakersSupported;

/**
 * Why the core refused a start, a Cancel or a switch, as a code the page words itself (the phone's improveFailedWords):
 * the core answers in English (desktop/src-tauri/src/error.rs CODE_TEXT), so its sentences are known here by their words.
 * "needs_transcription_key" (Add my Groq key), "busy" (another change under way), "cannot_retranscribe", "rate_limited",
 * "improved_often" (three starts in 24 hours), "not_running" (it ended meanwhile), "gone" (no longer on the server), "offline", else "later".
 */
export function improveRefusal(error: unknown): string {
  const text = (typeof error === "string" ? error : error instanceof Error ? error.message : String((error as { message?: unknown } | null)?.message ?? "")).trim();
  const known: [string, string][] = [
    ["This plan transcribes with your own Groq key.", "needs_transcription_key"],
    ["The transcript is being improved.", "busy"],
    ["This recording's audio isn't on the server yet", "cannot_retranscribe"],
    ["The server is busy.", "rate_limited"],
    ["You can improve a recording 3 times a day.", "improved_often"],
    ["The transcript isn't being improved any more.", "not_running"],
    ["That is no longer on the server.", "gone"],
  ];
  if (isConnectionText(text)) return "offline";
  return known.find(([start]) => text.startsWith(start))?.[1] ?? "later";
}

const STATUSES = new Set(["waiting", "running", "done", "failed", "cancelled"]);

/** The job in a server answer (`{"job": …}`, or `GET /api/sessions/{id}`'s `improve`), or null when there is none. */
export function jobOf(value: unknown): ImproveJob | null {
  if (!value || typeof value !== "object") return null;
  const job = value as Partial<ImproveJob>;
  return typeof job.id === "string" && typeof job.status === "string" && STATUSES.has(job.status)
    ? { ...job, progress: typeof job.progress === "number" ? job.progress : 0, language: job.language ?? null, speakers: job.speakers ?? null } as ImproveJob
    : null;
}

/**
 * `GET /api/sessions/{id}/improve`'s answer, which is also the session's `improve` (2.0.0-ac): the job (null when there
 * was none) and the sheet's offer; null for no answer (a recording that is not the person's own).
 */
export function improveStateOf(value: unknown): { job: ImproveJob | null; offer: ImproveOffer } | null {
  if (!value || typeof value !== "object") return null;
  const answer = value as { job?: unknown; estimate_minutes?: unknown; speakers_supported?: unknown };
  const minutes = answer.estimate_minutes;
  return {
    job: jobOf(answer.job),
    offer: {
      estimateMinutes: typeof minutes === "number" && Number.isFinite(minutes) && minutes > 0 ? Math.ceil(minutes) : null,
      speakersSupported: answer.speakers_supported !== false,
    },
  };
}
