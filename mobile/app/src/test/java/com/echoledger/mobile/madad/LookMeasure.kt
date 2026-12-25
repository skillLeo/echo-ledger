package com.echoledger.mobile.madad

import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.toSize
import kotlin.math.abs

/**
 * What an eye would find wrong on a screen, measured: words cut off, a number in two pieces or turned around, something
 * beside the screen or under its edge, a button too small, without a name or on top of another one. The words of a screen are
 * not checked here: that is for somebody who reads the language.
 */
internal class LookMeasure(private val compose: ComposeTestRule) {
    private val density get() = compose.density.density

    /** [newest]: the text that must stay whole in sight, whatever else is open. */
    fun findings(newest: String? = null): List<String> {
        val texts = texts()
        val taps = nodes(hasClickAction())
        val root = compose.onRoot().fetchSemanticsNode().size
        return texts.flatMap(::text) +
            (texts + taps).distinctBy { it.id }.mapNotNull { place(it, root) } +
            taps.flatMap(::tap) +
            onTop(taps) +
            listOfNotNull(newest?.let { inSight(it, texts) })
    }

    /** Whether [words] stand on the screen. */
    fun reads(words: String): Boolean = texts().any { words.bare() in it.words() }

    /** Where the words of each line stand, by the line and what they say. */
    fun places(call: CallNow): Map<String, Map<String, Rect>> {
        val texts = texts()
        return call.lines.filter { !it.gone }.associate { (line) ->
            val both = listOfNotNull(line.shown.text, line.translation?.text).map { it.bare() }.filter { it.isNotEmpty() }
            val nodes = both.associateWith { words -> texts.lastOrNull { it.words() == words } }
            line.id to nodes.mapNotNull { (words, node) -> node?.let { words to Rect(it.positionInRoot, it.size.toSize()) } }.toMap()
        }
    }

    /** What another line did when [changed] did: it may give way by the rows that line has got more, and by nothing else. */
    fun moved(before: Map<String, Map<String, Rect>>, after: Map<String, Map<String, Rect>>, changed: String): List<String> {
        fun rows(at: Map<String, Map<String, Rect>>) = at[changed].orEmpty().values.sumOf { it.height.toDouble() }.toFloat()
        val more = rows(after) - rows(before)
        return before.filterKeys { it != changed }.flatMap { (line, places) ->
            places.mapNotNull { (words, was) ->
                val now = after[line]?.get(words) ?: return@mapNotNull null
                val moved = now.topLeft - was.topLeft
                "MOVED by $moved, not by ${-more}: $words".takeIf { abs(moved.y + more) > 1 || abs(moved.x) > 1 }
            }
        }
    }

    private fun texts() = nodes(SemanticsMatcher.keyIsDefined(SemanticsActions.GetTextLayoutResult), unmerged = true)

    private fun SemanticsNode.words() = laid()?.layoutInput?.text?.text.orEmpty().bare()

    private fun nodes(what: SemanticsMatcher, unmerged: Boolean = false) =
        compose.onAllNodes(what, useUnmergedTree = unmerged).fetchSemanticsNodes()

    private fun text(node: SemanticsNode): List<String> {
        val laid = node.laid() ?: return emptyList()
        val words = laid.layoutInput.text.text
        if (laid.hasVisualOverflow || (0 until laid.lineCount).any(laid::isLineEllipsized)) return listOf("CUT: $words")
        return NUMBER.findAll(words).filterNot { whole(laid, it.range) }.map { "NUMBER ${it.value} in: $words" }.toList()
    }

    /** All on one line, and each sign to the right of the one before it: so is a number read in Arabic and Urdu too. */
    private fun whole(laid: TextLayoutResult, range: IntRange): Boolean {
        val boxes = range.map(laid::getBoundingBox)
        return range.map(laid::getLineForOffset).distinct().size == 1 &&
            boxes.zipWithNext().all { (one, next) -> next.left >= one.left && next.right > one.left }
    }

    private fun place(node: SemanticsNode, root: IntSize): String? {
        val at = node.positionInRoot
        val around = generateSequence(node) { it.parent }.toList()
        val aside = around.none { SemanticsProperties.HorizontalScrollAxisRange in it.config }
        val below = around.none { SemanticsProperties.VerticalScrollAxisRange in it.config }
        return when {
            aside && (at.x < -1 || at.x + node.size.width > root.width + 1) -> "BESIDE THE SCREEN: ${node.reads()}"
            below && (at.y < -1 || at.y + node.size.height > root.height + 1) -> "UNDER THE EDGE: ${node.reads()}"
            else -> null
        }
    }

    private fun tap(node: SemanticsNode): List<String> {
        val finger = FINGER_DP * density - 1
        return listOfNotNull(
            "SMALL: ${node.reads()} ${node.size}".takeIf { node.size.width < finger || node.size.height < finger },
            "NO NAME: a button at ${node.boundsInRoot}".takeIf { node.reads().isBlank() }
        )
    }

    private fun onTop(taps: List<SemanticsNode>): List<String> = taps.flatMapIndexed { index, one ->
        taps.drop(index + 1).filter { other ->
            val both = one.boundsInRoot.intersect(other.boundsInRoot)
            both.width > 1 && both.height > 1 && !one.holds(other) && !other.holds(one)
        }.map { "ON TOP OF EACH OTHER: ${one.reads()} and ${it.reads()}" }
    }

    private fun inSight(newest: String, texts: List<SemanticsNode>): String? {
        val node = texts.lastOrNull { it.words() == newest.bare() } ?: return "NOT THERE: $newest"
        return "NOT WHOLE IN SIGHT: $newest".takeIf { node.boundsInRoot.height < node.size.height - 1 }
    }

    private fun SemanticsNode.holds(other: SemanticsNode) = generateSequence(other.parent) { it.parent }.any { it.id == id }

    private fun SemanticsNode.laid(): TextLayoutResult? = mutableListOf<TextLayoutResult>().also {
        config.getOrNull(SemanticsActions.GetTextLayoutResult)?.action?.invoke(it)
    }.firstOrNull()

    private fun SemanticsNode.reads(): String = (
        config.getOrNull(SemanticsProperties.Text).orEmpty().map { it.text } +
            config.getOrNull(SemanticsProperties.ContentDescription).orEmpty()
        ).joinToString(" ")

    /** Without the invisible marks around numbers and names, which only the painting adds. */
    private fun String.bare() = filterNot { it in '\u2066'..'\u2069' || it == '\u200E' || it == '\u200F' }.replace('\u00A0', ' ').trim()

    private companion object {
        const val FINGER_DP = 48

        /** Two digits or more with what stands inside a price, a time or a date. */
        val NUMBER = Regex("""\p{Nd}(?:[\p{Nd},.:/٬٫-]*\p{Nd})""")
    }
}
