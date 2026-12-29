package com.echoledger.mobile.madad

/*
 * One stored line in pieces, each with the look the record gives it (docs/MADAD_CONTRACT.md sections 4.2 and 5), the same
 * way as the window on the computer (desktop/src/madad/store/paintLine.ts). The text is only cut at the places that come
 * with it; no word or number is read, made or changed here.
 */

/** How a piece of text looks. Without one it is settled. [MOVING]: grey, it may still change. */
enum class Look {
    MOVING,
    HELD,
    CLEAR,
    CHECKING,
    ASK,
    UNSURE,
    NOT_CHECKED;

    val red: Boolean get() = this == CHECKING || this == ASK || this == UNSURE
    val grey: Boolean get() = this == MOVING || this == HELD || this == NOT_CHECKED
}

data class Piece(
    val text: String,
    val look: Look? = null,
    val mark: CallMark? = null,
    /** Changed once after listening again: a soft background for a moment. */
    val corrected: Boolean = false,
    /** Heard better by the second engine when the line settled: one soft step, no more. */
    val soft: Boolean = false,
    /** A name that is on the list, and was heard so. Every other name is a word like any other. */
    val known: Boolean = false
)

data class PaintedRow(val lang: String, val pieces: List<Piece>) {
    val text: String get() = pieces.joinToString("") { it.text }
}

/** The small words under the newest line. */
sealed interface LineNote {
    data class Ask(val question: String) : LineNote
    data object Listening : LineNote

    /** The translation says something else. [value] is what was said, when it is one short thing. */
    data class Translation(val value: String?) : LineNote

    /** [value] stayed a guess and has no place in the big row, which would look certain without this. */
    data class NotHeard(val value: String) : LineNote
    data object NotChecked : LineNote

    /** [value]: the new words, when they are other ones than before. */
    data class Clear(val value: String?) : LineNote
}

data class PaintedLine(
    val id: String,
    val mine: Boolean,
    /** Older lines are smaller and dimmer. */
    val old: Boolean,
    /** Taken back: nothing is seen, but its place stays. */
    val gone: Boolean,
    /** Their words (theirs) or what they hear (yours): small and grey. Without words its place stays empty. */
    val small: PaintedRow?,
    /** Your language (theirs) or your own words (yours): big. */
    val big: PaintedRow,
    val note: LineNote?,
    /** The fact that the note names: its question, or the word that was not heard clearly. */
    val named: String? = null
)

/** The line to paint. [uiLang] is the language of the screen, [call] says whether checks run and who speaks what. */
fun paintLine(stored: StoredLine, uiLang: String, call: CallState?, old: Boolean): PaintedLine {
    val line = stored.line
    val shown = line.shown
    val translation = line.translation
    val mine = line.side == "me"
    // Never said after all: nothing is painted for it.
    val facts = line.facts.filter { !it.neverSaid }
    fun has(state: FactState) = facts.any { it.look == state }

    val lang = line.lang ?: line.sideLang ?: call?.sides?.let { if (mine) it.me.lang else it.them.lang }.orEmpty()
    // Half a sentence says so also while nobody checks: "we agree" may have gone on with "but not now".
    val quiet = !line.cut && has(FactState.NOT_CHECKED) && (call?.checks == "paused" || call?.checks == "off")
    // Empty and settled: the line is in the reader's own language. Its words are big, and the second row keeps its place.
    val ownLanguage = translation?.state == "settled" && translation.text.isEmpty()
    val corrected = stored.moments.filterIsInstance<Moment.Corrected>().map { it.factId }
    val better = stored.moments.filterIsInstance<Moment.Soft>().flatMap { it.at }
    val inOrder = facts.sortedByDescending { it.look.red }

    fun placesOf(inTranslation: Boolean, grey: Int): List<Place> = inOrder.mapNotNull { fact ->
        val at = (if (inTranslation) fact.inTranslation else fact.inShown).place() ?: return@mapNotNull null
        val look = if (quiet && fact.look == FactState.NOT_CHECKED) Look.CLEAR else fact.look.paint()
        // Behind the settled part a translation still says what is about to change: the old value wears nothing new.
        if (look == Look.CLEAR && at.last >= grey) return@mapNotNull Place(at, Piece("", Look.MOVING))
        val isThere = look == Look.CLEAR && (if (inTranslation) "translation" else "shown") !in fact.missing
        val wears = Piece(
            text = "",
            // A clear fact is a piece of its own too, so the letters around it do not move when its red line goes.
            look = look,
            mark = if (look == Look.CLEAR) stored.marks[fact.id] else null,
            corrected = isThere && fact.id in corrected,
            soft = !inTranslation && better.any { it.first <= at.last && it.last >= at.first },
            known = isThere && fact.look == FactState.CLEAR && fact.kind == "name" && fact.ref != null
        )
        Place(at, wears)
    }

    val spokenGrey = if (line.moving) shown.stable ?: 0 else Int.MAX_VALUE
    val softly = better.map { Place(it, Piece("", soft = true)) }
    val spoken = PaintedRow(lang, cut(shown.text, placesOf(false, spokenGrey) + softly, spokenGrey))
    val translatedGrey = if (translation?.state == "moving") translation.stable ?: 0 else Int.MAX_VALUE
    val doubts = translation?.doubt.orEmpty()
    val translated = translation?.let {
        val wrong = doubts.mapNotNull { doubt -> doubt.at.place()?.let { at -> Place(at, Piece("", Look.UNSURE)) } }
        PaintedRow(it.lang, cut(it.text, wrong + placesOf(true, translatedGrey), translatedGrey))
    }

    // Theirs is read in the translation, yours in your own words.
    val readsSpoken = mine || translated == null || ownLanguage

    val asked = facts.firstOrNull { it.look == FactState.ASK && it.question != null }
    val canName = asked == null && !has(FactState.CHECKING) && doubts.isEmpty() && !readsSpoken && translation?.state == "settled"
    val unheard = facts.firstOrNull { canName && it.look == FactState.UNSURE && it.inTranslation.place() == null }
        ?.takeIf { it.inShown.place() != null }

    // What the user can do first, then what runs, then what to be careful with.
    fun note(): LineNote? {
        asked?.question?.let { question ->
            return LineNote.Ask(question.meaning?.takeIf { it.lang == uiLang }?.text ?: question.text)
        }
        if (has(FactState.CHECKING)) return LineNote.Listening
        if (doubts.isNotEmpty()) {
            val about = doubts.firstNotNullOfOrNull { doubt -> facts.firstOrNull { it.id == doubt.factId }?.inShown.place() }
            return LineNote.Translation(about?.let(shown.text::words) ?: shown.text.takeIf { it.length <= SHORT })
        }
        unheard?.inShown.place()?.let { return LineNote.NotHeard(shown.text.words(it)) }
        if ((line.cut || has(FactState.NOT_CHECKED)) && !quiet) return LineNote.NotChecked
        val cleared = stored.moments.filterIsInstance<Moment.Cleared>().lastOrNull() ?: return null
        val fact = facts.firstOrNull { it.id == cleared.factId && it.look == FactState.CLEAR } ?: return null
        if (!cleared.changed) return LineNote.Clear(null)
        // "Clear. Now 9,000": the new words of the big row. Nothing until that row has them, never the old ones.
        val at = (if (readsSpoken) fact.inShown else fact.inTranslation).place() ?: return null
        if ((if (readsSpoken) "shown" else "translation") in fact.missing) return null
        if (!readsSpoken && translation?.state != "settled") return null
        return LineNote.Clear((if (readsSpoken) shown.text else translation!!.text).words(at))
    }

    return PaintedLine(
        id = line.id,
        mine = mine,
        old = old,
        gone = stored.gone,
        // An older line in the reader's own language keeps no place for a row that never comes.
        small = if (old && ownLanguage) {
            null
        } else if (readsSpoken) {
            translated
        } else {
            spoken
        },
        big = if (readsSpoken) spoken else translated!!,
        note = if (old || stored.gone) null else note(),
        named = if (old || stored.gone) null else (asked ?: unheard)?.id
    )
}

/** A spoken sentence up to this long stands whole in the note about its translation. */
private const val SHORT = 40

/** The contract's limit for the text of a line, in UTF-16 units. */
private const val LONGEST_LINE = 2_000

private class Place(val at: IntRange, val wears: Piece)

private fun List<Int>?.place(): IntRange? = this?.takeIf { it.size == 2 && it[0] in 0 until it[1] }?.let { it[0] until it[1] }

/** The words at a place; a place that does not fit its text gives what there is of it, never a crash. */
private fun String.words(at: IntRange): String = substring(at.first.coerceAtMost(length), (at.last + 1).coerceAtMost(length))

private fun FactState.paint(): Look = when (this) {
    FactState.HELD -> Look.HELD
    FactState.CLEAR -> Look.CLEAR
    FactState.CHECKING -> Look.CHECKING
    FactState.ASK -> Look.ASK
    FactState.UNSURE -> Look.UNSURE
    FactState.NOT_CHECKED -> Look.NOT_CHECKED
}

/** The text in pieces. Where places meet, the first one given is seen. The rest is settled, and grey from [grey] on. */
private fun cut(text: String, places: List<Place>, grey: Int): List<Piece> {
    val edges = (places.flatMap { listOf(it.at.first, it.at.last + 1) } + grey + text.length).filter { it in 1..text.length }
    val out = ArrayList<Piece>()
    var from = 0
    var before: Any? = null
    for (to in edges.distinct().sorted()) {
        val place = places.firstOrNull { it.at.first <= from && it.at.last + 1 >= to }
        val wears = place?.wears ?: Piece("", if (from >= grey) Look.MOVING else null)
        // A place stays one piece, whatever else begins or ends inside it. Grey is grey, whether a fact stands there or not.
        val same: Any = place?.takeIf { it.wears.look != Look.MOVING } ?: (place != null || from >= grey)
        if (same == before) {
            out[out.lastIndex] = out.last().let { it.copy(text = it.text + text.substring(from, to)) }
        } else {
            out += wears.copy(text = text.substring(from, to))
        }
        before = same
        from = to
    }
    return out
}

/** The places in [after] whose words are not in [before]: whole words, compared letter by letter, meaning nothing. */
internal fun newWords(before: String, after: String): List<IntRange> {
    // Longer than the contract allows: the table below would grow with the product of both, for a moment nobody needs.
    if (maxOf(before.length, after.length) > LONGEST_LINE) return emptyList()
    val old = WORD.findAll(before).map { it.value }.toList()
    val now = WORD.findAll(after).toList()
    // shared[i][j]: how many words the two texts have in common, in order, from word i of the new and j of the old one.
    val shared = Array(now.size + 1) { IntArray(old.size + 1) }
    for (i in now.indices.reversed()) {
        for (j in old.indices.reversed()) {
            shared[i][j] = if (now[i].value == old[j]) shared[i + 1][j + 1] + 1 else maxOf(shared[i + 1][j], shared[i][j + 1])
        }
    }
    val places = ArrayList<IntRange>()
    var j = 0
    var open = false
    for ((i, word) in now.withIndex()) {
        while (j < old.size && old[j] != word.value && shared[i][j + 1] >= shared[i + 1][j]) j++
        val known = j < old.size && old[j] == word.value
        when {
            known -> j++

            // New words side by side are one place.
            open -> places[places.lastIndex] = places.last().first..word.range.last

            else -> places += word.range
        }
        open = !known
    }
    return places
}

private val WORD = Regex("\\S+")
