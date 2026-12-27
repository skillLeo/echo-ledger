package com.echoledger.mobile.madad.agreed

import android.content.Context
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Canvas
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.CanvasDrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.drawscope.scale
import androidx.compose.ui.graphics.drawscope.translate
import androidx.compose.ui.graphics.vector.PathParser
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.TextMeasurer
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.drawText
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.font.createFontFamilyResolver
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.em
import androidx.compose.ui.unit.sp
import com.echoledger.mobile.madad.Letters
import com.echoledger.mobile.madad.drawnRow
import com.echoledger.mobile.madad.inItsLetters
import com.echoledger.mobile.ui.v2.theme.EchoV2Colors
import kotlin.math.ceil

/*
 * The card as a picture for a chat: both languages side by side, the same points at the same height, as the computer draws
 * it (desktop/src/madad/agreed/drawCard.ts). It is always light and always of one size, whatever this phone has on:
 * whoever gets it sees it on their own.
 */

/** Sizes in units of the picture, which are the computer's. */
private const val HALF = 276f
private const val ONE = 376f
private const val EDGE = 8f
private const val PADDING = 28f
private const val GAP = 32f
private const val CORNER = 20f
private const val LINE = 1f
private const val ICON = 22f
private const val ROOM = 12f

/** Dots of a unit, so that it stays sharp on a phone. */
private const val SCALE = 2f

private enum class Look(val size: Float, val weight: FontWeight, val ink: (EchoV2Colors) -> Color) {
    TITLE(22f, FontWeight.SemiBold, { it.success }),
    TOPIC(15f, FontWeight.Normal, { it.textSecondary }),
    VALUE(18f, FontWeight.SemiBold, { it.textPrimary }),
    YES(13f, FontWeight.Normal, { it.textSecondary });

    /** The other letters have a taller line of their own ([Letters.of]). */
    val style = TextStyle(fontSize = size.sp, lineHeight = 1.4.em, fontWeight = weight)
}

/** A text with the place of its box, in units. */
private class Placed(val text: TextLayoutResult, val look: Look, val x: Float, val y: Float)

internal fun drawCard(context: Context, card: AgreementCard): ImageBitmap {
    val density = Density(SCALE, fontScale = 1f)
    val measurer = TextMeasurer(createFontFamilyResolver(context), density, LayoutDirection.Ltr, cacheSize = 0)
    val half = if (card.sides.size > 1) HALF else ONE
    val inside = EDGE + PADDING
    val width = inside * 2 + half * card.sides.size + GAP * (card.sides.size - 1)
    val texts = ArrayList<Placed>()
    val rules = ArrayList<Float>()

    // One text on each side, from the same height down. Gives back where the longer one ends.
    fun put(at: Float, look: Look, moved: Float = 0f, said: (CardSide) -> String): Float = card.sides.withIndex().maxOf { (n, side) ->
        val letters = Letters.of(side.language)
        val move = if (n == 0) moved else 0f
        val left = inside + n * (half + GAP) + if (letters.rtl) 0f else move
        val laid = measurer.measure(
            drawnRow(said(side), letters.rtl).inItsLetters(letters),
            letters.of(look.style, side.language),
            overflow = TextOverflow.Visible,
            constraints = Constraints.fixedWidth(((half - move) * SCALE).toInt())
        )
        texts += Placed(laid, look, left, at)
        at + laid.size.height / SCALE
    }

    var y = put(inside, Look.TITLE, moved = ICON + ROOM) { it.title } + ROOM
    for (n in card.sides.first().rows.indices) {
        rules += y
        y = put(y + ROOM, Look.TOPIC) { it.rows[n].topic }
        y = put(y, Look.VALUE) { it.rows[n].value } + ROOM
    }
    rules += y
    val height = put(y + ROOM, Look.YES) { it.yes } + inside

    val first = Letters.of(card.sides.first().language)
    val icon = Offset(if (first.rtl) inside + half - ICON else inside, inside + (texts.first().text.getLineBottom(0) / SCALE - ICON) / 2)
    val colors = EchoV2Colors.Light
    val picture = ImageBitmap(ceil(width * SCALE).toInt(), ceil(height * SCALE).toInt())
    CanvasDrawScope().draw(density, LayoutDirection.Ltr, Canvas(picture), Size(width * SCALE, height * SCALE)) {
        drawRect(colors.bgSurface, size = Size(picture.width.toFloat(), picture.height.toFloat()))
        scale(SCALE, pivot = Offset.Zero) {
            val place = Offset(EDGE, EDGE)
            val box = Size(width - EDGE * 2, height - EDGE * 2)
            drawRoundRect(colors.successSoft, place, box, CornerRadius(CORNER))
            drawRoundRect(colors.success, place, box, CornerRadius(CORNER), Stroke(LINE))
            for (rule in rules) drawRect(colors.borderDefault, Offset(inside, rule), Size(width - inside * 2, LINE))
            translate(icon.x, icon.y) {
                scale(ICON / SIGN, pivot = Offset.Zero) {
                    val sign = PathParser().parsePathString(if (card.senderHeard) ONE_YES else BOTH_YES).toPath()
                    drawPath(sign, colors.success, style = Stroke(2f, cap = StrokeCap.Round, join = StrokeJoin.Round))
                }
            }
        }
        for (one in texts) drawText(one.text, one.look.ink(colors), Offset(one.x, one.y) * SCALE)
    }
    return picture
}

/** The design's own signs, in a square of 24. */
private const val SIGN = 24f
private const val BOTH_YES = "M2.5 12.5 7 17l8.5-8.5M12.5 16l1 1L22 8.5"
private const val ONE_YES = "M4.5 12.5 9.5 17.5 19.5 7.5"
