package com.echoledger.mobile.core

import com.echoledger.mobile.data.ProgressDto
import com.echoledger.mobile.data.SegmentDto
import java.util.Locale

/**
 * Plain-text export of a transcript, identical on Android, desktop and the web console (pure; unit-tested):
 * one line per segment, `[m:ss] ` prefix when timestamps are requested, `Speaker: ` prefix unless only one speaker.
 */
object TranscriptText {
    fun render(segments: List<SegmentDto>, withTimestamps: Boolean): String = renderLines(segments, withTimestamps).joinToString("\n")

    /** One rendered line per segment (the speaker prefix is left out when there is only one speaker). */
    fun renderLines(segments: List<SegmentDto>, withTimestamps: Boolean): List<String> {
        val singleSpeaker = segments.map { it.speaker }.distinct().size <= 1
        return segments.map { s ->
            buildString {
                if (withTimestamps) append('[').append(stamp(s.startMs)).append("] ")
                if (!singleSpeaker) append(s.speaker).append(": ")
                append(s.text)
            }
        }
    }

    internal val MARKED = Regex("""\[\?([^\]]+)]""")

    /** "[?word]" in the console's style: kept (`brackets`), "word(?)" (`suffix`), or plain (`off`). */
    fun restyle(text: String, style: String): String = when (style) {
        "suffix" -> MARKED.replace(text, "$1(?)")
        "off" -> MARKED.replace(text, "$1")
        else -> text
    }

    /** The first line of Copy for AI: what the marks mean, in [style]. */
    fun note(style: String): String =
        "Note: ${if (style == "suffix") "word(?)" else "[?word]"} = the transcription is unsure about this word; [unclear] = inaudible audio."

    /**
     * A line as copied (plan A4): the view's text when one is shown (it already carries "[?word]"), else the words with
     * the unsure ones (scored below [threshold]) marked; an edited line has no words and is copied as it is.
     */
    fun markedLine(segment: SegmentDto, inView: String?, threshold: Double, style: String): String {
        if (inView != null) return restyle(inView, style)
        // The line keeps its own text (punctuation, words without timing); each unsure word is found in order and wrapped.
        val line = segment.text
        val out = StringBuilder()
        var at = 0
        for (w in segment.words) {
            val word = w.text.trim()
            val pos = if (word.isEmpty()) -1 else line.indexOf(word, at)
            if (pos < 0) continue
            val unsure = w.confidence?.let { it < threshold } == true && !word.startsWith("[")
            out.append(line, at, pos).append(if (unsure) "[?$word]" else word)
            at = pos + word.length
        }
        return restyle(out.append(line.substring(at)).toString(), style)
    }

    /**
     * What Copy puts on the clipboard. Unsure words are marked in the console's style; marks turned off in the console
     * stay off, for Copy for AI too (one recording or many: the same rule). The note line comes first for Copy for AI
     * whenever the marks are on, and for a plain copy when the console has the note on and the text has marks.
     */
    fun copied(
        segments: List<SegmentDto>,
        inView: (Int) -> String?,
        withTimestamps: Boolean,
        style: String,
        threshold: Double,
        noteOn: Boolean,
        forAi: Boolean = false,
        screens: List<com.echoledger.mobile.data.ScreenDto> = emptyList(),
        /**
         * False: the lines only, without the note line. Several recordings copied at once have one note at the top
         * ([com.echoledger.mobile.ui.v2.library.RecordingCopy.forAiMany]).
         */
        withNote: Boolean = true,
        /** What to check in the view's lines ([ViewChecks]): said behind each of them, never dropped. */
        checks: Map<Int, List<com.echoledger.mobile.data.ViewCheckDto>> = emptyMap()
    ): String {
        val used = style
        val withMarks = segments.mapIndexed { i, s ->
            s.copy(text = markedLine(s, inView(i), threshold, used) + ViewChecks.plain(checks[i].orEmpty(), isolated = !forAi))
        }
        // Since v1.5 Copy for AI puts "[Screen 7 at 14:32: …]" after the line it belongs to, so "this page" has a picture.
        val after = if (forAi) ScreenMoments.byLine(segments, screens) else emptyMap()
        val body = renderLines(withMarks, withTimestamps).flatMapIndexed { i, line ->
            listOf(line) +
                after[i].orEmpty().map(ScreenMoments::marker)
        }
            .joinToString("\n")
        val marked = MARKED.containsMatchIn(body) || body.contains("[unclear") || body.contains("(?)")
        if (!withNote) return body
        val noted = if (forAi) used != "off" else noteOn && used != "off" && marked
        return if (noted) note(used) + "\n\n" + body else body
    }

    /** "Transcribing… part 3 of 8" while a long recording is transcribed in parts; "Transcribing…" otherwise. */
    fun transcribing(progress: ProgressDto?): String {
        if (progress == null || progress.total < 2) return "Transcribing…"
        return "Transcribing… part ${minOf(progress.total, progress.done + 1)} of ${progress.total}"
    }

    /**
     * Since v1.5, while an Urdu or Auto transcript waits for its preferred engine: "Waiting to transcribe — retrying at
     * 2:05 pm" (in this phone's time zone; "(busy)" when the engine was busy); null when it is not waiting. Never the
     * engine's name (since v1.8.1, P-001).
     */
    fun waitingForEngine(t: com.echoledger.mobile.data.TranscriptDto, zone: java.time.ZoneId = java.time.ZoneId.systemDefault()): String? {
        val at = t.retryAt?.let { runCatching { java.time.Instant.parse(it) }.getOrNull() } ?: return null
        val time = at.atZone(zone).format(java.time.format.DateTimeFormatter.ofPattern("h:mm a", Locale.ENGLISH)).lowercase(Locale.ENGLISH)
        val why = if (t.retryReason == "rate_limited") " (busy)" else ""
        return "Waiting to transcribe$why — retrying at $time"
    }

    /** `m:ss`, or `h:mm:ss` from one hour. Unlike duration formatting, 0 ms renders as `0:00`. */
    fun stamp(ms: Long): String {
        val total = ms.coerceAtLeast(0) / 1000
        val h = total / 3600
        val m = (total % 3600) / 60
        val s = total % 60
        // ASCII digits whatever the phone language, so copied text reads the same everywhere.
        return if (h > 0) String.format(Locale.ROOT, "%d:%02d:%02d", h, m, s) else String.format(Locale.ROOT, "%d:%02d", m, s)
    }
}
