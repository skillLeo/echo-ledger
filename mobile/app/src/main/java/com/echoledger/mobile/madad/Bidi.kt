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
}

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

private const val ISOLATE_LTR = '\u2066'
private const val ISOLATE_FIRST = '\u2068'
private const val ISOLATE_END = '\u2069'

/** Letters and digits mixed (v2, COVID-19), any digits, with their inside marks (7,000 · 3:12 · 1.5 · info@harbor.com). */
private const val CORE = """[\p{script=Latin}\p{Nd}]+"""

/** One such word, with a sign or a currency before it ($500 · +971) and a percent or a currency after it. */
private const val LTR_WORD = """[+\-−±#@%]?[${'$'}€£¥₹]?$CORE(?:[.,:/٫٬\-–'’&+_@]$CORE)*[%٪‰°]?[${'$'}€£¥₹]?"""

/** With only spaces between them they are one run: a name of two words, a phone number, "5:20 PM". */
private val LTR_RUN = Regex("""$LTR_WORD(?:[ \u00A0]+$LTR_WORD)*""")
