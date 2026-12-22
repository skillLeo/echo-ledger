// Live Assist (v1.9 L4) on the desktop: the typed seam between the screens and the core. The core owns the relay
// connection (docs/API_ASSIST.md 1.9.0-n: tokens, refresh, resume, pinning) and the REST calls; the screens only call
// these commands (lib/ipc.ts) and listen to one event. fixture.ts plays a session in development builds and tests.
//
// Commands (core):
//   assist_preps_list { status: string | null }           → Prep[]          GET /api/assist/preps?status=
//   assist_prep_save { prep: PrepDraft }                  → Prep            POST /api/assist/preps, or PATCH with prep.id
//   assist_prep_delete { id }                             → void            DELETE /api/assist/preps/{id}
//   assist_prep_documents_add { id, fileIds }             → Prep            POST /api/assist/preps/{id}/documents
//   assist_prep_document_remove { id, fileId }            → Prep            DELETE /api/assist/preps/{id}/documents/{fileId}
//   assist_start { prepId, mode, practice, clientRef }    → AssistStarted   recording (or the offered call's) + session + relay
//   assist_schedule { prepId, at }                        → Prep            PATCH scheduled_at/status, arming per L4
//   assist_end                                            → void            POST /api/assist/sessions/{id}/end, stop recording
//   assist_send { kind }                                  → void            help_now | regenerate | shorter | formal | detailed | humanize | translate | cancel
//   assist_set { settings: { mode?, hint_level?, thinking?, paused?, muted_seconds? } }  → AssistSnapshot   context_update.settings
//                                                         (style and thinking level from the next answer, kept for the next call)
//   assist_feedback { suggestionId, action }              → void            POST …/suggestions/{id}/action (used | dismissed)
//   assist_card_hide                                      → void            hides the card window (the core keeps the session)
//   assist_state                                          → AssistSnapshot | null   for a window opened mid-session
// Event (core → windows):
//   assist:message  AssistMessage   every relay message the card needs, as the relay sends it (seq dropped), plus the
//                                   core's own `turn` (a caption line), `budget`, `ended` and `offer`
//   assist_start_replacing { sessionId, prepId, mode, practice, clientRef } → AssistStarted  ends the named running
//                                                         session and starts this one (409 session_active, 1.9.0-k)
//   assist_keep_running                                   → void            the person keeps the running session (409 asked)
//   assist_shown { suggestionId, renderMs }               → void            the first text of a suggestion was drawn
//   A start refused because another session runs comes as an `assist:message` of type `session_active`, or as
//   assist_start's rejection carrying the same fields with `code: "session_active"`.
import { api, errorMessage, type PracticeFrom, type ResizeEdge } from "../../lib/ipc";
import { listen } from "@tauri-apps/api/event";
import { wordsIn, type Lang } from "../../i18n";

export type MeetingType = "interview" | "boss" | "existing_client" | "new_client" | "general";
export type HintLevel = "keywords" | "outline" | "full" | "natural";
/** How long the model thinks (1.9.0-s): longer gives better answers later. */
export type Thinking = "less" | "medium" | "more";
export const THINKING_LEVELS: readonly Thinking[] = ["less", "medium", "more"];
/** Milliseconds to the first words at each level: the relay's median once `measured`, else its estimates. */
export type FirstWords = { less: number; medium: number; more: number; measured: boolean };
export type ThinkingInfo = { level: Thinking; model: string; first_words_ms: FirstWords };
export type AssistMode = "fast" | "balanced" | "deep" | "max";
export type LanguageHelp = "off" | "urdu" | "roman_urdu" | "arabic";
export type PrepStatus = "draft" | "scheduled" | "armed" | "done" | "cancelled";

export type PrepDocument = { file_id: string; name: string; tokens: number | null };

export type PrepDraft = {
  id?: string;
  meeting_type: MeetingType;
  title: string;
  counterpart: string;
  company: string;
  project_id: string | null;
  goals: string;
  done: string;
  not_done: string;
  to_discuss: string;
  instructions: string;
  hint_level: HintLevel;
  mode: AssistMode;
  language_help: LanguageHelp;
  scheduled_at: string | null;
};
export type Prep = PrepDraft & { id: string; status: PrepStatus; documents: PrepDocument[] };

export type AssistStarted = { session_id: string; auto_saved: boolean; mode: AssistMode | "captions_only"; allowed_modes: AssistMode[]; seconds_left: number | null };

export type SuggestionKind = "answer" | "help_now" | "regenerate" | "shorter" | "formal" | "detailed" | "humanize" | "translate" | "upgrade"
  /** Go deeper's answer (1.10.0): it replaces the one on the card from its first words, as any replacement does. */
  | "deeper";
export type SendKind = "help_now" | "regenerate" | "shorter" | "formal" | "detailed" | "humanize" | "translate" | "cancel"
  /** Practice's Next question (V23-08). */
  | "practice_next"
  /** Card v2: Go deeper (more detail, thought through more; on a plan without it, Free, the relay answers with the plan's
   * line and starts nothing, V23-21), Explain the question in Roman Urdu or Arabic. */
  | "deeper" | "translate_roman_urdu" | "translate_arabic";
export type LiveMode = AssistMode | "captions_only";

/** What the card receives: the relay's messages it needs (1.9.0-f) and three of the core's own. */
export type AssistMessage =
  /** The core's: the session is registered on this computer. The card comes on with it, before the relay's `ready`
   * (which waits for the relay connection), and says it listens until the call says something. */
  | { type: "started"; session_id: string; practice: boolean; mode: LiveMode; allowed_modes?: AssistMode[]; meeting_type?: MeetingType | null;
      /** Card v2's header: the session's name (the prep's title, or who the call is with), the call's app, its start. */
      title?: string | null; source_app?: string | null; started_at?: string | null;
      /** The prep it started from: a practice's Practice again starts the same one (V23-08). */
      prep_id?: string | null;
      /** The opening a client meeting's practice rehearses first (V23-23), and its language help (the Explain button's). */
      opening?: string | null; language_help?: string | null }
  | { type: "ready"; session_id: string; mode: LiveMode; requested_mode: AssistMode; allowed_modes: AssistMode[]; resumed: boolean; practice: boolean; meeting_type?: MeetingType; hint_level?: HintLevel; thinking?: ThinkingInfo | null;
      /** The rewrites the relay takes (1.9.0-t); none from an older relay. Card v2 shows only the chips it names. */
      rewrites?: string[] | null;
      /** What the relay takes beyond the protocol (`prep` and `practice_feedback`: the beginner practice, V23-23;
       * `companion`: Show on my phone, V23-33). */
      features?: string[] | null }
  /** The thinking level and each level's wait, after a change of level or mode (1.9.0-s). */
  | ({ type: "thinking" } & ThinkingInfo)
  | { type: "suggestion_start"; suggestion_id: string; turn_id: string | null; kind: SuggestionKind; speculative: boolean; replaces: string | null; mode: LiveMode; model: string; draft: boolean }
  | { type: "token"; suggestion_id: string; text: string }
  | { type: "suggestion_end"; suggestion_id: string; status: "done" | "cancelled" | "superseded" }
  /** A new question while I speak (1.10.0, `me_speaking`): its answer, `suggestion_id`, starts with `replaces: null` and
   * waits beside the answer I'm reading, which finishes. */
  | { type: "new_question"; suggestion_id: string; turn_id: string | null }
  /** The core's: I stopped speaking (`me_speaking` off went to the relay): a new question's waiting answer takes the card. */
  | { type: "me_stopped" }
  /** The card's own: Show on "New question". */
  | { type: "show_waiting" }
  | { type: "skip"; suggestion_id?: string | null; turn_id?: string | null }
  | { type: "mode_changed"; from?: LiveMode; to: LiveMode; reason: "budget" | "budget_restored" | "plan" | "assist_time" | "requested"; requested?: AssistMode | null }
  /** `answers`: the core's `practice_next` when the error answers a practice's Next question (V23-08). */
  | { type: "error"; code: string; message: string; retry: boolean; suggestion_id: string | null; in_reply_to: number | null; fatal: boolean; answers?: string }
  /** The core's: the words of the call reach Live Assist again (PILL-05), after an error with a `captions_*` code. */
  | { type: "hearing" }
  /** The core's: the speech engine is at its limit for new sessions and is asked again for about a minute (CA-A9). */
  | { type: "stream_starting" }
  | { type: "turn"; turn_id: string; channel: "me" | "other"; text: string; final: boolean }
  | { type: "budget"; seconds_left: number | null; seconds_total: number | null }
  | { type: "ended"; reason?: string; message?: string | null }
  /** The core's, for every prepared meeting's call (it never starts by itself): the card asks, and Start passes the
   * recording's client_ref back to assist_start. */
  | { type: "offer"; prep_id: string; title: string; client_ref: string; caller?: string | null; question?: string | null }
  /** The core's, for 409 session_active: the running session, its words and the button's label. */
  | { type: "session_active"; session_id: string; practice: boolean; text: string; action: string; again?: { prep_id: string | null; client_ref: string | null; mode: string; practice: boolean } }
  /** Screen help's answer and its errors (services/assist-relay/PROTOCOL.md "Screen help"), read by screenHelp/. */
  | ({ type: "screen_answer" } & import("./screenHelp/screenHelp").ScreenAnswer)
  | { type: "say_delta"; suggestion_id: string; text: string; reset?: boolean; n?: number }
  /** Practice (V23-08): the question to answer now (1-based `index` of `total`), as Them's turn `turn_id`. */
  | { type: "practice_question"; question_id: string; turn_id: string; index: number; total: number; text: string; prepared?: boolean; follow_up?: boolean; attempt?: number }
  /** Practice: every question was asked. */
  | { type: "practice_done"; asked: number }
  /** Practice (V23-23): gentle feedback on the answer, never a score. `good` and `tip` in the window's language,
   * `better_answer` and `english_fix` in English; the numbers counted by the relay; the prepared answer only now. */
  | { type: "practice_feedback"; question_id: string; attempt: number; good: string; tip: string; better_answer: string; english_fix: string | null;
      words: number; wpm: number | null; fillers: number; prepared_answer?: string | null }
  /** Practice: the answer said in Urdu, as simple first-person English. */
  | { type: "practice_english"; question_id: string; text: string }
  | { type: "screen_error"; code: string; message: string; retry: boolean; suggestion_id: string | null }
  /** The core's (V23-27): a call recorded 10 s with nothing from the other side (`on`), or now they are heard.
   * `can_retry`: this computer opens the call's system side again without a restart (a Mac's Try again). */
  | { type: "other_silent"; on: boolean; can_retry?: boolean }
  /** The core's (V23-27): the connection has been down 5 s (`on`: Your notes are offered), or is back. */
  | { type: "offline"; on: boolean }
  /** The core's (V23-27): the prep's notes for when the connection is down, held on this computer. */
  | ({ type: "notes" } & YourNotes)
  /** The core's (V23-27): the microphone hears the other side through the speakers; said once on this computer. */
  | { type: "headphones" }
  /** The plan stopped a Go deeper (1.10.1, V23-21): `tier_locked` (the plan has no Go deeper, or not `tier`) or
   * `deeper_used_up` (this month's Go deeper is used up). A code; the card holds the words (card.ts, planLineWords).
   * Screen help's own (`feature`, or its own Go deeper) stay with its panel: the core never sends them here. */
  | { type: "upgrade_hint"; code: string; tier?: string | null; feature?: string | null }
  /** Show on my phone (V23-33): the session is offered to the person's phone, and the phone follows it now. */
  | { type: "companion"; offered: boolean; connected: boolean }
  /** The core's: Show on my phone was turned off during this call (`ca_phone_view`); the phone's view is closed. */
  | { type: "companion_off" };

/** Your notes (V23-27): the opening (a client meeting's) or the introduction (an interview's), up to 3 stories with one
 * line each, and up to 5 questions to ask them. */
export type YourNotes = { opening: string | null; intro: string | null; stories: { title: string; line: string | null }[]; ask: string[] };

/** How the relay asks in a practice (V23-23). */
export type PracticeLevel = "gentle" | "real" | "tough";

/** A question a practice of chosen questions asks, with the answer the person may see after theirs. */
export type PracticeQuestionSpec = NonNullable<PracticeFrom["questions"]>[number];

/** The running session a start ran into (409 session_active), as the core describes it. */
/** A running session (409 session_active): the core's own words where it sends them, null for the app's (sessionActiveWords). */
export type SessionActive = { session_id: string | null; practice: boolean; text: string | null; action: string | null };

export type AssistSnapshot = { messages: AssistMessage[]; hint_level: HintLevel; thinking?: Thinking; paused: boolean; muted_until: string | null; meeting_type?: MeetingType | null };

/** The running session on this computer, from the core's snapshot: the last `ready`'s id (or its `started`'s, before the
 * relay is ready). */
export function activeSessionId(snapshot: { messages: { type: string; session_id?: string }[] } | null | undefined): string | null {
  const ready = [...(snapshot?.messages ?? [])].reverse().find((m) => (m.type === "ready" || m.type === "started") && typeof m.session_id === "string");
  return ready?.session_id ?? null;
}

/** When the running session is not on this computer: it is ended where it runs. */
export const NOT_HERE = "The other session runs on another device. End it there, then start this one.";

/**
 * A refusal's sentence on the prep and the card: the core's own as it comes; this app's own (NOT_HERE) in the window's
 * language, or in `lang` (classic's English prep).
 */
export function failureText(e: unknown, lang?: Lang): string {
  const said = errorMessage(e);
  return said === NOT_HERE ? wordsIn(lang).t(NOT_HERE) : said;
}

/**
 * The consent line of the prompt pack (1.0.1), for boss, client and general meetings: the person says it to the other
 * side, so it is English in every language, as on the phone (its values-ur keeps it English, P-093).
 */
export const CONSENT_LINE = "Just so you know: I record this call and use an AI assistant that takes notes and suggests points to me. Is that okay with you?";

/** The core's commands (lib/ipc.ts), typed for the card and the prep. */
export const assist = {
  preps: (status: PrepStatus | null = null) => api.assistPrepsList(status) as unknown as Promise<Prep[]>,
  savePrep: (prep: PrepDraft) => api.assistPrepSave(prep as never) as unknown as Promise<Prep>,
  deletePrep: (id: string) => api.assistPrepDelete(id),
  addDocuments: (id: string, fileIds: string[]) => api.assistPrepDocumentsAdd(id, fileIds) as unknown as Promise<Prep>,
  removeDocument: (id: string, fileId: string) => api.assistPrepDocumentRemove(id, fileId) as unknown as Promise<Prep>,
  /** `clientRef`: the recording an offer was for (the call already running), so the session joins it. */
  /** `from`: where a practice starts (a prepared question, or the opening). */
  start: (prepId: string | null, mode: AssistMode | null = null, clientRef: string | null = null, practice = false, from: PracticeFrom | null = null) =>
    api.assistStart(prepId, mode, practice, clientRef, from) as unknown as Promise<AssistStarted>,
  schedule: (prepId: string, at: string) => api.assistSchedule(prepId, at) as unknown as Promise<Prep>,
  end: () => api.assistEnd(),
  /**
   * Ends the running session (409 session_active) and starts this one. Without its id the core is asked which session
   * runs here (assist_state); a session that isn't on this computer is never ended by a guess.
   */
  startReplacing: async (sessionId: string | null, prepId: string | null, mode: AssistMode | null = null, practice = false, clientRef: string | null = null, from: PracticeFrom | null = null) => {
    const id = sessionId ?? activeSessionId(await api.assistState().catch(() => null));
    if (!id) throw new Error(NOT_HERE);
    return api.assistStartReplacing(id, prepId, mode, practice, clientRef, from) as unknown as Promise<AssistStarted>;
  },
  /** The answer to 409 session_active that keeps the running session (also when the card is closed while it asks). */
  keepRunning: () => api.assistKeepRunning(),
  send: (kind: SendKind) => api.assistSend(kind),
  /** The plan's line's See plans: the main window opens Plan & usage. */
  plans: () => api.screenHelpPlans(),
  /** A practice's action (V23-23): `begin` with its level, `answered`, `retry` or `in_english` for a question. */
  practice: (kind: "begin" | "answered" | "retry" | "in_english", questionId: string | null = null, level: PracticeLevel | null = null) =>
    api.assistPractice(kind, questionId, level),
  /** The practice card reads the question aloud (`on`) or stopped: the microphone is held back meanwhile. */
  practiceVoice: (on: boolean) => api.assistPracticeVoice(on),
  /** Say it in Urdu first is on or over: practice listens in Urdu with English meanwhile. */
  practiceLanguage: (urdu: boolean) => api.assistPracticeLanguage(urdu),
  /** Show on my phone (V23-33): the running session offered to the person's phone, or no longer. */
  phoneView: (on: boolean) => api.assistPhoneView(on),
  set: (settings: { mode?: AssistMode; hint_level?: HintLevel; thinking?: Thinking; paused?: boolean; muted_seconds?: number }) =>
    api.assistSet(settings) as unknown as Promise<AssistSnapshot>,
  feedback: (suggestionId: string, action: "used" | "dismissed") => api.assistFeedback(suggestionId, action),
  /** When a suggestion's first text appeared, from its suggestion_start (1.9.0-n's "shown" report). */
  shown: (suggestionId: string, renderMs: number, paintedAtMs?: number) => api.assistShown(suggestionId, renderMs, paintedAtMs),
  hideCard: () => api.assistCardHide(),
  /** CA-A5: true the first time this session asks (the core keeps it, so a card window built again doesn't repeat it). */
  shareTipOnce: (session: string) => api.privacyShareTipOnce(session),
  /** A press on the card's bar: the core's drag while it is held; dropped, the card stays there and that place is kept. */
  dragCard: () => api.overlayDrag(),
  /** A press on an edge or a corner of the card: the core resizes its window while it is held. */
  resizeCard: (edge: ResizeEdge) => api.overlayResize(edge),
  /** Card v2: the window follows the card, growing only during a call (`session`), at most as tall as it was dragged. */
  fitCard: (needed: number, menu: number | null, view: number, session: string | null, screenAnswer: boolean) => api.assistCardFit(needed, menu, view, session, screenAnswer),
  /** More › Reset position: the card back in its own place and size. */
  resetPlace: () => api.resetOverlayPlace(),
  state: () => api.assistState() as unknown as Promise<AssistSnapshot | null>,
  listen: (cb: (m: AssistMessage) => void) => listen<AssistMessage>("assist:message", (e) => cb(e.payload)),
};
