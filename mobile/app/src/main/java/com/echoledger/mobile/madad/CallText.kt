package com.echoledger.mobile.madad

import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.text.BasicText
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.CacheDrawScope
import androidx.compose.ui.draw.DrawResult
import androidx.compose.ui.draw.drawWithCache
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.PathEffect
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import com.echoledger.mobile.ui.design.Inter
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/*
 * Words of a call on the screen: in the letters and the direction of their own language, with the look each piece has
 * (docs/MADAD_CONTRACT.md section 5). A look changes the colour and what is drawn under the word, never its width or its
 * weight, so no word moves when it becomes clear.
 */

/** Words with one look, such as a sentence to say. */
@Composable
internal fun Said(
    text: String,
    language: String,
    style: TextStyle,
    color: Color,
    modifier: Modifier = Modifier,
    align: TextAlign = TextAlign.Start,
    maxLines: Int = Int.MAX_VALUE,
    letters: Letters = Letters.of(language)
) {
    val row = remember(text, language) { PaintedRow(language, listOf(Piece(text))) }
    Said(row, style, color, modifier, align, maxLines, letters = letters)
}

/** Letters so large that what else stands beside words has to go under them. */
@Composable
internal fun largeLetters(): Boolean = LocalDensity.current.fontScale >= LARGE_LETTERS

private const val LARGE_LETTERS = 1.5f

/** The screen's own words (a title, a label, a value, a button), in the plain letters of its language. */
@Composable
internal fun Word(
    text: String,
    style: TextStyle,
    color: Color,
    modifier: Modifier = Modifier,
    align: TextAlign = TextAlign.Start,
    maxLines: Int = Int.MAX_VALUE,
    language: String = CallLook.words.code
) = Said(text, language, style, color, modifier, align, maxLines, Letters.plain(language))

/** A row in pieces. [fine]: small words, whose marks are thinner and closer. */
@Composable
internal fun Said(
    row: PaintedRow,
    style: TextStyle,
    color: Color,
    modifier: Modifier = Modifier,
    align: TextAlign = TextAlign.Start,
    maxLines: Int = Int.MAX_VALUE,
    fine: Boolean = false,
    letters: Letters = Letters.of(row.lang),
    /** A tap on the words: the letter of the row it was on, null beside them. */
    onPress: ((Int?) -> Unit)? = null
) {
    val look = CallLook.colors
    val drawn = remember(row, letters, look) { draw(row, letters, look) }
    var laid by remember { mutableStateOf<TextLayoutResult?>(null) }
    val marks = if (drawn.marks.isEmpty()) {
        Modifier
    } else {
        Modifier.drawWithCache { marksUnder(laid, drawn.marks, letters, look, fine) }
    }
    val press by rememberUpdatedState(onPress)
    val presses = if (onPress == null) {
        Modifier
    } else {
        Modifier.pointerInput(drawn) { detectTapGestures { at -> press?.invoke(laid?.letterAt(at)?.let(drawn.row::own)) } }
    }
    BasicText(
        text = drawn.text,
        modifier = modifier.then(marks).then(presses),
        style = letters.of(style, row.lang).copy(color = color, textAlign = align),
        onTextLayout = { if (drawn.marks.isNotEmpty() || onPress != null) laid = it },
        overflow = if (maxLines == Int.MAX_VALUE) TextOverflow.Clip else TextOverflow.Ellipsis,
        maxLines = maxLines
    )
}

/** A piece that has something under or behind it, with its place in the drawn text. */
private class Marked(val from: Int, val to: Int, val piece: Piece)

private class DrawnText(val text: AnnotatedString, val marks: List<Marked>, val row: DrawnRow)

/** The letter under a finger. */
private fun TextLayoutResult.letterAt(at: Offset): Int? {
    val near = getOffsetForPosition(at)
    return listOf(near, near - 1).firstOrNull { it in 0 until layoutInput.text.length && getBoundingBox(it).contains(at) }
}

/** The letters a row is drawn with, and so what is measured where its width decides something. */
internal fun DrawnRow.inItsLetters(letters: Letters): AnnotatedString = buildAnnotatedString {
    append(unbroken())
    // Digits and Latin words keep their own face inside Arabic and Urdu, and an Arabic name its own in a Latin row.
    for (run in runs) addStyle(SpanStyle(fontFamily = Inter), run.first, run.last + 1)
    if (!letters.rtl) {
        for (run in ARABIC_RUN.findAll(text)) addStyle(SpanStyle(fontFamily = PlexArabic), run.range.first, run.range.last + 1)
    }
}

private fun draw(row: PaintedRow, letters: Letters, look: CallColors): DrawnText {
    val drawn = drawnRow(row.text, letters.rtl)
    val marks = ArrayList<Marked>()
    val text = buildAnnotatedString {
        append(drawn.inItsLetters(letters))
        var at = 0
        for (piece in row.pieces) {
            val from = drawn.place(at)
            at += piece.text.length
            val to = drawn.place(at)
            if (from == to) continue
            piece.ink(look)?.let { addStyle(SpanStyle(color = it), from, to) }
            if (piece.look?.red == true || piece.mark != null || piece.corrected || piece.known) marks += Marked(from, to, piece)
        }
    }
    return DrawnText(text, marks, drawn)
}

/** The colour of a piece; null is the row's own. A red word is red before anything else: nobody knows yet what was said. */
private fun Piece.ink(look: CallColors): Color? = when {
    this.look?.red == true -> look.app.danger
    this.look?.grey == true -> look.app.textSecondary
    mark == CallMark.DIFF -> look.app.warning
    mark == CallMark.HINT -> look.app.accentText
    mark == CallMark.AGREED -> look.app.success
    else -> null
}

/** The part of a piece that stands on one line of the screen. */
internal class Strip(val left: Float, val right: Float, val base: Float)

internal fun TextLayoutResult.strips(from: Int, to: Int): List<Strip> {
    val end = minOf(to, layoutInput.text.length)
    if (from >= end) return emptyList()
    return (getLineForOffset(from)..getLineForOffset(end - 1)).mapNotNull { line ->
        var left = Float.POSITIVE_INFINITY
        var right = Float.NEGATIVE_INFINITY
        for (i in maxOf(from, getLineStart(line)) until minOf(end, getLineEnd(line, visibleEnd = true))) {
            val box = getBoundingBox(i)
            if (box.width > 0f) {
                left = minOf(left, box.left)
                right = maxOf(right, box.right)
            }
        }
        if (left < right) Strip(left, right, getLineBaseline(line)) else null
    }
}

private fun CacheDrawScope.marksUnder(
    laid: TextLayoutResult?,
    marks: List<Marked>,
    letters: Letters,
    look: CallColors,
    fine: Boolean
): DrawResult {
    laid ?: return onDrawBehind { }
    val size = laid.layoutInput.style.fontSize.toPx()
    val close = (if (fine) EchoTokens.Phone.callMarkGapSmall else EchoTokens.Phone.callMarkGap).toPx()
    // Urdu letters reach deep under their line.
    val gap = if (letters == Letters.URDU) maxOf(close, size * EchoTokens.Phone.callMarkDeepUrdu) else close
    val strips = marks.flatMap { mark -> laid.strips(mark.from, mark.to).map { mark.piece to it } }
    return onDrawBehind {
        for ((piece, place) in strips) {
            val under = place.base + gap
            if (piece.corrected) changed(place, size, gap, look.changed)
            when {
                piece.look?.red == true -> wave(place, under, look.app.danger)
                piece.mark == CallMark.DIFF -> line(place, under, look.app.warning, thick = !fine)
                piece.mark == CallMark.HINT -> line(place, under, look.app.accentText, thick = false)
                piece.mark == CallMark.AGREED -> ticks(place, under, look.app.success)
                piece.known -> dots(place, under, look.app.textSecondary)
            }
        }
    }
}

/** Red words have a wave: the colour is never the only sign. */
internal fun DrawScope.wave(place: Strip, y: Float, color: Color) {
    val width = EchoTokens.Phone.callMarkWave.toPx()
    val half = EchoTokens.Phone.callMarkWaveLength.toPx() / 2
    val path = Path().apply {
        moveTo(place.left, y)
        var x = place.left
        var rise = -width * 2
        while (x < place.right) {
            val next = minOf(x + half, place.right)
            quadraticTo((x + next) / 2, y + rise, next, y)
            x = next
            rise = -rise
        }
    }
    drawPath(path, color, style = Stroke(width, cap = StrokeCap.Round))
}

private fun DrawScope.line(place: Strip, y: Float, color: Color, thick: Boolean) {
    val width = (if (thick) EchoTokens.Phone.callMarkLine else EchoTokens.Phone.callMarkLineSmall).toPx()
    drawLine(color, Offset(place.left, y), Offset(place.right, y), width)
}

/** A name of the list: a fine dotted line in the quiet colour. No other word has it. */
private fun DrawScope.dots(place: Strip, y: Float, color: Color) {
    val width = EchoTokens.Phone.callMarkLineSmall.toPx()
    val gaps = PathEffect.dashPathEffect(floatArrayOf(0f, width * 2))
    drawLine(color, Offset(place.left + width / 2, y), Offset(place.right, y), width, StrokeCap.Round, gaps)
}

/** Both said yes: a double tick under the middle of the word. */
private fun DrawScope.ticks(place: Strip, y: Float, color: Color) {
    val unit = EchoTokens.Icon.sm.toPx() / TICKS_WIDE
    val left = (place.left + place.right - EchoTokens.Icon.sm.toPx()) / 2
    val path = Path().apply {
        for (tick in TICKS) {
            tick.forEachIndexed { i, (x, down) ->
                if (i == 0) moveTo(left + x * unit, y + down * unit) else lineTo(left + x * unit, y + down * unit)
            }
        }
    }
    drawPath(path, color, style = Stroke(EchoTokens.Phone.callMarkWave.toPx(), cap = StrokeCap.Round, join = StrokeJoin.Round))
}

/** A word that changed once after listening again: a soft ground for a moment. */
private fun DrawScope.changed(place: Strip, size: Float, gap: Float, color: Color) {
    val side = EchoTokens.Radius.sm.toPx()
    val box = Rect(place.left - side, place.base - size, place.right + side, place.base + gap)
    drawRoundRect(color, box.topLeft, box.size, CornerRadius(side))
}

/** The double tick of the design ("M2.5 12.5 7 17l8.5-8.5 M12.5 16l1 1L22 8.5"), from its top left corner. */
private val TICKS = listOf(
    listOf(0f to 4f, 4.5f to 8.5f, 13f to 0f),
    listOf(10f to 7.5f, 11f to 8.5f, 19.5f to 0f)
)
private const val TICKS_WIDE = 19.5f
