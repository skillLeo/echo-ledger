package com.echoledger.mobile.assist

import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CodeBlock
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.FirstWords
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.ModeReason
import com.echoledger.mobile.ui.v2.assist.PlanItem
import com.echoledger.mobile.ui.v2.assist.ScreenAnswer
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.ThinkingInfo
import com.echoledger.mobile.ui.v2.assist.ThinkingLevel
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.buildJsonArray
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.longOrNull
import kotlinx.serialization.json.put

/**
 * The Live Assist relay's messages (docs/API_ASSIST.md 1.9.0-s, "WebSocket (relay)" and "HTTP mode"): what the phone
 * sends, framed with its `seq` on the relay, and what it reads back (the same messages on both transports). Words stay out of logs ([toString] of a message never shows them).
 */
sealed class ClientMessage(val type: String) {
    /** The fields given, each replacing what the relay had (an empty value clears it); see [AssistContext]. */
    class ContextUpdate(val fields: JsonObject) : ClientMessage("context_update")

    class TurnPartial(val turn: Turn) : ClientMessage("turn_partial")

    class TurnFinal(val turn: Turn) : ClientMessage("turn_final")

    class Command(val kind: SendKind, val turnId: String? = null, val suggestionId: String? = null, val language: String? = null) :
        ClientMessage(kind.wire)

    /**
     * The person is speaking or stopped (V23-26, PROTOCOL.md `me_speaking`): no words, only to a relay whose
     * `ready.features` lists it. While on, the relay never swaps the card's text; an `on` holds about 4 s unless said again.
     */
    data class MeSpeaking(val on: Boolean) : ClientMessage("me_speaking")

    class TokenRefresh(val token: String) : ClientMessage("token_refresh")

    data object PracticeNext : ClientMessage("practice_next")

    /**
     * Screen help (V23-28, PROTOCOL.md `screen_help`): the question (none: the other side's latest line) and one picture
     * of the phone's screen, taken on a press ([picture]; none: a question alone). `trigger` is always `tap`: one picture
     * per press, never in the background. [sentSeq] is the `seq` it went with on the relay, so an `error` about it
     * (`in_reply_to`) is told apart from the card's.
     */
    class ScreenHelp(val question: String, val picture: com.echoledger.mobile.assist.ScreenHelp.Encoded?, val deeper: Boolean = false) :
        ClientMessage("screen_help") {
        @Volatile var sentSeq: Int? = null
    }

    /**
     * The person finished answering ("I'm done", or a pause after they spoke): gentle feedback on their answer comes back
     * as `practice_feedback` (pack 2.1). Only to a relay whose `ready.features` lists `prep` and `practice_feedback`.
     */
    data class PracticeAnswered(val questionId: String?) : ClientMessage("practice_answered")

    /** The same question again (`practice_question` with its next `attempt`, no model call). Same relays only. */
    data object PracticeRetry : ClientMessage("practice_retry")

    /** The person answered in Urdu or Roman Urdu: it comes back in simple English (`practice_english`). Same relays only. */
    data class PracticeInEnglish(val questionId: String) : ClientMessage("practice_in_english")

    /** The JSON text with this connection's [seq]. */
    fun frame(seq: Int): String = json(seq)

    /** The JSON text for HTTP mode (contract 1.9.0-q): one POST per message, no `seq`. */
    fun body(): String = json(null)

    private fun json(seq: Int?): String = buildJsonObject {
        put("type", type)
        seq?.let { put("seq", it) }
        when (this@ClientMessage) {
            is ContextUpdate -> fields.forEach { (k, v) -> put(k, v) }

            is TurnPartial -> turn.into(this)

            is TurnFinal -> turn.into(this)

            is Command -> {
                turnId?.let { put("turn_id", it) }
                suggestionId?.let { put("suggestion_id", it) }
                language?.let { put("language", it) }
            }

            is MeSpeaking -> put("on", on)

            is TokenRefresh -> put("token", token)

            PracticeNext, PracticeRetry -> Unit

            is PracticeAnswered -> questionId?.let { put("question_id", it) }

            is PracticeInEnglish -> put("question_id", questionId)

            is ScreenHelp -> {
                if (question.isNotBlank()) put("question", question.take(com.echoledger.mobile.assist.ScreenHelp.MAX_QUESTION))
                put("intent", "auto")
                put("trigger", "tap")
                put("deeper", deeper)
                picture?.let { f ->
                    put(
                        "frame",
                        buildJsonObject {
                            put("media_type", "image/jpeg")
                            put("data", f.data)
                            put("width", f.width)
                            put("height", f.height)
                            put("source", com.echoledger.mobile.assist.ScreenHelp.SOURCE)
                            put("screen_of", "me")
                        }
                    )
                }
            }
        }
    }.toString()

    override fun toString(): String = "ClientMessage($type)"
}

/** One caption turn for the relay: `other` (the person on the call) or `me`; [turnId] shared by its partials and final. */
data class Turn(
    val turnId: String,
    val other: Boolean,
    val text: String,
    val startMs: Long? = null,
    val endMs: Long? = null,
    val silenceMs: Long? = null,
    val language: String? = null
) {
    internal fun into(o: kotlinx.serialization.json.JsonObjectBuilder) {
        o.put("turn_id", turnId)
        o.put("channel", if (other) "other" else "me")
        o.put("text", text)
        language?.let { o.put("language", it) }
        startMs?.let { o.put("start_ms", it) }
        endMs?.let { o.put("end_ms", it) }
        silenceMs?.let { o.put("silence_ms", it) }
    }

    override fun toString(): String = "Turn($turnId, other: $other, <${text.length} chars>)"
}

/** What the relay sends: the card's messages, plus the connection's own. */
sealed interface RelayEvent {
    data class Ready(
        val sessionId: String,
        val mode: LiveMode,
        val allowedModes: List<LiveMode>,
        val resumed: Boolean,
        val practice: Boolean,
        val expiresAt: String?,
        val messagesPerSecond: Int,
        val maxMessageBytes: Int,
        /** The thinking level and its waits (1.9.0-s): the relay takes the answer controls; null from an older one. */
        val thinking: ThinkingInfo? = null,
        /** The rewrites this relay takes (1.9.0-t: `shorter`, `detailed`, `deeper`…); null from a relay before it. */
        val rewrites: List<String>? = null,
        /** It marks key words (`⟦ ⟧`) for an app that asks (`settings.key_words = marked`, 1.9.0-t). */
        val keyWords: Boolean = false,
        /** What it takes beyond protocol 1 (V23-06: `go_deeper`, `me_speaking`…); null from a relay before it. */
        val features: List<String>? = null
    ) : RelayEvent

    data class TokenRefreshed(val expiresAt: String?) : RelayEvent

    data class Error(
        val code: String,
        val message: String,
        val retry: Boolean,
        val fatal: Boolean,
        val suggestionId: String?,
        val inReplyTo: Int?
    ) : RelayEvent

    /** Any message the card shows. */
    data class Card(val message: AssistMessage) : RelayEvent

    /** A practice session's own message (V23-24): the practice screen reads [event]; [card] is what a card shows of it. */
    data class Practice(val event: PracticeEvent, val card: AssistMessage? = null) : RelayEvent
}

/** What the relay says in a practice session (docs/API_ASSIST.md, PROTOCOL.md "practice_question" and after). */
sealed interface PracticeEvent {
    /**
     * The next question ([prepared]: one of the person's prepared questions, which gets no hint; [followUp]: a follow-up
     * on their last answer; [attempt] 2 or more after `practice_retry`). [turnId] is its `other` turn in the transcript.
     */
    data class Question(
        val questionId: String,
        val turnId: String,
        val index: Int,
        val total: Int,
        val text: String,
        val prepared: Boolean = false,
        val followUp: Boolean = false,
        val attempt: Int = 1
    ) : PracticeEvent {
        override fun toString(): String = "Question($questionId, $index of $total, attempt $attempt)"
    }

    /**
     * Gentle feedback on an answer, never a score: [good] and [tip] in the person's language; [betterAnswer] and
     * [englishFix] in English; [words], [wpm] and [fillers] counted by the relay; [preparedAnswer] for a prepared question.
     */
    data class Feedback(
        val questionId: String,
        val attempt: Int,
        val good: String?,
        val tip: String?,
        val betterAnswer: String?,
        val englishFix: String?,
        val words: Int?,
        val wpm: Int?,
        val fillers: Int?,
        val preparedAnswer: String?
    ) : PracticeEvent {
        override fun toString(): String = "Feedback($questionId, attempt $attempt)"
    }

    /** An answer given in Urdu or Roman Urdu, as simple first-person English. */
    data class English(val questionId: String, val text: String) : PracticeEvent {
        override fun toString(): String = "English($questionId)"
    }

    /** Every question was asked. */
    data class Done(val asked: Int) : PracticeEvent
}

/** Reads the relay's messages (an unknown `type` or bad JSON is null: the relay may add messages). */
object RelayDecoder {
    fun decode(text: String, receivedAtMs: Long, meetingType: MeetingType?): RelayEvent? {
        val o = runCatching { com.echoledger.mobile.data.ApiJson.parseToJsonElement(text).jsonObject }.getOrNull() ?: return null
        return when (o.str("type")) {
            "ready" -> RelayEvent.Ready(
                sessionId = o.str("session_id").orEmpty(),
                mode = LiveMode.from(o.str("mode")),
                allowedModes = o.list("allowed_modes").map(LiveMode::from),
                resumed = o.bool("resumed") ?: false,
                practice = o.bool("practice") ?: false,
                expiresAt = o.str("expires_at"),
                messagesPerSecond = o.obj("limits")?.int("messages_per_second")?.takeIf { it > 0 } ?: AssistOutbox.DEFAULT_RATE,
                maxMessageBytes = o.obj("limits")?.int("max_message_bytes")?.takeIf { it > 0 } ?: MAX_MESSAGE_BYTES,
                thinking = o.obj("thinking")?.let(::thinking),
                rewrites = if (o["rewrites"] is kotlinx.serialization.json.JsonArray) o.list("rewrites") else null,
                keyWords = o.bool("key_words") ?: false,
                features = if (o["features"] is kotlinx.serialization.json.JsonArray) o.list("features") else null
            )

            "thinking" -> RelayEvent.Card(AssistMessage.Thinking(thinking(o)))

            "token_refreshed" -> RelayEvent.TokenRefreshed(o.str("expires_at"))

            "error" -> RelayEvent.Error(
                code = o.str("code").orEmpty(),
                message = o.str("message").orEmpty(),
                retry = o.bool("retry") ?: false,
                fatal = o.bool("fatal") ?: false,
                suggestionId = o.str("suggestion_id"),
                inReplyTo = o.int("in_reply_to")
            )

            // A screen answer starts (V23-28): it never takes the card's place.
            "suggestion_start" -> if (o.str("kind") == "screen_help") {
                RelayEvent.Card(AssistMessage.ScreenStart(o.str("suggestion_id").orEmpty()))
            } else {
                RelayEvent.Card(
                    AssistMessage.SuggestionStart(
                        suggestionId = o.str("suggestion_id").orEmpty(),
                        turnId = o.str("turn_id"),
                        kind = kind(o.str("kind")),
                        speculative = o.bool("speculative") ?: false,
                        replaces = o.str("replaces"),
                        mode = LiveMode.from(o.str("mode")),
                        draft = o.bool("draft") ?: false,
                        receivedAtMs = receivedAtMs
                    )
                )
            }

            // Screen help's spoken part as it is written, then the whole answer (V23-28).
            "say_delta" -> RelayEvent.Card(
                AssistMessage.SayDelta(o.str("suggestion_id").orEmpty(), o.str("text").orEmpty(), o.bool("reset") ?: false)
            )

            "screen_answer" -> RelayEvent.Card(AssistMessage.ScreenAnswered(screenAnswer(o)))

            "token" -> RelayEvent.Card(AssistMessage.Token(o.str("suggestion_id").orEmpty(), o.str("text").orEmpty()))

            "suggestion_end" -> RelayEvent.Card(AssistMessage.SuggestionEnd(o.str("suggestion_id").orEmpty(), status(o.str("status"))))

            "skip" -> RelayEvent.Card(AssistMessage.Skip(o.str("suggestion_id"), o.str("turn_id")))

            "mode_changed" -> RelayEvent.Card(
                AssistMessage.ModeChanged(LiveMode.from(o.str("to") ?: o.str("mode")), reason(o.str("reason")))
            )

            "practice_question" -> {
                val question = PracticeEvent.Question(
                    questionId = o.str("question_id").orEmpty(),
                    turnId = o.str("turn_id").orEmpty(),
                    index = o.int("index") ?: 0,
                    total = o.int("total") ?: 0,
                    text = o.str("text").orEmpty(),
                    prepared = o.bool("prepared") ?: false,
                    followUp = o.bool("follow_up") ?: false,
                    attempt = o.int("attempt")?.takeIf { it > 0 } ?: 1
                )
                RelayEvent.Practice(
                    question,
                    AssistMessage.PracticeQuestion(question.questionId, question.turnId, question.index, question.total, question.text)
                )
            }

            "practice_feedback" -> RelayEvent.Practice(
                PracticeEvent.Feedback(
                    questionId = o.str("question_id").orEmpty(),
                    attempt = o.int("attempt")?.takeIf { it > 0 } ?: 1,
                    good = o.str("good")?.trim()?.ifEmpty { null },
                    tip = o.str("tip")?.trim()?.ifEmpty { null },
                    betterAnswer = o.str("better_answer")?.trim()?.ifEmpty { null },
                    englishFix = o.str("english_fix")?.trim()?.ifEmpty { null },
                    words = o.int("words")?.takeIf { it >= 0 },
                    wpm = o.int("wpm")?.takeIf { it >= 0 },
                    fillers = o.int("fillers")?.takeIf { it >= 0 },
                    preparedAnswer = o.str("prepared_answer")?.trim()?.ifEmpty { null }
                )
            )

            "practice_english" -> RelayEvent.Practice(PracticeEvent.English(o.str("question_id").orEmpty(), o.str("text").orEmpty().trim()))

            "practice_done" -> {
                val asked = o.int("asked") ?: 0
                RelayEvent.Practice(PracticeEvent.Done(asked), AssistMessage.PracticeDone(asked))
            }

            // V23-21: codes only; the card holds the words (HintCodes). Without a code there is nothing to say.
            "upgrade_hint" -> o.str("code")?.takeIf { it.isNotEmpty() }?.let {
                RelayEvent.Card(AssistMessage.UpgradeHint(it, o.str("tier"), o.str("feature")))
            }

            "notice" -> o.str("code")?.takeIf { it.isNotEmpty() }?.let { RelayEvent.Card(AssistMessage.Notice(it)) }

            "better_ready" -> RelayEvent.Card(
                AssistMessage.BetterReady(o.str("suggestion_id").orEmpty(), o.str("for_suggestion").orEmpty(), o.str("text").orEmpty())
            )

            "new_question" -> RelayEvent.Card(AssistMessage.NewQuestion(o.str("suggestion_id").orEmpty(), o.str("turn_id")))

            else -> null
        }
    }

    /** A `screen_answer` as the card keeps it: at most six code blocks; an unknown intent reads as `explain`. */
    private fun screenAnswer(o: JsonObject): ScreenAnswer {
        val estimate = o.obj("estimate")?.let { e -> e.int("min_minutes")?.let { min -> e.int("max_minutes")?.let { min to it } } }
        return ScreenAnswer(
            suggestionId = o.str("suggestion_id").orEmpty(),
            intent = o.str("intent")?.takeIf { it in setOf("explain", "change", "write") } ?: "explain",
            say = o.str("say").orEmpty(),
            where = o.str("where")?.takeIf { it.isNotBlank() },
            plan = o.objects("plan").mapNotNull { p ->
                p.str("file")?.takeIf { it.isNotBlank() }?.let { PlanItem(it, p.str("change").orEmpty()) }
            },
            code = o.objects("code").mapNotNull { c ->
                c.str("code")?.takeIf {
                    it.isNotBlank()
                }?.let { CodeBlock(c.str("language").orEmpty(), it, c.str("file_hint"), c.str("note")) }
            }.take(MAX_CODE_BLOCKS),
            openNext = o.str("open_next")?.takeIf { it.isNotBlank() },
            scrollDown = o.bool("scroll_down") ?: false,
            estimate = estimate,
            truncated = o.bool("truncated") ?: false,
            looksLeft = o.int("looks_left")
        )
    }

    private fun JsonObject.objects(key: String): List<JsonObject> =
        runCatching { this[key]?.jsonArray?.mapNotNull { it as? JsonObject } }.getOrNull().orEmpty()

    /** A screen answer's code blocks: one per file, at most this many. */
    const val MAX_CODE_BLOCKS = 6

    private fun kind(wire: String?): SuggestionKind = when (wire) {
        "help_now" -> SuggestionKind.HelpNow
        "regenerate" -> SuggestionKind.Regenerate
        "shorter" -> SuggestionKind.Shorter
        "formal" -> SuggestionKind.Formal
        "detailed" -> SuggestionKind.Detailed
        "humanize" -> SuggestionKind.Humanize
        "translate" -> SuggestionKind.Translate
        "upgrade" -> SuggestionKind.Upgrade
        else -> SuggestionKind.Answer
    }

    /** `ready.thinking` or a `thinking` message: the level, the model and each level's time to the first words. */
    private fun thinking(o: JsonObject): ThinkingInfo {
        val waits = o.obj("first_words_ms")
        return ThinkingInfo(
            level = ThinkingLevel.from(o.str("level")),
            model = o.str("model").orEmpty(),
            firstWordsMs = FirstWords(
                less = waits?.long("less") ?: 0,
                medium = waits?.long("medium") ?: 0,
                more = waits?.long("more") ?: 0,
                measured = waits?.bool("measured") ?: false
            )
        )
    }

    private fun status(wire: String?): EndStatus = when (wire) {
        "cancelled" -> EndStatus.Cancelled
        "superseded" -> EndStatus.Superseded
        else -> EndStatus.Done
    }

    private fun reason(wire: String?): ModeReason = when (wire) {
        "budget" -> ModeReason.Budget
        "budget_restored" -> ModeReason.BudgetRestored
        "plan" -> ModeReason.Plan
        "assist_time" -> ModeReason.AssistTime
        else -> ModeReason.Requested
    }

    private fun JsonObject.str(key: String): String? = (this[key] as? JsonPrimitive)?.takeUnless { it is JsonNull }?.contentOrNull
    private fun JsonObject.bool(key: String): Boolean? = (this[key] as? JsonPrimitive)?.booleanOrNull
    private fun JsonObject.int(key: String): Int? = (this[key] as? JsonPrimitive)?.intOrNull
    private fun JsonObject.long(key: String): Long? = (this[key] as? JsonPrimitive)?.longOrNull?.coerceAtLeast(0)
    private fun JsonObject.obj(key: String): JsonObject? = this[key] as? JsonObject
    private fun JsonObject.list(key: String): List<String> =
        runCatching { this[key]?.jsonArray?.mapNotNull { (it as? JsonPrimitive)?.contentOrNull } }.getOrNull().orEmpty()

    /** The relay's message limit when its `ready` names none (2 MiB). */
    const val MAX_MESSAGE_BYTES = 2 * 1024 * 1024
}

/**
 * The answer style and thinking level last chosen on the card, kept in the phone's settings for the next call (values
 * this app doesn't know are dropped).
 */
data class AssistChoice(val hintLevel: HintLevel? = null, val thinking: ThinkingLevel? = null) {
    companion object {
        fun of(hintLevel: String?, thinking: String?) = AssistChoice(HintLevel.from(hintLevel), ThinkingLevel.from(thinking))
    }
}

/**
 * The phone's side of `context_update.settings` (docs/API_ASSIST.md 1.9.0-s), as the person chose it: the style, the
 * thinking level and whether automatic suggestions are paused. The phone never picks a mode on the card; a prep's own
 * [mode] and [languageHelp] (V23-24), the answer language chosen under Get ready's boxes, and practice's level and
 * language go with every send, because `settings` replaces what the relay had.
 */
data class AssistSettings(
    val hintLevel: HintLevel,
    val thinking: ThinkingLevel,
    val paused: Boolean,
    /** Ask for key words marked `⟦ ⟧` (card v2 tints them): only to a relay whose `ready.key_words` says it marks them. */
    val keyWords: Boolean = false,
    /** `fast` | `balanced` | `deep` | `max`: the prep's or the tier's; null leaves the relay's default. */
    val mode: String? = null,
    /** `off` | `urdu` | `roman_urdu` | `arabic`: the prep's. */
    val languageHelp: String? = null,
    /** `english` | `roman_urdu` | `urdu` | `arabic` (1.9.0-t): only to a relay that takes the answer controls. */
    val answerLanguage: String? = null,
    /** Practice's `gentle` | `real` | `tough` (1.9.0-t): only to a relay that takes the answer controls. */
    val practiceLevel: String? = null,
    /** `en` | `ur`: the language of practice feedback's own words (1.9.0-t), with the same relays. */
    val uiLanguage: String? = null,
    /**
     * The card shows the relay's `upgrade_hint` as its one line (card v2): said in every settings frame as
     * `app_features: ["upgrade_hint"]` (1.10.1), so a Go deeper the plan doesn't give starts nothing, and a relay that
     * restarted hears it again with the whole context. An older relay ignores it.
     */
    val upgradeHint: Boolean = false
) {
    /**
     * The message for a relay: to one without the answer controls ([controls] false: its `ready` had no `thinking`),
     * `natural` goes as `full` and the thinking level not at all (an older relay refuses the whole frame).
     */
    fun forRelay(controls: Boolean): ClientMessage.ContextUpdate = ClientMessage.ContextUpdate(
        buildJsonObject {
            put(
                "settings",
                buildJsonObject {
                    put("hint_level", hintLevel.forRelay(controls).wire)
                    mode?.let { put("mode", it) }
                    languageHelp?.let { put("language_help", it) }
                    put("assist", if (paused) "paused" else "on")
                    if (controls) put("thinking", thinking.wire)
                    if (keyWords) put("key_words", "marked")
                    if (upgradeHint) put("app_features", buildJsonArray { add(JsonPrimitive(UPGRADE_HINT)) })
                    if (controls) {
                        answerLanguage?.let { put("answer_language", it) }
                        practiceLevel?.let { put("practice_level", it) }
                        uiLanguage?.let { put("ui_language", it) }
                    }
                }
            )
        }
    )

    companion object {
        /** The app feature that says the card shows `upgrade_hint` itself (`settings.app_features`, 1.10.1). */
        const val UPGRADE_HINT = "upgrade_hint"

        /**
         * A session's first settings: the prep's own style, else (Start now, or a prep without one) the one last chosen
         * on the card, else Natural (D3, V23-10). A thinking level kept from the card before is ignored: live answers
         * never think (1.9.0-t), so every session starts at less.
         */
        fun first(prepHintLevel: String?, remembered: AssistChoice, paused: Boolean) = AssistSettings(
            hintLevel = HintLevel.from(prepHintLevel) ?: remembered.hintLevel ?: HintLevel.Natural,
            thinking = ThinkingLevel.Less,
            paused = paused
        )
    }
}

/** The meeting's type for the relay (a one-click start has no prep, so the brief carries only this). */
fun meetingTypeUpdate(type: MeetingType): JsonObject = buildJsonObject {
    put("brief", buildJsonObject { put("meeting_type", type.wire) })
}
