package com.echoledger.mobile.madad

/*
 * Numbers, prices and Latin words inside an Arabic or Urdu row: each stands in its own place, so "7,000", "15%" or
 * "Harbor Foods" keep their order and never swap places with the words around them. The same rule as the computer's
 * (desktop/src/madad/bidi.ts). This is drawing only; which numbers matter is not decided here.
 */

/** A row as it is drawn, with invisible marks around its left-to-right runs, and where each letter of the text went. */
internal class DrawnRow(val text: String, val runs: List<IntRange>, private val at: IntArray?) {
    /** The place in [text] of a place in the row's own text. */
    fun place(own: Int): Int = at?.get(own.coerceIn(0, at.size - 1)) ?: own

    /** The place in the row's own text of a place in [text]. A mark that nobody sees belongs to the letter before it. */
    fun own(drawn: Int): Int = at?.indexOfLast { it <= drawn }?.coerceAtLeast(0) ?: drawn

    /** [text], where no line ends inside "5:20 PM" or "+971 50 123 4567". A long name of several words may still break. */
    fun unbroken(): String {
        val short = runs.filter { run -> run.last - run.first < SHORT && run.any { text[it].isDigit() } }
        if (short.isEmpty()) return text
        return StringBuilder(text).apply { for (run in short) for (i in run) if (this[i] == ' ') this[i] = '\u00A0' }.toString()
    }

    private companion object {
        const val SHORT = 20
    }
}

/** A proof's line, where no line ends inside a short part of it: "10:20 AM", "minute 14:32", "page 2". A long one may break. */
internal fun String.shortPartsWhole(): String {
    val between = BETWEEN.findAll(this).map { it.value }.toList() + ""
    return split(BETWEEN).zip(between).joinToString("") { (part, next) ->
        (if (part.length <= SHORT_PART) part.replace(' ', '\u00A0') else part) + next
    }
}

/** The dot or the comma between two parts. The comma in "5,000" parts nothing. */
private val BETWEEN = Regex(" · |[,،] ")

private const val SHORT_PART = 16

/** In a left-to-right row nothing needs a place of its own. */
internal fun drawnRow(text: String, rtl: Boolean): DrawnRow {
    if (!rtl) return DrawnRow(text, emptyList(), null)
    val found = LTR_RUN.findAll(text).map { it.range }.toList()
    if (found.isEmpty()) return DrawnRow(text, emptyList(), null)
    val at = IntArray(text.length + 1)
    val runs = ArrayList<IntRange>()
    val out = StringBuilder(text.length + found.size * 2)
    var next = 0
    for (i in 0..text.length) {
        val run = found.getOrNull(next)
        if (run != null && i == run.last + 1) {
            runs += at[run.first]..<out.length
            out.append(ISOLATE_END)
            next++
        }
        if (found.getOrNull(next)?.first == i) out.append(ISOLATE_LTR)
        at[i] = out.length
        if (i < text.length) out.append(text[i])
    }
    return DrawnRow(out.toString(), runs, at)
}

/** Words from outside (a name, a place) keep their own direction inside a sentence. */
internal fun own(text: String): String = "$ISOLATE_FIRST$text$ISOLATE_END"

/** Arabic letters inside a left-to-right row, as in a name. */
internal val ARABIC_RUN = Regex("""\p{script=Arabic}+(?:\s+\p{script=Arabic}+)*""")

private const val ISOLATE_LTR = '\u2066'
private const val ISOLATE_FIRST = '\u2068'
private const val ISOLATE_END = '\u2069'

/** Letters and digits mixed (v2, COVID-19), any digits, with their inside marks (7,000 · 3:12 · 1.5 · info@harbor.com). */
private const val CORE = """[\p{script=Latin}\p{Nd}]+"""

/** One such word, with a sign or a currency before it ($500 · +971) and a percent or a currency after it. */
private const val LTR_WORD = """[+\-−±#@%]?[${'$'}€£¥₹]?$CORE(?:[.,:/٫٬\-–'’&+_@]$CORE)*[%٪‰°]?[${'$'}€£¥₹]?"""

/** With only spaces between them they are one run: a name of two words, a phone number, "5:20 PM". */
private val LTR_RUN = Regex("""$LTR_WORD(?:[ \u00A0]+$LTR_WORD)*""")
