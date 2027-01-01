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
 * [text], typed in a line of [recording] (called [title]), that the server does not have yet: on its way ([saving]), or not
 * saved. [line]: where it belongs by now, and what stands there; [began]: what stood there when the person began; [failed]: the
 * last try did not go through.
 */
data class UnsavedLine(
    val id: Long,
    val recording: String,
    val title: String,
    val line: LineEdit,
    val began: String,
    val text: String,
    val saving: Boolean = true,
    val failed: Boolean = false
) {
    /** The line says something else than when the person began: they see it, and decide. */
    val newer: Boolean get() = !UnsavedLines.same(line.segment.text, began)
}

/**
 * The words typed in the lines of transcripts that are not saved yet. They are kept apart from the sheet and the page they were
 * typed in, so that none is lost when one of them closes, and wait for their recording. In memory only: what people said is
 * never written down here. They go with the app, and with the person ([forget]). The computer does the same
 * (desktop/src/v2/library/unsavedLines.ts).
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
        val sent = was?.copy(line = line, text = text, saving = true, failed = false)
            ?: UnsavedLine(ids.incrementAndGet(), recording, title, line, line.segment.text, text)
        kept.update { all -> all.filterNot { it.id == sent.id } + sent }
        return sent
    }

    /** What the person goes on typing in words that wait. */
    fun type(id: Long, text: String) = kept.update { all -> all.map { if (it.id == id && !it.saving) it.copy(text = text) else it } }

    /**
     * A try is over and nothing was saved: the words wait, in their line where the recording shows [now] (null: nobody could
     * say). False when they are not kept any more (signed out meanwhile).
     */
    fun waits(id: Long, now: TranscriptDto?, failed: Boolean): Boolean {
        kept.update { all ->
            all.map {
                if (it.id != id) return@map it
                val there = it.copy(line = now?.let(it.line::on) ?: it.line, saving = false)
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

    /** The person closes words that wait: emptied, or the line's own again, there is nothing left to save. */
    fun leave(id: Long) = kept.update { all ->
        all.filterNot { it.id == id && !it.saving && (it.text.isBlank() || same(it.text, it.line.segment.text)) }
    }

    /** [recording] shows [now]: what waits moves to its line there, and what stands in it by now was saved after all. */
    fun bring(recording: String, now: TranscriptDto) = kept.update { all ->
        all.mapNotNull {
            val line = if (it.recording == recording && !it.saving) it.line.on(now) else null
            if (line == null) it else it.copy(line = line).takeUnless { there -> same(line.segment.text, there.text) }
        }
    }

    /** Signed out, or somebody else signs in. */
    fun forget() {
        kept.value = emptyList()
    }

    companion object {
        private val SPACES = Regex("\\s+")

        /** The same words as the server keeps them: spaces and line breaks in a row are one space. */
        fun same(a: String, b: String): Boolean = a.replace(SPACES, " ").trim() == b.replace(SPACES, " ").trim()
    }
}
