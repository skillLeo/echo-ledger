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

    /** The cut turns' timer and clock, run by the test: [run] does every wait that is due by [now]. */
    private class Waits {
        var now = 0L
        private val waits = ArrayList<Pair<Long, () -> Unit>>()

        fun later(ms: Long, work: () -> Unit) {
            waits += (now + ms) to work
        }

        val pending: Int get() = waits.size

        fun run(at: Long) {
            now = at
            while (true) {
                val due = waits.filter { it.first <= now }.minByOrNull { it.first } ?: return
                waits.remove(due)
                due.second()
            }
        }
    }

    private fun turn(text: String, startMs: Long?, endMs: Long?) = SttHandOver.CutTurns.Turn(text, startMs, endMs)

    @Test
    fun `a turn the switch cut is joined to the new stream's next turn on its channel, and counts as one finished turn`() {
        val done = ArrayList<Pair<Int, SttHandOver.CutTurns.Turn>>()
        val waits = Waits()
        val cuts = SttHandOver.CutTurns({ channel, t ->
            done += channel to t
        }, quietMs = 1_500, later = waits::later, clock = { waits.now })

        assertEquals("no cut: a turn is as it came", turn("hello", 0, 400), cuts.final(0, turn("hello", 0, 400)))
        cuts.cut(1, turn("I was going ", 1_000, 2_000))
        assertTrue(cuts.holding)
        assertEquals("the other channel is not joined", turn("fine", 1_100, 1_900), cuts.final(0, turn("fine", 1_100, 1_900)))
        assertEquals("a partial reads on from it", "I was going to the", cuts.partial(1, "to the"))
        assertEquals("the other channel's partials are as they came", "yes", cuts.partial(0, "yes"))
        assertEquals(
            "one turn, from the cut's start to the next one's end",
            turn("I was going to the store.", 1_000, 3_200),
            cuts.final(1, turn("to the store.", 2_100, 3_200))
        )
        assertFalse(cuts.holding)
        assertEquals("the next turn is as it came", turn("Then home.", 3_300, 3_900), cuts.final(1, turn("Then home.", 3_300, 3_900)))
        assertEquals("a partial with nothing cut is as it came", "and", cuts.partial(1, "and"))
        cuts.closed(1)
        assertEquals("nothing held: nothing waits", 0, waits.pending)
        cuts.flush()
        assertTrue("nothing went out alone", done.isEmpty())

        // Two turns of one old stream both after the switch: one cut turn, its times kept where the second has none.
        cuts.cut(0, turn("one", 0, 300))
        cuts.cut(0, turn("two", null, null))
        assertEquals(turn("one two three", 0, 900), cuts.final(0, turn("three", 600, 900)))
    }

    @Test
    fun `a cut turn goes out alone once the new stream stayed quiet after the old one closed, or at the run's stop`() {
        val done = ArrayList<Pair<Int, SttHandOver.CutTurns.Turn>>()
        val waits = Waits()
        val cuts = SttHandOver.CutTurns({ channel, t ->
            done += channel to t
        }, quietMs = 1_500, later = waits::later, clock = { waits.now })

        // The old stream's last turn, then its close: the new stream says nothing for 1.5 s.
        cuts.cut(0, turn("over to you", 0, 800))
        waits.run(5_000)
        assertTrue("before the old stream closed, it waits", done.isEmpty())
        cuts.closed(0)
        waits.run(6_400)
        assertTrue(done.isEmpty())
        waits.run(6_500)
        assertEquals(listOf(0 to turn("over to you", 0, 800)), done)
        assertFalse(cuts.holding)
        assertEquals("the next turn is its own", turn("sure", 900, 1_200), cuts.final(0, turn("sure", 900, 1_200)))

        // The new stream's partials keep it waiting: the person is still saying it.
        done.clear()
        cuts.cut(1, turn("and then", 2_000, 2_500))
        cuts.closed(1)
        waits.run(7_000)
        cuts.partial(1, "we")
        waits.run(8_000)
        cuts.partial(1, "we went")
        waits.run(9_400)
        assertTrue("still hearing more", done.isEmpty())
        assertEquals(turn("and then we went", 2_000, 3_000), cuts.final(1, turn("we went", 2_600, 3_000)))
        waits.run(20_000)
        assertTrue("joined: nothing goes out alone later", done.isEmpty())

        // The run stops: every cut turn held goes out alone, at once.
        cuts.cut(0, turn("bye", 4_000, 4_300))
        cuts.cut(1, turn("see you", 4_000, 4_500))
        cuts.flush()
        assertEquals(setOf(0 to turn("bye", 4_000, 4_300), 1 to turn("see you", 4_000, 4_500)), done.toSet())
        cuts.closed(0)
        waits.run(60_000)
        assertEquals("once each", 2, done.size)
        assertEquals("a turn's words never go to a log", "Turn(<3 chars>, 4000-4300)", turn("bye", 4_000, 4_300).toString())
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
