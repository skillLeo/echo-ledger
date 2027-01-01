// Helpers for the Library's waiting line ("2 calls waiting · Review") and "Uploads that need you" (A2.5, A5.1, v1.5).
// The words are read when they are asked for, in the account's language (src/i18n), or in English when the caller says
// `lang` "en": a window still in English (classic's) keeps exactly the English it always had.
import { formatDuration, formatWhen, sourceAppLabel, whenPart } from "./format";
import type { AppStatus, PendingItem, SkipReason, SkippedItem, UploadItem } from "./ipc";
import type { ConfirmQuestion } from "./confirm";
import { isolate, isRtl, language, wordsIn, type Lang } from "../i18n";

/** Whether `lang`'s words are English: asked for in English, or the window speaks English. */
const english = (lang?: Lang) => lang === "en" || language() === "en";

/** The desktop hint added to a failed transcript whose `error_code` is `no_audio` (docs/API.md, DR18). */
export function noAudioHint(lang?: Lang): string {
  return wordsIn(lang).t("Check your microphone and the audio device, then try again.");
}
/** The same hint in English, for a window still in English (classic's recording view). */
export const NO_AUDIO_HINT = noAudioHint("en");

/** Confirmation before a waiting recording or a failed upload is thrown away (lib/confirm.ts). */
export function discardQuestion(lang?: Lang): ConfirmQuestion {
  const { t } = wordsIn(lang);
  return { title: t("Discard this recording?"), body: t("It can't be undone."), confirm: t("Discard"), tone: "danger" };
}
/** The question in English, for a window still in English (classic's queue and recorder). */
export const DISCARD_QUESTION = discardQuestion("en");
/** Delete a recording kept here while the storage is full (STO-C): it never reached the account, so it is gone for good. */
export function heldDeleteQuestion(lang?: Lang): ConfirmQuestion {
  const { t } = wordsIn(lang);
  return {
    title: t("Delete this recording?"), body: t("It's only on this computer and was never saved to your account. This can't be undone."),
    confirm: t("Delete"), tone: "danger",
  };
}
/** The same for several at once. */
export function discardAllQuestion(count: number, lang?: Lang): ConfirmQuestion {
  if (count === 1) return english(lang) ? DISCARD_QUESTION : discardQuestion(lang);
  const { t, tc } = wordsIn(lang);
  return { title: tc("Discard all :count recordings?", count), body: t("It can't be undone."), confirm: t("Discard all"), tone: "danger" };
}

/**
 * The same before recordings that are not uploaded are thrown away, in the new design: it says that this computer has
 * the only copy, and whose they are when they wait for another account. Once the server knows a recording (`sessionId`:
 * a call with live captions, an upload that had begun) the account may hold its transcript, and Discard deletes that
 * too: only its audio is on this computer alone. Classic ("en") keeps its words.
 */
export function discardUploadQuestion(items: readonly UploadItem[], lang?: Lang): ConfirmQuestion {
  const question = discardAllQuestion(items.length, lang);
  if (lang === "en" || items.length === 0) return question;
  const { t, tc } = wordsIn(lang);
  // What was recorded before any sign-in names its server, not an account.
  const account = items[0].claimable ? null : items[0].heldFor;
  const known = items.some((i) => i.sessionId);
  if (account && known) {
    return { ...question, body: tc("It belongs to :account. Its audio is only on this computer, and any transcript of it in that account is deleted too. This can't be undone.|They belong to :account. Their audio is only on this computer, and any transcripts of them in that account are deleted too. This can't be undone.", items.length, { account }) };
  }
  if (account) {
    return { ...question, body: tc("It belongs to :account and is only on this computer. This can't be undone.|They belong to :account and are only on this computer. This can't be undone.", items.length, { account }) };
  }
  if (items.length > 1) return question;
  return {
    ...question,
    body: known ? t("Its audio is only on this computer. Any transcript of it in your account is deleted too. This can't be undone.")
      : t("It's only on this computer and was never saved to your account. This can't be undone."),
  };
}

/** The waiting list's Delete (the call choice's words, docs/v2/copy/call-choice.md): the question before one or several
 * waiting recordings are deleted. Undo stays on the notice after it for a few seconds, so nothing goes at once. */
export function deleteWaitingQuestion(count: number, lang?: Lang): ConfirmQuestion {
  const { t, tc } = wordsIn(lang);
  if (count === 1) return { title: t("Delete this recording?"), body: t("You can undo it for a few seconds."), confirm: t("Delete"), tone: "danger" };
  return { title: tc("Delete all :count recordings?", count), body: t("You can undo it for a few seconds."), confirm: t("Delete all"), tone: "danger" };
}
/** The question for one, in English (classic's queue). */
export const DELETE_WAITING_QUESTION = deleteWaitingQuestion(1, "en");

/** The notice after Delete / Delete all, with its Undo: "Deleted · Undo", "Deleted 3 recordings · Undo". */
export function deletedNotice(count: number, lang?: Lang): string {
  const { t, tc } = wordsIn(lang);
  return count === 1 ? t("Deleted · Undo") : tc("Deleted :count recordings · Undo", count);
}

/** The notice after Transcribe all, Save audio only for all, or a failed upload's Discard all. */
export function bulkNotice(verb: "Transcribing" | "Saved as audio" | "Discarded" | "Deleted", count: number, lang?: Lang): string {
  const { tc } = wordsIn(lang);
  switch (verb) {
    case "Transcribing":
      return tc("Transcribing :count recording|Transcribing :count recordings", count);
    case "Saved as audio":
      return tc("Saved :count recording as audio|Saved :count recordings as audio", count);
    case "Deleted":
      return tc("Deleted :count recording|Deleted :count recordings", count);
    default:
      return tc("Discarded :count recording|Discarded :count recordings", count);
  }
}

const isCall = (item: PendingItem) => item.mode === "call" && item.sourceApp !== "voice_note";

/** Recordings that wait for the person: one whose after-call chip still counts down keeps itself and is not listed. */
export const waitingItems = (items: readonly PendingItem[]): PendingItem[] => items.filter((i) => !i.deadlineAt);

/** In place of a waiting recording's words when it is not surely this account's (`someoneElses`): what can be done with it. */
export const someoneElsesLine = (lang?: Lang): string => wordsIn(lang).t("This recording may have been made with another account. You can keep it or delete it.");

/** "3 calls waiting" ("recordings" once a voice note is among them). */
function waitingCount(items: readonly PendingItem[], lang?: Lang): string {
  const { tc } = wordsIn(lang);
  return items.every(isCall)
    ? tc(":count call waiting|:count calls waiting", items.length)
    : tc(":count recording waiting|:count recordings waiting", items.length);
}

/** The Library's slim line, "3 calls waiting" ("recordings" once a voice note is among them); "" for none. */
export function waitingLine(items: readonly PendingItem[], lang?: Lang): string {
  return items.length === 0 ? "" : waitingCount(items, lang);
}

/**
 * The one-line summary of the waiting recordings, as the phone shows it:
 * `4 calls waiting · oldest Oct 30 · 2:18 total`, or `1 call waiting · Oct 30 · 0:36 total` for one.
 * Any voice note turns the noun into "recording(s)". An empty list gives "". The day is in `timeZone` (this computer's
 * by default); in Urdu it has whenParts' shape for a date ("30 اکتوبر") and its own isolate (whenPart, or t()'s).
 */
export function waitingSummary(items: readonly PendingItem[], timeZone?: string, lang?: Lang): string {
  if (items.length === 0) return "";
  const { t } = wordsIn(lang);
  const oldest = items.reduce((min, i) => {
    const at = Date.parse(i.startedAt);
    return Number.isNaN(at) ? min : Math.min(min, at);
  }, Number.POSITIVE_INFINITY);
  // Of another year with that year, as every date line says it (dayMonth).
  const yearOf = (at: number) => new Intl.DateTimeFormat("en-US", { year: "numeric", timeZone }).format(at);
  const day = !Number.isFinite(oldest) ? ""
    : new Intl.DateTimeFormat(english(lang) ? "en-US" : "ur-PK", { year: yearOf(oldest) === yearOf(Date.now()) ? undefined : "numeric", month: "short", day: "numeric", timeZone }).format(oldest);
  const when = day && (items.length === 1 ? (english(lang) ? day : whenPart(day)) : t("oldest :day", { day }));
  const totalMs = items.reduce((sum, i) => sum + (i.durationMs > 0 ? i.durationMs : 0), 0);
  const total = t(":time total", { time: formatDuration(totalMs) || "0:00" });
  return [waitingCount(items, lang), when, total].filter(Boolean).join(" · ");
}

/**
 * Whether a recording is Record now's recording in the room (REC-02): the microphone alone with Source `other` while it
 * waits (call_guard::IN_PERSON_SOURCE), `in_person` once it is an upload. The one rule its titles follow.
 */
export function inPerson(item: { mode?: PendingItem["mode"] | "in_person"; sourceApp?: string; recordingMode?: string | null }): boolean {
  return item.recordingMode === "in_person" || item.mode === "in_person" || (item.mode === "mic_note" && item.sourceApp === "other");
}

/**
 * A waiting or uploading recording's Source in words, by the rule its title follows (REC-02): Record now's recording in
 * the room is a Recording; any other is its app's name, a call from another app "Other" (its title "Other call"), so
 * one row never names it two ways.
 */
export function queueSource(item: { mode?: PendingItem["mode"] | "in_person"; sourceApp: string; recordingMode?: string | null }, lang?: Lang): string {
  return inPerson(item) ? wordsIn(lang).t("Recording") : sourceAppLabel(item.sourceApp, lang);
}

/** The title when set, else "Call with <name>" when the meeting app named the other side, else `<Label> call`; voice
 * notes read `Voice note`, a phone call `Phone call` (never "Phone call call"), and Record now's recording in the room
 * `Recording` (REC-02: neither a voice note nor a call). */
export function recordingTitle(title: string | null | undefined, sourceApp: string, mode: PendingItem["mode"] | "in_person" = "call", callerName?: string | null, lang?: Lang): string {
  const own = title?.trim();
  if (own) return own;
  const { t } = wordsIn(lang);
  if (inPerson({ mode, sourceApp })) return t("Recording");
  if (mode !== "call" || sourceApp === "voice_note") return t("Voice note");
  const caller = callerName?.trim();
  if (caller) return t("Call with :name", { name: caller });
  // The phone's label is already a call.
  if (sourceApp === "phone_call") return sourceAppLabel(sourceApp, lang);
  return t(":app call", { app: sourceAppLabel(sourceApp, lang) });
}

export const pendingTitle = (item: PendingItem, lang?: Lang): string => recordingTitle(item.title, item.sourceApp, item.mode, item.callerName, lang);
export const uploadTitle = (item: UploadItem, lang?: Lang): string => recordingTitle(item.title, item.sourceApp, inPerson(item) ? "in_person" : "call", null, lang);

const ours = (items: readonly UploadItem[]): UploadItem[] => items.filter((i) => !i.heldFor);

/**
 * How many recordings are on this computer and not in the account yet: on their way, failed, or kept back for space. From
 * the list of uploads when it is given (this account's own); without it, from the status, whose failed and kept back ones
 * are every account's on this computer.
 */
export function notUploaded(status: Pick<AppStatus, "pendingUploads" | "failedUploads" | "storageHeld">, uploads?: readonly UploadItem[] | null): number {
  return uploads ? ours(uploads).length : status.pendingUploads + status.failedUploads + (status.storageHeld?.count ?? 0);
}

/** Uploads that stopped for good and wait for Retry or Discard, oldest first (the queue order). */
export const failedUploads = (items: readonly UploadItem[]): UploadItem[] => ours(items).filter((i) => i.state === "failed");

/** Recordings kept on this computer because the account's storage was full (STO-C): they upload once there's room. */
export const storageFullUploads = (items: readonly UploadItem[]): UploadItem[] => ours(items).filter((i) => i.state === "storage_full");

/** Uploads whose chunks are all sent and that wait for the server to verify the file. */
export const verifyingUploads = (items: readonly UploadItem[]): UploadItem[] => ours(items).filter((i) => i.state === "verifying");

/** Imported files on their way up (recordings made here upload quietly; the sidebar says "Uploading…"). */
export const importingUploads = (items: readonly UploadItem[]): UploadItem[] =>
  ours(items).filter((i) => i.imported && (i.state === "queued" || i.state === "uploading"));

/** Recordings made while another account was signed in here (v1.5), by the account they wait for, oldest first. */
export function heldUploads(items: readonly UploadItem[]): [string, UploadItem[]][] {
  const byAccount = new Map<string, UploadItem[]>();
  for (const item of items) {
    if (!item.heldFor) continue;
    byAccount.set(item.heldFor, [...(byAccount.get(item.heldFor) ?? []), item]);
  }
  return [...byAccount.entries()];
}

/** "2 recordings made while signed in as sara@example.com wait for that account. …" */
export function heldLine(account: string, count: number, lang?: Lang): string {
  return wordsIn(lang).tc(
    ":count recording made while signed in as :account waits for that account. Sign out and sign in as :account to upload it, or discard it.|:count recordings made while signed in as :account wait for that account. Sign out and sign in as :account to upload them, or discard them.",
    count, { account },
  );
}

/** The recordings the claim row offers (the claim step): made here before anyone's account on this server was known. */
export function claimableUploads(items: readonly UploadItem[]): UploadItem[] {
  return items.filter((item) => item.claimable === true);
}

/** The claim row's title: "3 recordings made on this computer before you signed in". */
export function claimTitle(count: number, lang?: Lang): string {
  return wordsIn(lang).tc(":count recording made on this computer before you signed in|:count recordings made on this computer before you signed in", count);
}

/** The question before the claim row's Delete: they are only on this computer, and it can't be undone. */
export function claimDeleteQuestion(count: number, lang?: Lang): ConfirmQuestion {
  if (count === 1) return heldDeleteQuestion(lang);
  const { t, tc } = wordsIn(lang);
  return { title: tc("Delete all :count recordings?", count), body: t("It can't be undone."), confirm: t("Delete all"), tone: "danger" };
}

/** The notice after Add: "Added 3 recordings to ayesha@example.com". */
export function claimedNotice(count: number, account: string, lang?: Lang): string {
  return wordsIn(lang).tc("Added :count recording to :account|Added :count recordings to :account", count, { account });
}

/** Where one import is: waiting its turn, or how much of it the server has. */
export function importProgressText(item: UploadItem, lang?: Lang): string {
  const { t } = wordsIn(lang);
  if (item.state === "queued") return t("Waiting to upload");
  return item.progress != null ? t("Uploading :percent%", { percent: item.progress }) : t("Uploading…");
}

/** "Skip calls shorter than" (v1.5): the choices in seconds, 0 = never; 10 by default (same as the phone). The units
 * stay Latin in every language. */
export function skipShorterThan(lang?: Lang): readonly (readonly [number, string])[] {
  const { t } = wordsIn(lang);
  const seconds = (n: number) => `${n} s`;
  return [[0, t("Never")], [5, seconds(5)], [10, t(":amount (default)", { amount: seconds(10) })], [20, seconds(20)], [30, seconds(30)]];
}

/** Why a call was skipped, in words. */
export function skipReasonText(reason: SkipReason, lang?: Lang): string {
  const { t } = wordsIn(lang);
  return reason === "too_short" ? t("Too short") : reason === "no_speech" ? t("No speech") : t("Skipped");
}

/** Activity's quiet line: "Skipped 3 short calls" / "Skipped 1 short call" (the phone's wording). */
export const skippedLine = (count: number, lang?: Lang): string => wordsIn(lang).tc("Skipped :count short call|Skipped :count short calls", count);

/** The new design's line over the skipped calls: that they were not kept, and when they go for good (skipped.rs keeps
 * them for 24 hours). It says "calls", not "short calls": one where nobody spoke can be long. */
export const notKeptLine = (count: number): string =>
  wordsIn().tc(":count call was not kept. It is deleted for good 24 hours after it ended.|:count calls were not kept. Each is deleted for good 24 hours after it ended.", count);

/** One skipped call: "WhatsApp · Today · 9:12 AM · 0:06 · Too short" (with the caller or the title first when known). */
export function skippedMeta(item: SkippedItem, now?: Date, lang?: Lang): string {
  const { t } = wordsIn(lang);
  const caller = item.callerName?.trim();
  // In a line that runs right to left a Latin name takes the number after it ("WhatsApp · 0:06") into its own order,
  // left to right, so the two change places: the name is a run of its own.
  const own = (name: string) => (isRtl(lang) ? isolate(name) : name);
  const who = item.title?.trim() ? own(item.title.trim()) : caller ? t("Call with :name", { name: caller }) : own(sourceAppLabel(item.sourceApp, lang));
  return [who, formatWhen(item.startedAt, now), formatDuration(item.durationMs) || "0:00", skipReasonText(item.reason, lang)].filter(Boolean).join(" · ");
}
