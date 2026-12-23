package com.echoledger.mobile.assist

import com.echoledger.mobile.ui.v2.assist.AssistMessage
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive

/**
 * What a Call Assistant session watches for its card about once a second (V23-27, as the desktop's `live::Watch`): how
 * long its call listened, whether the card says the other side is unheard ("I can't hear the other person yet", with Fix
 * it), and since when the relay's connection is down and whether the card offers Your notes (the prep held on the phone,
 * so they work offline). Pure: the caller gives the clock.
 */
class CallWatch {
    private var listenedMs = 0L
    private var lastAt: Long? = null
    private var downSince: Long? = null

    /** The card says the other side is unheard. */
    var otherSilent = false
        private set

    /** The card says the connection is down (with Your notes when the prep has them). */
    var offline = false
        private set

    /** The relay's connection dropped at [atMs], or is back (null). A drop while one is noted keeps its first moment. */
    fun connection(atMs: Long?) {
        downSince = if (atMs == null) null else downSince ?: atMs
    }

    /**
     * One look at [nowMs]: [listening] while the call's two-sided recording runs, is not paused and the card's
     * suggestions are on (a practice never listens for the other side), [heard] once the other side was voiced. The
     * card's messages that changed.
     */
    fun look(nowMs: Long, listening: Boolean, heard: Boolean): List<AssistMessage> {
        val step = lastAt?.let { (nowMs - it).coerceIn(0, MOST_LOOK_MS) } ?: 0
        lastAt = nowMs
        if (listening) listenedMs += step
        val changed = ArrayList<AssistMessage>(2)
        otherSilentChange(listenedMs, listening, heard, otherSilent)?.let {
            otherSilent = it
            changed += AssistMessage.OtherSilent(it)
        }
        offlineChange(downSince?.let { nowMs - it }, offline)?.let {
            offline = it
            changed += AssistMessage.Offline(it)
        }
        return changed
    }

    companion object {
        /** How often a session looks. */
        const val LOOK_MS = 1_000L

        /** A call that records this long (not paused) with nothing from the other side: the card says so. */
        const val NO_AUDIO_AFTER_MS = 10_000L

        /** The relay's connection down this long: the card offers Your notes. */
        const val NOTES_AFTER_MS = 5_000L

        /** One look counts for at most this long towards the time listened (a late look after a sleep is not all listening). */
        private const val MOST_LOOK_MS = 2_000L

        /**
         * On once the call listened [NO_AUDIO_AFTER_MS] without the other side heard, while it listens; off once they are
         * heard, or while it doesn't listen (paused); null otherwise.
         */
        fun otherSilentChange(listenedMs: Long, listening: Boolean, heard: Boolean, shown: Boolean): Boolean? = when {
            heard && shown -> false
            !heard && shown && !listening -> false
            !heard && !shown && listening && listenedMs >= NO_AUDIO_AFTER_MS -> true
            else -> null
        }

        /** On once the connection has been down [NOTES_AFTER_MS], off once it is back; null otherwise. */
        fun offlineChange(downForMs: Long?, shown: Boolean): Boolean? = when {
            downForMs != null && !shown && downForMs >= NOTES_AFTER_MS -> true
            downForMs == null && shown -> false
            else -> null
        }
    }
}

/**
 * Your notes (V23-27, as the desktop's `notes_message`): what the card shows while the connection is down, from Get
 * ready's result held on the phone: the opening (a client meeting's) or the introduction (an interview's), up to
 * [STORIES] stories, and up to [ASKS] questions to ask them.
 */
data class CallNotes(val opening: String?, val intro: String?, val stories: List<Story>, val ask: List<String>) {
    /** A story's title and the one line that says most of it: its outcome, else what was done, else the situation. */
    data class Story(val title: String, val line: String?)

    override fun toString(): String = "CallNotes(${stories.size} stories, ${ask.size} questions)"

    companion object {
        const val STORIES = 3
        const val ASKS = 5
        const val LINE_CHARS = 600

        /** From Get ready's result as the server sent it; null when it has none of these parts. */
        fun of(result: JsonObject?): CallNotes? {
            result ?: return null
            val stories = (result["stories"] as? JsonArray).orEmpty().mapNotNull { story ->
                val o = story as? JsonObject ?: return@mapNotNull null
                val title = text(o, "title") ?: return@mapNotNull null
                Story(title, listOf("result", "action", "situation").firstNotNullOfOrNull { text(o, it) })
            }.take(STORIES)
            val ask = (result["ask_them"] as? JsonArray).orEmpty().mapNotNull { line(it) }.take(ASKS)
            val opening = text(result, "opening")
            val intro = text(result, "intro")
            if (opening == null && intro == null && stories.isEmpty() && ask.isEmpty()) return null
            return CallNotes(opening, intro, stories, ask)
        }

        private fun text(o: JsonObject, key: String): String? = o[key]?.let(::line)

        private fun line(value: kotlinx.serialization.json.JsonElement): String? {
            val words = (value as? JsonPrimitive)?.takeIf { it.isString }?.content?.trim()?.takeIf { it.isNotEmpty() } ?: return null
            if (words.codePointCount(0, words.length) <= LINE_CHARS) return words
            return words.substring(0, words.offsetByCodePoints(0, LINE_CHARS))
        }
    }
}
