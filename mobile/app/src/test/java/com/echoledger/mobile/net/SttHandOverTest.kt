package com.echoledger.mobile.net

import java.time.Instant
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The hand-over to the next token before a grant ends (API 2.0.0-by): when it starts, when a token's time to open ran out,
 * the switch once every new stream started, and the new streams' words in turn after the old ones' last.
 */
class SttHandOverTest {
    @Test
    fun `the hand-over starts 20 s before the grant ends, counted from its open, and never for a short or open-ended grant`() {
        assertEquals("15 minutes: at 14 min 40 s", 880_000L, SttHandOver.startAfterMs(900))
        assertEquals("what is left plus 5 minutes", 280_000L, SttHandOver.startAfterMs(300))
        assertEquals("a minute, the shortest with one", 40_000L, SttHandOver.startAfterMs(60))
        assertNull("under a minute: its end is a reconnect", SttHandOver.startAfterMs(59))
        assertNull("no length", SttHandOver.startAfterMs(null))
        assertNull(SttHandOver.startAfterMs(0))
        assertNull(SttHandOver.startAfterMs(-5))
        assertEquals("an older server's 3 hours", 10_780_000L, SttHandOver.startAfterMs(10_800))
    }

    @Test
    fun `a token's time to open has run out once its redeem_by has passed, by this phone's clock`() {
        val redeemBy = "2026-12-23T10:00:15+00:00"
        val at = Instant.parse("2026-12-23T10:00:15Z").toEpochMilli()
        assertFalse(SttHandOver.ranOut(redeemBy, at - 1))
        assertTrue(SttHandOver.ranOut(redeemBy, at))
        assertTrue(SttHandOver.ranOut("2026-12-23T10:00:15Z", at + 1))
        assertTrue("another offset", SttHandOver.ranOut("2026-12-23T15:00:15+05:00", at))
        assertFalse("none", SttHandOver.ranOut(null, at))
        assertFalse("unreadable", SttHandOver.ranOut("soon", at))
    }

    @Test
    fun `the switch comes once every new stream started, the first time, and only an unswitched move is let go`() {
        val move = SttHandOver.Move<String>()
        assertTrue(move.pending)
        assertTrue(move.opening(listOf("me", "client")))
        assertFalse("another stream", move.started("other"))
        assertFalse("one of two", move.started("me"))
        assertFalse("the same one again", move.started("me"))
        assertTrue("both", move.started("client"))
        assertFalse("the first time only", move.started("client"))
        assertTrue(move.switched)
        assertFalse(move.pending)
        assertEquals("after the switch nothing is let go", emptyList<String>(), move.letGo())
        assertTrue(move.switched)
    }

    @Test
    fun `a move let go while its token comes opens nothing, and one let go while its streams open gives them back`() {
        val asking = SttHandOver.Move<String>()
        assertEquals(emptyList<String>(), asking.letGo())
        assertFalse("let go: its streams are the caller's to close", asking.opening(listOf("me")))
        assertFalse(asking.started("me"))

        val opening = SttHandOver.Move<String>()
        assertTrue(opening.opening(listOf("me")))
        assertEquals(listOf("me"), opening.letGo())
        assertEquals("once", emptyList<String>(), opening.letGo())
        assertFalse("no switch after it", opening.started("me"))
        assertFalse(opening.switched)
    }

    @Test
    fun `a new stream's words wait for the old stream's last words, then come in order, and later ones at once`() {
        val move = SttHandOver.Move<String>()
        move.opening(listOf("me", "client"))
        move.started("me")
        move.started("client")
        val said = mutableListOf<String>()
        move.words("me") { said += "new 1" }
        move.words("me") { said += "new 2" }
        move.words("client") { said += "other side" }
        said += "old last"
        move.lastWords("me")
        move.words("me") { said += "new 3" }
        assertEquals(listOf("old last", "new 1", "new 2", "new 3"), said)
        move.lastWords("client")
        move.lastWords("client")
        assertEquals("each channel waits for its own old stream, once", listOf("old last", "new 1", "new 2", "new 3", "other side"), said)
    }

    @Test
    fun `the time from asking to the new streams' start is measured, and the debug line holds numbers only`() {
        var now = 1_000L
        val move = SttHandOver.Move<String>(clock = { now })
        move.opening(listOf("me"))
        assertNull(move.askToStartMs)
        now = 1_850L
        move.started("me")
        assertEquals(850L, move.askToStartMs)
        assertEquals(
            "hand-over: token to start 850 ms, overlap 3100 ms, frames in the last second: old 20, new 19",
            SttHandOver.line(850L, 3_100L, 20, 19)
        )
    }

    private class Times(val opened: Long?, val closed: Long?) : SttHandOver.Measured {
        override fun openedAt() = opened
        override fun closedAt() = closed
        override fun framesWithin(ms: Long) = 0
    }

    @Test
    fun `the overlap runs from the first new socket's open to the last old socket's close`() {
        val old = listOf(Times(0, 10_400), Times(0, 10_900))
        val next = listOf(Times(8_000, null), Times(8_200, null))
        assertEquals(2_900L, SttHandOver.overlapMs(old, next))
        assertNull("an old one still open", SttHandOver.overlapMs(listOf(Times(0, null)), next))
        assertNull("no new one opened", SttHandOver.overlapMs(old, listOf(Times(null, null))))
    }
}
