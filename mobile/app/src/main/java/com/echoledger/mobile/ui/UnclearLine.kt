package com.echoledger.mobile.ui

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.sizeIn
import androidx.compose.foundation.layout.wrapContentSize
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.compositionLocalOf
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.layout.FirstBaseline
import androidx.compose.ui.layout.LastBaseline
import androidx.compose.ui.layout.layout
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.style.TextDecoration
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.R
import com.echoledger.mobile.core.TranscriptText
import com.echoledger.mobile.core.Uncertain
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.madad.strips
import com.echoledger.mobile.madad.wave
import com.echoledger.mobile.ui.design.UrduNastaliq
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlin.math.ceil

/*
 * What stays unclear in a saved recording, on both transcript pages: only words have the sign, the wave of a live call, and their
 * letters keep their colour. A line that is unclear as a whole says it in small words, and can be heard again, slower.
 */

/** The wave under each of [words] of the laid-out text, on every row it spans. Urdu letters reach deep under their row. */
internal fun DrawScope.unsureWaves(layout: TextLayoutResult?, words: List<IntRange>, colour: Color) {
    layout ?: return
    val near = EchoTokens.Phone.callMarkGap.toPx()
    val style = layout.layoutInput.style
    val gap = if (style.fontFamily == UrduNastaliq) maxOf(near, style.fontSize.toPx() * EchoTokens.Phone.callMarkDeepUrdu) else near
    for (word in words) for (row in layout.strips(word.first, word.last + 1)) wave(row, row.base + gap, colour)
}

/** A view's line without the brackets of its "[?word]" marks, and where those words stand in it. */
internal fun unsureParts(line: String): Pair<String, List<IntRange>> {
    val text = StringBuilder()
    val words = mutableListOf<IntRange>()
    var at = 0
    for (mark in TranscriptText.MARKED.findAll(line)) {
        text.append(line, at, mark.range.first)
        words += text.length until text.length + mark.groupValues[1].length
        text.append(mark.groupValues[1])
        at = mark.range.last + 1
    }
    return text.append(line, at, line.length).toString() to words
}

/** Hears a line of the recording page again, slower. Null: the page has no player. */
internal val LocalListenAgain = compositionLocalOf<((SegmentDto) -> Unit)?> { null }

/** Something on this line stays unclear, as it is shown now: in its own words, or in those of a [view]. */
internal fun isUnclear(segment: SegmentDto, view: String?): Boolean =
    if (view == null) segment.uncertain || Uncertain.hasWords(segment) else TranscriptText.MARKED.containsMatchIn(view)

/** Under a line with something unclear on it. [onAgain] is null while there is no sound to hear. */
@Composable
internal fun UnclearNote(segment: SegmentDto, view: String?, style: TextStyle, colour: Color, onAgain: (() -> Unit)?) {
    val whole = segment.uncertain && view == null
    if (!isUnclear(segment, view) || (!whole && onAgain == null)) return
    FlowRow(
        Modifier.asHighAsNote(style),
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
        itemVerticalAlignment = Alignment.CenterVertically
    ) {
        if (whole) Text(stringResource(R.string.v2_rec_not_clear), style = style, color = colour)
        if (onAgain != null) {
            Text(
                stringResource(R.string.v2_rec_listen_again),
                style = style.copy(textDecoration = TextDecoration.Underline),
                color = colour,
                modifier = Modifier
                    .sizeIn(minWidth = EchoTokens.Layout.controlTouchMin, minHeight = EchoTokens.Layout.controlTouchMin)
                    .clickable(role = Role.Button, onClick = onAgain)
                    .wrapContentSize(Alignment.CenterStart)
            )
        }
    }
}

/** Buttons as large as a finger needs go over the edges of a row of small words, which is no higher than a note in [style]. */
internal fun Modifier.asHighAsNote(style: TextStyle) = layout { measurable, constraints ->
    val placeable = measurable.measure(constraints)
    val over = (minOf(EchoTokens.Layout.controlTouchMin.roundToPx(), placeable.height) - rowOf(style)).coerceAtLeast(0)
    layout(placeable.width, placeable.height - over) { placeable.place(0, -over / 2) }
}

/**
 * The same for one text that is a button itself: with large letters it takes several lines, and each has its room. Only what is
 * left above and below them goes over the edges.
 */
internal fun Modifier.asHighAsItsWords(style: TextStyle) = layout { measurable, constraints ->
    val placeable = measurable.measure(constraints)
    val words = rowOf(style) + placeable[LastBaseline] - placeable[FirstBaseline]
    val over = (placeable.height - words).coerceAtLeast(0)
    layout(placeable.width, placeable.height - over) { placeable.place(0, -over / 2) }
}

/** How high a row of small words in [style] is. */
private fun Density.rowOf(style: TextStyle): Int {
    val line = style.lineHeight
    val words = when {
        line.isEm -> style.fontSize.toPx() * line.value
        line.isSp -> line.toPx()
        else -> 0f
    }
    return maxOf(EchoTokens.Phone.callNoteRoom.roundToPx(), ceil(words).toInt())
}
