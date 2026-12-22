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
    /** The suggestion written for the question (its hint, with the line that explains it), streamed. */
    val suggestionId: String? = null,
    val suggestion: String = "",
    /** The suggestion came whole (or failed): nothing more of it will come. */
    val suggestionDone: Boolean = false,
    /** A hint was asked for (`help_now`): none came with the question. */
    val hintAsked: Boolean = false,
    /** Explain in Urdu was pressed for this question. */
    val explain: Boolean = false,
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
    /** Every question asked, in order, with its feedback (the end's "Practice these again" is chosen from them). */
    val log: List<PracticeRecord> = emptyList(),
    /** Over 3 s of quiet before answering: "It's fine to pause." */
    val pauseTip: Boolean = false,
    val listeningSinceMs: Long? = null,
    val lastSpeechMs: Long? = null,
    val ended: PracticeEnd? = null
) {
    override fun toString(): String = "PracticeUi($phase, question ${question?.questionId}, spoke $spoke, hint $hintStep)"

    /** The answer's help stays hidden until the person answered out loud; trouble hearing them lets it go. */
    val holds: Boolean get() = question != null && !spoke && trouble == null && feedback == null

    /** What the hint is made from: the prepared answer, else the suggestion written for the question (its own lines). */
    val hintSource: String get() = prepared?.takeIf { it.isNotBlank() } ?: Practice.hintText(suggestion)

    /** The next hint step can be shown now (a hint is asked for when none came; one that came empty has no more). */
    val canHintMore: Boolean get() = question != null && hintStep < (if (holds) 2 else 3) &&
        (hintSource.isNotBlank() || !(hintAsked && suggestionDone))

    /** A hint step is shown but its words are still on their way. */
    val findingHint: Boolean get() = hintStep > 0 && hintSource.isBlank() && !suggestionDone

    /** Explain in Urdu's line, from the hint (null until it came). */
    val explanation: Practice.Explanation? get() = Practice.explanation(suggestion)

    /** Questions to practise again (as the desktop's end): the two with the most to work on, all of them when two or fewer. */
    val again: List<PracticeRecord> get() = Practice.again(log)
}

/** One question asked in a practice, and its feedback once it came. */
data class PracticeRecord(val questionId: String, val text: String, val prepared: Boolean, val feedback: PracticeEvent.Feedback? = null) {
    override fun toString(): String = "PracticeRecord($questionId, feedback ${feedback != null})"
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
        suggestionDone = false,
        hintAsked = false,
        explain = false,
        prepared = if (q.prepared) prepared else null,
        log = if (ui.log.any { it.questionId == q.questionId }) ui.log else ui.log + PracticeRecord(q.questionId, q.text, q.prepared),
        problem = null,
        nextAsked = false,
        asked = maxOf(ui.asked, q.index),
        total = q.total,
        pauseTip = false,
        listeningSinceMs = null,
        lastSpeechMs = null
    )

    /**
     * A question that counts toward a practice of chosen questions (as the desktop's): a prepared one asked the first
     * time; never a follow-up, a question the relay wrote, or a Try again.
     */
    fun countsAsChosen(q: PracticeEvent.Question): Boolean = q.prepared && !q.followUp && q.attempt <= 1

    /**
     * "Question n of m" in a practice of [limit] chosen questions, [count] of them asked (a follow-up keeps its
     * question's number); without a limit, the relay's own numbers.
     */
    fun numbers(limit: Int?, count: Int, q: PracticeEvent.Question): PracticeEvent.Question =
        if (limit == null) q else q.copy(index = count.coerceIn(1, maxOf(limit, 1)), total = limit)

    /** A practice of chosen questions asked them all: its next question is its end, said here. */
    fun finishedHere(limit: Int?, count: Int): Boolean = limit != null && count >= limit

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
        return ui.copy(
            phase = PracticePhase.Feedback,
            feedback = f,
            waitingFeedback = false,
            prepared = f.preparedAnswer ?: ui.prepared,
            wpms = f.wpm?.takeIf { it > 0 }?.let { ui.wpms + it } ?: ui.wpms,
            wentWell = f.good?.let { (ui.wentWell + it).distinct() } ?: ui.wentWell,
            log = ui.log.map { if (it.questionId == (ui.question?.questionId ?: f.questionId)) it.copy(feedback = f) else it },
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

    /** A suggestion began: the question's own (by its turn), or the one asked for (Show a hint, Explain in Urdu). */
    fun suggestionStart(ui: PracticeUi, suggestionId: String, turnId: String?): PracticeUi {
        val q = ui.question ?: return ui
        if (turnId != q.turnId && !ui.hintAsked) return ui
        return ui.copy(suggestionId = suggestionId, suggestion = "", suggestionDone = false)
    }

    fun token(ui: PracticeUi, suggestionId: String, text: String): PracticeUi =
        if (suggestionId == ui.suggestionId) ui.copy(suggestion = ui.suggestion + text) else ui

    /** The suggestion ended (whole, or failed). */
    fun suggestionEnd(ui: PracticeUi, suggestionId: String): PracticeUi =
        if (suggestionId == ui.suggestionId) ui.copy(suggestionDone = true) else ui

    /** A hint must be asked for (`help_now`): the question came with none and none was asked yet. */
    fun needsHint(ui: PracticeUi): Boolean = ui.question != null && ui.suggestionId == null && !ui.hintAsked

    fun hintAsked(ui: PracticeUi): PracticeUi = ui.copy(hintAsked = true)

    fun hintMore(ui: PracticeUi): PracticeUi = if (ui.canHintMore) ui.copy(hintStep = ui.hintStep + 1) else ui

    /** Explain in Urdu: the hint's line that explains the question shows (asked for first when none came). */
    fun explain(ui: PracticeUi): PracticeUi = if (ui.question != null) ui.copy(explain = true) else ui

    /** `practice_next` sent. */
    fun asking(ui: PracticeUi): PracticeUi = ui.copy(nextAsked = true, problem = null, pauseTip = false)

    /** The relay refused the last step: Next question works again; [code] is said. A hint asked for won't come then. */
    fun refused(ui: PracticeUi, code: String): PracticeUi = ui.copy(
        nextAsked = false,
        waitingFeedback = false,
        problem = code,
        suggestionDone = ui.suggestionDone || (ui.hintAsked && ui.suggestionId == null)
    )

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

    /** The hint's first step (as the desktop's): the words it marked ⟦like this⟧ or **like this**, else its longest plain words, at most five, in the order they come. */
    fun keyWords(text: String): List<String> {
        val marked = Regex("⟦([^⟧]+)⟧|\\*\\*([^*]+)\\*\\*").findAll(text)
            .map { (it.groups[1] ?: it.groups[2])?.value?.trim().orEmpty() }
            .filter { it.isNotEmpty() }
            .toList()
        if (marked.isNotEmpty()) return marked.distinctBy { it.lowercase() }.take(KEY_WORDS)
        val words = plainHint(text).split(" ").map { it.replace(EDGES, "") }
        val content = words.filter { it.length >= 5 && it.lowercase() !in STOP }.distinctBy { it.lowercase() }
        val chosen = content.sortedByDescending { it.length }.take(KEY_WORDS).map { it.lowercase() }.toSet()
        return content.filter { it.lowercase() in chosen }
    }

    /**
     * The hint's second step (as the desktop's): its first line's first sentence (an outline's first point), at most
     * [FIRST_WORDS] words, and never the whole hint (a hint of one sentence gives its first half); "…" where it was cut.
     */
    fun firstSentence(text: String): String {
        val all = plainHint(text).split(" ").filter { it.isNotEmpty() }
        val line = plainHint(text.lines().map { it.trim() }.firstOrNull { it.isNotEmpty() }.orEmpty())
        val end = Regex("[.!?۔؟](\\s|$)").find(line)?.range?.first
        val words = (if (end == null) line else line.substring(0, end + 1)).split(" ").filter { it.isNotEmpty() }
        val most = if (words.size >= all.size) maxOf(1, all.size / 2) else FIRST_WORDS
        return if (words.size > most) words.take(most).joinToString(" ") + "…" else words.joinToString(" ")
    }

    /** A hint's plain words: its key-word marks and Markdown taken off, its lines joined. */
    fun plainHint(text: String): String =
        text.replace(Regex("[⟦⟧*_#>`]"), "").replace(Regex("(?m)^\\s*[-•]\\s*"), "").replace(Regex("\\s+"), " ").trim()

    /** A suggestion's text without its key-word marks (⟦these⟧ and **these**). */
    fun plain(text: String): String = text.replace("⟦", "").replace("⟧", "").replace("**", "")

    /** A hint's own lines: without the line that explains the question (Explain in Urdu shows it) or "Say next". */
    fun hintText(text: String): String = text.lines().map { it.trim() }
        .filter { it.isNotEmpty() && !LANGUAGE_LINE.containsMatchIn(it) && !it.startsWith("say next:", ignoreCase = true) }
        .joinToString("\n")

    /** The line of a hint that explains the question, in Urdu, Roman Urdu or Arabic. */
    data class Explanation(val language: String, val text: String)

    /** The hint's line that explains the question (its marks taken off); null when it has none. */
    fun explanation(text: String): Explanation? = text.lines().map { it.trim() }
        .mapNotNull { LANGUAGE_LINE.find(it) }
        .lastOrNull()
        ?.let { Explanation(it.groupValues[1], it.groupValues[2].replace(Regex("[⟦⟧*]"), "").trim()) }
        ?.takeIf { it.text.isNotEmpty() }

    /**
     * The end's questions to practise again (as the desktop's): with more than two asked, the two whose answers had the
     * most to work on (no answer at all, an English fix, filler words above the line, a pace off its band, a short
     * answer), the later first on a tie, in the order asked; with two or fewer, all of them.
     */
    fun again(log: List<PracticeRecord>): List<PracticeRecord> {
        if (log.size <= 2) return log
        val earlier = mutableListOf<Int>()
        val work = log.mapIndexed { i, r ->
            val f = r.feedback
            var score = 0
            if (f == null) {
                score += 3
            } else {
                if (!f.englishFix.isNullOrBlank()) score++
                if (manyFillers(f.fillers, f.words)) score++
                pace(f.wpm, earlier)?.let { if (it != Pace.Calm) score++ }
                if ((f.words ?: 0) < SHORT_WORDS) score++
                f.wpm?.takeIf { it > 0 }?.let { earlier += it }
            }
            Triple(r, i, score)
        }
        return work.sortedWith(compareByDescending<Triple<PracticeRecord, Int, Int>> { it.third }.thenByDescending { it.second })
            .take(2)
            .sortedBy { it.second }
            .map { it.first }
    }

    /** At most this many key words. */
    private const val KEY_WORDS = 5

    /** The hint ladder's second step is at most this many words. */
    const val FIRST_WORDS = 12

    /** An answer under this many words has more to say. */
    private const val SHORT_WORDS = 25

    private val EDGES = Regex("^[^\\p{L}\\p{N}]+|[^\\p{L}\\p{N}]+$")
    private val LANGUAGE_LINE = Regex("^(Urdu|Roman Urdu|Arabic):\\s*(.*)$")

    private val STOP = (
        "about after again also because been before being between both could does doing during each from have having " +
            "here into just like more most much only other over same should some such than that their them then there these they this " +
            "those through under until very want were what when where which while with would your yours myself really thing things"
        ).split(" ").toSet()
}
