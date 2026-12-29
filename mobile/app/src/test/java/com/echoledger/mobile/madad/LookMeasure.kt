package com.echoledger.mobile.madad

import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.layout.LayoutInfo
import androidx.compose.ui.layout.findRootCoordinates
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
            listOfNotNull(newest?.let(::inSight))
    }

    /** Whether [words] stand on the screen. */
    fun reads(words: String): Boolean = texts().any { words.bare() in it.words() }

    /** Whether [words] stand there as a text of their own: "Ask", and not the one in "Ask again". */
    fun readsAlone(words: String): Boolean = texts().any { it.words() == words.bare() }

    /** A line on the screen: how high it is with everything that belongs to it, and where its words stand. */
    class Place(val height: Int, val words: Map<String, Offset>)

    /** The lines in sight, the oldest first. */
    fun places(call: CallNow): Map<String, Place> {
        // A row that has left the list may wait beside it for a while, where it stood last: nobody sees it.
        val texts = captions().filter { !it.boundsInRoot.isEmpty }
        return call.lines.filter { !it.gone }.mapNotNull { (line) ->
            val both = listOfNotNull(line.shown.text, line.translation?.text).map { it.bare() }.filter { it.isNotEmpty() }
            val nodes = both.mapNotNull { words -> texts.lastOrNull { it.words() == words } }
            val whole = nodes.firstOrNull()?.parent ?: return@mapNotNull null
            line.id to Place(whole.size.height, nodes.associate { it.words() to it.box().topLeft })
        }.toMap()
    }

    /** What the other lines did when [changed] did: those above give way by what it has grown, those below stay. */
    fun moved(before: Map<String, Place>, after: Map<String, Place>, changed: String): List<String> {
        val was = before[changed] ?: return emptyList()
        val grown = (after[changed] ?: return listOf("NOT THERE ANY MORE: the line that changed")).height - was.height
        val at = before.keys.indexOf(changed)
        return before.entries.flatMapIndexed { index, (line, place) ->
            val right = if (index < at) -grown else 0
            place.words.mapNotNull { (words, old) ->
                val moved = (after[line]?.words?.get(words) ?: return@mapNotNull null) - old
                val wrong = index != at && (abs(moved.y - right) > 1 || abs(moved.x) > 1)
                if (wrong) "MOVED by $moved, not by $right: $words" else null
            }
        }
    }

    private fun texts() = nodes(SemanticsMatcher.keyIsDefined(SemanticsActions.GetTextLayoutResult), unmerged = true)

    /** The words of the list alone. What the help says to say can be the same words, and it stays where it is. */
    private fun captions() = texts().filter { text ->
        generateSequence(text.parent) { it.parent }.any { SemanticsActions.ScrollToIndex in it.config }
    }

    private fun SemanticsNode.words() = laid()?.layoutInput?.text?.text.orEmpty().bare()

    private fun nodes(what: SemanticsMatcher, unmerged: Boolean = false) =
        compose.onAllNodes(what, useUnmergedTree = unmerged).fetchSemanticsNodes().filter { it.layoutInfo.stands() }

    /** On the screen with all it stands in: a row that a list has only got ready says of its own words that they are placed. */
    private fun LayoutInfo.stands() = generateSequence(this) { it.parentInfo }.all { it.isPlaced }

    private fun text(node: SemanticsNode): List<String> {
        val laid = node.laid() ?: return emptyList()
        val words = laid.layoutInput.text.text
        if (laid.cut()) return listOf("CUT: $words")
        return NUMBER.findAll(words).filterNot { whole(laid, it.range) }.map { "NUMBER ${it.value} in: $words" }.toList()
    }

    /**
     * More than its place holds. A last pixel is only how a size was rounded: Arabic letters have one more now and then. The
     * lines themselves are measured: the paragraph around a plain text says how much room it was offered, not what it took.
     */
    private fun TextLayoutResult.cut() = multiParagraph.didExceedMaxLines || (0 until lineCount).any(::isLineEllipsized) ||
        multiParagraph.height > size.height + 1 || (0 until lineCount).any { getLineRight(it) - getLineLeft(it) > size.width + 1 }

    /** All on one line, and each sign to the right of the one before it: so is a number read in Arabic and Urdu too. */
    private fun whole(laid: TextLayoutResult, range: IntRange): Boolean {
        val boxes = range.map(laid::getBoundingBox)
        return range.map(laid::getLineForOffset).distinct().size == 1 &&
            boxes.zipWithNext().all { (one, next) -> next.left >= one.left && next.right > one.left }
    }

    private fun place(node: SemanticsNode, root: IntSize): String? {
        val at = node.box()
        val around = generateSequence(node) { it.parent }.toList()
        val aside = around.none { SemanticsProperties.HorizontalScrollAxisRange in it.config }
        val below = around.none { SemanticsProperties.VerticalScrollAxisRange in it.config }
        return when {
            aside && (at.left < -1 || at.right > root.width + 1) ->
                "BESIDE THE SCREEN, at ${at.left}, ${node.size.width} wide: ${node.reads()}"

            below && (at.top < -1 || at.bottom > root.height + 1) -> "UNDER THE EDGE: ${node.reads()}"

            else -> null
        }
    }

    /**
     * Where it is drawn, on the screen or beside it. Not `positionInRoot`: a row that a list uses again for another line may
     * still name the place of the line before.
     */
    private fun SemanticsNode.box(): Rect {
        val all = layoutInfo.getModifierInfo().map { it.coordinates } + layoutInfo.coordinates
        val own = all.lastOrNull { it.size == size } ?: layoutInfo.coordinates
        return own.findRootCoordinates().localBoundingBoxOf(own, clipBounds = false)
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

    private fun inSight(newest: String): String? {
        val node = captions().lastOrNull { it.words() == newest.bare() } ?: return "NOT THERE: $newest"
        val seen = node.boundsInRoot.height
        return "NOT WHOLE IN SIGHT, $seen of ${node.size.height}: $newest".takeIf { seen < node.size.height - 1 }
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
