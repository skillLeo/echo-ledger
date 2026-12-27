// The Assistant page's plain parts (V23-22, PLAN_CALL_ASSISTANT CA-B1..B3): the kinds of call and their boxes, the
// bubbles' lines, the plan's limits as the composer says them, the refusals in words with the server's own numbers,
// the tiers the plan has, and Get ready's progress. Every number comes from the server (a prep's `limits`, the
// entitlements' `limits.prep` and `call_assistant`); a line whose number is missing is left out, never guessed.
import { api, errorMessage, type AssistPrep, type AssistPrepV2, type Entitlements, type PrepItem, type PrepLimits, type PrepSection, type PrepSizes } from "../../lib/ipc";
import { numberLocale, t, tc } from "../../i18n";
import type { AssistMode, MeetingType, PrepDraft } from "../assist/adapter";

/** The three equal choices on the page, in CA-B1's order (Client or boss meeting first), and the two under "More types". */
export type CallKind = "interview" | "client" | "practice" | "new_client" | "general";
export const MAIN_KINDS: readonly CallKind[] = ["client", "interview", "practice"];
export const MORE_KINDS: readonly CallKind[] = ["new_client", "general"];

/** Who a client or boss meeting is with (CA-B2): Client uses the existing_client template, Boss and Team the boss one. */
export type Who = "client" | "boss" | "team";
export const WHO: readonly Who[] = ["client", "boss", "team"];

/** The kind's meeting type for the server (pure). */
export function meetingTypeOf(kind: CallKind, who: Who = "client"): MeetingType {
  if (kind === "interview" || kind === "practice") return "interview";
  if (kind === "new_client") return "new_client";
  if (kind === "general") return "general";
  return who === "client" ? "existing_client" : "boss";
}

/** The kind a prep is shown as (pure): an interview prep is an interview (practice is a way to start one). */
export function kindOf(type: MeetingType): CallKind {
  if (type === "interview") return "interview";
  if (type === "new_client" || type === "general") return type;
  return "client";
}

/** The kind's name and its one line (English keys, said through t()). */
export const KIND_WORDS: Readonly<Record<CallKind, { name: string; line: string }>> = {
  interview: { name: "Job interview", line: "Applying for a job. Uses the job post and your CV." },
  client: { name: "Client or boss meeting", line: "A meeting about your work. Starts with your update." },
  practice: { name: "Practice", line: "A mock interview, out loud. No call is recorded." },
  new_client: { name: "Prospective client", line: "A first talk with someone who may hire you." },
  general: { name: "Other meeting", line: "Any other call you want help with." },
};

/** Get ready's line under its title, said once for all its boxes (never under each). */
export const PREP_INTRO = "Tell it what you know: type, attach files or send a voice note. Any language is fine.";

export type BoxSpec = { section: PrepSection; label: string; placeholder: string };

const CLIENT_ASKED: BoxSpec = {
  section: "client_asked", label: "What did they ask for?",
  placeholder: "Type it, paste the requirements, attach the brief, or send a voice note.",
};

/** Each kind's boxes, top to bottom (CA-B2's labels and placeholders, English keys). */
export function boxesOf(kind: CallKind): BoxSpec[] {
  switch (kind) {
    case "interview":
      return [
        { section: "job", label: "The job (optional)", placeholder: "Paste the job post or attach it." },
        { section: "cv", label: "About you", placeholder: "Attach your CV, or tell me about your projects in a voice note." },
      ];
    case "practice":
      return [{ section: "job", label: "The job you want to practise for (optional)", placeholder: "Paste the job post or attach it." }];
    case "client":
      return [CLIENT_ASKED, { section: "my_work", label: "What have you done, and what's left?", placeholder: "e.g. Login done. Payments 70%. Waiting for the API keys." }];
    case "new_client":
      return [CLIENT_ASKED, { section: "notes", label: "Anything else (optional)", placeholder: "Your price, your past work, what worries you." }];
    case "general":
      return [{ section: "notes", label: "What is the meeting about?", placeholder: "Type it, paste it, attach a file or send a voice note." }];
  }
}

/** A new prep of this kind: the boxes stand in for the old brief, so it starts empty (Natural answers). */
export function draftOf(kind: CallKind, who: Who = "client", mode: AssistMode = "balanced"): PrepDraft {
  return {
    meeting_type: meetingTypeOf(kind, who), title: "", counterpart: "", company: "", project_id: null, goals: "", done: "", not_done: "",
    to_discuss: "", instructions: "", hint_level: "natural", mode, language_help: "off", scheduled_at: null,
  };
}

// ---- limits ------------------------------------------------------------------------------------------------------

/** The limits in use (pure): the prep's own, else the entitlements' `limits.prep`; none when neither came. */
export function limitsOf(prep: Pick<AssistPrepV2, "limits"> | null | undefined, e: Entitlements | null | undefined): PrepLimits | null {
  return prep?.limits ?? e?.prep_limits ?? null;
}

const isNumber = (n: unknown): n is number => typeof n === "number" && Number.isFinite(n) && n >= 0;

/** The files a prep holds (pure): files, photos and the saved CV count; typed text, voice notes and the project don't. */
export function filesIn(items: readonly PrepItem[], section?: string): number {
  return items.filter((i) => (i.kind === "file" || i.kind === "saved_cv") && (section === undefined || i.section === section)).length;
}

export function voiceNotesIn(items: readonly PrepItem[]): number {
  return items.filter((i) => i.kind === "voice").length;
}

/**
 * The voice notes a prep has used (pure): the server's count when it says (a voice note deleted still counts; a quick
 * answer's spoken words never do), else the voice bubbles there and the `gone` ones removed while the page was open;
 * never fewer than those.
 */
export function voiceNotesUsed(prep: Pick<AssistPrepV2, "items" | "voice_notes_added"> | null | undefined, gone = 0): number {
  const here = voiceNotesIn(prep?.items ?? []) + gone;
  return isNumber(prep?.voice_notes_added) ? Math.max(prep.voice_notes_added, here) : here;
}

/**
 * Whether the quick questions take a spoken answer (pure): only once the server reads its words without keeping a voice
 * note (`limits.voice_words`, `POST …/voice-words`), so an answer never uses up one of the prep's voice notes. Absent
 * (an older server) is false.
 */
export function quickVoiceOn(limits: PrepLimits | null | undefined): boolean {
  return limits?.voice_words === true;
}

/** A spoken answer the server heard nothing in, or couldn't read: said as an answer, not as a voice note. */
export const ANSWER_UNHEARD = "I couldn't hear your answer. Try again.";

/** A quick question's line after the server said it can't hear spoken words now (503 voice_not_set_up). */
export const SPEAKING_OFF = "Speaking isn't available right now. Type your answer.";

/**
 * A quick answer's words refused (pure): `off` when the server can't hear spoken words now (`503 voice_not_set_up`:
 * the microphones go, that question says to type its answer instead (`SPEAKING_OFF`, a note, never an error), and
 * typing still answers); the unheard line for audio it couldn't read; else none (the refusal's own words: a limit, the
 * month's minutes, too long).
 */
export function spokenRefusal(e: unknown): "off" | "unheard" | null {
  const code = refusalOf(e).code;
  return code === "voice_not_set_up" ? "off" : code === "voice_unreadable" || code === "voice_type_not_supported" ? "unheard" : null;
}

/**
 * What a quick answer's refusal says (pure): as [`refusalWords`], but one too long is an answer, never a voice note
 * ("Answers can be up to 1:00.", the plan's longest).
 */
export function quickRefusalWords(e: unknown, limits: PrepLimits | null = null, planName?: (key: string) => string): string {
  if (refusalOf(e).code !== "voice_too_long") return refusalWords(e, limits, planName);
  return isNumber(limits?.voice_seconds) ? t("Answers can be up to :time.", { time: clock(limits.voice_seconds) }) : t("This answer is too long.");
}

/** "3 of 10 files · 1 of 10 voice notes" (pure): each part only with the server's number. */
export function limitsLine(items: readonly PrepItem[], limits: PrepLimits | null, voiceUsed: number = voiceNotesIn(items)): string | null {
  const parts: string[] = [];
  if (isNumber(limits?.files)) parts.push(tc(":used of :count file|:used of :count files", limits.files, { used: String(filesIn(items)) }));
  if (isNumber(limits?.voice_notes)) parts.push(tc(":used of :count voice note|:used of :count voice notes", limits.voice_notes, { used: String(voiceUsed) }));
  return parts.length ? parts.join(" · ") : null;
}

/** Whether another file is refused here before it is sent (pure): the prep's files, or this box's, at the server's number. */
export function filesFull(items: readonly PrepItem[], section: string, limits: PrepLimits | null, perBox: number | null): string | null {
  if (isNumber(limits?.files) && filesIn(items) >= limits.files) return limitWords("files", limits.files);
  const box = isNumber(limits?.files_per_box) ? limits.files_per_box : perBox;
  if (isNumber(box) && filesIn(items, section) >= box) return limitWords("files_per_box", box);
  return null;
}

/** Whether another voice note is refused here before it records (pure): `used` (voiceNotesUsed) at the server's number. */
export function voiceFull(used: number, limits: PrepLimits | null): string | null {
  return isNumber(limits?.voice_notes) && used >= limits.voice_notes ? limitWords("voice_notes", limits.voice_notes) : null;
}

/** The sizes a file is checked against before it is read (the plan's MB), from the limits. */
export function sizesOf(limits: PrepLimits | null): PrepSizes | null {
  if (!limits) return null;
  return { fileMb: isNumber(limits.file_mb) ? limits.file_mb : null, photoMb: isNumber(limits.photo_mb) ? limits.photo_mb : null };
}

/** m:ss (pure). */
export function clock(seconds: number): string {
  const s = Math.max(0, Math.floor(seconds));
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, "0")}`;
}

// ---- refusals ----------------------------------------------------------------------------------------------------

/** A refusal as the core passes it: its code and the server's numbers. */
export type Refusal = { code?: string; limit?: string | null; value?: number | null; lowest_plan?: string | null; feature?: string | null; text?: string; message?: string };

function refusalOf(e: unknown): Refusal {
  return e && typeof e === "object" ? (e as Refusal) : {};
}

/** A limit in words with the server's number (pure); without one, the line has no number. */
export function limitWords(limit: string | null | undefined, value: number | null | undefined): string {
  const n = isNumber(value) ? value : null;
  switch (limit) {
    case "files":
      return n === null ? t("This prep has all the files it can take.") : t("Your plan takes :n files in one prep.", { n: String(n) });
    case "files_per_box":
      return n === null ? t("This box has all the files it can take.") : t("One box takes :n files.", { n: String(n) });
    case "pages":
      return n === null ? t("These files have more pages than your plan reads.") : tc("Your plan reads :count page in a prep.|Your plan reads :count pages in a prep.", n);
    case "voice_notes":
      return n === null ? t("This prep has all the voice notes it can take.") : tc("This prep takes :count voice note.|This prep takes :count voice notes.", n);
    case "voice_notes_month":
      return n === null ? t("You've used this month's voice notes.") : tc("You've used this month's :count voice note.|You've used this month's :count voice notes.", n);
    case "saved_cvs":
      return n === null ? t("You can't save more CVs. Delete one first.") : t("Your plan keeps :n saved CVs.", { n: String(n) });
    case "get_ready":
      return n === null ? t("You've used this month's Get ready.") : tc("You've used this month's :count Get ready.|You've used this month's :count Get ready.", n);
    default:
      return t("Your plan's limit is reached.");
  }
}

/** A tier's name (Light, Standard, Best). */
export function tierName(tier: string): string {
  return tier === "best" ? t("Best") : tier === "standard" ? t("Standard") : t("Light");
}

/**
 * What a refusal says (pure): the server's code in the app's words, with the server's numbers (`value`, the plan's
 * limits for a voice note's length); never a number of the app's own. Other failures say what the core said.
 */
export function refusalWords(e: unknown, limits: PrepLimits | null = null, planName: (key: string) => string = (k) => k): string {
  const r = refusalOf(e);
  switch (r.code) {
    case "limit_reached":
      return limitWords(r.limit, r.value);
    case "file_too_large":
      return isNumber(r.value) ? t("This file is over :count MB. Save a smaller copy and try again.", { count: String(r.value) }) : t("This file is too large to send.");
    case "file_type_not_supported":
      return t("Add a PDF, a Word file, a photo or text.");
    case "file_unreadable":
      return t("I couldn't read this file. Try another copy, or paste the text.");
    case "pdf_pages_unknown":
      return t("I couldn't count this PDF's pages. If it has a password, save it without one and try again.");
    case "photo_too_large":
      return t("This photo is too large. Send a smaller one.");
    case "voice_too_long":
      return isNumber(limits?.voice_seconds) ? t("Voice notes can be up to :time.", { time: clock(limits.voice_seconds) }) : t("This voice note is too long.");
    case "voice_type_not_supported":
    case "voice_unreadable":
      return t("I couldn't hear this voice note. Try again.");
    case "microphone_off":
      return r.text || errorMessage(e);
    case "budget_exceeded":
      return t("This month's minutes are used.");
    case "budget_exhausted":
      return t("This month’s preparing is used up. It starts again next month.");
    case "prep_busy":
      return t("Wait a moment: your other prep or files are still being read.");
    case "prep_building":
      return t("Get ready is still working on this prep.");
    case "prep_not_ready":
      return t("Press Get ready first.");
    case "corrections_used":
      return t("Press Get ready again.");
    case "feature_not_in_plan": {
      const tier = r.feature === "prep_best" ? "best" : r.feature === "prep_standard" ? "standard" : null;
      if (tier && r.lowest_plan) return t(":tier comes with :plan.", { tier: tierName(tier), plan: planName(r.lowest_plan) });
      return t("This isn't in your plan.");
    }
    case "storage_full":
      return t("Your storage is full.");
    case "turned_off":
      return t("Get ready is paused for now. Your recordings are safe: try again later.");
    case "voice_not_set_up":
      return t("Voice notes are not set up on the server yet.");
    case "prep_not_set_up":
    case "pdf_not_set_up":
      return t("Get ready isn’t set up on the server yet.");
    case "prep_unavailable":
      return t("Get ready could not finish. Try again.");
    default:
      return r.text || errorMessage(e);
  }
}

/**
 * A text longer than one bubble takes (pure): the server's `item_chars` (counted in characters, as the server counts
 * them), said in the window's language; none when it fits or the server named no length.
 */
export function tooLong(text: string, limits: PrepLimits | null): string | null {
  const most = limits?.item_chars;
  if (!isNumber(most) || most <= 0) return null;
  return [...text].length > most ? t("This is longer than one box takes (:count characters). Attach it as a file, or send it in parts.", { count: most.toLocaleString(numberLocale()) }) : null;
}

/** A failed bubble's line (its `error` code). */
export function itemErrorWords(code: string | null): string {
  switch (code) {
    case "pdf_pages_unknown":
      return refusalWords({ code });
    case "limit_reached":
      return t("Your plan's limit is reached.");
    case "budget_exhausted":
    case "turned_off":
      return refusalWords({ code });
    default:
      return refusalWords({ code: "file_unreadable" });
  }
}

// ---- bubbles -----------------------------------------------------------------------------------------------------

/** A bubble's kind of thing, for its icon and its screen reader name. */
export type BubbleLook = "file" | "photo" | "voice" | "cv" | "project" | "text";

export function lookOf(item: PrepItem): BubbleLook {
  if (item.kind === "voice") return "voice";
  if (item.kind === "saved_cv") return "cv";
  if (item.kind === "project") return "project";
  if (item.kind === "file") return item.mime?.startsWith("image/") ? "photo" : "file";
  return "text";
}

/**
 * A bubble's two lines (pure): its name or its words, then what is known of it ("12 pages", "0:42", "Reading…", the
 * reason it failed). Names and words are the person's own, shown as they are.
 */
export function bubbleLines(item: PrepItem): { title: string; meta: string | null } {
  const look = lookOf(item);
  const words = (item.text ?? "").trim();
  const meta: string[] = [];
  if (item.status === "reading") meta.push(t("Reading…"));
  else if (item.status === "failed") meta.push(itemErrorWords(item.error));
  if (look === "voice") {
    if (isNumber(item.duration_ms)) meta.unshift(clock(item.duration_ms / 1000));
    if (item.edited) meta.push(t("Edited"));
    return { title: words || t("Voice note"), meta: meta.join(" · ") || null };
  }
  if (look === "file" || look === "photo" || look === "cv") {
    if (isNumber(item.pages) && item.status !== "failed") meta.unshift(tc(":count page|:count pages", item.pages));
    const name = item.name?.trim() || (look === "photo" ? t("Photo") : t("File"));
    return { title: look === "cv" ? t("Your saved CV: :name", { name }) : name, meta: meta.join(" · ") || null };
  }
  if (look === "project") return { title: t("From the project"), meta: words ? null : meta.join(" · ") || null };
  return { title: words, meta: meta.join(" · ") || null };
}

/** The bubbles of a box, in their order (pure). */
export function itemsOf(items: readonly PrepItem[], section: string): PrepItem[] {
  return items.filter((i) => i.section === section).sort((a, b) => (a.position ?? 0) - (b.position ?? 0));
}

// ---- Get ready ---------------------------------------------------------------------------------------------------

/** The page asks again every 2 s while a bubble is read or Get ready runs (API_ASSIST "Get ready"). */
export const POLL_MS = 2000;

/** Whether the page asks again (pure). */
export function needsPolling(prep: AssistPrepV2 | null): boolean {
  if (!prep) return false;
  return prep.items.some((i) => i.status === "reading") || prep.prep?.status === "building";
}

/** Get ready's state as the page shows it (pure). */
export type ReadyState = "none" | "building" | "ready" | "stale" | "failed";
export function readyState(prep: AssistPrepV2 | null): ReadyState {
  const s = prep?.prep?.status;
  return s === "building" || s === "ready" || s === "stale" || s === "failed" ? s : "none";
}

/**
 * Get ready's progress line (pure): the files being read ("Reading your files (2 of 3)…"), then understanding, then
 * writing, by how long it has run.
 */
export function progressLine(prep: AssistPrepV2, kind: CallKind, ranMs: number): string {
  const files = prep.items.filter((i) => i.kind === "file" || i.kind === "saved_cv");
  const reading = files.filter((i) => i.status === "reading").length;
  if (reading > 0 && files.length > 0) return t("Reading your files (:done of :all)…", { done: String(files.length - reading), all: String(files.length) });
  if (ranMs < 6000) return kind === "interview" || kind === "practice" ? t("Understanding the job…") : t("Understanding the meeting…");
  return t("Writing your answers…");
}

// ---- tiers -------------------------------------------------------------------------------------------------------

export type Tier = "light" | "standard" | "best";
export const TIERS: readonly Tier[] = ["light", "standard", "best"];

/** The tier row's name, the same on the web console's Get ready: Quality, with Light, Standard and Best. */
export const QUALITY_LABEL = "Quality";

/** Each tier's line (CA-A10), the same on the web console, and the mode a session asks for with it. */
export const TIER_WORDS: Readonly<Record<Tier, { line: string; mode: AssistMode }>> = {
  light: { line: "Fastest. Good for most calls.", mode: "fast" },
  standard: { line: "Smarter on “why” and “how” questions.", mode: "balanced" },
  best: { line: "Strongest for hard technical rounds.", mode: "deep" },
};

/**
 * The tiers this plan has, lightest first (pure): the prep's `limits.tiers`, else the entitlements' `call_assistant`;
 * none when neither says (the row is left out).
 */
export function planTiers(limits: PrepLimits | null, e: Entitlements | null | undefined): Tier[] | null {
  const given = limits?.tiers ?? e?.call_assistant?.tiers ?? null;
  if (!Array.isArray(given)) return null;
  const tiers = TIERS.filter((tier) => given.includes(tier));
  return tiers.length ? tiers : null;
}

/** The tier a prep's mode was saved with (pure): fast is Light, balanced Standard, deep Best; none for another. */
export function tierOfMode(mode: string | null | undefined): Tier | null {
  return (TIERS.find((tier) => TIER_WORDS[tier].mode === mode) ?? null);
}

/**
 * The tier chosen first (pure). A saved prep (`saved`: its mode) opens with its own tier when the plan has it; a new
 * prep with the one kept from last time when the plan has it; else the server's default.
 */
export function firstTier(tiers: readonly Tier[] | null, kept: string | null, limits: PrepLimits | null, saved?: { mode: string | null }): Tier | null {
  if (!tiers) return null;
  const own = saved ? tierOfMode(saved.mode) : kept && tiers.includes(kept as Tier) ? (kept as Tier) : null;
  if (own && tiers.includes(own)) return own;
  const fallback = limits?.default_tier;
  return fallback && tiers.includes(fallback as Tier) ? (fallback as Tier) : tiers[0];
}

/**
 * A meeting's time (RFC 3339, as the server keeps it) in a date-and-time field (pure): the local date and time it is
 * here, "YYYY-MM-DDTHH:mm"; none when it can't be read.
 */
export function localInput(iso: string | null | undefined): string {
  const at = iso ? new Date(iso) : null;
  if (!at || Number.isNaN(at.getTime())) return "";
  const two = (n: number) => String(n).padStart(2, "0");
  return `${at.getFullYear()}-${two(at.getMonth() + 1)}-${two(at.getDate())}T${two(at.getHours())}:${two(at.getMinutes())}`;
}

/** The answer languages (the relay's `answer_language`), English first. */
export const ANSWER_LANGUAGES: readonly { value: string; label: string }[] = [
  { value: "english", label: "English" },
  { value: "roman_urdu", label: "Roman Urdu" },
  { value: "urdu", label: "Urdu" },
  { value: "arabic", label: "Arabic" },
];

// ---- remembered on this computer ---------------------------------------------------------------------------------

export const KIND_KEY = "echoledger.assistantKind";
export const TIER_KEY = "echoledger.assistantTier";
export const HOW_IT_WORKS_KEY = "echoledger.assistantHowItWorksSeen";

export function remembered(key: string): string | null {
  try {
    return globalThis.localStorage?.getItem(key) ?? null;
  } catch {
    return null;
  }
}

export function remember(key: string, value: string): void {
  try {
    globalThis.localStorage?.setItem(key, value);
  } catch {
    // Kept for this time only.
  }
}

/** Where "Who is it with?" is kept for a prep on this computer (Team and Boss share the server's boss meeting). */
const whoKey = (prepId: string) => `el.assistant.who.${prepId}`;

/** Keeps a prep's "Who is it with?" on this computer. */
export function rememberWho(prepId: string, who: Who): void {
  remember(whoKey(prepId), who);
}

/**
 * A prep's "Who is it with?" (pure on what is kept): the choice kept on this computer while it still fits the prep's
 * meeting type (Team or Boss for a boss meeting, Client for a client's), else what the meeting type says.
 */
export function whoOf(prep: Pick<AssistPrep, "id" | "meeting_type"> | null | undefined): Who {
  const fromType: Who = prep?.meeting_type === "boss" ? "boss" : "client";
  const kept = prep ? remembered(whoKey(prep.id)) : null;
  if (kept === "team" || kept === "boss") return fromType === "boss" ? kept : fromType;
  return fromType;
}

/** A prep as the list gives it (the single read adds its items' words and Get ready's result). */
type Listed = Pick<AssistPrep, "status" | "title" | "counterpart" | "company" | "goals" | "done" | "not_done" | "to_discuss" | "instructions" | "scheduled_at">
  & { documents?: readonly unknown[] | null; items?: readonly { name?: string | null }[] | null; prep?: { status?: string | null } | null; updated_at?: string | null };

/**
 * Whether a draft prep has anything in it (pure): a box's item, a document, any field typed, or Get ready run on it.
 * The server sends every prep's Get ready, as "none" until it ran: that alone is nothing.
 */
export function hasContent(prep: Listed): boolean {
  const typed = [prep.title, prep.counterpart, prep.company, prep.goals, prep.done, prep.not_done, prep.to_discuss, prep.instructions].some((f) => (f ?? "").trim() !== "");
  const built = !!prep.prep && (prep.prep.status ?? "none") !== "none";
  return typed || (prep.documents ?? []).length > 0 || (prep.items ?? []).length > 0 || built;
}

const timeOf = (iso: string | null | undefined): number | null => {
  const ms = iso ? Date.parse(iso) : NaN;
  return Number.isFinite(ms) ? ms : null;
};

/**
 * Coming up (pure), from every prep as the server lists them: the armed ones first, then the scheduled ones soonest
 * first, then the drafts with something in them, the last changed first (the server's order where nothing says).
 * Done and cancelled ones, and empty drafts, are left out.
 */
export function comingUp<P extends Listed>(preps: readonly P[]): P[] {
  const group = (p: Listed) => (p.status === "armed" ? 0 : p.status === "scheduled" ? 1 : 2);
  const kept = preps.filter((p) => p.status === "scheduled" || p.status === "armed" || (p.status === "draft" && hasContent(p)));
  // Soonest first (a time missing last); drafts by their last change, newest first.
  const key = (p: Listed): number | null => (group(p) === 2 ? (timeOf(p.updated_at) === null ? null : -(timeOf(p.updated_at) as number)) : timeOf(p.scheduled_at));
  return kept
    .map((p, i) => ({ p, i }))
    .sort((a, b) => {
      const g = group(a.p) - group(b.p);
      if (g !== 0) return g;
      const ka = key(a.p);
      const kb = key(b.p);
      if (ka !== kb) return ka === null ? 1 : kb === null ? -1 : ka - kb;
      return a.i - b.i;
    })
    .map(({ p }) => p);
}

/**
 * A Coming up row's second line (pure, its parts): with a title, the kind first; an untitled one is named by its kind
 * already, so not again: who it is with and when, else its first file's name, else when it was saved.
 */
export function comingUpMeta(p: Listed, kindName: string, when: (iso: string) => string, day: (iso: string) => string): string[] {
  const parts = [p.counterpart?.trim() || null, p.scheduled_at ? when(p.scheduled_at) : null].filter((x): x is string => !!x);
  if (p.title?.trim()) return [kindName, ...parts];
  if (parts.length) return parts;
  const first = (p.items ?? []).map((i) => i.name?.trim()).find((n): n is string => !!n);
  if (first) return [first];
  return p.updated_at && timeOf(p.updated_at) !== null ? [t("Saved :date", { date: day(p.updated_at) })] : [];
}

/** A pasted picture's file name (pure): JPEG, PNG or WebP, its extension from its type; none for another type. */
export function pastedPictureName(type: string, name: string | null | undefined): string | null {
  const ext = ({ "image/jpeg": "jpg", "image/png": "png", "image/webp": "webp" } as Record<string, string>)[type];
  if (!ext) return null;
  const base = (name ?? "").trim().replace(/\.[^./\\]*$/, "") || "Pasted picture";
  return `${base}.${ext}`;
}

/** The last choice (pure on its input): one of the page's kinds, else none (nothing chosen the first time). */
export function lastKind(): CallKind | null {
  const kept = remembered(KIND_KEY);
  return kept && (MAIN_KINDS.includes(kept as CallKind) || MORE_KINDS.includes(kept as CallKind)) ? (kept as CallKind) : null;
}

// ---- the core's calls, typed for the page ------------------------------------------------------------------------

export const getReady = {
  create: async (draft: PrepDraft): Promise<AssistPrepV2> => {
    const made = (await api.assistPrepSave(draft as never)) as AssistPrep;
    return api.assistPrepGet(made.id);
  },
  save: (draft: PrepDraft & { id: string }) => api.assistPrepSave(draft as never) as Promise<AssistPrep>,
  get: (id: string) => api.assistPrepGet(id),
  addText: (id: string, section: PrepSection, text: string) => api.assistPrepAddText(id, section, text),
  addFile: (id: string, section: PrepSection, path: string, sizes: PrepSizes | null) => api.assistPrepAddFile(id, section, path, sizes),
  addData: (id: string, section: PrepSection, name: string, data: string, sizes: PrepSizes | null) => api.assistPrepAddData(id, section, name, data, sizes),
  addSaved: (id: string, section: PrepSection, libraryFileId: string) => api.assistPrepAddSaved(id, section, libraryFileId),
  change: (id: string, item: string, change: { text?: string; section?: PrepSection }) => api.assistPrepItemChange(id, item, change),
  remove: (id: string, item: string) => api.assistPrepItemDelete(id, item),
  prepare: (id: string, tier: Tier | null) => api.assistPrepPrepare(id, tier),
  correct: (id: string, text: string) => api.assistPrepCorrect(id, text),
  ownAnswer: (id: string, n: number, text: string) => api.assistPrepOwnAnswer(id, n, text),
  fields: (id: string, fields: { myName?: string; useProject?: boolean; keep?: boolean }) => api.assistPrepSetFields(id, fields),
  pickFiles: () => api.assistPrepPickFiles(),
  library: () => api.assistLibraryList(),
  saveCv: (path: string, sizes: PrepSizes | null) => api.assistLibrarySave(path, sizes),
};

/** A file's name from its path (either separator). */
export function fileName(path: string): string {
  return path.split(/[\\/]/).pop() || path;
}
