package com.echoledger.mobile.overlay

import android.view.Gravity
import kotlin.math.max
import kotlin.math.roundToInt

/**
 * The side of the screen the recording pill rests on, as Settings keeps it ("left" / "right"), and the window gravity
 * that holds it there. Absolute LEFT and RIGHT, never START and END: the pill stays where it was left in Urdu too.
 */
internal enum class PillEdge(val wire: String, val gravity: Int) {
    LEFT("left", Gravity.TOP or Gravity.LEFT),
    RIGHT("right", Gravity.TOP or Gravity.RIGHT);

    companion object {
        fun of(wire: String?): PillEdge = if (wire == RIGHT.wire) RIGHT else LEFT
    }
}

/** A window's place as WindowManager takes it: its [gravity] and its [x] from the side that gravity names. */
internal data class Anchor(val gravity: Int, val x: Int)

/** The More menu's window: its top [y], the most it may grow to ([maxHeight]), and whether it sits [below] the pill. */
internal data class MenuPlace(val y: Int, val maxHeight: Int, val below: Boolean)

/**
 * Where the phone's recording pill and its More menu sit (PILL-08), in pixels, from the screen's top-left: pure, so the
 * window code only applies it. The pill rests on the left or right edge like a call bubble, its top in the upper part
 * of the screen, away from a call screen's mute and end buttons.
 */
internal object PillPlacement {
    /** A release faster than this sideways (dp per second) throws the pill to that side, wherever its centre is. */
    const val FLING_DP_PER_S = 750f

    /** The glide to the edge after a drop (shorter under the system's animator scale; none when animations are off). */
    const val GLIDE_MS = 200L

    /** The edge a dropped pill goes to: a sideways fling beyond [flingPx] (px/s) decides; else the side its centre is on. */
    fun edge(left: Int, width: Int, screenWidth: Int, velocityX: Float, flingPx: Float): PillEdge = when {
        velocityX >= flingPx -> PillEdge.RIGHT
        velocityX <= -flingPx -> PillEdge.LEFT
        left + width / 2f >= screenWidth / 2f -> PillEdge.RIGHT
        else -> PillEdge.LEFT
    }

    /** The pill's top: [wanted], below [avoidBelow] when given (the caption panel's lower edge), then within [minY]..[maxY]. */
    fun top(wanted: Int, minY: Int, maxY: Int, avoidBelow: Int? = null): Int =
        (avoidBelow?.let { max(wanted, it) } ?: wanted).coerceIn(minY, max(minY, maxY))

    /** How a pill resting on [edge] is anchored: to that edge, [margin] in, so it grows towards the middle. */
    fun anchored(edge: PillEdge, margin: Int): Anchor = Anchor(edge.gravity, margin)

    /** The left x of a pill resting on [edge]: where the glide after a drop ends. */
    fun restingLeft(edge: PillEdge, width: Int, screenWidth: Int, margin: Int): Int =
        if (edge == PillEdge.RIGHT) screenWidth - width - margin else margin

    /** The left x of a window [width] wide whose gravity is [side] with offset [x] (WindowManager counts x from that side). */
    fun leftOf(side: PillEdge, x: Int, width: Int, screenWidth: Int): Int = if (side == PillEdge.RIGHT) screenWidth - width - x else x

    /** A dragged window: where it was when the drag began plus the finger's travel on the screen, never off the screen. */
    fun dragged(
        startX: Int,
        startY: Int,
        dx: Float,
        dy: Float,
        width: Int,
        height: Int,
        screenWidth: Int,
        screenHeight: Int
    ): Pair<Int, Int> = Pair(
        (startX + dx.roundToInt()).coerceIn(0, max(0, screenWidth - width)),
        (startY + dy.roundToInt()).coerceIn(0, max(0, screenHeight - height))
    )

    /** The lowest the More menu reaches: above the bottom 20 % of the screen, where a call's answer and hang-up buttons are. */
    fun menuFloor(screenHeight: Int): Int = (screenHeight * MENU_FLOOR).toInt()

    /** The share of the screen's height the More menu stays above. */
    const val MENU_FLOOR = 0.8f

    /** One step of the glide: [fraction] (0..1, already eased) of the way from [from] to [to]. */
    fun step(from: Int, to: Int, fraction: Float): Int = from + ((to - from) * fraction).roundToInt()

    /**
     * The More menu next to the pill (its top [pillTop], its bottom [pillBottom]), between [top] and [bottom] of the usable
     * screen, [gap] away from the pill. It may grow to the larger room (above or below the pill) and scrolls past that;
     * it sits below the pill when its [height] (as last measured, 0 before) fits there, else above. The cap does not
     * depend on the side, so a measured height never flips it back and forth.
     */
    fun menu(pillTop: Int, pillBottom: Int, height: Int, top: Int, bottom: Int, gap: Int): MenuPlace {
        val below = max(0, bottom - pillBottom - gap)
        val above = max(0, pillTop - gap - top)
        val cap = max(below, above)
        val h = height.coerceIn(0, cap)
        return if (h <= below) MenuPlace(pillBottom + gap, cap, below = true) else MenuPlace(pillTop - gap - h, cap, below = false)
    }

    /** Whether ([x], [y]) on the screen falls in the window whose top-left is ([left], [top]) and is [width] by [height]. */
    fun inside(x: Float, y: Float, left: Int, top: Int, width: Int, height: Int): Boolean =
        width > 0 && height > 0 && x >= left && x < left + width && y >= top && y < top + height
}
