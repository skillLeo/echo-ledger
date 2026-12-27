package com.echoledger.mobile.core

/**
 * While `gt_numbers` is on, no number is suggested to a speech engine: the server takes every word with a digit out of a
 * name before an engine gets it (KeytermPolicy::toSend). Where a name is typed, a quiet line says what is listened for; the
 * name is saved as it was typed. The web (HintLine.php) and the desktop (hintWords.ts) say the same. While it is off the
 * engines get the names as they are, and nothing is said.
 */
object HintWords {
    /** The server's flag (`ui_flags`); one that doesn't send it has it off. */
    const val FLAG = "gt_numbers"

    /** A digit of any script (½ and Ⅷ too), a percent sign or a currency sign. */
    private const val NUMBER = "\\p{N}%٪‰％﹪\\p{Sc}"
    private const val LETTER = "\\p{L}\\p{M}'’$NUMBER"
    private const val SPACE = "\\s\\p{Z}"

    /** The word goes with the signs that touch it: "Khalid (2)", "price-5000". */
    private val numbered = Regex("[^$SPACE$LETTER]*[$LETTER]*[$NUMBER][$LETTER]*[^$SPACE$LETTER]*")
    private val hasNumber = Regex("[$NUMBER]")
    private val quotes = Regex("[()\"“”«»]+")
    private val ends = Regex("^[^\\p{L}]+|[^\\p{L}\\p{M}]+$")
    private val spaces = Regex("[$SPACE]+")
    private val aName = Regex("\\p{L}[\\p{L}\\p{M}'’]")

    /** A name for an engine has at most this many letters and words. */
    private const val MAX_CHARS = 50
    private const val MAX_WORDS = 5

    /** [typed] without its words that carry a number; empty when no word of two letters or more is left. */
    fun withoutNumbers(typed: String): String {
        val left = typed.replace(numbered, " ").replace(quotes, " ").replace(ends, "").replace(spaces, " ")
        return if (aName.containsMatchIn(left)) left else ""
    }

    /**
     * What is listened for of [typed]: the name without its number, empty when nothing of it is; null when there is nothing
     * to say (no number in it, or a name too long for every engine with or without it).
     */
    fun heard(typed: String): String? {
        if (!hasNumber.containsMatchIn(typed)) return null
        val name = withoutNumbers(typed)
        val fits = name.codePointCount(0, name.length) <= MAX_CHARS && name.split(" ").size <= MAX_WORDS
        return name.takeIf { fits }
    }
}
