package com.echoledger.mobile.captions

/**
 * One caption line and the rules that keep it calm: the engine changes its mind many times a second, and the reader must
 * not see that. The same rules and answers as the Python reference (caption_line.py) and its Rust port; the tests compare
 * with Python's own answers.
 *
 * 1. Only whole words are shown ([wholeWords] joins the engine's small pieces).
 * 2. New words appear at once at the end of the line.
 * 3. The last two words may still change at once: the person is still saying them.
 * 4. A word further back changes only when the engine has said the new word in two messages in a row, or made it final.
 * 5. While the person speaks, the line never gets shorter. Extra old words leave only when the line is final.
 * 6. A final word changes at most twice: once when the line settles ([settle]) and once after "listen again" ([correct]).
 *
 * Rule 7 (a key fact stays grey until the second ear has answered) is not here: [Word.held] and [Word.red] are carried,
 * and nothing in these rules sets or reads them. Rule 8 (painting at most 12 times a second) is [PaintLimit].
 *
 * Each call returns what changed on the line. One line belongs to one thread at a time; it knows no clock and no screen.
 */
class CaptionLine {
    /**
     * The words now. The list is replaced, never changed in place, so a view can keep the one it got. The line's owner may
     * put marks on words ([Word.held], [Word.red]) by setting a new list.
     */
    var words: List<Word> = emptyList()

    /** The line is finished: [update] does nothing any more. */
    var closed = false
        private set
    var settled = false
        private set

    /** Words that changed while they were one of the last two. */
    var changesAtEnd = 0
        private set

    /** Words that changed further back: this is what makes people tired. */
    var changesBehind = 0
        private set

    /** The words as one text. */
    fun text(): String = words.joinToString(" ") { it.text }

    /**
     * One engine message: [final] is all final words of this line so far, [moving] the engine's present guess for the rest,
     * and [done] says that the line is finished.
     */
    fun update(final: List<String>, moving: List<String>, done: Boolean = false): List<Op> {
        if (closed) return emptyList()
        val ops = mutableListOf<Op>()
        val line = words.toMutableList()
        val new = final + moving
        for ((i, text) in new.withIndex()) {
            val isFinal = i < final.size || done
            if (i >= line.size) { // rule 2
                line += Word(text, isFinal)
                ops += Op.Add(i, text)
                continue
            }
            val w = line[i]
            val nearEnd = i >= line.size - 2
            when {
                // Rule 6: the engine may not change it any more.
                w.final -> Unit

                w.text == text -> line[i] = w.copy(final = isFinal, wish = null)

                // Rules 3 and 4.
                isFinal || nearEnd || w.wish == text -> {
                    line[i] = w.copy(text = text, final = isFinal, wish = null)
                    ops += Op.Change(i, w.text, text)
                    if (nearEnd) changesAtEnd++ else changesBehind++
                }

                else -> line[i] = w.copy(wish = text)
            }
        }
        if (done) {
            // Rule 5: extra old words leave only now, from the end.
            for (i in line.lastIndex downTo new.size) ops += Op.Remove(i, line.removeAt(i).text)
            closed = true
        }
        words = line
        return ops
    }

    /**
     * The line is finished and the second ear has answered with [words]: grey becomes white. Only words that differ change,
     * once, in one soft step. Words are matched, not counted, so one extra word does not move the whole line.
     */
    fun settle(words: List<String>): List<Op> {
        if (settled) return emptyList()
        settled = true
        closed = true
        val old = this.words.map { it.text }
        this.words = words.map { Word(it, final = true) }
        return SequenceMatcher(old, words).getOpcodes().filter { it.tag != Tag.Equal }
            .map { Op.Settle(it.tag, old.slice(it.i1 until it.i2), words.slice(it.j1 until it.j2)) }
    }

    /**
     * After "listen again". Works once for each word. A position that is not on the line changes nothing (Python stops with
     * an error there, and counts a negative one from the end).
     */
    fun correct(i: Int, text: String): List<Op> {
        val w = words.getOrNull(i) ?: return emptyList()
        if (w.corrected || w.text == text) return emptyList()
        words = words.toMutableList().also { it[i] = w.copy(text = text, corrected = true) }
        return listOf(Op.Correct(i, w.text, text))
    }
}

/** One word on the line. */
data class Word(
    val text: String,
    /** The engine made it final: the engine may not change it any more (rule 6). */
    val final: Boolean = false,
    /** A key fact that waits for the second ear: grey. Not set by these rules. */
    val held: Boolean = false,
    /** Not set by these rules. */
    val red: Boolean = false,
    /** Changed once after "listen again"; it never changes again that way. */
    val corrected: Boolean = false,
    /** What the engine says now for a word further back, seen once (rule 4). */
    val wish: String? = null
)

/** A change the window must paint; `i` is the word's position on the line. */
sealed interface Op {
    data class Add(val i: Int, val text: String) : Op
    data class Change(val i: Int, val old: String, val new: String) : Op
    data class Remove(val i: Int, val text: String) : Op

    /** The line settled: the [old] words become the [new] ones in one soft step. Like the Python's, it has no position. */
    data class Settle(val tag: Tag, val old: List<String>, val new: List<String>) : Op
    data class Correct(val i: Int, val old: String, val new: String) : Op
}

/** One engine message for a line, as [CaptionLine.update] takes it. */
data class Message(val final: List<String>, val moving: List<String>, val done: Boolean = false)

/**
 * The engine sends small pieces, each with whether it is final: " thou", "sand", " ri". A piece that starts with a space
 * starts a new word. A word is final only when every piece of it is final and the next word has started. Returns the final
 * words and the moving ones; the last word is always moving, even when it is only half a word.
 */
fun wholeWords(pieces: List<Pair<String, Boolean>>): Pair<List<String>, List<String>> {
    val words = mutableListOf<Pair<String, Boolean>>()
    for ((text, final) in pieces) {
        if (words.isEmpty() || (text.isNotEmpty() && isPySpace(text[0]))) words += "" to true
        val (word, allFinal) = words[words.lastIndex]
        words[words.lastIndex] = word + text.trim(::isPySpace) to (allFinal && final)
    }
    words.removeAll { (word, _) -> word.isEmpty() }
    var n = 0
    while (n < words.size - 1 && words[n].second) n++
    val texts = words.map { (word, _) -> word }
    return texts.take(n) to texts.drop(n)
}

/** How many words behind the last two would change if the window simply showed every message. */
fun withoutRules(messages: List<Message>): Int {
    var shown = emptyList<String>()
    var behind = 0
    for (m in messages) {
        val new = m.final + m.moving
        behind += shown.dropLast(2).withIndex().count { (i, word) -> new.getOrNull(i) != word }
        shown = new
    }
    return behind
}

/**
 * Python's `str.isspace()` for one character (Unicode category Zs, or bidirectional class WS, B or S). Written out: Kotlin's
 * isWhitespace() leaves out U+0085, and its answer comes from the phone's own Unicode tables.
 */
internal fun isPySpace(c: Char): Boolean = when (c) {
    in '\t'..'\r', in '\u001c'..' ', '\u0085', '\u00a0', '\u1680', in '\u2000'..'\u200a' -> true
    '\u2028', '\u2029', '\u202f', '\u205f', '\u3000' -> true
    else -> false
}

/** What one stretch of an opcode list does. */
enum class Tag { Replace, Delete, Insert, Equal }

/** `a[i1 until i2]` becomes `b[j1 until j2]`. */
internal data class Opcode(val tag: Tag, val i1: Int, val i2: Int, val j1: Int, val j2: Int)

/** `a[i until i + size]` is the same as `b[j until j + size]`. */
internal data class Match(val i: Int, val j: Int, val size: Int)

/**
 * Python's `difflib.SequenceMatcher(None, a, b, autojunk=False)`, written again step by step so the answers are the same,
 * ties included. Only that setting is here: no junk test, and popular words are never left out.
 */
internal class SequenceMatcher<T>(private val a: List<T>, private val b: List<T>) {
    /** For each word of [b], where it stands in [b], in rising order. */
    private val b2j: Map<T, List<Int>> = b.indices.groupBy { b[it] }

    /**
     * The longest matching block in `a[alo until ahi]` and `b[blo until bhi]`. Of all longest blocks it is the one that
     * starts first in [a], and of those the one that starts first in [b]. No match gives (alo, blo, 0).
     */
    fun findLongestMatch(alo: Int, ahi: Int, blo: Int, bhi: Int): Match {
        var besti = alo
        var bestj = blo
        var bestsize = 0
        // j2len[j] = the length of the longest match that ends with a[i - 1] and b[j].
        var j2len = emptyMap<Int, Int>()
        for (i in alo until ahi) {
            val newj2len = HashMap<Int, Int>()
            for (j in b2j[a[i]].orEmpty()) {
                if (j < blo) continue
                if (j >= bhi) break
                val k = (j2len[j - 1] ?: 0) + 1
                newj2len[j] = k
                if (k > bestsize) {
                    besti = i - k + 1
                    bestj = j - k + 1
                    bestsize = k
                }
            }
            j2len = newj2len
        }
        // Python then grows the block over equal neighbours. With no junk and nothing left out this never finds any, but it
        // stays, so the steps are difflib's.
        while (besti > alo && bestj > blo && a[besti - 1] == b[bestj - 1]) {
            besti--
            bestj--
            bestsize++
        }
        while (besti + bestsize < ahi && bestj + bestsize < bhi && a[besti + bestsize] == b[bestj + bestsize]) bestsize++
        return Match(besti, bestj, bestsize)
    }

    /** The matching blocks, rising in [a] and [b], ending with (a.size, b.size, 0). Blocks that touch are joined. */
    fun getMatchingBlocks(): List<Match> {
        val queue = ArrayDeque(listOf(listOf(0, a.size, 0, b.size)))
        val blocks = mutableListOf<Match>()
        while (queue.isNotEmpty()) {
            val (alo, ahi, blo, bhi) = queue.removeLast()
            val found = findLongestMatch(alo, ahi, blo, bhi)
            val (i, j, k) = found
            if (k > 0) {
                blocks += found
                if (alo < i && blo < j) queue += listOf(alo, i, blo, j)
                if (i + k < ahi && j + k < bhi) queue += listOf(i + k, ahi, j + k, bhi)
            }
        }
        blocks.sortWith(compareBy(Match::i, Match::j, Match::size))
        val joined = mutableListOf<Match>()
        var last = Match(0, 0, 0)
        for (next in blocks) {
            if (last.i + last.size == next.i && last.j + last.size == next.j) {
                last = last.copy(size = last.size + next.size)
            } else {
                if (last.size > 0) joined += last
                last = next
            }
        }
        if (last.size > 0) joined += last
        joined += Match(a.size, b.size, 0)
        return joined
    }

    /** How to turn [a] into [b], as Python's `get_opcodes()`. */
    fun getOpcodes(): List<Opcode> {
        val opcodes = mutableListOf<Opcode>()
        var i = 0
        var j = 0
        for ((ai, bj, size) in getMatchingBlocks()) {
            when {
                i < ai && j < bj -> opcodes += Opcode(Tag.Replace, i, ai, j, bj)
                i < ai -> opcodes += Opcode(Tag.Delete, i, ai, j, bj)
                j < bj -> opcodes += Opcode(Tag.Insert, i, ai, j, bj)
            }
            i = ai + size
            j = bj + size
            if (size > 0) opcodes += Opcode(Tag.Equal, ai, i, bj, j)
        }
        return opcodes
    }
}
