package com.echoledger.mobile.ui.v2.assist

import com.echoledger.mobile.assist.ScreenHelp

/**
 * One screen help request from the card (V23-28), as [AssistAdapter.screenHelp] sends it: the question (empty: the
 * other side's latest line, or "explain what's on the screen"), the picture (none: a question alone), and for a chip
 * the answer it asks again about. Its words never show in a log.
 */
class ScreenRequest(
    val question: String,
    val frame: ScreenHelp.Encoded? = null,
    /** Go deeper: the same request on the plan's Go deeper model (one Go deeper). */
    val deeper: Boolean = false,
    /** A chip on this answer: its answer takes that one's place, with its code. */
    val rewriteOf: String? = null,
    val again: ScreenHelp.Again? = null
) {
    override fun toString(): String = "ScreenRequest(<${question.length} chars>, frame: ${frame != null}, deeper: $deeper, again: $again)"
}

/** One block of the Code view, with Copy: its file (`file_hint`) and a short note when the relay gives them. */
data class CodeBlock(val language: String, val code: String, val fileHint: String?, val note: String?) {
    /** The block's place as the card says it: its file, else its language. */
    val title: String get() = fileHint?.takeIf { it.isNotBlank() } ?: language.ifBlank { "text" }

    override fun toString(): String = "CodeBlock($language, <${code.length} chars>)"
}

/** A file of a change's plan: `new`, `+N lines` or `edit`. */
data class PlanItem(val file: String, val change: String)

/**
 * The relay's `screen_answer` (PROTOCOL.md), as the card keeps it; [partial] while only its Say's first words came
 * (`say_delta`). [at] and [source] are the phone's own: when it came and what it looked at (null: a question alone).
 */
data class ScreenAnswer(
    val suggestionId: String,
    val intent: String = "explain",
    val say: String = "",
    val where: String? = null,
    val plan: List<PlanItem> = emptyList(),
    val code: List<CodeBlock> = emptyList(),
    val openNext: String? = null,
    val scrollDown: Boolean = false,
    val estimate: Pair<Int, Int>? = null,
    val truncated: Boolean = false,
    val looksLeft: Int? = null,
    val partial: Boolean = false,
    /** A chip's answer: what it asked of the answer it took the place of. */
    val rewrite: ScreenHelp.Again? = null,
    val atMs: Long? = null,
    val looked: Boolean = false
) {
    /** Laid out as steps for the person: where it goes, or a plan of files. */
    val laidOut: Boolean get() = !where.isNullOrBlank() || plan.isNotEmpty()

    /** It has a Code view. */
    val hasCode: Boolean get() = code.isNotEmpty() || plan.isNotEmpty()

    override fun toString(): String = "ScreenAnswer($suggestionId, $intent, <${say.length} chars>, ${code.size} blocks)"
}

/** What the phone asked of screen help (the core's own message when it sends one), for the answer that comes. */
data class ScreenAsk(
    /** A picture went with it. */
    val looked: Boolean,
    val atMs: Long,
    /** A chip about this answer: its answer takes that one's place, with its code. */
    val rewriteOf: String? = null,
    val rewrite: ScreenHelp.Again? = null,
    /** A chip or Go deeper: asked again about the last request, so the answer on the card stays until the new one comes. */
    val again: Boolean = false
)

/**
 * This call's screen help on the card: its answers (newest last, ten at most), the request being answered, and the last
 * error about a request. Built only by [ScreenAnswers.reduce].
 */
data class ScreenState(
    val answers: List<ScreenAnswer> = emptyList(),
    /** A request was sent and its answer hasn't come (one at a time). */
    val asked: ScreenAsk? = null,
    /** The suggestion answering [asked] (its `suggestion_start`), and the chip it answers. */
    val answering: String? = null,
    val rewrites: Map<String, ScreenAsk> = emptyMap(),
    /** All screen suggestions of this session, to tell their ends and errors from the card's. */
    val ids: Set<String> = emptySet(),
    val error: ScreenError? = null
) {
    val latest: ScreenAnswer? get() = answers.lastOrNull()

    /** The answers given whole, for the list after the call. */
    val finished: List<ScreenAnswer> get() = answers.filter { !it.partial }

    /** A request is out: the next press says it's still looking. */
    val waiting: Boolean get() = asked != null
}

/** An error about a screen request: its code (the card holds the words, [HintCodes.screenCode]) and the relay's text. */
data class ScreenError(val code: String, val message: String)

/** Screen help's answers as a pure reducer, as the desktop's `answersReducer` (screenHelp.ts). */
object ScreenAnswers {
    const val KEPT = 10

    private fun ScreenState.keep(list: List<ScreenAnswer>) = copy(answers = list.takeLast(KEPT))

    fun reduce(state: ScreenState, m: AssistMessage): ScreenState = when (m) {
        is AssistMessage.ScreenAsked -> state.copy(asked = m.ask, answering = null, error = null)

        is AssistMessage.ScreenStart -> {
            val ask = state.asked
            state.copy(
                answering = m.suggestionId,
                ids = state.ids + m.suggestionId,
                rewrites = if (ask?.rewriteOf != null) state.rewrites + (m.suggestionId to ask) else state.rewrites
            )
        }

        is AssistMessage.SayDelta -> sayDelta(state, m)

        is AssistMessage.ScreenAnswered -> answered(state, m.answer)

        is AssistMessage.ScreenFailed -> state.copy(
            answers = state.answers.filterNot { it.partial && it.suggestionId == m.suggestionId },
            asked = null,
            answering = null,
            error = ScreenError(m.code, m.message)
        )

        is AssistMessage.SuggestionEnd -> if (m.suggestionId !in state.ids) {
            state
        } else {
            // Ended without its answer (cancelled, or a newer look took its place): its first words go.
            val gone = m.status != EndStatus.Done
            state.copy(
                answers = if (gone) state.answers.filterNot { it.partial && it.suggestionId == m.suggestionId } else state.answers,
                asked = if (state.answering == m.suggestionId) null else state.asked,
                answering = if (state.answering == m.suggestionId) null else state.answering
            )
        }

        // The core's own: no answer in time.
        AssistMessage.ScreenGaveUp -> state.copy(asked = null, answering = null, error = ScreenError("screen_no_answer", ""))

        // A new session starts with none; one resumed keeps them, and the request in flight gets no answer.
        is AssistMessage.Ready -> if (m.resumed) state.copy(asked = null, answering = null) else ScreenState()

        else -> state
    }

    private fun sayDelta(state: ScreenState, d: AssistMessage.SayDelta): ScreenState {
        val at = state.answers.firstOrNull { it.suggestionId == d.suggestionId }
        if (at != null && !at.partial) return state
        val text = d.text.trim()
        // `reset`: a new attempt; the words of the one before are never shown, copied or read out again.
        val joined = if (at != null && !d.reset && at.say.isNotEmpty()) "${at.say} $text" else text
        val ask = state.rewrites[d.suggestionId]
        // A chip's first words show with the code of the answer it rewrites.
        val base = if (at ==
            null
        ) {
            ask?.rewriteOf?.let { of -> state.answers.firstOrNull { it.suggestionId == of && !it.partial } }
        } else {
            null
        }
        val looked = (if (state.answering == d.suggestionId) state.asked else ask)?.looked ?: false
        val grown = when {
            at != null -> at.copy(say = joined)
            base != null -> base.copy(suggestionId = d.suggestionId, say = text, partial = true, rewrite = ask?.rewrite)
            else -> ScreenAnswer(d.suggestionId, say = text, partial = true, atMs = state.asked?.atMs, looked = looked)
        }
        return state.keep(state.answers.filterNot { it.suggestionId == d.suggestionId } + grown).copy(error = null)
    }

    private fun answered(state: ScreenState, a: ScreenAnswer): ScreenState {
        val ask = state.rewrites[a.suggestionId] ?: state.asked?.takeIf { state.answering == a.suggestionId || state.answering == null }
        val done = state.copy(
            asked = if (state.answering == null || state.answering == a.suggestionId) null else state.asked,
            answering = if (state.answering == a.suggestionId) null else state.answering,
            error = null
        )
        // A chip's answer changes only what is said: the answer it rewrites keeps its place, code and plan.
        val base = ask?.rewriteOf?.let { of -> state.answers.firstOrNull { it.suggestionId == of && !it.partial } }
        if (base != null) {
            val answer = base.copy(
                suggestionId = a.suggestionId,
                say = a.say,
                looksLeft = a.looksLeft ?: base.looksLeft,
                partial = false,
                rewrite = ask.rewrite,
                atMs = ask.atMs
            )
            return done.keep(state.answers.filterNot { it.suggestionId == a.suggestionId || it.suggestionId == base.suggestionId } + answer)
        }
        val answer = a.copy(atMs = ask?.atMs ?: a.atMs, looked = ask?.looked ?: a.looked)
        return done.keep(state.answers.filterNot { it.suggestionId == a.suggestionId } + answer)
    }

    /** Copy all: every screen answer of the call, what to say and its code, as plain text. */
    fun copyAll(answers: List<ScreenAnswer>): String = answers.filter { !it.partial }.joinToString("\n\n---\n\n") { a ->
        (listOf(ScreenHelp.stripMarks(a.say)) + a.code.map { it.code }).filter { it.isNotBlank() }.joinToString("\n\n")
    }
}
