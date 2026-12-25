package com.echoledger.mobile.core

/** The words worth offering for the vocabulary after a line's edit, as the computer offers them (pure, unit-tested). */
object VocabularyTerms {
    private val edges = Regex("^[^\\p{L}\\p{N}]+|[^\\p{L}\\p{N}]+$")
    private val capital = Regex("^\\p{Lu}")
    private val digit = Regex("\\p{N}")

    /** 5,000, 3:30, 15, 5pm, 10k, 3rd, Rs5,000: right in that line only. Q3, PO-4471 and 5G are names. */
    private val number = Regex(
        "(?:rs|pkr|sar|aed|usd)?\\.?\\p{N}[\\p{N}.,:/٫٬،-]*(?:k|m|mn|bn|am|pm|st|nd|rd|th|kg|km|rs|pkr|sar|aed|usd)?",
        RegexOption.IGNORE_CASE
    )
    private val spaces = Regex("\\s+")

    /**
     * Words the edit added that were not in the line [before]: capitalised or with a digit, at most three, no punctuation.
     * Never a bare number: an engine leans towards its vocabulary and would hear 5,000 where 4,000 was said. With
     * [neverNumbers] ("Remember for Khalid:", behind md_people) none with a digit at all.
     */
    fun newTerms(before: String, after: String, neverNumbers: Boolean = false): List<String> {
        fun clean(word: String) = word.replace(edges, "")
        val old = before.split(spaces).map { clean(it).lowercase() }.toSet()
        val terms = mutableListOf<String>()
        for (word in after.split(spaces).map(::clean)) {
            if (word.length < 2 || word.lowercase() in old || word in terms || number.matches(word)) continue
            val numbered = digit.containsMatchIn(word)
            if (numbered && neverNumbers) continue
            if (numbered || capital.containsMatchIn(word)) terms += word
        }
        return terms.take(MAX)
    }

    private const val MAX = 3
}
