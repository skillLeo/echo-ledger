package com.echoledger.mobile.core

/** The words worth offering for the vocabulary after a line's edit, as the computer offers them (pure, unit-tested). */
object VocabularyTerms {
    private val edges = Regex("^[^\\p{L}\\p{N}]+|[^\\p{L}\\p{N}]+$")
    private val capital = Regex("^\\p{Lu}")
    private val digit = Regex("\\p{N}")
    private val spaces = Regex("\\s+")

    /** Words the edit added that were not in the line [before]: capitalised or with a digit, at most three, no punctuation. */
    fun newTerms(before: String, after: String): List<String> {
        fun clean(word: String) = word.replace(edges, "")
        val old = before.split(spaces).map { clean(it).lowercase() }.toSet()
        val terms = mutableListOf<String>()
        for (word in after.split(spaces).map(::clean)) {
            if (word.length < 2 || word.lowercase() in old || word in terms) continue
            if (capital.containsMatchIn(word) || digit.containsMatchIn(word)) terms += word
        }
        return terms.take(MAX)
    }

    private const val MAX = 3
}
