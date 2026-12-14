package com.echoledger.mobile.overlay

import android.view.Gravity
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The phone pill's geometry (PILL-08), in pixels: the frame it may use (the screen less its bars and cutout), the edge a
 * drop goes to (a fling beats the centre), the top kept in the upper part of the frame, the glide's end and the anchor
 * that follows it, the drag kept in the frame, and the More menu's place and height above the 80 % line.
 *
 * The phones here are made by hand (no Robolectric): a 360 × 780 dp phone at 3x, with a 24 dp status bar, a 48 dp
 * navigation bar and a 30 dp cutout at the top, upright and turned.
 */
class PillPlacementTest {
    private val density = 3

    private fun dp(value: Int) = value * density

    /** The 360 × 780 dp phone upright: status bar and cutout at the top, the navigation bar at the bottom. */
    private val upright = PillFrame.of(
        Sides(0, 0, dp(360), dp(780)),
        Sides(0, dp(24), 0, 0),
        Sides(0, 0, 0, dp(48)),
        Sides(0, dp(30), 0, 0)
    )

    /** The same phone turned: the status bar on top, the cutout on the left, the navigation bar on the right. */
    private val turned = PillFrame.of(
        Sides(0, 0, dp(780), dp(360)),
        Sides(0, dp(24), 0, 0),
        Sides(0, 0, dp(48), 0),
        Sides(dp(30), 0, 0, 0)
    )

    private val margin = dp(8)
    private val gap = dp(8)
    private val fling = 750f * density

    @Test
    fun `the frame is the screen less its bars and cutout, each side as far as the furthest comes in`() {
        assertEquals(PillFrame(dp(360), dp(780), 0, dp(30), dp(360), dp(780 - 48)), upright)
        assertEquals(dp(702), upright.height)
        assertFalse(upright.landscape)
        assertEquals("80 % of the way down the frame", dp(30) + (dp(702) * 0.8f).toInt(), upright.floor)
        assertEquals(PillFrame(dp(780), dp(360), dp(30), dp(24), dp(780 - 48), dp(360)), turned)
        assertTrue(turned.landscape)
        assertEquals("no insets: the whole screen", PillFrame(100, 200, 0, 0, 100, 200), PillFrame.of(Sides(0, 0, 100, 200)))
        assertEquals("a window not at the corner is measured from its own", 100, PillFrame.of(Sides(50, 50, 150, 250)).width)
        assertEquals("insets wider than the screen leave an empty frame", 0, PillFrame.of(Sides(0, 0, 100, 100), Sides(80, 0, 80, 0)).width)
    }

    @Test
    fun `without a fling the side the pill's centre is on wins`() {
        val w = upright.width
        assertEquals(PillEdge.LEFT, PillPlacement.edge(left = 100, width = 300, frame = upright, velocityX = 0f, flingPx = fling))
        assertEquals(PillEdge.RIGHT, PillPlacement.edge(left = w / 2, width = 300, frame = upright, velocityX = 0f, flingPx = fling))
        assertEquals("the exact middle goes right", PillEdge.RIGHT, PillPlacement.edge(w / 2 - 150, 300, upright, 0f, fling))
        assertEquals("a slow sideways release does not count", PillEdge.LEFT, PillPlacement.edge(100, 300, upright, fling - 1f, fling))
        assertEquals(PillEdge.RIGHT, PillPlacement.edge(w - 320, 300, upright, -(fling - 1f), fling))
        // Turned, the middle is the frame's, between the cutout and the navigation bar.
        val middle = (turned.left + turned.right) / 2
        assertEquals(PillEdge.RIGHT, PillPlacement.edge(middle - 150, 300, turned, 0f, fling))
        assertEquals(PillEdge.LEFT, PillPlacement.edge(middle - 151, 300, turned, 0f, fling))
    }

    @Test
    fun `a sideways fling throws the pill to that side wherever its centre is`() {
        assertEquals(PillEdge.RIGHT, PillPlacement.edge(left = 20, width = 300, frame = upright, velocityX = fling, flingPx = fling))
        assertEquals(PillEdge.LEFT, PillPlacement.edge(left = 760, width = 300, frame = upright, velocityX = -fling * 3, flingPx = fling))
    }

    @Test
    fun `the top rests in the upper part of the frame, under the status bar and cutout, and under the captions while they are open`() {
        val highest = dp(30) + margin
        assertEquals(highest, PillPlacement.highest(upright, margin))
        assertEquals(dp(30) + (dp(702) * 0.45f).toInt(), PillPlacement.lowest(upright, underCaptions = false))
        assertEquals(dp(30) + (dp(702) * 0.62f).toInt(), PillPlacement.lowest(upright, underCaptions = true))
        assertEquals("22 % down the frame", dp(30) + (0.22f * dp(702)).toInt(), PillPlacement.restingTop(upright, 0.22f, margin, null))
        assertEquals("never under the status bar or the cutout", highest, PillPlacement.restingTop(upright, 0f, margin, null))
        val lowest = PillPlacement.lowest(upright, false)
        assertEquals("never over a call's mute and end buttons", lowest, PillPlacement.restingTop(upright, 1f, margin, null))
        assertEquals("below the caption panel", 900 + margin, PillPlacement.restingTop(upright, 0.1f, margin, avoidBelow = 900))
        assertEquals(
            "under the captions it may go lower, never past 62 %",
            PillPlacement.lowest(upright, true),
            PillPlacement.restingTop(upright, 0.1f, margin, avoidBelow = dp(700))
        )
        assertEquals(500, PillPlacement.top(500, 154, 1080))
        assertEquals("a frame too short for the range keeps the highest top", 154, PillPlacement.top(300, 154, 100))
    }

    @Test
    fun `a drop remembers its height as a share of the frame, within the range`() {
        val top = PillPlacement.restingTop(upright, 0.3f, margin, null)
        assertEquals(0.3f, PillPlacement.fraction(top, upright, margin), 0.002f)
        assertEquals(top, PillPlacement.restingTop(upright, PillPlacement.fraction(top, upright, margin), margin, null))
        val highest = margin / dp(702).toFloat()
        assertEquals("dropped over the status bar: its highest", highest, PillPlacement.fraction(0, upright, margin), 0.0001f)
        assertEquals("dropped low: 45 %", 0.45f, PillPlacement.fraction(dp(780), upright, margin), 0.002f)
    }

    @Test
    fun `a pill rests on its edge anchored to that edge, absolute left or right, inside the frame`() {
        assertEquals(Anchor(Gravity.TOP or Gravity.RIGHT, margin), PillPlacement.anchored(PillEdge.RIGHT, upright, margin))
        assertEquals(Anchor(Gravity.TOP or Gravity.LEFT, margin), PillPlacement.anchored(PillEdge.LEFT, upright, margin))
        // Turned: clear of the navigation bar on the right and the cutout on the left.
        assertEquals(Anchor(Gravity.TOP or Gravity.RIGHT, dp(48) + margin), PillPlacement.anchored(PillEdge.RIGHT, turned, margin))
        assertEquals(Anchor(Gravity.TOP or Gravity.LEFT, dp(30) + margin), PillPlacement.anchored(PillEdge.LEFT, turned, margin))
        val sides = PillEdge.RIGHT.gravity or PillEdge.LEFT.gravity
        assertEquals("never START or END: the same side in Urdu", 0, sides and Gravity.RELATIVE_LAYOUT_DIRECTION)
        assertEquals(PillEdge.RIGHT, PillEdge.of("right"))
        assertEquals(PillEdge.LEFT, PillEdge.of("left"))
        assertEquals("anything else is the left, as before", PillEdge.LEFT, PillEdge.of("middle"))
    }

    @Test
    fun `the glide ends exactly where the edge's anchor puts the pill, upright and turned, so nothing jumps`() {
        for (frame in listOf(upright, turned)) {
            for (width in listOf(dp(48), dp(200), dp(320))) {
                for (edge in PillEdge.entries) {
                    val end = PillPlacement.restingLeft(edge, width, frame, margin)
                    val anchor = PillPlacement.anchored(edge, frame, margin)
                    assertEquals("$edge $width ${frame.landscape}", end, PillPlacement.leftOf(edge, anchor.x, width, frame))
                    assertTrue("inside the frame: $edge ${frame.landscape}", end >= frame.left && end + width <= frame.right)
                }
            }
        }
        assertEquals(dp(780 - 48) - margin - dp(200), PillPlacement.restingLeft(PillEdge.RIGHT, dp(200), turned, margin))
        assertEquals(dp(30) + margin, PillPlacement.restingLeft(PillEdge.LEFT, dp(200), turned, margin))
    }

    @Test
    fun `turned, the pill takes the place kept for landscape at once, the same each time`() {
        // A drop upright and one turned keep their own heights; turning back and forth places the pill the same way.
        val keptUpright = PillPlacement.fraction(dp(300), upright, margin)
        val keptTurned = PillPlacement.fraction(dp(60), turned, margin)
        val a = PillPlacement.restingTop(turned, keptTurned, margin, null)
        val b = PillPlacement.restingTop(upright, keptUpright, margin, null)
        assertEquals(dp(60), a)
        assertEquals(dp(300), b)
        assertEquals(a, PillPlacement.restingTop(turned, keptTurned, margin, null))
        assertEquals(b, PillPlacement.restingTop(upright, keptUpright, margin, null))
    }

    @Test
    fun `a pill anchored right grows towards the middle with no move`() {
        // The same anchor, a wider pill (opened): its right side stays, its left side moves towards the middle.
        val small = PillPlacement.leftOf(PillEdge.RIGHT, margin, 200, upright)
        val open = PillPlacement.leftOf(PillEdge.RIGHT, margin, 700, upright)
        assertEquals(small + 200, open + 700)
        assertTrue(open < small)
    }

    @Test
    fun `the drag adds the finger's travel to where the window began, and keeps it in the frame`() {
        assertEquals(Pair(300 - 120, 400 + 50), PillPlacement.dragged(300, 400, -120f, 50f, 200, 110, upright))
        assertEquals(
            "never under the status bar or cutout",
            Pair(0, dp(30)),
            PillPlacement.dragged(300, 400, -9_000f, -9_000f, 200, 110, upright)
        )
        assertEquals(
            "never under the navigation bar",
            Pair(dp(360) - 200, dp(732) - 110),
            PillPlacement.dragged(300, 400, 9_000f, 9_000f, 200, 110, upright)
        )
        assertEquals(
            "turned: clear of the cutout and the navigation bar",
            Pair(dp(30), dp(24)),
            PillPlacement.dragged(300, 400, -9_000f, -9_000f, 200, 110, turned)
        )
        assertEquals(Pair(dp(732) - 200, dp(360) - 110), PillPlacement.dragged(300, 400, 9_000f, 9_000f, 200, 110, turned))
    }

    @Test
    fun `the glide's steps go from start to end`() {
        assertEquals(100, PillPlacement.step(100, 900, 0f))
        assertEquals(900, PillPlacement.step(100, 900, 1f))
        assertEquals(500, PillPlacement.step(100, 900, 0.5f))
        assertEquals(700, PillPlacement.step(900, 100, 0.25f))
    }

    @Test
    fun `the pill, small or open, stays above the 80 % line`() {
        val low = PillPlacement.restingTop(upright, 0.1f, margin, avoidBelow = dp(700))
        assertEquals("the small pill rests where it was left", low, PillPlacement.arrange(upright, low, dp(48), null, margin, gap).pillTop)
        val open = PillPlacement.arrange(upright, low, dp(150), null, margin, gap)
        assertEquals("open and tall, it rises to end on the line", upright.floor - dp(150), open.pillTop)
        assertTrue(open.pillTop + dp(150) <= upright.floor)
        val huge = PillPlacement.arrange(upright, low, dp(900), null, margin, gap)
        assertEquals("taller than the frame: at the top, never under the status bar", PillPlacement.highest(upright, margin), huge.pillTop)
    }

    @Test
    fun `the menu sits under the pill when it fits there`() {
        val top = PillPlacement.restingTop(upright, 0.05f, margin, null)
        val place = PillPlacement.arrange(upright, top, dp(98), dp(200), margin, gap)
        assertEquals("the pill stays", top, place.pillTop)
        val m = place.menu!!
        assertTrue(m.below)
        assertEquals(top + dp(98) + gap, m.y)
        val room = upright.floor - (PillPlacement.highest(upright, margin) + dp(98) + gap)
        assertEquals("it may grow to the room under the pill raised to the top", room, m.maxHeight)
        assertTrue("above the line", m.y + dp(200) <= upright.floor)
    }

    @Test
    fun `before it is measured the menu starts under the pill, at the most it may grow to`() {
        val top = PillPlacement.restingTop(upright, 0.22f, margin, null)
        val m = PillPlacement.arrange(upright, top, dp(98), 0, margin, gap)
        assertEquals(top, m.pillTop)
        assertTrue(m.menu!!.below)
        assertEquals(top + dp(98) + gap, m.menu!!.y)
        assertTrue(m.menu!!.maxHeight > dp(400))
    }

    @Test
    fun `a menu that fits over the pill and not under it goes over it, starting below the status bar`() {
        // Under the captions the pill is low: a short menu goes over it.
        val low = PillPlacement.restingTop(upright, 0.1f, margin, avoidBelow = dp(450))
        val m = PillPlacement.arrange(upright, low, dp(98), dp(260), margin, gap)
        assertEquals("the pill stays", low, m.pillTop)
        assertFalse(m.menu!!.below)
        assertEquals(low - gap - dp(260), m.menu!!.y)
        assertTrue("below the status bar and cutout", m.menu!!.y >= PillPlacement.highest(upright, margin))
    }

    @Test
    fun `a menu that fits neither way raises the pill just enough to fit under it, Stop and delete on the screen`() {
        // The default place (22 %), a call's menu in English (about 360 dp) and in Urdu (about 416 dp).
        val top = PillPlacement.restingTop(upright, 0.22f, margin, null)
        for (menu in listOf(dp(360), dp(416))) {
            val place = PillPlacement.arrange(upright, top, dp(98), menu, margin, gap)
            val m = place.menu!!
            assertTrue("raised: $menu", place.pillTop < top)
            assertTrue("never under the status bar: $menu", place.pillTop >= PillPlacement.highest(upright, margin))
            assertTrue(m.below)
            assertEquals(place.pillTop + dp(98) + gap, m.y)
            assertEquals("its last line ends on the line: $menu", upright.floor, m.y + menu)
            assertTrue("whole, it does not scroll: $menu", menu <= m.maxHeight)
            // Measured again where it is: the same place, so it never flips.
            assertEquals(place, PillPlacement.arrange(upright, top, dp(98), menu, margin, gap))
        }
    }

    @Test
    fun `a menu taller than any room is capped, scrolls inside the frame, and stays above the line`() {
        // Turned, the frame is short: the pill goes to the top and the menu under it scrolls, Stop and delete within reach.
        val top = PillPlacement.restingTop(turned, 0.22f, margin, null)
        val place = PillPlacement.arrange(turned, top, dp(98), dp(416), margin, gap)
        val m = place.menu!!
        assertEquals(PillPlacement.highest(turned, margin), place.pillTop)
        assertTrue(m.below)
        assertEquals(turned.floor - m.y, m.maxHeight)
        assertTrue("it scrolls", dp(416) > m.maxHeight)
        assertEquals(place, PillPlacement.arrange(turned, top, dp(98), m.maxHeight, margin, gap))
    }

    @Test
    fun `wherever the pill rests and whatever the menu's height, both stay in the frame above the line and apart`() {
        for (frame in listOf(upright, turned)) {
            val highest = PillPlacement.highest(frame, margin)
            for (fraction in listOf(0f, 0.1f, 0.22f, 0.3f, 0.45f, 0.62f, 1f)) {
                for (captions in listOf(null, frame.top + frame.height / 2)) {
                    val resting = PillPlacement.restingTop(frame, fraction, margin, captions)
                    for (pill in listOf(dp(48), dp(98), dp(130))) {
                        for (height in listOf(0, dp(120), dp(257), dp(360), dp(416), dp(1_500))) {
                            val place = PillPlacement.arrange(frame, resting, pill, height, margin, gap)
                            val m = place.menu!!
                            val shown = minOf(height, m.maxHeight)
                            val at = "${frame.landscape} $fraction $captions $pill $height"
                            assertTrue("pill above the line: $at", place.pillTop + pill <= frame.floor)
                            assertTrue("pill under the status bar: $at", place.pillTop >= highest)
                            assertTrue("menu above the line: $at", m.y + shown <= frame.floor)
                            assertTrue("menu under the status bar: $at", m.y >= highest)
                            assertTrue("never on the pill: $at", m.y >= place.pillTop + pill + gap || m.y + shown <= place.pillTop - gap)
                        }
                    }
                }
            }
        }
    }

    @Test
    fun `a point is inside a window only within its bounds`() {
        assertTrue(PillPlacement.inside(10f, 10f, 10, 10, 5, 5))
        assertTrue(PillPlacement.inside(14.9f, 14.9f, 10, 10, 5, 5))
        assertFalse(PillPlacement.inside(15f, 12f, 10, 10, 5, 5))
        assertFalse(PillPlacement.inside(9f, 12f, 10, 10, 5, 5))
        assertFalse("an empty window holds nothing", PillPlacement.inside(10f, 10f, 10, 10, 0, 0))
    }
}
