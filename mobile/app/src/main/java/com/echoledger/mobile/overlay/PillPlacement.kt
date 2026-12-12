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

/** Where the pill's top goes ([pillTop]) and its More menu ([menu], null while it is closed). */
internal data class PillPlace(val pillTop: Int, val menu: MenuPlace?)

/**
 * Four sides in pixels: a rectangle (its left, top, right and bottom) or insets (how far each side comes in). What
 * Android's Rect and Insets hold, without Android, so the pill's maths runs and is tested anywhere.
 */
internal data class Sides(val left: Int, val top: Int, val right: Int, val bottom: Int)

/**
 * The part of the screen the recording pill and its More menu may use (PILL-08), in pixels from the screen's top-left:
 * the window's bounds less the system bars and the display cutout ([of]). The pill is dragged, anchored and its menu
 * placed within it, so neither goes under the status bar, a cutout or the navigation bar, in either orientation.
 */
internal data class PillFrame(
    val screenWidth: Int,
    val screenHeight: Int,
    val left: Int,
    val top: Int,
    val right: Int,
    val bottom: Int
) {
    val width: Int get() = right - left
    val height: Int get() = bottom - top

    /** Wider than high: the pill keeps a height of its own there, apart from the one it has upright. */
    val landscape: Boolean get() = width > height

    /**
     * The line the pill, open or not, and its menu stay above: 80 % of the way down the frame. A call screen's answer
     * and hang-up buttons are below it.
     */
    val floor: Int get() = top + (height * PillPlacement.FLOOR).toInt()

    companion object {
        /**
         * The frame inside [bounds] (the window's, as Android's WindowMetrics gives them) less [insets]: the system bars
         * and the display cutout, each side as far as the furthest of them comes in.
         */
        fun of(bounds: Sides, vararg insets: Sides): PillFrame {
            val width = max(0, bounds.right - bounds.left)
            val height = max(0, bounds.bottom - bounds.top)
            val left = insets.maxOfOrNull { it.left }?.coerceIn(0, width) ?: 0
            val top = insets.maxOfOrNull { it.top }?.coerceIn(0, height) ?: 0
            val right = insets.maxOfOrNull { it.right }?.coerceAtLeast(0) ?: 0
            val bottom = insets.maxOfOrNull { it.bottom }?.coerceAtLeast(0) ?: 0
            return PillFrame(width, height, left, top, max(left, width - right), max(top, height - bottom))
        }
    }
}

/**
 * Where the phone's recording pill and its More menu sit (PILL-08), in pixels, from the screen's top-left, within a
 * [PillFrame]: pure, so the window code only applies it. The pill rests on the left or right edge like a call bubble,
 * its top in the upper part of the frame, away from a call screen's mute and end buttons; open, and with its menu, it
 * stays above the frame's 80 % line.
 */
internal object PillPlacement {
    /** A release faster than this sideways (dp per second) throws the pill to that side, wherever its centre is. */
    const val FLING_DP_PER_S = 750f

    /** The glide to the edge after a drop (shorter under the system's animator scale; none when animations are off). */
    const val GLIDE_MS = 200L

    /** The share of the frame's height the pill and its menu stay above. */
    const val FLOOR = 0.8f

    /** The lowest the small pill rests, as a share of the frame's height: a call screen's mute and end buttons are lower. */
    const val LOWEST = 0.45f

    /** The lowest it rests under the caption panel. */
    const val LOWEST_UNDER_CAPTIONS = 0.62f

    /** The edge a dropped pill goes to: a sideways fling beyond [flingPx] (px/s) decides; else the side its centre is on. */
    fun edge(left: Int, width: Int, frame: PillFrame, velocityX: Float, flingPx: Float): PillEdge = when {
        velocityX >= flingPx -> PillEdge.RIGHT
        velocityX <= -flingPx -> PillEdge.LEFT
        left + width / 2f >= (frame.left + frame.right) / 2f -> PillEdge.RIGHT
        else -> PillEdge.LEFT
    }

    /** The pill's top: [wanted], below [avoidBelow] when given (the caption panel's lower edge), then within [minY]..[maxY]. */
    fun top(wanted: Int, minY: Int, maxY: Int, avoidBelow: Int? = null): Int =
        (avoidBelow?.let { max(wanted, it) } ?: wanted).coerceIn(minY, max(minY, maxY))

    /** The highest the pill's top (or an upward menu's) goes: [margin] under the frame's top (status bar, cutout). */
    fun highest(frame: PillFrame, margin: Int): Int = frame.top + margin

    /** The lowest the small pill's top rests: 45 % down the frame, 62 % while it keeps under the caption panel. */
    fun lowest(frame: PillFrame, underCaptions: Boolean): Int =
        frame.top + (frame.height * if (underCaptions) LOWEST_UNDER_CAPTIONS else LOWEST).toInt()

    /**
     * Where the pill's top rests: [yFraction] of the frame's height down from its top, under [avoidBelow] (the caption
     * panel's lower edge) while that is open, never above [highest] or below [lowest].
     */
    fun restingTop(frame: PillFrame, yFraction: Float, margin: Int, avoidBelow: Int?): Int = top(
        frame.top + (yFraction * frame.height).roundToInt(),
        highest(frame, margin),
        lowest(frame, underCaptions = avoidBelow != null),
        avoidBelow?.plus(margin)
    )

    /** The height to remember for a pill dropped with its top at [top]: a share of the frame's, within its range. */
    fun fraction(top: Int, frame: PillFrame, margin: Int): Float {
        if (frame.height <= 0) return 0f
        return (top(top, highest(frame, margin), lowest(frame, underCaptions = false)) - frame.top) / frame.height.toFloat()
    }

    /**
     * How a pill resting on [edge] is anchored: to that side of the screen, [margin] inside the frame (clear of a
     * navigation bar or cutout on that side), so it grows towards the middle.
     */
    fun anchored(edge: PillEdge, frame: PillFrame, margin: Int): Anchor =
        Anchor(edge.gravity, if (edge == PillEdge.RIGHT) frame.screenWidth - frame.right + margin else frame.left + margin)

    /** The left x of a pill resting on [edge]: where the glide after a drop ends, the same place its anchor holds. */
    fun restingLeft(edge: PillEdge, width: Int, frame: PillFrame, margin: Int): Int =
        if (edge == PillEdge.RIGHT) frame.right - margin - width else frame.left + margin

    /** The left x of a window [width] wide whose gravity is [side] with offset [x] (WindowManager counts x from that side). */
    fun leftOf(side: PillEdge, x: Int, width: Int, frame: PillFrame): Int = if (side == PillEdge.RIGHT) frame.screenWidth - width - x else x

    /** A dragged window: where it was when the drag began plus the finger's travel on the screen, never out of [frame]. */
    fun dragged(startX: Int, startY: Int, dx: Float, dy: Float, width: Int, height: Int, frame: PillFrame): Pair<Int, Int> = Pair(
        (startX + dx.roundToInt()).coerceIn(frame.left, max(frame.left, frame.right - width)),
        (startY + dy.roundToInt()).coerceIn(frame.top, max(frame.top, frame.bottom - height))
    )

    /** One step of the glide: [fraction] (0..1, already eased) of the way from [from] to [to]. */
    fun step(from: Int, to: Int, fraction: Float): Int = from + ((to - from) * fraction).roundToInt()

    /**
     * The pill, [pillHeight] high (small or open) with its top resting at [resting], and its More menu, [menuHeight]
     * high as last measured (0 before; null while it is closed), in [frame].
     *
     * The pill ends above the frame's 80 % line, open or not. The menu may grow to the room under the pill raised as
     * high as it goes ([highest]), and scrolls past that; that cap does not depend on where it ends up, so a measured
     * height never flips it back and forth. It sits under the pill when it fits there, else over it when it fits there
     * (never above [highest], so never under the status bar); when it fits neither way the pill rises, only as far as
     * the menu needs, and the menu sits under it: Stop and delete, last, stays on the screen above the line.
     */
    fun arrange(frame: PillFrame, resting: Int, pillHeight: Int, menuHeight: Int?, margin: Int, gap: Int): PillPlace {
        val highest = highest(frame, margin)
        val floor = frame.floor
        val held = resting.coerceAtMost(floor - pillHeight).coerceAtLeast(highest)
        if (menuHeight == null) return PillPlace(held, null)
        val most = max(0, floor - (highest + pillHeight + gap))
        val h = menuHeight.coerceIn(0, most)
        val below = floor - (held + pillHeight + gap)
        val above = held - gap - highest
        return when {
            h <= below -> PillPlace(held, MenuPlace(held + pillHeight + gap, most, below = true))

            h <= above -> PillPlace(held, MenuPlace(held - gap - h, most, below = false))

            else -> {
                val raised = max(highest, floor - h - gap - pillHeight)
                PillPlace(raised, MenuPlace(raised + pillHeight + gap, most, below = true))
            }
        }
    }

    /** Whether ([x], [y]) on the screen falls in the window whose top-left is ([left], [top]) and is [width] by [height]. */
    fun inside(x: Float, y: Float, left: Int, top: Int, width: Int, height: Int): Boolean =
        width > 0 && height > 0 && x >= left && x < left + width && y >= top && y < top + height
}
