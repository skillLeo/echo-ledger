// The Live Assist card's state from the relay's messages (docs/API_ASSIST.md 1.9.0-f), as a pure reducer:
// - a suggestion streams token by token onto the card;
// - one named by a new start's `replaces` stays on the card until the replacement's first token, or its own
//   `superseded` end, whichever comes first: the card is never blank in between;
// - one that ends `superseded` (a refusal after words were shown, a draft replaced by its upgrade, or the next
//   question taking the card) has its text cleared at that moment, before its replacement's first token;
// - `cancelled` (they kept talking) leaves the card as it was before it started;
// - a failure ends with an `error` naming the suggestion, never a `suggestion_end`;
// - `mode_changed` says why the mode changed (its `to`); captions never stop.
// Since 1.9.0-n: a `skip` naming a suggestion ends it; `ready` with `resumed: true` clears a card still streaming;
// every error code gets the app's own plain sentence (errorWords); a `session_active` refusal offers to end the running
// session and start this one; the core's `offer` asks whether to start Live Assist for the call.
// The app's words are in the window's language (D-264), or in English where a caller asks for it (classic's prep).
import { PDI, isRtl, language, numberLocale, wordsIn, type Lang } from "../../i18n";
import { newNames } from "../../i18n/names";
import { assistantName } from "../../lib/assistantName";
import type { AssistMessage, AssistMode, FirstWords, LiveMode, MeetingType, SessionActive, SuggestionKind, Thinking, YourNotes } from "./adapter";
import { planName } from "../../lib/entitlements";

export type Suggestion = {
  id: string;
  turnId: string | null;
  kind: SuggestionKind;
  replaces: string | null;
  draft: boolean;
  speculative: boolean;
  text: string;
  status: "streaming" | "done" | "cancelled" | "superseded" | "failed" | "skipped";
};

export type CaptionLine = { turnId: string; channel: "me" | "other"; text: string; final: boolean };

/** Gentle feedback on one answer (V23-23): never a score. */
export type PracticeFeedback = {
  attempt: number;
  good: string;
  tip: string;
  betterAnswer: string;
  englishFix: string | null;
  words: number;
  wpm: number | null;
  fillers: number;
  /** The person's prepared answer for a prepared question: only once they have answered. */
  preparedAnswer: string | null;
};

/**
 * A question asked in this practice and the feedback on its last answer (the end screen reads them); `earlierFillers`:
 * the filler words of the try before it (Try again), for "last time".
 */
export type PracticeRecord = { id: string; text: string; prepared: boolean; feedback: PracticeFeedback | null; earlierFillers: number | null };

export type CardState = {
  sessionId: string | null;
  /** Card v2's header: the session's name, the call's app and when it started (ms); null when not said. */
  title: string | null;
  sourceApp: string | null;
  startedAt: number | null;
  /** The model the relay answers with (its `thinking`, or the latest answer's), for ⋯'s information line. */
  model: string | null;
  /** The rewrites the relay takes (its `ready.rewrites`, 1.9.0-t); null from an older relay or before its `ready`. */
  rewrites: string[] | null;
  /** The relay said `ready` for this session: until then the card says it connects (the core's `started` put it on). */
  connected: boolean;
  /** A practice session (its `ready`): what is said about its answers is said about practice, and its × ends it. */
  practice: boolean;
  meetingType: MeetingType | null;
  mode: LiveMode;
  requestedMode: AssistMode | null;
  allowedModes: AssistMode[];
  suggestions: Suggestion[];
  /** The suggestion on the card (the latest one that took it). */
  shownId: string | null;
  /**
   * A new question's answer waiting off the card (1.10.0 `new_question`, card v2 only) while I read the one on it: it
   * takes the card when I stop speaking (the core's `me_stopped`) or on Show. One at a time; a newer question takes its
   * place, and it goes with its answer (a skip, a failure, an end other than done, a lost stream).
   */
  waitingId: string | null;
  /** That question's turn, for "New question: …". */
  waitingTurn: string | null;
  /** The card can offer a waiting answer with Show (card v2, `ca_card_v2`): the old card shows a new question's answer as
   * it starts. */
  offersShow: boolean;
  /**
   * Screen help's answer came after the answer on the card took it: the three chips ask about it, under it (D3). Only
   * another answer taking the card (or Show) makes the card's own answer the latest again; one waiting off the card
   * (a new question's, a replacement) does not.
   */
  screenLast: boolean;
  /** The other side's turns by id, for the question line. */
  turns: Record<string, string>;
  /** The captions strip: the last two lines. */
  captions: CaptionLine[];
  /**
   * Why the mode changed, until the next change: the mode and the reason, worded when the card is drawn (modeNote), so a
   * language changed meanwhile says it in the new one. Null when there is nothing to say (the person asked for it).
   */
  modeChange: { mode: LiveMode; reason: ModeReason } | null;
  /**
   * The last error the card shows (a failed suggestion or the session): the relay's code and whether it retries, worded
   * when drawn (errorText); or, for a failure the app met itself, its words as said then (`text`).
   */
  error: { code?: string; retry?: boolean; text?: string; fatal: boolean; suggestionId: string | null } | null;
  /** The core offers Live Assist for this call (a matching prep). */
  offer: { prepId: string; title: string; clientRef: string; caller: string | null } | null;
  /** Another session runs (409 session_active): the card offers to end it and start this one. */
  sessionActive: SessionActive | null;
  /** What the last start asked for (the offer's prep and call), to ask again after ending the running session. */
  pendingStart: { prepId: string | null; clientRef: string | null; mode?: AssistMode | null; practice?: boolean } | null;
  /** The last other turn needed no reply. */
  skipped: boolean;
  budget: { left: number | null; total: number | null };
  ended: boolean;
  /** The speech engine is at its limit for new sessions and is asked again (CA-A9): the card says "Starting…". */
  starting: boolean;
  /**
   * How long the model thinks (1.9.0-s): the level the relay answers at (or the one just chosen here, until it says so)
   * and each level's time to the first words; null waits until a relay tells them.
   */
  thinking: { level: Thinking; waits: FirstWords | null };
  /** Practice (V23-08): the question to answer now, and once every one was asked, how many; or once the server refused
   * its speech for good (API 2.0.0-ax), how many were asked and why it `stopped`. `endedAt` (ms) is when its end came:
   * its minutes stand at that, never growing while the end shows. */
  practiceQuestion: { id: string; turnId: string | null; index: number; total: number; text: string } | null;
  practiceDone: { asked: number; stopped?: PracticeStopped; endedAt?: number } | null;
  /** Next question was pressed: its button waits for the relay's answer (a question, done, or an error that answers it). */
  practiceAsking: boolean;
  /** The question didn't come (an error that answers Next question): before question 1, Next question is offered. */
  practiceStuck: boolean;
  /**
   * The person answered the current question out loud (a final turn of theirs after it). Until then the card holds back
   * any answer to it, so they try in their own words first.
   */
  practiceSpoke: boolean;
  /** The turns already under way when the question came: their end is not an answer to it. */
  practiceEarlier: string[];
  /** The relay takes the beginner practice (V23-23: its `ready` lists `prep` and `practice_feedback`). */
  practiceKinds: boolean;
  /** The current question's attempt (Try again: 2, 3…), and whether it is one of the person's prepared ones. */
  practiceAttempt: number;
  practicePrepared: boolean;
  /** The feedback on the current question's last answer, and that answer in English (Say it in Urdu first). */
  practiceFeedback: PracticeFeedback | null;
  practiceEnglish: string | null;
  /** I'm done or Make it English was pressed: it waits for the relay's answer. */
  practiceWaiting: "feedback" | "english" | null;
  /** Every question asked in this practice, in order. */
  practiceLog: PracticeRecord[];
  /** The suggestions already on the card when the current question came: a hint for it is one that came after. */
  practiceBefore: string[];
  /** The opening a client meeting's practice rehearses first (the core's `started`). */
  practiceOpening: string | null;
  /** The attempt the English of an Urdu answer was made for: Try again in English belongs to it alone. */
  practiceEnglishAttempt: number;
  /** A practice's language help (`urdu`, `roman_urdu`, `arabic`): its Explain button names that language. */
  practiceLanguage: string | null;
  /** The prep the session started from (the core's `started`): Practice again starts it again. */
  prepId: string | null;
  /** V23-27: the call has recorded a while with nothing from the other side: "I can't hear the other person yet." */
  otherSilent: boolean;
  /** V23-27: this computer opens the call's system side again without a restart (a Mac's Try again). */
  canRetry: boolean;
  /** V23-27: how far Fix it got while the other side is unheard (kept while the card is hidden; a new silence starts over). */
  audioFix: AudioFix;
  /** V23-27: the connection has been down a while: the card says so and offers Your notes. */
  offline: boolean;
  /** V23-27: the prep's notes, held on this computer for when the connection is down; null without a prep's. */
  notes: YourNotes | null;
  /** V23-27: the microphone hears the other side through the speakers: the card suggests headphones (once, until OK). */
  headphones: boolean;
  /** What the relay takes beyond protocol 1 (its `ready.features`): `plan_limits` lets Free's card show Go deeper, whose
   * press (the `deeper` rewrite) the relay answers with the plan's line (V23-21). Null from an older relay or before its
   * `ready`. */
  features: string[] | null;
  /** The plan stopped a Go deeper (`upgrade_hint`): its line by the chips until it goes ([`PLAN_LINE_MS`], or Keep fast
   * answers). Null when there is none. */
  planLine: PlanLine | null;
  /** The relay takes Show on my phone (V23-33: its `ready` lists `companion`). */
  phoneTakes: boolean;
  /** Show on my phone: the session is offered to the phone, and whether the phone follows it now (the relay's
   * `companion`, or the person's choice until it says); null when not offered. */
  phone: { offered: boolean; connected: boolean } | null;
  /** Show on my phone was turned off during this call (the core's `companion_off`): not offered again until the next. */
  phoneOff: boolean;
};

/**
 * Fix it's steps for "I can't hear the other person yet" (V23-27): `opened` the system's settings, `retried` the call's
 * system side opened again (Try again), `failed` it couldn't be.
 */
export type AudioFix = "none" | "opened" | "retried" | "failed";

/** The card's own actions on its call lines (V23-27), kept in its state so they survive the card being hidden. */
export type CallLineAction =
  /** Fix it was pressed, or Try again answered. */
  | { type: "audio_fix"; step: Exclude<AudioFix, "none"> }
  /** The headphones line's OK. */
  | { type: "headphones_ok" };

/** The plan's line about Go deeper: what stopped it, the tier that would have answered, and `n`, which tells one line
 * from the next (its time runs from when it came). */
export type PlanLine = { code: "tier_locked" | "deeper_used_up"; tier: "standard" | "best"; n: number };

/** The plan names each Go deeper tier comes with (the plans on offer), for the line; none when the app doesn't know. */
export type TierPlans = { standard?: string; best?: string };

/** How long the plan's line stays (the owner's 7.8: one line under the chips, never a pop-up, gone after 8 s). */
export const PLAN_LINE_MS = 8_000;

export const EMPTY_CARD: CardState = {
  sessionId: null, rewrites: null, title: null, sourceApp: null, startedAt: null, model: null, connected: false, practice: false, meetingType: null, mode: "balanced", requestedMode: null, allowedModes: [], suggestions: [], shownId: null, waitingId: null, waitingTurn: null, offersShow: false, screenLast: false, turns: {},
  captions: [], modeChange: null, error: null, skipped: false, budget: { left: null, total: null }, ended: false, starting: false,
  offer: null, sessionActive: null, pendingStart: null, thinking: { level: "less", waits: null }, practiceQuestion: null, practiceDone: null,
  practiceAsking: false, practiceStuck: false, practiceSpoke: false, practiceEarlier: [], prepId: null,
  practiceKinds: false, practiceAttempt: 1, practicePrepared: false, practiceFeedback: null, practiceEnglish: null, practiceWaiting: null, practiceLog: [],
  practiceBefore: [], practiceOpening: null, practiceEnglishAttempt: 0, practiceLanguage: null, features: null, planLine: null,
  phoneTakes: false, phone: null, phoneOff: false,
  otherSilent: false, canRetry: false, audioFix: "none", offline: false, notes: null, headphones: false,
};

/**
 * The plan's line in words (pure), in the window's language, or in `lang`: Go deeper's tier and the plan it comes with
 * (the CA-A10 names), or that Go deeper is used up for now. `keepFast`: the line also offers Keep fast answers,
 * which puts it away (7.8); every line offers See plans.
 */
export function planLineWords(line: Pick<PlanLine, "code" | "tier">, plans: TierPlans, lang?: Lang): { text: string; keepFast: boolean } {
  const { t } = wordsIn(lang);
  if (line.code === "deeper_used_up") return { text: t("Go deeper is used up for now. Fast answers continue."), keepFast: false };
  const plan = plans[line.tier];
  if (line.tier === "best") {
    return { text: plan ? t("Go deeper uses the Best model, which comes with :plan.", { plan }) : t("The Best model isn't in your plan."), keepFast: true };
  }
  return { text: plan ? t("Go deeper uses the Standard model, which comes with :plan.", { plan }) : t("Go deeper isn't in your plan."), keepFast: true };
}

/** The first plan on offer with each Go deeper tier, by its name (pure): the plans come cheapest first. */
export function tierPlans(plans: readonly { key: string; name: string; call_assistant?: { tiers: string[] } | null }[] | null | undefined): TierPlans {
  const named = (tier: string) => {
    const plan = plans?.find((p) => Array.isArray(p.call_assistant?.tiers) && p.call_assistant.tiers.includes(tier));
    return plan ? planName(plan) || undefined : undefined;
  };
  return { standard: named("standard"), best: named("best") };
}

/** A thinking level's name, in the window's language. */
export function thinkingWords(level: Thinking, lang?: Lang): string {
  const { t } = wordsIn(lang);
  switch (level) {
    case "less": return t("Less");
    case "medium": return t("Medium");
    case "more": return t("More");
  }
}

/**
 * The expected time to the first words, as the card shows it: "~0.8 s" (tenths) under 10 s, "~10+ s" from there, in
 * the language's digits. In a right-to-left line "10+" is in a left-to-right isolate, so the plus stays after the 10.
 */
export function waitWords(ms: number, lang?: Lang): string {
  const { t } = wordsIn(lang);
  const rtl = isRtl(lang ?? language());
  const digits = new Intl.NumberFormat(lang === "en" ? "en-US" : numberLocale(), { maximumFractionDigits: 1 });
  const seconds = ms < 10_000 ? digits.format(Math.round(ms / 100) / 10) : rtl ? `${LRI}${digits.format(10)}+${PDI}` : `${digits.format(10)}+`;
  return t("~:seconds s", { seconds });
}

/** U+2066 LEFT-TO-RIGHT ISOLATE (closed by PDI). */
const LRI = "\u2066";

/** A mode's name, in the window's language. */
export function modeLabel(mode: LiveMode, lang?: Lang): string {
  const { t } = wordsIn(lang);
  switch (mode) {
    case "fast": return t("Fast");
    case "balanced": return t("Balanced");
    case "deep": return t("Deep");
    case "max": return t("Max");
    case "captions_only": return t("Captions only");
  }
}

/** Why a mode changed, as the relay says it. */
export type ModeReason = Extract<AssistMessage, { type: "mode_changed" }>["reason"];

/** Why the mode changed, in words (never a code), in the window's language. */
export function modeNote(mode: LiveMode, reason: ModeReason, lang?: Lang): string | null {
  const { t } = wordsIn(lang);
  if (reason === "requested") return null;
  if (mode === "captions_only") {
    return reason === "plan" ? t("Live Assist isn't in your plan. Captions go on.") : t("This month's assist hours are used. Assist is paused; captions go on.");
  }
  const named = modeLabel(mode, lang);
  switch (reason) {
    case "budget": return t("Switched to :mode to stay within your assist hours.", { mode: named });
    case "budget_restored": return t("Back to :mode.", { mode: named });
    case "plan": return t(":mode is the best mode your plan has.", { mode: named });
    case "assist_time": return t("Switched to :mode: this session is close to its time limit.", { mode: named });
  }
}

const patch = (state: CardState, id: string, change: (s: Suggestion) => Suggestion): CardState => ({
  ...state,
  suggestions: state.suggestions.map((s) => (s.id === id ? change(s) : s)),
});

/** `id` no longer waits off the card (it went without words). */
const unhold = (state: CardState, id: string): CardState => (id === state.waitingId ? { ...state, waitingId: null, waitingTurn: null } : state);

/** The suggestion the card falls back to when `id` goes without words: the one shown before it, if it still has text. */
function previousShown(state: CardState, id: string): string | null {
  const i = state.suggestions.findIndex((s) => s.id === id);
  for (let j = i - 1; j >= 0; j--) {
    const s = state.suggestions[j];
    if (s.text && (s.status === "done" || s.status === "streaming")) return s.id;
  }
  return null;
}

/**
 * The app's own sentence for a relay error code (1.9.0-n), never the code itself; null when the card says nothing
 * (an unknown message type, a token being renewed). Never the relay's text: its words are not the app's. In the
 * window's language, or in `lang`.
 */
export function errorWords(code: string, retry: boolean, _message = "", lang?: Lang, practice = false): string | null {
  const { t } = wordsIn(lang);
  // A practice has no call, recording or captions: its own words for the microphone it hears on.
  if (practice) {
    switch (code) {
      case "captions_budget": return t("This month's speaking time is used up, so practice can't hear you.");
      case "captions_off": return t("Speech isn't set up on this server, so practice can't hear you.");
      case "captions_unavailable": return t("Can't hear you right now. Try again in a moment.");
      // The beginner practice (V23-23): I'm done before a word was heard, and a question that is no longer the one asked.
      case "no_answer": return t("Answer out loud first, then press I'm done.");
      case "not_practice": return t("That question has moved on. Go to the next one.");
      case "turned_off": return t("Practice is paused for now. Your recordings are safe: try again later.");
    }
  }
  switch (code) {
    case "budget_exhausted": return retry ? t("Try again in a moment.") : t("Suggestions are off for this call.");
    case "provider_not_configured": return t("Live Assist isn't set up on this server yet.");
    // The AI answers nothing for now (its account or a switch of the server): the call goes on without it.
    case "turned_off": return t("Suggestions are paused for now. Your recording and captions go on.");
    case "provider_unavailable":
    case "provider_timeout": return t("That suggestion didn't come through. Try again in a moment.");
    case "model_declined": return t("This one can't be answered here. Try Regenerate, or ask in other words.");
    case "nothing_to_rewrite": return t("There's nothing on the card to rewrite yet.");
    case "documents_too_large": return t("The documents are too large for this session. The earlier ones are still used.");
    case "rate_limited": return t("Too many requests at once. Try again in a moment.");
    case "session_active": return t("Another Live Assist session is running.");
    // The words of the call can't reach Live Assist (the recording's live stream; PILL-05).
    case "captions_budget": return t("This month's live captions time is used up, so Live Assist can't hear the call.");
    case "captions_off": return t("Live captions are off on this server, so Live Assist can't hear the call.");
    case "captions_unavailable": return t("Live Assist can't hear the call right now. Your recording is safe.");
    case "bad_message": return null;
    // The plan's answer to a Go deeper: its own line by the chips (upgrade_hint) says it, never an error as well.
    case "tier_locked": return null;
    case "token_expired": return retry ? null : t("Live Assist stopped: sign in again to start a new session.");
    default: return t("Something went wrong with Live Assist.");
  }
}

/**
 * Why a practice stopped before its end (the core's `ended` reasons, API 2.0.0-ax): `budget`, this month's Practice time
 * is used up (`practice_budget`); `ended`, the server ended the practice, so it is parked as it was (`practice_parked`).
 */
export type PracticeStopped = "budget" | "ended";

function practiceStoppedBy(reason: string | undefined): PracticeStopped | null {
  return reason === "practice_budget" ? "budget" : reason === "practice_parked" ? "ended" : null;
}

/** What a stopped practice's card says (the plan's line when its time is used up), in the window's language or `lang`. */
export function practiceStoppedWords(stopped: PracticeStopped, lang?: Lang): string {
  const { t } = wordsIn(lang);
  return stopped === "budget" ? t("This month's Practice time is used up. It starts again next month.") : t("This practice has ended. You can start a new one.");
}

/** The codes the core sends when the words of the call can't reach Live Assist (PILL-05). */
const STREAM_TROUBLE = ["captions_budget", "captions_off", "captions_unavailable"];

/** The card says its words can't reach Live Assist (the stream gave up), so it waits for nothing the person says. */
export function streamTrouble(state: CardState): boolean {
  return !!state.error?.code && STREAM_TROUBLE.includes(state.error.code);
}

export function cardReducer(state: CardState, m: AssistMessage | CallLineAction): CardState {
  const next = step(state, m);
  // Another answer took the card (or Show brought the waiting one): the card's answer is the latest again (D3).
  return next.screenLast && next.shownId !== null && next.shownId !== state.shownId ? { ...next, screenLast: false } : next;
}

function step(state: CardState, m: AssistMessage | CallLineAction): CardState {
  switch (m.type) {
    // The session is registered on this computer: the card is on from now, a new session on a fresh card (one that ended
    // before leaves nothing on it); the same session told again (a window reading the snapshot) changes nothing.
    case "started":
      if (state.sessionId === m.session_id && !state.ended) return state;
      return {
        ...EMPTY_CARD, thinking: state.thinking, offersShow: state.offersShow,
        sessionId: m.session_id, practice: m.practice === true, mode: m.mode, allowedModes: m.allowed_modes ?? [], meetingType: m.meeting_type ?? null,
        title: m.title?.trim() || null, sourceApp: m.source_app || null, startedAt: m.started_at ? Date.parse(m.started_at) || null : null,
        prepId: m.prep_id || null, practiceOpening: m.opening?.trim() || null, practiceLanguage: m.language_help || null,
      };
    case "ready": {
      // Resumed: a suggestion that was streaming when the connection dropped gets no end; it leaves the card.
      const suggestions = m.resumed
        ? state.suggestions.map((s) => (s.status === "streaming" ? { ...s, text: "", status: "cancelled" as const } : s))
        : state.suggestions;
      const shownGone = m.resumed && state.suggestions.find((s) => s.id === state.shownId)?.status === "streaming";
      // A new question's answer still being written is gone with it: nothing waits for Show.
      const waitingGone = m.resumed && state.suggestions.find((s) => s.id === state.waitingId)?.status === "streaming";
      return {
        ...state, suggestions, shownId: shownGone ? null : state.shownId,
        ...(waitingGone ? { waitingId: null, waitingTurn: null } : {}),
        sessionId: m.session_id, connected: true, rewrites: Array.isArray(m.rewrites) ? m.rewrites : null, practice: m.practice === true, mode: m.mode, requestedMode: m.requested_mode, allowedModes: m.allowed_modes,
        meetingType: m.meeting_type ?? state.meetingType, ended: false, offer: null, sessionActive: null, pendingStart: null, offline: false,
        error: state.error?.fatal ? null : state.error,
        thinking: m.thinking ? { level: m.thinking.level, waits: m.thinking.first_words_ms } : state.thinking,
        model: m.thinking?.model || state.model,
        practiceKinds: m.practice === true && !!m.features?.includes("prep") && !!m.features.includes("practice_feedback"),
        features: Array.isArray(m.features) ? m.features : null,
        // Show on my phone (V23-33): only with a relay that takes it. One that restarted lost the phone (the core offers
        // again): still offered, the phone to open again.
        phoneTakes: !!m.features?.includes("companion"),
        phone: !m.features?.includes("companion") ? null : state.phone && !m.resumed ? { offered: true, connected: false } : state.phone,
      };
    }
    // Show on my phone: offered or not, and whether the phone follows the session now.
    case "companion":
      return { ...state, phone: m.offered && !state.phoneOff ? { offered: true, connected: m.connected === true } : null };
    // Turned off during the call: its item and its line go together, a relay that restarts afterwards included.
    case "companion_off":
      return { ...state, phone: null, phoneOff: true };
    case "thinking":
      return { ...state, thinking: { level: m.level, waits: m.first_words_ms }, model: m.model || state.model };
    case "session_active": {
      // A start made elsewhere (the pill, the Live page): the core says what it was, so the card can start it again.
      // The question shows whatever came before it: a card that ended, or one that said "Starting…".
      const again = m.again ? { prepId: m.again.prep_id, clientRef: m.again.client_ref, mode: (m.again.mode || null) as AssistMode | null, practice: m.again.practice } : null;
      return { ...state, sessionActive: sessionActiveOf(m), pendingStart: again ?? state.pendingStart, ended: false, starting: false };
    }
    case "offer":
      return { ...state, offer: { prepId: m.prep_id, title: m.title, clientRef: m.client_ref, caller: m.caller?.trim() || null }, ended: false };
    case "suggestion_start": {
      const s: Suggestion = { id: m.suggestion_id, turnId: m.turn_id, kind: m.kind, replaces: m.replaces, draft: m.draft, speculative: m.speculative, text: "", status: "streaming" };
      const reading = !!state.suggestions.find((x) => x.id === state.shownId)?.text;
      // A replacement waits off the card while the one it replaces still has words on it.
      const waits = m.replaces !== null && m.replaces === state.shownId && reading;
      // A new question's answer (or the one replacing it) waits while I read; a newer question's takes the card and its
      // place.
      const held = state.waitingId !== null && (m.suggestion_id === state.waitingId || m.replaces === state.waitingId);
      const waitingId = held && reading ? m.suggestion_id : held || m.replaces === null ? null : state.waitingId;
      return {
        ...state, suggestions: [...state.suggestions.slice(-19), s], shownId: waits || (held && reading) ? state.shownId : m.suggestion_id,
        waitingId, waitingTurn: waitingId ? state.waitingTurn : null, skipped: false, error: null, model: m.model || state.model,
      };
    }
    // A new question while I speak (1.10.0): its answer waits off the card where Show can bring it (card v2); the old
    // card shows it as it starts.
    case "new_question":
      return state.offersShow ? { ...state, waitingId: m.suggestion_id, waitingTurn: m.turn_id } : state;
    // The core's: I stopped speaking (`me_speaking` off went to the relay). The new question's answer takes the card.
    case "me_stopped":
    // The card's own: Show on "New question".
    case "show_waiting": {
      const asked = newQuestion(state);
      // Show is the person going back to the call's answer: its chips are the card's again.
      const shows = m.type === "show_waiting" && state.screenLast ? { screenLast: false } : {};
      return asked || state.waitingId ? { ...state, shownId: asked ? asked.id : state.shownId, waitingId: null, waitingTurn: null, ...shows } : state;
    }
    case "token": {
      const s = state.suggestions.find((x) => x.id === m.suggestion_id);
      if (!s || s.status !== "streaming") return state;
      const next = patch(state, m.suggestion_id, (x) => ({ ...x, text: x.text + m.text }));
      // Its first token takes the card from the suggestion it replaces.
      return s.replaces && state.shownId === s.replaces && !s.text ? { ...next, shownId: s.id } : next;
    }
    case "suggestion_end": {
      if (m.status === "superseded") {
        // A waiting answer that ends other than done takes its bar with it.
        const next = patch(unhold(state, m.suggestion_id), m.suggestion_id, (x) => ({ ...x, text: "", status: "superseded" }));
        if (state.shownId !== m.suggestion_id) return next;
        // Its replacement, if one has started, takes the card at once (still writing: never a blank card).
        const replacement = [...state.suggestions].reverse().find((x) => x.replaces === m.suggestion_id);
        return replacement ? { ...next, shownId: replacement.id } : next;
      }
      if (m.status === "cancelled") {
        const next = patch(unhold(state, m.suggestion_id), m.suggestion_id, (x) => ({ ...x, status: "cancelled" }));
        return state.shownId === m.suggestion_id ? { ...next, shownId: previousShown(state, m.suggestion_id) } : next;
      }
      return patch(state, m.suggestion_id, (x) => ({ ...x, status: "done" }));
    }
    case "skip": {
      // No reply needed: the suggestion it names ends without words.
      if (!m.suggestion_id) return { ...state, skipped: true };
      const next = patch(unhold(state, m.suggestion_id), m.suggestion_id, (x) => ({ ...x, text: "", status: "skipped" }));
      return { ...next, skipped: true, shownId: state.shownId === m.suggestion_id ? null : state.shownId };
    }
    case "mode_changed":
      return { ...state, mode: m.to, requestedMode: m.requested ?? state.requestedMode, modeChange: m.reason === "requested" ? null : { mode: m.to, reason: m.reason } };
    case "error": {
      const next = m.suggestion_id ? patch(unhold(state, m.suggestion_id), m.suggestion_id, (x) => ({ ...x, text: "", status: "failed" })) : state;
      if (m.code === "session_active") return { ...next, sessionActive: sessionActiveOf(m), error: null, ended: false, starting: false };
      // Whether the card says anything doesn't depend on the language; its words are found when it is drawn.
      // The stream gave up after its minute of tries: it says that, no longer that it starts.
      const stopped = STREAM_TROUBLE.includes(m.code) ? { ...next, starting: false } : next;
      // Next question may be pressed again only after an error that answers it (the core's `answers`: practice_busy, its
      // seq, a question the relay couldn't write); a suggestion's error leaves it waiting.
      const asked0 = m.answers === "practice_next" ? { ...stopped, practiceAsking: false, practiceStuck: true } : stopped;
      // I'm done or Make it English that the relay couldn't answer (nothing said yet, busy, a model failure): asked again.
      const asked = asked0.practiceWaiting && !m.suggestion_id ? { ...asked0, practiceWaiting: null } : asked0;
      return errorWords(m.code, m.retry) === null ? asked : { ...asked, error: { code: m.code, retry: m.retry, fatal: m.fatal, suggestionId: m.suggestion_id } };
    }
    // The stream is live again: what it said about not hearing the call goes; any other error stays.
    case "hearing":
      return { ...state, starting: false, error: state.error?.code && STREAM_TROUBLE.includes(state.error.code) ? null : state.error };
    // The speech engine is busy for a moment: asked again for about a minute, the card says it starts (CA-A9).
    // After a session ended, a new start's busy minute (before its session exists): a fresh card that is starting, which
    // keeps what the window's card offers (its Show on a new question).
    case "stream_starting":
      return state.ended ? { ...EMPTY_CARD, thinking: state.thinking, offersShow: state.offersShow, starting: true } : { ...state, starting: true };
    case "turn": {
      const turns = m.channel === "other" ? { ...state.turns, [m.turn_id]: m.text } : state.turns;
      const rest = state.captions.filter((c) => c.turnId !== m.turn_id);
      // The person's own final words, begun after the practice's question: its answer may show now. A turn already under
      // way when the question came is not an answer to it.
      const spoke = state.practiceSpoke
        || (state.practice && !!state.practiceQuestion && m.channel === "me" && m.final && m.text.trim() !== "" && !state.practiceEarlier.includes(m.turn_id));
      return { ...state, starting: false, turns, practiceSpoke: spoke, captions: [...rest, { turnId: m.turn_id, channel: m.channel, text: m.text, final: m.final }].slice(-2) };
    }
    case "budget":
      return { ...state, budget: { left: m.seconds_left, total: m.seconds_total } };
    case "ended": {
      // A practice the server stopped (its speech token refused for good): it stays on the card, stopped, with why.
      const stopped = state.practice ? practiceStoppedBy(m.reason) : null;
      if (stopped) {
        return { ...state, ended: true, starting: false, practiceAsking: false, practiceStuck: false, practiceWaiting: null, practiceQuestion: null,
          practiceDone: { asked: state.practiceDone?.asked ?? state.practiceLog.length, stopped, endedAt: state.practiceDone?.endedAt ?? Date.now() }, otherSilent: false, audioFix: "none", offline: false, phone: null };
      }
      return { ...state, ended: true, starting: false, practiceAsking: false, otherSilent: false, audioFix: "none", offline: false, phone: null };
    }
    // Practice (V23-08): the question takes the card's practice area (and is Them's turn, for the answer's question line).
    case "practice_question": {
      const same = state.practiceQuestion?.id === m.question_id;
      const attempt = m.attempt ?? 1;
      // A new question, or the same one again (Try again): its answer waits for the person's own first, begun after it.
      const fresh = !same || attempt !== state.practiceAttempt;
      return {
        ...state, practiceDone: null, practiceAsking: false, practiceStuck: false, practiceWaiting: null,
        ...(fresh ? { practiceSpoke: false, practiceEarlier: state.captions.filter((c) => !c.final).map((c) => c.turnId), practiceFeedback: null } : {}),
        // A hint for a new question is one that comes after it (Try again keeps the one it had).
        ...(same ? {} : { practiceBefore: state.suggestions.map((s) => s.id) }),
        // The English of an Urdu answer stays for the try in English; a new question starts without it.
        practiceEnglish: same ? state.practiceEnglish : null,
        practiceAttempt: attempt, practicePrepared: m.prepared === true,
        practiceQuestion: { id: m.question_id, turnId: m.turn_id || null, index: m.index, total: m.total, text: m.text },
        practiceLog: same ? state.practiceLog : [...state.practiceLog, { id: m.question_id, text: m.text, prepared: m.prepared === true, feedback: null, earlierFillers: null }],
        turns: m.turn_id ? { ...state.turns, [m.turn_id]: m.text } : state.turns,
      };
    }
    case "practice_feedback": {
      if (m.question_id && state.practiceQuestion && m.question_id !== state.practiceQuestion.id) return state;
      const feedback: PracticeFeedback = {
        attempt: m.attempt || state.practiceAttempt, good: m.good ?? "", tip: m.tip ?? "", betterAnswer: m.better_answer ?? "", englishFix: m.english_fix || null,
        words: m.words ?? 0, wpm: typeof m.wpm === "number" && m.wpm > 0 ? m.wpm : null, fillers: m.fillers ?? 0, preparedAnswer: m.prepared_answer || null,
      };
      const id = m.question_id || state.practiceQuestion?.id;
      return {
        ...state, practiceFeedback: feedback, practiceWaiting: null, practiceSpoke: true,
        practiceLog: state.practiceLog.map((r) => (r.id === id ? { ...r, feedback, earlierFillers: r.feedback && r.feedback.attempt !== feedback.attempt ? r.feedback.fillers : r.earlierFillers } : r)),
      };
    }
    case "practice_english":
      if (m.question_id && state.practiceQuestion && m.question_id !== state.practiceQuestion.id) return state;
      return { ...state, practiceEnglish: m.text, practiceEnglishAttempt: state.practiceAttempt, practiceWaiting: null };
    case "practice_done":
      return { ...state, practiceQuestion: null, practiceDone: { asked: m.asked, endedAt: Date.now() }, practiceAsking: false, practiceStuck: false, practiceWaiting: null };
    // V23-27, the core's measured lines: the other side unheard, the connection down (with Your notes), headphones.
    case "other_silent":
      return { ...state, otherSilent: m.on, canRetry: m.can_retry === true, audioFix: m.on ? state.audioFix : "none" };
    case "audio_fix":
      return state.otherSilent ? { ...state, audioFix: m.step } : state;
    case "offline":
      return { ...state, offline: m.on };
    case "notes":
      return { ...state, notes: { opening: m.opening, intro: m.intro, stories: m.stories ?? [], ask: m.ask ?? [] } };
    case "headphones":
      return { ...state, headphones: true };
    case "headphones_ok":
      return { ...state, headphones: false };
    // The plan stopped a Go deeper (V23-21): one line by the chips, never in the answer, which stays as it is. Screen
    // help's own never come here (the core keeps them for its panel); a code without words here shows nothing.
    case "upgrade_hint": {
      if (m.feature || (m.code !== "tier_locked" && m.code !== "deeper_used_up")) return state;
      return { ...state, planLine: { code: m.code, tier: m.tier === "best" ? "best" : "standard", n: (state.planLine?.n ?? 0) + 1 } };
    }
    // Screen help's (screenHelp/): its own panel reads them; the card only knows its answer is the latest.
    case "screen_answer":
    case "say_delta":
      return state.screenLast ? state : { ...state, screenLast: true };
    case "screen_error":
      return state;
    // Anything else changes nothing: a newer core's message, or `better_ready` (1.10.0: a better answer offered for the
    // one on the card, never swapped in; the core doesn't pass it on yet).
    default:
      return state;
  }
}

/** The suggestion on the card, if any. */
export function shown(state: CardState): Suggestion | null {
  return state.suggestions.find((s) => s.id === state.shownId) ?? null;
}

/** "New question": a new question's answer that started and waits off the card (its bar offers Show). */
export function newQuestion(state: CardState): Suggestion | null {
  const id = state.waitingId;
  return (id && id !== state.shownId && state.suggestions.find((s) => s.id === id)) || null;
}

/**
 * The hint for a practice's current question (V23-23): the latest suggestion that came after it (the relay's own hint
 * for a question it wrote, or one asked for with Show a hint or Explain in Urdu), while it is written or once done.
 */
export function practiceHint(state: CardState): Suggestion | null {
  if (!state.practiceQuestion) return null;
  const hints = state.suggestions.filter((s) => !state.practiceBefore.includes(s.id) && (s.status === "streaming" || s.status === "done"));
  return hints[hints.length - 1] ?? null;
}

/**
 * A practice holds back any answer to its current question until the person has said theirs (V23-08): the card shows no
 * suggestion, rewrite or Help me now for it meanwhile.
 */
export function practiceHolds(state: CardState): boolean {
  // Not when the stream gave up: nothing the person says can arrive, so the answer and Help me now are theirs again.
  return state.practice && !!state.practiceQuestion && !state.practiceDone && !state.practiceSpoke && !streamTrouble(state);
}

export type ParsedSuggestion = {
  first: string;
  bullets: string[];
  sayNext: string | null;
  language: { label: "Urdu" | "Roman Urdu" | "Arabic"; text: string } | null;
};

/** The output contract's parts: the first line, up to three bullets, "Say next", and the language line. */
export function parseSuggestion(text: string): ParsedSuggestion {
  const lines = text.split("\n").map((l) => l.trim()).filter(Boolean);
  const out: ParsedSuggestion = { first: "", bullets: [], sayNext: null, language: null };
  for (const line of lines) {
    const lang = /^(Urdu|Roman Urdu|Arabic):\s*(.*)$/.exec(line);
    if (lang) out.language = { label: lang[1] as "Urdu" | "Roman Urdu" | "Arabic", text: lang[2] };
    else if (/^say next:/i.test(line)) out.sayNext = line.replace(/^say next:\s*/i, "");
    else if (/^[-•*]\s+/.test(line)) { if (out.bullets.length < 3) out.bullets.push(line.replace(/^[-•*]\s+/, "")); }
    else if (!out.first) out.first = line;
  }
  return out;
}

/** "**key** rest" as parts, the bold ones marked. */
export function boldParts(text: string): { text: string; bold: boolean }[] {
  // A relay since 1.9.0-t marks key words ⟦like this⟧: the card before v2 shows them bold, never the brackets.
  return text.split(/(\*\*[^*]+\*\*|⟦[^⟦⟧]+⟧)/).filter(Boolean).map((p) => (p.startsWith("**") && p.endsWith("**") ? { text: p.slice(2, -2), bold: true }
    : p.startsWith("⟦") && p.endsWith("⟧") ? { text: p.slice(1, -1), bold: true } : { text: p.replace(/[⟦⟧]/g, ""), bold: false }));
}

/**
 * "Start Live Assist for Interview at Kestrel Foods with Ayesha Siddiqui?" ("with …" only when the caller is known), in
 * the window's language.
 */
export function offerQuestion(offer: { title: string; caller: string | null }, lang?: Lang): string {
  const { t } = wordsIn(lang);
  const title = offer.title.trim();
  const caller = offer.caller;
  if (title) return caller ? t("Start Live Assist for :title with :caller?", { title, caller }) : t("Start Live Assist for :title?", { title });
  return caller ? t("Start Live Assist for this call with :caller?", { caller }) : t("Start Live Assist for this call?");
}

/** Whether a rejection is the server's 409 session_active (the core passes its code along). */
export function isSessionActive(e: unknown): boolean {
  const code = (e as { code?: unknown } | null)?.code;
  return code === "session_active" || (typeof e === "string" && /session_active/.test(e));
}

/** The core's description of the running session: its own words where it sends them, else null (sessionActiveWords). */
export function sessionActiveOf(e: unknown): SessionActive {
  const o = (e && typeof e === "object" ? e : {}) as Record<string, unknown>;
  const str = (v: unknown) => (typeof v === "string" && v.trim() ? v.trim() : null);
  return { session_id: str(o.session_id), practice: o.practice === true, text: str(o.text), action: str(o.action) };
}

/** What the card says of a running session when it is drawn: the core's words (English) in an English window, else the
 * app's in the window's language (or `lang`). */
export function sessionActiveWords(a: SessionActive, lang?: Lang): { text: string; action: string } {
  const { t } = wordsIn(lang);
  const core = (lang ?? language()) === "en";
  return {
    // The core's words name the assistant as this window's `ca_names` says, as the app's own do.
    text: (core && a.text ? assistantName(a.text, newNames()) : null) ?? (a.practice ? t("A practice session is running.") : t("Another Live Assist session is running.")),
    action: (core ? a.action : null) ?? t("End it and start this one"),
  };
}

/** An error's words when the card is drawn: the app's own failure as said then, else the relay's code in the window's language (or `lang`). */
export function errorText(error: NonNullable<CardState["error"]>, lang?: Lang, practice = false): string {
  return error.text ?? errorWords(error.code ?? "", error.retry ?? false, "", lang, practice) ?? "";
}
