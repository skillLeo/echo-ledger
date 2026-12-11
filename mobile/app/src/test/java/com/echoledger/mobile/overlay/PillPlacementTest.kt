package com.echoledger.mobile.overlay

import android.view.Gravity
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The phone pill's geometry (PILL-08), on a 1080 x 2400 px screen: the edge a drop goes to (a fling beats the centre),
 * the top kept in the upper part of the screen, the glide's end and the anchor that follows it, the drag kept on the
 * screen, and the More menu's place and height.
 */
class PillPlacementTest {
    private val w = 1080
    private val h = 2400
    private val fling = 750f * 2.75f // 750 dp/s at 2.75x

    @Test
    fun `without a fling the side the pill's centre is on wins`() {
        assertEquals(PillEdge.LEFT, PillPlacement.edge(left = 100, width = 300, screenWidth = w, velocityX = 0f, flingPx = fling))
        assertEquals(PillEdge.RIGHT, PillPlacement.edge(left = 400, width = 300, screenWidth = w, velocityX = 0f, flingPx = fling))
        assertEquals("the exact middle goes right", PillEdge.RIGHT, PillPlacement.edge(390, 300, w, 0f, fling))
        assertEquals("a slow sideways release does not count", PillEdge.LEFT, PillPlacement.edge(100, 300, w, fling - 1f, fling))
        assertEquals(PillEdge.RIGHT, PillPlacement.edge(700, 300, w, -(fling - 1f), fling))
    }

    @Test
    fun `a sideways fling throws the pill to that side wherever its centre is`() {
        assertEquals(PillEdge.RIGHT, PillPlacement.edge(left = 20, width = 300, screenWidth = w, velocityX = fling, flingPx = fling))
        assertEquals(PillEdge.LEFT, PillPlacement.edge(left = 760, width = 300, screenWidth = w, velocityX = -fling * 3, flingPx = fling))
    }

    @Test
    fun `the top stays between the lowest and highest place, and under the captions while they are open`() {
        val minY = 154
        val maxY = (h * 0.45f).toInt()
        assertEquals(500, PillPlacement.top(500, minY, maxY))
        assertEquals("never under the status bar", minY, PillPlacement.top(10, minY, maxY))
        assertEquals("never over a call's mute and end buttons", maxY, PillPlacement.top(2000, minY, maxY))
        assertEquals("below the caption panel", 822, PillPlacement.top(500, minY, (h * 0.62f).toInt(), avoidBelow = 822))
        assertEquals("already below it", 900, PillPlacement.top(900, minY, (h * 0.62f).toInt(), avoidBelow = 822))
        assertEquals("a screen too short for the range keeps the lowest top", minY, PillPlacement.top(300, minY, 100))
    }

    @Test
    fun `a pill rests on its edge anchored to that edge, absolute left or right`() {
        assertEquals(Anchor(Gravity.TOP or Gravity.RIGHT, 22), PillPlacement.anchored(PillEdge.RIGHT, 22))
        assertEquals(Anchor(Gravity.TOP or Gravity.LEFT, 22), PillPlacement.anchored(PillEdge.LEFT, 22))
        val sides = PillEdge.RIGHT.gravity or PillEdge.LEFT.gravity
        assertEquals("never START or END: the same side in Urdu", 0, sides and Gravity.RELATIVE_LAYOUT_DIRECTION)
        assertEquals(PillEdge.RIGHT, PillEdge.of("right"))
        assertEquals(PillEdge.LEFT, PillEdge.of("left"))
        assertEquals("anything else is the left, as before", PillEdge.LEFT, PillEdge.of("middle"))
    }

    @Test
    fun `the glide ends exactly where the edge's anchor puts the pill, so switching to it does not move it`() {
        val width = 320
        val margin = 22
        listOf(PillEdge.LEFT, PillEdge.RIGHT).forEach { edge ->
            val end = PillPlacement.restingLeft(edge, width, w, margin)
            val anchor = PillPlacement.anchored(edge, margin)
            assertEquals(edge.name, end, PillPlacement.leftOf(edge, anchor.x, width, w))
        }
        assertEquals(w - width - margin, PillPlacement.restingLeft(PillEdge.RIGHT, width, w, margin))
        assertEquals(margin, PillPlacement.restingLeft(PillEdge.LEFT, width, w, margin))
    }

    @Test
    fun `a pill anchored right grows towards the middle with no move`() {
        val margin = 22
        // The same anchor, a wider pill (opened): its right side stays, its left side moves towards the middle.
        val small = PillPlacement.leftOf(PillEdge.RIGHT, margin, 200, w)
        val open = PillPlacement.leftOf(PillEdge.RIGHT, margin, 700, w)
        assertEquals(small + 200, open + 700)
        assertTrue(open < small)
    }

    @Test
    fun `the drag adds the finger's travel to where the window began, and keeps it on the screen`() {
        assertEquals(Pair(300 - 120, 400 + 50), PillPlacement.dragged(300, 400, -120f, 50f, 200, 110, w, h))
        assertEquals(Pair(0, 0), PillPlacement.dragged(300, 400, -900f, -900f, 200, 110, w, h))
        assertEquals(Pair(w - 200, h - 110), PillPlacement.dragged(300, 400, 5_000f, 5_000f, 200, 110, w, h))
    }

    @Test
    fun `the glide's steps go from start to end`() {
        assertEquals(100, PillPlacement.step(100, 900, 0f))
        assertEquals(900, PillPlacement.step(100, 900, 1f))
        assertEquals(500, PillPlacement.step(100, 900, 0.5f))
        assertEquals(700, PillPlacement.step(900, 100, 0.25f))
    }

    @Test
    fun `the menu sits under the pill when it fits there`() {
        val m = PillPlacement.menu(pillTop = 400, pillBottom = 520, height = 900, top = 66, bottom = h - 44, gap = 22)
        assertTrue(m.below)
        assertEquals(542, m.y)
        assertEquals("it may grow to the room below", h - 44 - 520 - 22, m.maxHeight)
        assertTrue("on the screen", m.y + 900 <= h - 44)
    }

    @Test
    fun `before it is measured the menu starts under the pill`() {
        val m = PillPlacement.menu(400, 520, height = 0, top = 66, bottom = h - 44, gap = 22)
        assertTrue(m.below)
        assertEquals(542, m.y)
    }

    @Test
    fun `a menu that does not fit under the pill goes over it, never off the screen`() {
        // A landscape-like screen 1000 px high, the pill low (under the captions).
        val m = PillPlacement.menu(pillTop = 600, pillBottom = 720, height = 450, top = 66, bottom = 956, gap = 22)
        assertFalse(m.below)
        assertEquals(600 - 22 - 450, m.y)
        assertTrue(m.y >= 66)
        assertEquals(600 - 22 - 66, m.maxHeight)
    }

    @Test
    fun `a menu taller than any room is capped to the larger one and scrolls`() {
        val m = PillPlacement.menu(pillTop = 300, pillBottom = 420, height = 5_000, top = 66, bottom = 956, gap = 22)
        assertEquals(956 - 420 - 22, m.maxHeight)
        assertTrue(m.below)
        assertEquals(442, m.y)
        // Measured again at its cap: the same place (the cap does not depend on the side, so it never flips).
        assertEquals(m, PillPlacement.menu(300, 420, m.maxHeight, 66, 956, 22))
        val high = PillPlacement.menu(pillTop = 600, pillBottom = 720, height = 5_000, top = 66, bottom = 956, gap = 22)
        assertFalse(high.below)
        assertEquals(66, high.y)
        assertEquals(high, PillPlacement.menu(600, 720, high.maxHeight, 66, 956, 22))
    }

    @Test
    fun `the menu never reaches into the bottom 20 % of the screen, where a call's answer and hang-up buttons are`() {
        val floor = PillPlacement.menuFloor(h)
        assertEquals(1920, floor)
        // Under the pill it ends above the line: under it.
        val under = PillPlacement.menu(pillTop = 400, pillBottom = 520, height = 900, top = 66, bottom = floor, gap = 22)
        assertTrue(under.below)
        assertEquals(542, under.y)
        // Under the pill it would cross the line, over it it fits: over it.
        val over = PillPlacement.menu(pillTop = 1000, pillBottom = 1120, height = 900, top = 66, bottom = floor, gap = 22)
        assertFalse(over.below)
        assertEquals(1000 - 22 - 900, over.y)
        // Neither fits: capped to the larger room (it scrolls), still above the line and on the screen.
        val capped = PillPlacement.menu(pillTop = 1000, pillBottom = 1120, height = 3_000, top = 66, bottom = floor, gap = 22)
        assertEquals(1000 - 22 - 66, capped.maxHeight)
        assertFalse(capped.below)
        assertEquals(66, capped.y)
        // Wherever the pill rests (its top between 56 dp and 62 % of the screen), whatever the menu's height.
        for (pillTop in 154..(h * 0.62f).toInt() step 37) {
            for (height in listOf(0, 300, 900, 1_500, 3_000)) {
                val m = PillPlacement.menu(pillTop, pillTop + 120, height, top = 66, bottom = floor, gap = 22)
                val shown = minOf(height, m.maxHeight)
                assertTrue("$pillTop/$height ends above the line", m.y + shown <= floor)
                assertTrue("$pillTop/$height under the status bar", m.y >= 66)
                assertTrue("$pillTop/$height never on the pill", m.y >= pillTop + 120 + 22 || m.y + shown <= pillTop - 22)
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
