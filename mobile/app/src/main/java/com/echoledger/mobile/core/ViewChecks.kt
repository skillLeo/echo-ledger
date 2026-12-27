package com.echoledger.mobile.core

import com.echoledger.mobile.data.TranscriptViewsDto
import com.echoledger.mobile.data.ViewCheckDto

/**
 * "Check amount" (pure, unit-tested): a line of a reading view whose number, amount, percent, date or time still differs
 * from what was said carries a mark with the original's words beside it, the same words and rules as the console's. The
 * mark says "check", never "wrong": the translation may be right. Nothing of a line may reach a log.
 */
object ViewChecks {
    /** The mark's words, in English as in everything the phone copies; the screens have them in the phone's language. */
    enum class Word(val english: String) {
        AMOUNT("Check amount"),
        NUMBER("Check number"),
        DATE("Check date"),
        TIME("Check time")
    }

    /** One thing to check in a line; [heard] is the original's words, null when the translation added it. */
    data class Mark(val word: Word, val heard: String?)

    /** What to check in [view] ("roman", "english", "urdu"), by line; empty when every line of it agrees. */
    fun of(views: TranscriptViewsDto?, view: String?): Map<Int, List<ViewCheckDto>> {
        val lines = view?.let { views?.check?.get(it) } ?: return emptyMap()
        return lines.entries.mapNotNull { (line, checks) -> line.toIntOrNull()?.takeIf { checks.isNotEmpty() }?.to(checks) }.toMap()
    }

    /** A percent, a length of time and a kind the phone does not know yet are amounts too. */
    fun word(kind: String): Word = when (kind) {
        "number", "code" -> Word.NUMBER
        "date", "month" -> Word.DATE
        "time" -> Word.TIME
        else -> Word.AMOUNT
    }

    /**
     * What a line's mark says, each thing once: "Check amount" alone is left out beside a "Check amount" with words.
     */
    fun marks(checks: List<ViewCheckDto>): List<Mark> {
        val all = checks.map { Mark(word(it.kind), words(it.heard)) }.distinct()
        val named = all.filter { it.heard != null }.map { it.word }.toSet()
        return all.filter { it.heard != null || it.word !in named }
    }

    /**
     * The mark as plain text behind a copied line: " [Check amount: پندرہ ہزار روپے]"; "" with nothing to check.
     * [isolated] keeps the direction of the original's words for a person's eyes; text for an AI goes without those
     * invisible characters.
     */
    fun plain(checks: List<ViewCheckDto>, isolated: Boolean = true): String {
        val marks = marks(checks).ifEmpty { return "" }
        return marks.joinToString("; ", " [", "]") { mark ->
            when {
                mark.heard == null -> mark.word.english
                isolated -> "${mark.word.english}: \u2068${mark.heard}\u2069"
                else -> "${mark.word.english}: ${mark.heard}"
            }
        }
    }

    /**
     * [head], the start of [text] that fits somewhere, without a last line whose mark did not fit: nobody reads a number
     * and misses that it is to be checked. A first line is kept: there is nothing before it to end with. As on the web.
     */
    fun cut(head: String, text: String): String {
        val from = head.lastIndexOf('\n').takeIf { it >= 0 } ?: return head
        val line = text.substring(from + 1).substringBefore('\n')
        val shown = head.length - from - 1
        return if (MARK.findAll(line).any { it.range.last >= shown }) head.take(from).trimEnd() else head
    }

    /**
     * Where the words in doubt stand in [line] as the screen shows it, without the brackets of its "[?word]" marks: `at`
     * counts in the line as the server gives it. One that is not in the line is left out: its mark stays.
     */
    fun places(checks: List<ViewCheckDto>, line: String): List<IntRange> = checks.mapNotNull { check ->
        val (start, end) = check.at?.takeIf { it.size == 2 } ?: return@mapNotNull null
        if (start < 0 || end <= start || end > line.length) return@mapNotNull null
        (shownAt(line, start) until shownAt(line, end)).takeIf { !it.isEmpty() }
    }

    /** The place [at] of [line] once the brackets before it are gone. */
    private fun shownAt(line: String, at: Int): Int {
        var gone = 0
        for (m in TranscriptText.MARKED.findAll(line)) {
            // "[?" in front of the word and "]" behind it.
            gone += (at - m.range.first).coerceIn(0, 2)
            if (at > m.range.last) gone++
        }
        return at - gone
    }

    /** The original's words on one line, without the pieces of an unsure mark ("[?fifteen] thousand"); null for none. */
    private fun words(heard: String?): String? = heard?.replace(PIECES, "")?.replace(SPACES, " ")?.trim()?.takeIf { it.isNotEmpty() }

    private val PIECES = Regex("""\|[^\]]*]|\[\?|[\[\]]""")
    private val SPACES = Regex("""\s+""")
    private val MARK = Regex(Word.entries.joinToString("|", """ \[(?:""", """)\b[^\]]*\]""") { it.english })
}
