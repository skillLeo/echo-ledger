package com.echoledger.mobile.core

import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptDto
import java.util.concurrent.atomic.AtomicLong
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update

/**
 * A line of a transcript as it stands in front of the person: line [index] of the transcript [transcriptId]. [moment]: the
 * middle of the line that was chosen, by which it is found in another version of the text.
 */
data class LineEdit(
    val transcriptId: String,
    val index: Int,
    val segment: SegmentDto,
    val moment: Double = (segment.startMs + segment.endMs) / 2.0
) {
    /**
     * The same line where the recording shows [now]. Another version has other lines: there it is the one at the same moment,
     * the last that has begun by then. Null when there is none.
     */
    fun on(now: TranscriptDto): LineEdit? {
        val there = if (now.id == transcriptId) index else now.segments.indexOfLast { it.startMs <= moment }.coerceAtLeast(0)
        return now.segments.getOrNull(there)?.let { copy(transcriptId = now.id, index = there, segment = it) }
    }
}

/**
 * [text], typed in a line of [recording] (called [title]), that the server does not have yet: a [draft], which was never sent, on
 * its way ([saving]), or not saved. [line]: where it belongs by now, and what stands there; [began]: what stood there when the
 * person began; [failed]: the last try did not go through; [unsure]: or it did after all, nobody could say. [closed]: the person
 * has closed its sheet, and it opens when they open it, not by itself.
 */
data class UnsavedLine(
    val id: Long,
    val recording: String,
    val title: String,
    val line: LineEdit,
    val began: String,
    val text: String,
    val saving: Boolean = true,
    val failed: Boolean = false,
    val unsure: Boolean = false,
    val draft: Boolean = false,
    val closed: Boolean = false
) {
    /** The line says something else than when the person began: they see it, and decide. */
    val newer: Boolean get() = !UnsavedLines.same(line.segment.text, began)

    /** Emptied, or the line's own words again: there is nothing left to save. */
    val saysNothing: Boolean get() = UnsavedLines.same(text, "") || UnsavedLines.same(text, line.segment.text)
}

/**
 * The words typed in the lines of transcripts that are not saved yet, from their first letter on. They are kept apart from the
 * sheet and the page they are typed in, so that none is lost when one of them goes (closed, a notice, the phone turned), and wait
 * for their recording. Only the person sends them. In memory only: what people said is never written down here. They go with the
 * app, and with the person ([forget]). The computer does the same (desktop/src/v2/library/unsavedLines.ts).
 */
class UnsavedLines {
    private val kept = MutableStateFlow<List<UnsavedLine>>(emptyList())
    val lines: StateFlow<List<UnsavedLine>> = kept.asStateFlow()
    private val ids = AtomicLong()

    /** The transcript on the recording page that is open: that page shows itself what was not saved in it. */
    @Volatile var shown: String? = null

    operator fun get(id: Long?): UnsavedLine? = kept.value.firstOrNull { it.id == id }

    /** [text] is sent for [line]: for the first time, or as the next try of the words that waited ([was]). */
    fun sending(recording: String, title: String, line: LineEdit, text: String, was: UnsavedLine? = null): UnsavedLine {
        // The title as it is by now: words can wait for long.
        val sent = was?.copy(
            title = title,
            line = line,
            text = text,
            saving = true,
            failed = false,
            unsure = false,
            draft = false,
            closed = false
        ) ?: UnsavedLine(ids.incrementAndGet(), recording, title, line, line.segment.text, text)
        kept.update { all -> all.filterNot { it.id == sent.id } + sent }
        return sent
    }

    /**
     * [text] stands in the sheet of [line] by now. Words that differ from the line wait as a draft; one that is emptied, or says
     * the same as its line again, is gone. Words that were sent before stay until the sheet is closed ([leave]): they can be sent
     * again as they are. [id]: the words the sheet held so far, and returned is what it holds now; null when nothing of it waits.
     */
    fun typed(id: Long?, recording: String, title: String, line: LineEdit, text: String): Long? {
        val was = get(id)
        if (id != null && was?.draft != true) {
            kept.update { all -> all.map { if (it.id == id && !it.saving) it.copy(text = text) else it } }
            return id
        }
        val draft = was ?: UnsavedLine(ids.incrementAndGet(), recording, title, line, line.segment.text, text, saving = false, draft = true)
        val now = draft.copy(text = text).takeUnless { it.saysNothing }
        kept.update { all -> all.filterNot { it.id == id } + listOfNotNull(now) }
        return now?.id
    }

    /**
     * A try is over and nothing was saved, or nobody could say ([unsure]): the words wait, in their line where the recording shows
     * [now] (null: it could not be read). False when they are not kept any more (signed out meanwhile).
     */
    fun waits(id: Long, now: TranscriptDto?, failed: Boolean, unsure: Boolean = false): Boolean {
        kept.update { all ->
            all.map {
                if (it.id != id) return@map it
                val there = it.copy(line = now?.let(it.line::on) ?: it.line, saving = false, unsure = unsure)
                there.copy(failed = failed || !there.newer)
            }
        }
        return get(id) != null
    }

    /** Saved, or given up. False when they were not kept any more. */
    fun drop(id: Long): Boolean {
        val there = get(id) != null
        kept.update { all -> all.filterNot { it.id == id } }
        return there
    }

    /** The person closes the sheet of words that wait: from now on it opens when they open it ([open]), not by itself. */
    fun leave(id: Long) = kept.update { all ->
        all.mapNotNull { if (it.id == id && !it.saving) it.copy(closed = true).takeUnless { left -> left.saysNothing } else it }
    }

    /** The person opens the sheet of words that wait. */
    fun open(id: Long) = kept.update { all -> all.map { if (it.id == id) it.copy(closed = false) else it } }

    /**
     * [recording] shows [now]: what waits moves to its line there, and what stands in it by now was saved after all. Not the
     * draft the person is [typing]: its line is the one they see, until the sheet is closed.
     */
    fun bring(recording: String, now: TranscriptDto, typing: Long? = null) = kept.update { all ->
        all.mapNotNull {
            val moves = it.recording == recording && !it.saving && !(it.draft && it.id == typing)
            val line = if (moves) it.line.on(now) else null
            if (line == null) it else it.copy(line = line).takeUnless { there -> same(line.segment.text, there.text) }
        }
    }

    /** Signed out, or somebody else signs in. */
    fun forget() {
        kept.value = emptyList()
    }

    companion object {
        private val SPACES = Regex("[\\s\\u0085\\u180E\\p{Z}]+")

        /**
         * Marks that nobody sees, such as those of direction that a keyboard for Urdu or Arabic writes. The server takes them off
         * both ends of a line (its framework's Str::trim, which knows a few signs of written music as well).
         */
        private const val UNSEEN = "\u0000\u00AD\u034F\u061C\u115F\u1160\u17B4\u17B5\u200B\u200C\u200D\u200E\u200F\u2060\u2061\u2062" +
            "\u2063\u2064\u2065\u206A\u206B\u206C\u206D\u206E\u206F\u2800\u3164\uFEFF\uFFA0"

        /** The same words as the server compares them (TranscriptEditor::words): spaces in a row are one, and both ends are bare. */
        fun same(a: String, b: String): Boolean = words(a) == words(b)

        private fun words(text: String): String = text.replace(SPACES, " ").trim { it == ' ' || it in UNSEEN }
    }
}
