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
    val (plain, whole) = flat(text)
    val between = LTR_RUN.findAll(plain).map { it.range }.filter { run -> whole.none { run.first in it } }
    val found = (whole + between).sortedBy { it.first }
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
        if (i < text.length && plain[i] == text[i]) out.append(text[i])
    }
    return DrawnRow(out.toString(), runs, at)
}

/**
 * [text] where [GONE] stands for each mark that began or ended a part, and the parts that go from left to right.
 *
 * Android orders a row wrongly when a part from the right that holds a number stands behind an earlier number: its
 * AndroidBidi.directions steps over a part, and "40 boxes · 3,200 riyals" in Urdu came out with the money before its number.
 * So those marks are not drawn, and no part stands inside another: in a row from the right, a part from the right needs none.
 * The English in such a part is held together by itself (see [english]).
 */
private fun flat(text: String): Pair<String, List<IntRange>> {
    if (text.none { it in PART_BEGINS }) return text to emptyList()
    val out = StringBuilder(text)
    val whole = ArrayList<IntRange>()
    val mixed = ArrayList<IntRange>()
    var i = 0
    while (i < text.length) {
        if (text[i] !in PART_BEGINS) {
            i++
            continue
        }
        val end = endOfPart(text, i)
        val inside = i + 1..<end
        out[i] = GONE
        if (end < text.length) out[end] = GONE
        if (isFromRight(text, i, inside)) {
            if (mixed.none { i in it }) mixed += inside
            i++ // What stands in it is looked at too.
        } else {
            for (k in inside) if (text[k] in PART_BEGINS || text[k] == ISOLATE_END) out[k] = GONE
            if (!inside.isEmpty()) whole += inside
            i = end + 1
        }
    }
    val rest = StringBuilder(out)
    for (run in whole) for (k in run) rest[k] = GONE
    return out.toString() to whole + mixed.flatMap { english(rest, it) }
}

/**
 * The English in a [part] that has Urdu or Arabic too. Each stretch stays whole, with its "&", "-", comma and brackets, or
 * "Smith & Sons" came out as "Sons & Smith" and "3 - 5 days" as "5 days - 3".
 */
private fun english(text: CharSequence, part: IntRange): List<IntRange> {
    val found = ArrayList<IntRange>()
    var from = part.first
    while (from <= part.last) {
        var to = from
        while (to <= part.last && text[to] !in BREAKS && !isRight(text, to)) to++
        if (to > from) {
            val behind = from > part.first && text[from - 1] !in BREAKS
            val before = to <= part.last && text[to] !in BREAKS
            stretch(text, from, to, behind, before)?.let { found += it }
        }
        from = maxOf(to, from + 1)
    }
    return found
}

/**
 * The English between [from] and [to]; null: there is none. [behind] and [before] a word from the right, a number goes with that
 * word ("5 days, 7" and then "days" in Urdu), and so does the sign that ends its sentence.
 */
private fun stretch(text: CharSequence, from: Int, to: Int, behind: Boolean, before: Boolean): IntRange? {
    val words = LTR_RUN.findAll(text.substring(from, to)).filter { run -> run.value.any(Char::isLetter) }.toList()
    if (words.isEmpty()) return null
    var first = if (behind) from + words.first().range.first else from
    var last = if (before) from + words.last().range.last else to - 1
    while (behind && first > from && text[first - 1] in OPENS) first--
    while (before && last + 1 < to && (text[last + 1] in CLOSES || text[last + 1] in ENDS)) last++
    fun alone(sign: Char, signs: String, others: String): Boolean {
        val all = text.subSequence(first, last + 1)
        return sign in signs && if (sign in others) all.count { it == sign } % 2 == 1 else others[signs.indexOf(sign)] !in all
    }
    fun isMinus() = text[first] == '-' && text[first + 1].isDigit()
    while (first < last && !isMinus() && (text[first] in LOOSE || text[first] in ENDS || alone(text[first], OPENS, CLOSES))) first++
    while (first < last && (text[last] in LOOSE || (behind && text[last] in ENDS) || alone(text[last], CLOSES, OPENS))) last--
    return first..last
}

/** A letter of a word from the right, or a mark over one. */
private fun isRight(text: CharSequence, at: Int): Boolean {
    var i = at
    while (i > 0 && Character.getType(text[i]) == Character.NON_SPACING_MARK.toInt()) i--
    return Character.getDirectionality(text[i]) in LETTERS_FROM_RIGHT
}

/** Where the part that begins at [start] ends; the end of the text when nothing ends it. */
private fun endOfPart(text: String, start: Int): Int {
    var open = 0
    for (i in start..<text.length) {
        if (text[i] in PART_BEGINS) open++
        if (text[i] == ISOLATE_END && --open == 0) return i
    }
    return text.length
}

/**
 * One letter from the right is enough: "Sends the price, Tuesday 5 January 2027" with its day in Urdu, held together from
 * left to right, came out as "Tuesday 2027 January 5". A part with numbers alone goes from left to right.
 */
private fun isFromRight(text: String, start: Int, inside: IntRange): Boolean =
    text[start] == ISOLATE_RTL || inside.any { Character.getDirectionality(text[it]) in LETTERS_FROM_RIGHT }

/** What a person said or wrote, in its own direction: as it came, but for parts that Android would put in a wrong order. */
internal fun saidRow(text: String): String =
    if (text.any { it in PART_BEGINS } && beginsFromRight(text)) drawnRow(text, rtl = true).text else text

/** The direction of a whole row is that of its first letter that stands in no part. */
private fun beginsFromRight(text: String): Boolean {
    var i = 0
    while (i < text.length) {
        val direction = Character.getDirectionality(text[i])
        if (direction in LETTERS) return direction in LETTERS_FROM_RIGHT
        i = if (text[i] in PART_BEGINS) endOfPart(text, i) + 1 else i + 1
    }
    return false
}

/** Words from outside (a name, a place) keep their own direction inside a sentence. */
internal fun own(text: String): String = "$ISOLATE_FIRST$text$ISOLATE_END"

/** Arabic letters inside a left-to-right row, as in a name. */
internal val ARABIC_RUN = Regex("""\p{script=Arabic}+(?:\s+\p{script=Arabic}+)*""")

private const val ISOLATE_LTR = '\u2066'
private const val ISOLATE_RTL = '\u2067'
private const val ISOLATE_FIRST = '\u2068'
private const val ISOLATE_END = '\u2069'

/** In the place of a mark that is not drawn, so that two numbers on its two sides stay two. */
private const val GONE = '\u200F'

/** What parts two things in a row: a mark that is not drawn, the dot between two parts, and the signs of Urdu and Arabic. */
private const val BREAKS = "$GONE·\u060C\u061B\u061F\u06D4\n"

/** Brackets and quotes, each at the same place in both. */
private const val OPENS = "([“\""
private const val CLOSES = ")]”\""

private const val ENDS = ".!?…"

/** At an end of a stretch these belong to nobody. */
private const val LOOSE = " \u00A0,;:/&-–—"

private val PART_BEGINS = setOf(ISOLATE_LTR, ISOLATE_RTL, ISOLATE_FIRST)

private val LETTERS_FROM_RIGHT = setOf(Character.DIRECTIONALITY_RIGHT_TO_LEFT, Character.DIRECTIONALITY_RIGHT_TO_LEFT_ARABIC)
private val LETTERS = LETTERS_FROM_RIGHT + Character.DIRECTIONALITY_LEFT_TO_RIGHT

/** Letters and digits mixed (v2, COVID-19), any digits, with their inside marks (7,000 · 3:12 · 1.5 · info@harbor.com). */
private const val CORE = """[\p{script=Latin}\p{Nd}]+"""

/** One such word, with a sign or a currency before it ($500 · +971) and a percent or a currency after it. */
private const val LTR_WORD = """[+\-−±#@%]?[${'$'}€£¥₹]?$CORE(?:[.,:/٫٬\-–'’&+_@]$CORE)*[%٪‰°]?[${'$'}€£¥₹]?"""

/** With only spaces between them they are one run: a name of two words, a phone number, "5:20 PM". */
private val LTR_RUN = Regex("""$LTR_WORD(?:[ \u00A0]+$LTR_WORD)*""")
