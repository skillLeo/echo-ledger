package com.echoledger.mobile.ui.v2.assist

/** The meeting a Live Assist session is for (docs/API_ASSIST.md "Preps"), as the relay's brief names it. */
enum class MeetingType(val wire: String) {
    Interview("interview"),
    Boss("boss"),
    ExistingClient("existing_client"),
    NewClient("new_client"),
    General("general");

    companion object {
        fun from(wire: String?): MeetingType? = entries.firstOrNull { it.wire == wire }
    }
}

/** A suggestion mode; [CaptionsOnly] is where the budget leaves it, never one the person picks. */
enum class LiveMode(val wire: String) {
    Fast("fast"),
    Balanced("balanced"),
    Deep("deep"),
    Max("max"),
    CaptionsOnly("captions_only");

    companion object {
        fun from(wire: String?): LiveMode = entries.firstOrNull { it.wire == wire } ?: Balanced
    }
}

/** What asked for a suggestion (`suggestion_start.kind`; `detailed` and `humanize` since 1.9.0-s). */
enum class SuggestionKind { Answer, HelpNow, Regenerate, Shorter, Formal, Detailed, Humanize, Translate, Upgrade }

/**
 * What the phone sends from the card (`help_now`, `regenerate`, `shorter`, `formal`, `translate`, `cancel`; `detailed`
 * and `humanize` since 1.9.0-s, only to a relay that takes them).
 */
enum class SendKind(val wire: String, val language: String? = null) {
    HelpNow("help_now"),
    Regenerate("regenerate"),
    Shorter("shorter"),
    Formal("formal"),
    Detailed("detailed"),
    Humanize("humanize"),

    /** Go deeper (1.9.0-t): sent only to a relay whose `ready.rewrites` lists it. */
    Deeper("deeper"),

    /** Explain the question in Urdu, Roman Urdu or Arabic: one `translate` each, with its `language`. */
    Translate("translate", "urdu"),
    TranslateRomanUrdu("translate", "roman_urdu"),
    TranslateArabic("translate", "arabic"),
    Cancel("cancel");

    /** A rewrite of the suggestion on the card (one at a time: never while one is being written). */
    val rewrite: Boolean get() = this != HelpNow && this != Cancel

    /** Only a relay of 1.9.0-s or later takes it (an older one refuses the whole frame). */
    val needsControls: Boolean get() = this == Detailed || this == Humanize
}

/**
 * The answer style (`settings.hint_level`): [Natural] ("Humanize answers", one short spoken paragraph) only to a relay of
 * 1.9.0-s or later; an older one gets [Full] instead.
 */
enum class HintLevel(val wire: String) {
    Keywords("keywords"),
    Outline("outline"),
    Full("full"),
    Natural("natural");

    /** The next style on the card's button, in turn; without the answer controls there is no [Natural]. */
    fun next(controls: Boolean): HintLevel = when (this) {
        Keywords -> Outline
        Outline -> Full
        Full -> if (controls) Natural else Keywords
        Natural -> Keywords
    }

    /** As a relay takes it: [Natural] goes as [Full] to one without the answer controls. */
    fun forRelay(controls: Boolean): HintLevel = if (this == Natural && !controls) Full else this

    companion object {
        fun from(wire: String?): HintLevel? = entries.firstOrNull { it.wire == wire }
    }
}

/** How long the model thinks before it answers (`settings.thinking`, 1.9.0-s): longer gives a better answer, later. */
enum class ThinkingLevel(val wire: String) {
    Less("less"),
    Medium("medium"),
    More("more");

    companion object {
        fun from(wire: String?): ThinkingLevel? = entries.firstOrNull { it.wire == wire }
    }
}

/** Milliseconds to the first words at each thinking level: the relay's median once [measured], else its estimates. */
data class FirstWords(val less: Long, val medium: Long, val more: Long, val measured: Boolean) {
    fun of(level: ThinkingLevel): Long = when (level) {
        ThinkingLevel.Less -> less
        ThinkingLevel.Medium -> medium
        ThinkingLevel.More -> more
    }

    companion object {
        /** From 10 s on the card says "~10+ s". */
        const val CAP_MS = 10_000L

        /** U+2066 LEFT-TO-RIGHT ISOLATE and U+2069 POP DIRECTIONAL ISOLATE: "10+" keeps its plus after the 10 in Urdu. */
        private const val LRI = "\u2066"
        private const val PDI = "\u2069"

        /**
         * The number of seconds in "~0.4 s": tenths under 10 s ("0.4", "1.5", "3"), "10+" from there. In a right-to-left
         * line "10+" is isolated left to right.
         */
        fun seconds(ms: Long, rtl: Boolean): String {
            if (ms >= CAP_MS) return if (rtl) "${LRI}10+$PDI" else "10+"
            val tenths = Math.round(ms.coerceAtLeast(0) / 100.0)
            return if (tenths % 10 == 0L) "${tenths / 10}" else "${tenths / 10}.${tenths % 10}"
        }
    }
}

/**
 * `ready.thinking` and the `thinking` message (1.9.0-s): the level the relay answers at (null: one this app doesn't
 * know), the model, and each level's time to the first words. Its presence says the relay takes the answer controls.
 */
data class ThinkingInfo(val level: ThinkingLevel?, val model: String, val firstWordsMs: FirstWords)

/** How a suggestion ended (`suggestion_end.status`). */
enum class EndStatus { Done, Cancelled, Superseded }

/** Why the mode changed (`mode_changed.reason`). */
enum class ModeReason { Budget, BudgetRestored, Plan, AssistTime, Requested }

/**
 * What the card receives (contract 1.9.0-n): the relay's messages it needs, as the relay sends them (`seq` dropped),
 * plus three of the core's own: a caption line ([Turn]), the month's assist time ([Budget]) and the end ([Ended]).
 */
sealed interface AssistMessage {
    data class Ready(
        val sessionId: String,
        val mode: LiveMode,
        val allowedModes: List<LiveMode>,
        val resumed: Boolean,
        val meetingType: MeetingType?,
        /** The thinking level and its waits (1.9.0-s); null from an older relay, which has no answer controls. */
        val thinking: ThinkingInfo? = null,
        /** The core's: the answer style this session uses (the prep's, or the one last chosen on the card). */
        val hintLevel: HintLevel? = null,
        /** The rewrites the relay takes (1.9.0-t); null from a relay before it. */
        val rewrites: List<String>? = null,
        /** The relay marks key words (`⟦ ⟧`) in this session's answers. */
        val keyWords: Boolean = false,
        /**
         * The core's: Go deeper stays on Free, its press bringing the upgrade line (the card shows `upgrade_hint` itself,
         * the relay lists `plan_limits`, and the session isn't a practice).
         */
        val upgradeHint: Boolean = false
    ) : AssistMessage

    /** The thinking level and each level's wait, after a change of level or mode (1.9.0-s). */
    data class Thinking(val info: ThinkingInfo) : AssistMessage

    /**
     * The core's own: the style and thinking level the session uses (at its start, and when the person picks another on
     * the card), so a card opened later shows them too.
     */
    data class Choice(val hintLevel: HintLevel, val thinking: ThinkingLevel) : AssistMessage

    data class SuggestionStart(
        val suggestionId: String,
        val turnId: String?,
        val kind: SuggestionKind,
        val speculative: Boolean,
        val replaces: String?,
        val mode: LiveMode,
        val draft: Boolean,
        /** When the core received it (elapsed realtime), for the "shown" report's render_ms. */
        val receivedAtMs: Long = 0
    ) : AssistMessage

    data class Token(val suggestionId: String, val text: String) : AssistMessage
    data class SuggestionEnd(val suggestionId: String, val status: EndStatus) : AssistMessage

    /** No reply needed: ends the suggestion it names (no tokens came). */
    data class Skip(val suggestionId: String?, val turnId: String?) : AssistMessage
    data class ModeChanged(val mode: LiveMode, val reason: ModeReason) : AssistMessage
    data class Error(val code: String, val message: String, val retry: Boolean, val suggestionId: String?, val fatal: Boolean) :
        AssistMessage
    data class Turn(val turnId: String, val other: Boolean, val text: String, val final: Boolean) : AssistMessage
    data class Budget(val secondsLeft: Long?, val secondsTotal: Long?) : AssistMessage
    data object Ended : AssistMessage

    /**
     * The core's own (HTTP mode, contract 1.9.0-q): the stream writing these suggestions dropped, so they get no end and
     * are cleared as after a resumed [Ready]; suggestions of other streams are left alone.
     */
    data class Lost(val suggestionIds: Set<String>) : AssistMessage

    /** The core's own: automatic suggestions are paused for this session (a mono recording); Help me now still works. */
    data object AutoPaused : AssistMessage

    /** Practice: the relay plays Them; the question counts as their turn. */
    data class PracticeQuestion(val questionId: String, val turnId: String, val index: Int, val total: Int, val text: String) :
        AssistMessage

    /** Practice is over after [asked] questions (the last one, or one that couldn't be written). */
    data class PracticeDone(val asked: Int) : AssistMessage

    /**
     * The plan stopped something (V23-21, `upgrade_hint`): [code] `tier_locked` (Go deeper ran lighter, or [feature] is
     * not in the plan) or `deeper_used_up`; [tier] the one that would have answered. The card says it in one line.
     */
    data class UpgradeHint(val code: String, val tier: String?, val feature: String?) : AssistMessage

    /** One line about the plan's limits (`notice`): `budget_light` or `live_minutes_used`. */
    data class Notice(val code: String) : AssistMessage

    /** A finished better answer for [forSuggestion] (`better_ready`): offered while that one is on the card, never swapped in. */
    data class BetterReady(val suggestionId: String, val forSuggestion: String, val text: String) : AssistMessage

    /** They asked something new while the person was speaking (`new_question`): [suggestionId]'s answer waits off the card. */
    data class NewQuestion(val suggestionId: String, val turnId: String?) : AssistMessage

    /** The card's own: the person (or a one-click start, with the last one used) set the meeting's type. */
    data class MeetingChosen(val type: MeetingType) : AssistMessage

    /** The card's own: the person pressed Show on "Better answer ready" or "New question". */
    data object ShowWaiting : AssistMessage

    /** The card's own: the plan's line went (its time, or the person put it away). */
    data object HintSeen : AssistMessage

    /**
     * The core's own: the person stopped speaking (`me_speaking` off went to the relay). A new question's answer waiting
     * off the card takes it then (PROTOCOL.md `new_question`: "shows the new one when I stop").
     */
    data object MeStopped : AssistMessage

    /**
     * The core's own (V23-28): a screen help request went to the relay ([ask]: with a picture or not, and the answer it
     * asks again about). Its answer comes as [ScreenStart], [SayDelta] and [ScreenAnswered].
     */
    data class ScreenAsked(val ask: ScreenAsk) : AssistMessage

    /** `suggestion_start` of kind `screen_help`: a screen answer starts; it never takes the card's place. */
    data class ScreenStart(val suggestionId: String) : AssistMessage

    /** `say_delta`: the Say tab's next sentence; [reset] clears the ones shown before it (another model took over). */
    data class SayDelta(val suggestionId: String, val text: String, val reset: Boolean) : AssistMessage

    /** `screen_answer`: the whole screen answer, in place of its first sentences. */
    data class ScreenAnswered(val answer: ScreenAnswer) : AssistMessage

    /**
     * An `error` about a screen help request (its `in_reply_to`, or its suggestion), or the core's own
     * (`screen_http_unavailable`): the screen part says it; the card's answer stays.
     */
    data class ScreenFailed(val code: String, val message: String, val suggestionId: String? = null) : AssistMessage

    /** The core's own: no answer to the screen request in time ([com.echoledger.mobile.assist.ScreenHelp.ANSWER_WAIT_MS]). */
    data object ScreenGaveUp : AssistMessage

    /**
     * The core's own (V23-27): a two-sided call has recorded a while with nothing from the other side ([on]), or they are
     * heard now: the card says "I can't hear the other person yet" with Fix it meanwhile.
     */
    data class OtherSilent(val on: Boolean) : AssistMessage

    /** The core's own (V23-27): the relay's connection has been down a while ([on]), or is back. */
    data class Offline(val on: Boolean) : AssistMessage

    /** The core's own (V23-27): Your notes, from the prep's Get ready, for the card while the connection is down. */
    data class Notes(val notes: com.echoledger.mobile.assist.CallNotes) : AssistMessage
}

enum class SuggestionStatus { Streaming, Done, Cancelled, Superseded, Failed, Skipped }

data class Suggestion(
    val id: String,
    val turnId: String?,
    val kind: SuggestionKind,
    val replaces: String?,
    val draft: Boolean,
    val text: String,
    val status: SuggestionStatus,
    val receivedAtMs: Long = 0
)

/**
 * Why the card shows an error, as a kind the screen puts in its own plain sentence (never the relay's code). The relay's
 * own text is kept only for [NotSetUp], whose fixed message names no vendor.
 */
enum class AssistProblem {
    Reconnecting,
    Session,
    Busy,
    NotSetUp,
    Slow,
    Declined,
    NothingToRewrite,
    DocumentsTooLarge,
    TooFast,
    BadMessage,
    BudgetOff,
    BudgetWait,

    /** The AI answers nothing for now (`turned_off`): the recording and the captions go on. */
    Paused,

    /** HTTP mode: another live session of this person answered; the message is not sent again by itself. */
    BusyTryAgain,

    /** HTTP mode (1.9.0-q): this session needs a newer app (`426 app_update_required`). */
    UpdateApp,

    /** HTTP mode: the server can't reach the relay right now (`503 relay_unavailable`). */
    CantConnect,

    /** HTTP mode: a message couldn't reach the server (offline, a redirect, the server down). */
    Unreachable,
    Other
}

/** The plan's line on the card: its code, and for `upgrade_hint` the tier and feature; [serial] tells one from the next. */
data class CardHint(val code: String, val tier: String? = null, val feature: String? = null, val serial: Int = 0)

/** The card's state, built only by [AssistCard.reduce]. */
data class CardState(
    val sessionId: String? = null,
    val meetingType: MeetingType? = null,
    val mode: LiveMode = LiveMode.Balanced,
    val allowedModes: List<LiveMode> = emptyList(),
    val suggestions: List<Suggestion> = emptyList(),
    /** The suggestion on the card: the latest one that took it. */
    val shownId: String? = null,
    /** The other side's turns by id, for the question line. */
    val turns: Map<String, String> = emptyMap(),
    /** Why the mode changed, until the next change; null when it was asked for. */
    val modeChange: Pair<LiveMode, ModeReason>? = null,
    val problem: AssistProblem? = null,
    /** The relay's fixed message for [AssistProblem.NotSetUp]. */
    val problemText: String? = null,
    /** Practice: the question on the card and how many there are; [practiceDone] once it is over. */
    val practice: Pair<Int, Int>? = null,
    val practiceDone: Int? = null,
    val skipped: Boolean = false,
    val secondsLeft: Long? = null,
    val secondsTotal: Long? = null,
    val ended: Boolean = false,
    /** Automatic suggestions are paused (a mono recording): only Help me now asks for one. */
    val autoPaused: Boolean = false,
    /** The rewrites the relay takes (its `ready.rewrites`, 1.9.0-t); null from a relay before it (card v2's chips). */
    val rewrites: List<String>? = null,
    /** The relay marks key words in this session's answers (card v2 tints them). */
    val keyWords: Boolean = false,
    /** Go deeper stays when the plan has none, for the upgrade line (see [AssistMessage.Ready.upgradeHint], [CardV2.chipsShown]). */
    val upgradeHint: Boolean = false,
    /** The model the relay answers with now (its `thinking.model`); null until it says (card v2's ⋯ names it). */
    val model: String? = null,
    /** The answer style the session uses (the prep's, or the one last chosen on the card). */
    val hintLevel: HintLevel = HintLevel.Outline,
    /** The thinking level: the one the relay answers at, or the one just chosen here until it says so. */
    val thinking: ThinkingLevel = ThinkingLevel.Less,
    /** Each thinking level's time to the first words; null until a relay of 1.9.0-s tells them. */
    val waits: FirstWords? = null,
    /** How many suggestion starts and errors came: a rewrite tapped at one count waits for the next ([rewriteOpen]). */
    val replies: Int = 0,
    /** The plan's line (an `upgrade_hint`, a `notice`, or a Go deeper refused in the grace) until it goes; see [HintCodes]. */
    val hint: CardHint? = null,
    /** How many plan lines came. */
    val hintSerial: Int = 0,
    /** A better answer the relay finished (`better_ready`); offered only while its suggestion is on the card ([betterOffer]). */
    val better: AssistMessage.BetterReady? = null,
    /** A new question's answer waiting off the card (`new_question`) until the person presses Show. */
    val waitingId: String? = null,
    /** That question's turn, for "New question: …". */
    val waitingTurn: String? = null,
    /** The session started without a prep (a one-click start): the card asks what kind of meeting it is. */
    val oneClick: Boolean = false,
    /** The host draws card v2 (its flag): only that card has the "New question" bar with Show. */
    val cardV2: Boolean = false,
    /** An answer has been on the card: a one-click start's question about the kind of call is over for good. */
    val typeAsked: Boolean = false,
    /** Screen help's answers of this call (V23-28), apart from the card's own ([ScreenAnswers]). */
    val screen: ScreenState = ScreenState(),
    /**
     * Screen help's answer is the newest (D3: one row of chips): from a new screen answer until the card shows an answer
     * of its own, by the order the messages came.
     */
    val screenNewest: Boolean = false,
    /** V23-27: the call has recorded a while with nothing from the other side ("I can't hear the other person yet"). */
    val otherSilent: Boolean = false,
    /** V23-27: the relay's connection has been down a while (the card says it reconnects, with Your notes). */
    val offline: Boolean = false,
    /** V23-27: Your notes from the prep, shown while the connection is down; null without a prep, or one with none. */
    val notes: com.echoledger.mobile.assist.CallNotes? = null
) {
    val shown: Suggestion? get() = suggestions.firstOrNull { it.id == shownId }

    /** "Better answer ready": only while the answer it betters is the one on the card. */
    val betterOffer: AssistMessage.BetterReady? get() = better?.takeIf { it.forSuggestion == shownId && shownId != null }

    /** "New question": its answer started and waits off the card. */
    val newQuestion: Suggestion? get() = waitingId?.let { id -> suggestions.firstOrNull { it.id == id && id != shownId } }

    /**
     * The card can offer a waiting answer with Show: card v2 (its flag, or a session whose answers come marked, which the
     * host draws on card v2 too). The old card has no such bar, so a new question's answer takes it at once there.
     */
    val offersShow: Boolean get() = cardV2 || keyWords
    val captionsOnly: Boolean get() = mode == LiveMode.CaptionsOnly

    /** The relay takes the answer controls (Thinking, Detailed, Humanize, the natural style): it told the waits. */
    val controls: Boolean get() = waits != null

    /** The style as the card shows it: without the answer controls the natural style is sent, and shown, as Full answer. */
    val style: HintLevel get() = hintLevel.forRelay(controls)

    /**
     * A rewrite of the suggestion on the card can be asked for: there is one, it isn't still being written, and nothing
     * replacing it is (a rewrite waits off the card until its first words).
     */
    val canRewrite: Boolean get() = shown?.let { on ->
        on.status != SuggestionStatus.Streaming &&
            suggestions.none { it.replaces == on.id && it.status == SuggestionStatus.Streaming }
    } == true

    /**
     * The rewrite buttons are open: [canRewrite], and no rewrite tapped at [pendingAt] (the [replies] count then) still
     * waits for the relay's answer, its `suggestion_start` or an `error`. The card also opens them after 1.5 s. The
     * relay bills each rewrite it starts, so a double tap must not send two.
     */
    fun rewriteOpen(pendingAt: Int?): Boolean = canRewrite && pendingAt != replies

    /** Collapsed, the card is a dot that lights when a suggestion has words. */
    val ready: Boolean get() = shown?.let {
        it.text.isNotBlank() && it.status != SuggestionStatus.Failed &&
            it.status != SuggestionStatus.Superseded
    } ==
        true
}

/**
 * The Live Assist card as a pure reducer (contract 1.9.0-n, the same rules as the desktop card, checked against the
 * same sequences: docs/v2/assist-card-sequences.json):
 * - a suggestion streams token by token onto the card; `replaces` names the one it takes the place of;
 * - a start whose `replaces` names the suggestion on the card waits off the card while that one has words; its first
 *   token moves the card to it (the replaced one keeps its text until its own end), so the card is never blank;
 * - one that ends `superseded` (a refusal after words were shown, a draft replaced by its upgrade, or the next question
 *   taking the card) has its text cleared at that moment, and a replacement that started takes the card at once;
 * - `cancelled` (they kept talking) puts back what the card showed before it started;
 * - a failure ends with an `error` naming the suggestion, never a `suggestion_end`; its text is cleared;
 * - `skip` ends the suggestion it names, which never had words, and the card says "No reply needed";
 * - `ready` with `resumed: true` clears a suggestion still streaming (it gets no end) and, if it was on the card, the
 *   card; a finished answer and "No reply needed" stay;
 * - each error code has its own sentence; `budget_exhausted` says "suggestions are off" (retry false) or "try again
 *   in a moment" (retry true); a question the budget gate holds sends nothing, so the card says nothing;
 * - practice shows the question number and its end;
 * - `mode_changed` keeps why the mode changed; captions never stop;
 * - `upgrade_hint`, `notice` and a Go deeper refused for the plan (`deeper_used_up`, `deeper_unavailable_in_grace`)
 *   become the plan's one line ([CardState.hint]), never a problem;
 * - `better_ready` is offered while the answer it betters is on the card, never swapped in; Show puts it there and the
 *   one before goes to the earlier answers;
 * - after `new_question` that question's answer waits off the card (what is being read stays) until Show, or until the
 *   person stops speaking ([AssistMessage.MeStopped]); only on card v2 ([CardState.offersShow]): the old card has no
 *   Show, so there the answer takes the card as it starts;
 * - saving hours' line covers the budget's mode change for good, so its note never comes in later.
 */
object AssistCard {
    private const val KEEP = 20

    private fun CardState.patch(id: String, change: (Suggestion) -> Suggestion) =
        copy(suggestions = suggestions.map { if (it.id == id) change(it) else it })

    /** Takes [id] off the card for good: its text cleared, never put back. */
    private fun CardState.supersede(id: String) = patch(id) { it.copy(text = "", status = SuggestionStatus.Superseded) }

    /** What the card falls back to when [id] goes without words: the one shown before it, if it still has text. */
    private fun CardState.previousShown(id: String): String? {
        val i = suggestions.indexOfFirst { it.id == id }
        for (j in i - 1 downTo 0) {
            val s = suggestions[j]
            if (s.text.isNotEmpty() && (s.status == SuggestionStatus.Done || s.status == SuggestionStatus.Streaming)) return s.id
        }
        return null
    }

    /** The card's sentence for an `error` (1.9.0-n "What the apps must handle"), by its code and `retry`. */
    fun problemOf(code: String, retry: Boolean, fatal: Boolean): AssistProblem = when (code) {
        "token_expired" -> if (retry) AssistProblem.Reconnecting else AssistProblem.Session

        "token_missing", "token_invalid", "wrong_session", "not_practice" -> AssistProblem.Session

        "relay_busy", "practice_busy" -> AssistProblem.Busy

        // Nothing is sent again by itself, so the words ask the person to try again (HTTP mode, 409 session_active).
        "session_active" -> AssistProblem.BusyTryAgain

        "provider_not_configured" -> AssistProblem.NotSetUp

        "turned_off" -> AssistProblem.Paused

        "provider_unavailable", "provider_timeout" -> AssistProblem.Slow

        "model_declined" -> AssistProblem.Declined

        "nothing_to_rewrite" -> AssistProblem.NothingToRewrite

        "documents_too_large" -> AssistProblem.DocumentsTooLarge

        "rate_limited" -> AssistProblem.TooFast

        // HTTP mode (1.9.0-q), from the phone's own HTTP client.
        "app_update_required" -> AssistProblem.UpdateApp

        "relay_unavailable" -> AssistProblem.CantConnect

        "connection_failed" -> AssistProblem.Unreachable

        "bad_message" -> AssistProblem.BadMessage

        // retry false: help now or a rewrite in captions_only; retry true: the budget gate refused it for now.
        "budget_exhausted" -> if (retry) AssistProblem.BudgetWait else AssistProblem.BudgetOff

        else -> if (fatal) AssistProblem.Session else AssistProblem.Other
    }

    fun reduce(state: CardState, m: AssistMessage): CardState = step(state, m).let {
        // The kind of call is asked once: from the first answer on the card, the question never comes back.
        if (it.shownId != null && !it.typeAsked) it.copy(typeAsked = true) else it
    }.let {
        // Screen help's answers beside the card's, never in its place (V23-28).
        val screen = ScreenAnswers.reduce(it.screen, m)
        if (screen === it.screen) it else it.copy(screen = screen)
    }.let { next -> newest(state, next) }

    /**
     * Which answer came last, the card's or screen help's (pure): a screen answer not seen before makes screen help's the
     * newest, a new answer on the card the card's; a new session starts with the card's. An earlier screen answer coming
     * back as the latest (a newer one's first words dropped) changes nothing.
     */
    private fun newest(before: CardState, next: CardState): CardState {
        val was = if (next.sessionId != before.sessionId) false else before.screenNewest
        val screenId = next.screen.latest?.suggestionId
        val now = when {
            screenId != null && before.screen.answers.none { a -> a.suggestionId == screenId } -> true
            next.shownId != null && next.shownId != before.shownId -> false
            else -> was
        }
        return if (now == next.screenNewest) next else next.copy(screenNewest = now)
    }

    private fun step(state: CardState, m: AssistMessage): CardState = when (m) {
        is AssistMessage.Ready -> {
            // Resumed: a suggestion running when the connection dropped gets no end, so it is cleared now.
            val streaming = if (m.resumed) {
                state.suggestions.filter { it.status == SuggestionStatus.Streaming }.map { it.id }.toSet()
            } else {
                emptySet()
            }
            state.clear(streaming).copy(
                sessionId = m.sessionId,
                mode = m.mode,
                allowedModes = m.allowedModes,
                meetingType = m.meetingType ?: state.meetingType,
                ended = false,
                problem = state.problem.takeIf { it != AssistProblem.Reconnecting && it != AssistProblem.Busy },
                // An older relay (no `thinking`) has no answer controls: the card hides them again.
                thinking = m.thinking?.level ?: state.thinking,
                waits = m.thinking?.firstWordsMs,
                hintLevel = m.hintLevel ?: state.hintLevel,
                rewrites = m.rewrites,
                keyWords = m.keyWords,
                upgradeHint = m.upgradeHint,
                model = m.thinking?.model?.takeIf { it.isNotBlank() } ?: state.model
            )
        }

        is AssistMessage.Thinking -> state.copy(
            thinking = m.info.level ?: state.thinking,
            waits = m.info.firstWordsMs,
            model = m.info.model.takeIf { it.isNotBlank() } ?: state.model
        )

        is AssistMessage.Choice -> state.copy(hintLevel = m.hintLevel, thinking = m.thinking)

        is AssistMessage.Lost -> state.clear(
            state.suggestions.filter { it.id in m.suggestionIds && it.status == SuggestionStatus.Streaming }.map { it.id }.toSet()
        )

        is AssistMessage.SuggestionStart -> {
            val s = Suggestion(m.suggestionId, m.turnId, m.kind, m.replaces, m.draft, "", SuggestionStatus.Streaming, m.receivedAtMs)
            val reading = state.shown?.text?.isNotEmpty() == true
            // A replacement waits off the card while the one it replaces still has words on it.
            val waits = m.replaces != null && m.replaces == state.shownId && reading
            // A new question's answer (or the answer replacing it) waits while the person reads; a newer question doesn't.
            val held = state.waitingId != null && (m.suggestionId == state.waitingId || m.replaces == state.waitingId)
            val waiting = when {
                held && reading -> m.suggestionId
                held || m.replaces == null -> null
                else -> state.waitingId
            }
            state.copy(
                suggestions = state.suggestions.takeLast(KEEP - 1) + s,
                shownId = if (waits || (held && reading)) state.shownId else m.suggestionId,
                skipped = false,
                problem = null,
                problemText = null,
                replies = state.replies + 1,
                waitingId = waiting,
                waitingTurn = state.waitingTurn.takeIf { waiting != null }
            )
        }

        is AssistMessage.Token -> {
            val s = state.suggestions.firstOrNull { it.id == m.suggestionId }
            if (s == null ||
                s.status != SuggestionStatus.Streaming
            ) {
                state
            } else {
                val next = state.patch(m.suggestionId) { it.copy(text = it.text + m.text) }
                // Its first token takes the card from the suggestion it replaces (which keeps its text until its end).
                if (s.replaces != null && state.shownId == s.replaces && s.text.isEmpty()) next.copy(shownId = s.id) else next
            }
        }

        is AssistMessage.SuggestionEnd -> state.unhold(m.suggestionId.takeIf { m.status != EndStatus.Done }).ended(m)

        is AssistMessage.Skip -> {
            if (m.suggestionId == null) {
                state.copy(skipped = true)
            } else {
                state.unhold(m.suggestionId).patch(m.suggestionId) { it.copy(text = "", status = SuggestionStatus.Skipped) }
                    .copy(skipped = true, shownId = if (state.shownId == m.suggestionId) null else state.shownId)
            }
        }

        is AssistMessage.ModeChanged -> state.copy(
            mode = m.mode,
            // The change that saving hours' line already says (the relay sends both) never gets its own note later.
            modeChange = (m.mode to m.reason).takeIf { m.reason != ModeReason.Requested && !state.savingHours(m.reason) }
        )

        is AssistMessage.Error -> {
            val next =
                m.suggestionId?.let { id -> state.unhold(id).patch(id) { it.copy(text = "", status = SuggestionStatus.Failed) } } ?: state
            if (HintCodes.isPlanLine(m.code)) {
                // The plan said no to a Go deeper: one line, not a problem; the answer on the card stays.
                next.lined(CardHint(m.code)).copy(replies = state.replies + 1)
            } else {
                val problem = problemOf(m.code, m.retry, m.fatal)
                next.copy(
                    problem = problem,
                    problemText = m.message.takeIf { problem == AssistProblem.NotSetUp },
                    replies = state.replies + 1
                )
            }
        }

        is AssistMessage.Turn -> if (m.other) state.copy(turns = state.turns + (m.turnId to m.text)) else state

        is AssistMessage.Budget -> state.copy(secondsLeft = m.secondsLeft, secondsTotal = m.secondsTotal)

        AssistMessage.Ended -> state.copy(ended = true, otherSilent = false, offline = false)

        AssistMessage.AutoPaused -> state.copy(autoPaused = true)

        is AssistMessage.PracticeQuestion -> state.copy(turns = state.turns + (m.turnId to m.text), practice = m.index to m.total)

        is AssistMessage.PracticeDone -> state.copy(practiceDone = m.asked)

        // The relay answered a Go deeper too (nothing may start): the chips open again.
        is AssistMessage.UpgradeHint -> state.lined(CardHint(m.code, m.tier, m.feature)).copy(replies = state.replies + 1)

        is AssistMessage.Notice -> state.lined(CardHint(m.code)).let {
            // Saving hours says what the mode change before it said: that change's note is covered for good.
            if (m.code == HintCodes.BUDGET_LIGHT && it.modeChange?.second == ModeReason.Budget) it.copy(modeChange = null) else it
        }

        AssistMessage.HintSeen -> state.copy(hint = null)

        // Offered only for the answer on the card; for any other it is dropped.
        is AssistMessage.BetterReady -> if (m.forSuggestion == state.shownId && m.text.isNotBlank()) state.copy(better = m) else state

        // Held off the card only where Show can bring it (card v2); the old card shows it as it starts.
        is AssistMessage.NewQuestion -> if (state.offersShow) state.copy(waitingId = m.suggestionId, waitingTurn = m.turnId) else state

        // The person stopped speaking: the new question waiting takes the card (a better answer still waits for Show).
        AssistMessage.MeStopped -> state.newQuestion?.let { state.copy(shownId = it.id, waitingId = null, waitingTurn = null) } ?: state

        is AssistMessage.MeetingChosen -> state.copy(meetingType = m.type)

        AssistMessage.ShowWaiting -> state.showWaiting()

        is AssistMessage.OtherSilent -> state.copy(otherSilent = m.on && !state.ended)

        is AssistMessage.Offline -> state.copy(offline = m.on && !state.ended)

        is AssistMessage.Notes -> state.copy(notes = m.notes)

        // Screen help's own ([ScreenAnswers]): the card's answer and its chips are never touched.
        is AssistMessage.ScreenAsked, is AssistMessage.ScreenStart, is AssistMessage.SayDelta, is AssistMessage.ScreenAnswered,
        is AssistMessage.ScreenFailed, AssistMessage.ScreenGaveUp -> state
    }

    /** A mode change for the budget while saving hours' line says so. */
    private fun CardState.savingHours(reason: ModeReason) = reason == ModeReason.Budget && hint?.code == HintCodes.BUDGET_LIGHT

    /** How the suggestion [m] names ends (`suggestion_end`). */
    private fun CardState.ended(m: AssistMessage.SuggestionEnd): CardState {
        val state = this
        return when (m.status) {
            EndStatus.Superseded -> {
                // Cleared at once; a replacement that started takes the card (still writing: never a blank card).
                val replacement = state.suggestions.lastOrNull { it.replaces == m.suggestionId }
                val next = state.supersede(m.suggestionId)
                if (state.shownId == m.suggestionId && replacement != null) next.copy(shownId = replacement.id) else next
            }

            EndStatus.Cancelled -> {
                val next = state.patch(m.suggestionId) { it.copy(status = SuggestionStatus.Cancelled) }
                if (state.shownId == m.suggestionId) next.copy(shownId = state.previousShown(m.suggestionId)) else next
            }

            EndStatus.Done -> state.patch(m.suggestionId) { it.copy(status = SuggestionStatus.Done) }
        }
    }

    /** The plan's line [hint], a new one each time (its 8 s start again). */
    private fun CardState.lined(hint: CardHint): CardState = copy(hint = hint.copy(serial = hintSerial + 1), hintSerial = hintSerial + 1)

    /** [id] went without an answer: a new question waiting on it waits no more. */
    private fun CardState.unhold(id: String?): CardState =
        if (id != null && id == waitingId) copy(waitingId = null, waitingTurn = null) else this

    /**
     * Show: the new question's answer waiting off the card (its bar is the one shown when both wait), else the better
     * answer on offer takes the card (the one it betters goes to the earlier answers).
     */
    private fun CardState.showWaiting(): CardState {
        newQuestion?.let { return copy(shownId = it.id, waitingId = null, waitingTurn = null, better = null) }
        betterOffer?.let { b ->
            val fitted =
                Suggestion(b.suggestionId, shown?.turnId, SuggestionKind.Answer, b.forSuggestion, false, b.text, SuggestionStatus.Done)
            return copy(
                suggestions = suggestions.filter {
                    it.id != b.suggestionId
                }.takeLast(KEEP - 1) + fitted,
                shownId = b.suggestionId,
                better = null
            )
        }
        return copy(waitingId = null, waitingTurn = null)
    }

    /** Suggestions still streaming whose writer is gone: emptied; only such a suggestion leaves the card (a finished one stays). */
    private fun CardState.clear(streaming: Set<String>): CardState = if (streaming.isEmpty()) {
        this
    } else {
        copy(
            suggestions = suggestions.map { if (it.id in streaming) it.copy(text = "", status = SuggestionStatus.Cancelled) else it },
            shownId = if (shownId in streaming) null else shownId,
            // A new question's answer that was still being written is gone too: nothing waits for Show.
            waitingId = waitingId.takeUnless { it in streaming },
            waitingTurn = waitingTurn.takeUnless { waitingId in streaming }
        )
    }

    fun reduce(messages: List<AssistMessage>, from: CardState = CardState()): CardState = messages.fold(from, ::reduce)
}

/** The output contract's parts: the first line, up to three bullets, "Say next", and the language line. */
data class ParsedSuggestion(val first: String, val bullets: List<String>, val sayNext: String?, val language: Pair<String, String>?)

object SuggestionText {
    private val LANGUAGE = Regex("""^(Urdu|Roman Urdu|Arabic):\s*(.*)$""")
    private val BULLET = Regex("""^[-•*]\s+""")
    private val SAY_NEXT = Regex("""^say next:\s*""", RegexOption.IGNORE_CASE)

    fun parse(text: String): ParsedSuggestion {
        var first = ""
        val bullets = mutableListOf<String>()
        var sayNext: String? = null
        var language: Pair<String, String>? = null
        // A relay's key-word marks never reach this card (card v2 tints them; here they are only taken off).
        val plain = text.replace("⟦", "").replace("⟧", "")
        for (line in plain.lines().map { it.trim() }.filter { it.isNotEmpty() }) {
            val lang = LANGUAGE.matchEntire(line)
            when {
                lang != null -> language = lang.groupValues[1] to lang.groupValues[2]
                SAY_NEXT.containsMatchIn(line) -> sayNext = line.replace(SAY_NEXT, "")
                BULLET.containsMatchIn(line) -> if (bullets.size < 3) bullets += line.replace(BULLET, "")
                first.isEmpty() -> first = line
            }
        }
        return ParsedSuggestion(first, bullets, sayNext, language)
    }

    /** "**key** rest" as parts, the bold ones marked. */
    fun boldParts(text: String): List<Pair<String, Boolean>> {
        val out = mutableListOf<Pair<String, Boolean>>()
        var last = 0
        for (m in Regex("""\*\*([^*]+)\*\*""").findAll(text)) {
            if (m.range.first > last) out += text.substring(last, m.range.first) to false
            out += m.groupValues[1] to true
            last = m.range.last + 1
        }
        if (last < text.length) out += text.substring(last) to false
        return out
    }
}
