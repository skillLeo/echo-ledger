// Improve a transcript (RTX-01, contract 2.0.0-ab and -ac), the parts with no screen: which line the recording page shows
// over the transcript, and the job, the plan minutes and Speakers as the server sent them. The phone works the line out the same way
// (ImproveLines), so both say the same thing at the same moment.
import type { ImproveJob } from "./ipc";

/**
 * What the sheet offers before it starts (2.0.0-ac): the plan minutes an Improve would use, as the usage ledger bills
 * them (null when it bills nothing, the person's own key on Free: no "Uses about N min" then), and whether the Speakers
 * choice is used (not for Urdu or Arabic, nor a call's two channels: no Speakers then).
 */
export interface ImproveOffer {
  estimateMinutes: number | null;
  speakersSupported: boolean;
}

/** The one line over the transcript: offer Improve, how far it is, that it is done, or that it failed. */
export type ImproveLine = { kind: "quick" } | { kind: "running"; progress: number } | { kind: "done" } | { kind: "failed" };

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
 * backup engine wrote); else none.
 */
export function improveLine(job: ImproveJob | null | undefined, quick: boolean, watched: boolean, now = Date.now()): ImproveLine | null {
  const ended = job?.finished_at ? Date.parse(job.finished_at) : Number.NaN;
  const within = (ms: number) => watched || (!Number.isNaN(ended) && now - ended >= 0 && now - ended <= ms);
  if (improveActive(job)) return { kind: "running", progress: Math.max(0, Math.min(99, Math.round(job!.progress || 0))) };
  if (job?.status === "failed" && within(FAILED_SHOWN_MS)) return { kind: "failed" };
  if (job?.status === "done" && within(DONE_SHOWN_MS)) return { kind: "done" };
  return quick ? { kind: "quick" } : null;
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
