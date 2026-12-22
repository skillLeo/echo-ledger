package com.echoledger.mobile.ui.v2.assistant

import com.echoledger.mobile.assist.PracticeEvent
import com.echoledger.mobile.assist.PracticeMic

/** Where a practice is (V23-24, as the desktop's V23-08 and V23-23). */
enum class PracticePhase {
    /** The session is starting, or the first question is on its way. */
    Starting,

    /** A client or boss meeting rehearses its opening first. */
    Opening,

    /** A question is asked: the phone reads it, then listens. */
    Question,

    /** Gentle feedback on the answer just given. */
    Feedback,

    /** Every question was asked (or the person ended it). */
    Done
}

/** Why a practice ended early. */
enum class PracticeEnd { Person, Recording, Lost }

/** The pace of an answer, by words a minute (never a score). */
enum class Pace { Calm, Fast, Slow }

/**
 * A practice screen's state (pure; [Practice] moves it). The prepared answer and a question's hint stay hidden until the
 * person's own answer after the question ([holds]); trouble hearing them lets them go.
 */
data class PracticeUi(
    val phase: PracticePhase = PracticePhase.Starting,
    val question: PracticeEvent.Question? = null,
    /** The phone is reading the question aloud (the microphone is held meanwhile). */
    val reading: Boolean = false,
    /** The person's own final words after the question (a turn already under way then doesn't count). */
    val spoke: Boolean = false,
    /** What was heard of the answer so far. */
    val heard: String = "",
    val partial: String = "",
    /** "I'm done" was sent: feedback is on its way. */
    val waitingFeedback: Boolean = false,
    val feedback: PracticeEvent.Feedback? = null,
    /** "Say it in Urdu first": the answer back in simple English. */
    val urduFirst: Boolean = false,
    val english: String? = null,
    /** 0 none; 1 key words; 2 the first sentence; 3 the whole answer (only once the person answered). */
    val hintStep: Int = 0,
    /** The suggestion written for a question the model wrote (its hint), streamed. */
    val suggestionId: String? = null,
    val suggestion: String = "",
    /** The prepared answer of a prepared question, from Get ready (shown only after the answer, or as the hint asked). */
    val prepared: String? = null,
    /** Practice can't hear the person (the hold is released then). */
    val trouble: PracticeMic.Trouble? = null,
    /** The microphone opens again in another language ("Say it in Urdu first"): nothing is heard meanwhile. */
    val starting: Boolean = false,
    /** The phone reads the questions aloud (false: it has no voice, so a screen reader says them). */
    val readAloud: Boolean = true,
    /** The relay's refusal of the last step (`no_answer`, `budget_exhausted`…); null when none. */
    val problem: String? = null,
    /** `practice_next` was sent: Next question waits for its question (an error gives it back). */
    val nextAsked: Boolean = false,
    /** It was answered and the relay takes feedback: the next step is the feedback, not the question. */
    val asked: Int = 0,
    val total: Int = 0,
    /** The words a minute of the answers so far (the pace follows the person's own after three). */
    val wpms: List<Int> = emptyList(),
    val wentWell: List<String> = emptyList(),
    /** Questions to practise again: the ones that got a tip, the latest first. */
    val again: List<String> = emptyList(),
    /** Over 3 s of quiet before answering: "It's fine to pause." */
    val pauseTip: Boolean = false,
    val listeningSinceMs: Long? = null,
    val lastSpeechMs: Long? = null,
    val ended: PracticeEnd? = null
) {
    override fun toString(): String = "PracticeUi($phase, question ${question?.questionId}, spoke $spoke, hint $hintStep)"

    /** The answer's help stays hidden until the person answered out loud; trouble hearing them lets it go. */
    val holds: Boolean get() = question != null && !spoke && trouble == null && feedback == null

    /** What the hint is made from: the prepared answer, else the suggestion written for the question. */
    val hintSource: String get() = prepared?.takeIf { it.isNotBlank() } ?: Practice.plain(suggestion)

    /** The next hint step can be shown now. */
    val canHintMore: Boolean get() = hintSource.isNotBlank() && hintStep < (if (holds) 2 else 3)
}

/** The practice's rules (pure). */
object Practice {
    /** The person stopped talking this long after speaking: their answer is done (as "I'm done"). */
    const val ANSWERED_AFTER_MS = 4_000L

    /** This long quiet after the question before any answer: "It's fine to pause." */
    const val PAUSE_TIP_AFTER_MS = 3_000L

    /** A new question: everything of the last one goes. */
    fun question(ui: PracticeUi, q: PracticeEvent.Question, prepared: String?): PracticeUi = ui.copy(
        phase = PracticePhase.Question,
        question = q,
        reading = true,
        spoke = false,
        heard = "",
        partial = "",
        waitingFeedback = false,
        feedback = null,
        urduFirst = false,
        english = null,
        hintStep = 0,
        suggestionId = null,
        suggestion = "",
        prepared = if (q.prepared) prepared else null,
        problem = null,
        nextAsked = false,
        asked = maxOf(ui.asked, q.index),
        total = q.total,
        pauseTip = false,
        listeningSinceMs = null,
        lastSpeechMs = null
    )

    /** The phone started or stopped reading the question; listening starts when it stops. */
    fun reading(ui: PracticeUi, on: Boolean, nowMs: Long): PracticeUi =
        ui.copy(reading = on, listeningSinceMs = if (on) null else ui.listeningSinceMs ?: nowMs)

    /** Words under way. */
    fun partial(ui: PracticeUi, text: String, nowMs: Long): PracticeUi {
        if (ui.question == null || ui.reading || text.isBlank()) return ui
        return ui.copy(partial = text.trim(), lastSpeechMs = nowMs, pauseTip = false)
    }

    /**
     * Final words. [begunBeforeQuestion]: the turn was already under way when the question came (it isn't the answer).
     * Before any question (the opening), nothing changes.
     */
    fun final(ui: PracticeUi, text: String, nowMs: Long, begunBeforeQuestion: Boolean): PracticeUi {
        if (ui.question == null || text.isBlank()) return ui
        if (begunBeforeQuestion) return ui.copy(partial = "")
        val heard = listOf(ui.heard, text.trim()).filter { it.isNotEmpty() }.joinToString(" ")
        return ui.copy(spoke = true, heard = heard, partial = "", lastSpeechMs = nowMs, pauseTip = false, problem = null)
    }

    /** What the clock decides: the answer done after a pause, or the pause tip. */
    sealed interface Tick {
        data object Nothing : Tick

        data object Answered : Tick

        data class Shown(val ui: PracticeUi) : Tick
    }

    fun tick(ui: PracticeUi, nowMs: Long): Tick {
        if (ui.phase != PracticePhase.Question || ui.reading || ui.waitingFeedback) return Tick.Nothing
        val last = ui.lastSpeechMs
        if (ui.spoke && last != null && ui.partial.isEmpty() && nowMs - last >= ANSWERED_AFTER_MS) return Tick.Answered
        val since = ui.listeningSinceMs ?: return Tick.Nothing
        if (!ui.spoke && last == null && !ui.pauseTip && nowMs - since >= PAUSE_TIP_AFTER_MS) return Tick.Shown(ui.copy(pauseTip = true))
        return Tick.Nothing
    }

    /** "I'm done" (or the pause after speaking) was sent; [feedback]: the relay answers it with feedback. */
    fun answered(ui: PracticeUi, feedback: Boolean): PracticeUi = ui.copy(waitingFeedback = feedback, pauseTip = false)

    fun feedback(ui: PracticeUi, f: PracticeEvent.Feedback): PracticeUi {
        if (ui.question?.questionId != f.questionId && ui.question != null && f.questionId.isNotEmpty()) return ui
        val asked = ui.question?.text
        return ui.copy(
            phase = PracticePhase.Feedback,
            feedback = f,
            waitingFeedback = false,
            prepared = f.preparedAnswer ?: ui.prepared,
            wpms = f.wpm?.takeIf { it > 0 }?.let { ui.wpms + it } ?: ui.wpms,
            wentWell = f.good?.let { (ui.wentWell + it).distinct() } ?: ui.wentWell,
            again = if (f.tip != null && asked != null) (listOf(asked) + ui.again).distinct() else ui.again,
            problem = null
        )
    }

    /** "Say it in Urdu first": the person answers in Urdu or Roman Urdu, then sees it in English. */
    fun urduFirst(ui: PracticeUi): PracticeUi = ui.copy(urduFirst = true, english = null)

    /** The microphone opens again in another language ([on]), or is open: "Starting…" meanwhile. */
    fun starting(ui: PracticeUi, on: Boolean): PracticeUi = ui.copy(starting = on)

    /** The answer back in simple English: the person tries it again in English (a fresh answer). */
    fun english(ui: PracticeUi, e: PracticeEvent.English): PracticeUi {
        if (ui.question?.questionId != e.questionId) return ui
        return ui.copy(
            english = e.text,
            spoke = false,
            heard = "",
            partial = "",
            waitingFeedback = false,
            lastSpeechMs = null,
            urduFirst = false
        )
    }

    /** A suggestion began: the question's own (by its turn) is the hint of a question the model wrote. */
    fun suggestionStart(ui: PracticeUi, suggestionId: String, turnId: String?): PracticeUi {
        val q = ui.question ?: return ui
        if (turnId == null || turnId != q.turnId) return ui
        return ui.copy(suggestionId = suggestionId, suggestion = "")
    }

    fun token(ui: PracticeUi, suggestionId: String, text: String): PracticeUi =
        if (suggestionId == ui.suggestionId) ui.copy(suggestion = ui.suggestion + text) else ui

    fun hintMore(ui: PracticeUi): PracticeUi = if (ui.canHintMore) ui.copy(hintStep = ui.hintStep + 1) else ui

    /** `practice_next` sent. */
    fun asking(ui: PracticeUi): PracticeUi = ui.copy(nextAsked = true, problem = null, pauseTip = false)

    /** The relay refused the last step: Next question works again; [code] is said. */
    fun refused(ui: PracticeUi, code: String): PracticeUi = ui.copy(nextAsked = false, waitingFeedback = false, problem = code)

    fun trouble(ui: PracticeUi, trouble: PracticeMic.Trouble): PracticeUi =
        ui.copy(trouble = trouble, waitingFeedback = false, starting = false)

    fun done(ui: PracticeUi, asked: Int): PracticeUi =
        ui.copy(phase = PracticePhase.Done, asked = maxOf(ui.asked, asked), nextAsked = false, reading = false, waitingFeedback = false)

    fun ended(ui: PracticeUi, why: PracticeEnd): PracticeUi =
        if (ui.phase == PracticePhase.Done) ui.copy(ended = ui.ended ?: why) else done(ui, ui.asked).copy(ended = why)

    /**
     * The pace of [wpm] (never a score): calm at about 100 to 160 words a minute, "a bit fast" above 170 and "a bit slow"
     * below 90; after three answers it follows the person's own average, so their natural pace is never flagged.
     */
    fun pace(wpm: Int?, before: List<Int>): Pace? {
        if (wpm == null || wpm <= 0) return null
        val own = before.takeIf { it.size >= 3 }?.average()?.toInt()
        val fast = if (own == null) FAST else maxOf(FAST, own + OWN_MARGIN)
        val slow = if (own == null) SLOW else minOf(SLOW, own - OWN_MARGIN)
        return when {
            wpm > fast -> Pace.Fast
            wpm < slow -> Pace.Slow
            else -> Pace.Calm
        }
    }

    private const val FAST = 170
    private const val SLOW = 90
    private const val OWN_MARGIN = 20

    /** Filler words are mentioned only above about 4 in 100 words. */
    fun manyFillers(fillers: Int?, words: Int?): Boolean {
        if (fillers == null || words == null || words <= 0) return false
        return fillers * 100 > words * 4
    }

    /** The hint's first step: the marked key words, else up to four of the answer's longest words. */
    fun keyWords(answer: String): List<String> {
        val marked = Regex("⟦([^⟧]+)⟧").findAll(answer).map { it.groupValues[1].trim() }.filter { it.isNotEmpty() }.distinct().toList()
        if (marked.isNotEmpty()) return marked.take(4)
        return Regex("[\\p{L}\\p{N}'-]+").findAll(answer).map { it.value }
            .filter { it.length >= 5 && it.lowercase() !in COMMON }
            .distinctBy { it.lowercase() }
            .sortedByDescending { it.length }
            .take(4)
            .toList()
    }

    /** The hint's second step: the answer's first sentence. */
    fun firstSentence(answer: String): String {
        val text = plain(answer).trim()
        val end = Regex("[.!?۔](\\s|$)").find(text)?.range?.first ?: return text
        return text.substring(0, end + 1)
    }

    /** A suggestion's text without its key-word marks. */
    fun plain(text: String): String = text.replace("⟦", "").replace("⟧", "")

    private val COMMON =
        setOf("about", "which", "their", "there", "these", "those", "would", "could", "should", "where", "while", "because")
}
