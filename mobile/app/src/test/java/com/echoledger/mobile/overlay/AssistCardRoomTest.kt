package com.echoledger.mobile.overlay

import org.junit.Assert.assertEquals
import org.junit.Test

/** The Call Assistant card is never taller than its own window's room (split screen and pop-up view included). */
class AssistCardRoomTest {
    @Test
    fun `the card's tallest is its window's height less the bars and its margins`() {
        // A phone's whole screen at 3x: 2400 px, a 36 dp status bar and a 20 dp navigation bar.
        assertEquals(648, AssistCardWindow.maxHeightDp(2400, 108, 60, 3f))
        // The same screen in a window half as tall (split screen, a pop-up view): half the room, not the screen's.
        assertEquals(248, AssistCardWindow.maxHeightDp(1200, 108, 60, 3f))
        // Landscape on a small screen: no room left is no room, never a negative height.
        assertEquals(0, AssistCardWindow.maxHeightDp(250, 30, 30, 2f))
    }
}
