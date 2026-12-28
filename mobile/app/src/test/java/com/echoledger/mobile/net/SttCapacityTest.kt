package com.echoledger.mobile.net

import com.echoledger.mobile.data.Grant
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Speech starts on launch day (CA-A9, API 2.0.0-ba), as the desktop's `one_stream`: a busy provider is waited out, never
 * a failure; after a refusal and its two retries the token asks for Soniox, within 2 minutes of the refused start.
 */
class SttCapacityTest {
    private var now = 0L
    private fun plan() = SttCapacity.Plan(clock = { now })

    @Test
    fun `before the first start a busy refusal waits 2, 4, 8 and then 15 s, as long as it takes`() {
        val plan = plan()
        plan.granted("assemblyai")
        assertEquals(listOf(2_000L, 4_000L, 8_000L, 15_000L, 15_000L), List(5) { plan.ended(SttCapacity.End.Busy).waitMs })
        assertFalse(plan.quiet())
    }

    @Test
    fun `after a refusal and its two retries the next token asks for Soniox, only within 2 minutes of the refused start`() {
        val plan = plan()
        plan.granted("assemblyai")
        plan.ended(SttCapacity.End.Busy)
        assertFalse("one refusal", plan.fallback())
        now += 2_000
        plan.granted("assemblyai")
        plan.ended(SttCapacity.End.Busy)
        assertFalse("its first retry", plan.fallback())
        now += 4_000
        plan.granted("assemblyai")
        plan.ended(SttCapacity.End.Busy)
        assertTrue("its second retry refused too", plan.fallback())

        now += SttCapacity.FALLBACK_WITHIN_MS + 1
        assertFalse("the server takes the ask only within 2 minutes of that start", plan.fallback())
    }

    @Test
    fun `a Soniox start counts no new window, and a busy Soniox keeps the ask while its AssemblyAI start is recent`() {
        val plan = plan()
        repeat(3) {
            plan.granted("assemblyai")
            plan.ended(SttCapacity.End.Busy)
        }
        plan.granted("soniox")
        now += 10_000
        plan.ended(SttCapacity.End.Busy)
        assertTrue(plan.fallback())
    }

    @Test
    fun `a stream that started clears the refusals, and a busy one then reconnects after 5, 15, 30 and 60 s, then no more`() {
        val plan = plan()
        repeat(3) {
            plan.granted("assemblyai")
            plan.ended(SttCapacity.End.Busy)
        }
        plan.opened(1, 1)
        assertTrue(plan.started(1, 0))
        assertTrue(plan.quiet())
        assertFalse(plan.fallback())
        assertEquals(listOf(5_000L, 15_000L, 30_000L, 60_000L, null), List(5) { plan.ended(SttCapacity.End.Busy).waitMs })
    }

    private fun next(waitMs: Long?, shown: SttCapacity.Shown) = SttCapacity.Next(waitMs, shown)

    @Test
    fun `a dropped stream reconnects after 5, 15, 30 and 60 s, says unavailable from the third in a row, then stops trying`() {
        val plan = plan()
        plan.opened(1, 1)
        plan.started(1, 0)
        assertEquals(
            listOf(
                next(5_000, SttCapacity.Shown.Reconnecting),
                next(15_000, SttCapacity.Shown.Reconnecting),
                next(30_000, SttCapacity.Shown.Unavailable),
                next(60_000, SttCapacity.Shown.Unavailable),
                next(null, SttCapacity.Shown.Unavailable)
            ),
            List(5) { plan.ended(SttCapacity.End.Dropped) }
        )
        // A stream that starts again clears them.
        plan.opened(2, 1)
        assertTrue(plan.started(2, 0))
        assertEquals(next(5_000, SttCapacity.Shown.Reconnecting), plan.ended(SttCapacity.End.Dropped))
    }

    /**
     * A link that drops right after each start (each start clearing the failures) opened a new provider session every
     * 5 s for the whole call; now at most 3 reopens in any 5 minutes, the bubble still saying reconnecting meanwhile.
     */
    @Test
    fun `a stream that drops right after each start reopens at most 3 times in any 5 minutes, then waits for the window`() {
        val plan = plan()
        plan.opened(0, 1)
        assertTrue(plan.started(0, 0))
        val opens = mutableListOf<Long>()
        var set = 0
        while (now < 600_000L) {
            val next = plan.ended(SttCapacity.End.Dropped)
            assertEquals(SttCapacity.Shown.Reconnecting, next.shown)
            now += next.waitMs ?: error("a live stream that started again is always tried again")
            plan.opened(++set, 1)
            opens += now
            now += 500
            assertTrue(plan.started(set, 0))
        }
        for (at in opens) {
            val within = opens.count { it >= at && it < at + 300_000L }
            assertTrue("at most 3 reopens in the 5 minutes from $at: $opens", within <= 3)
        }
        assertEquals(
            "3 in each 5 minutes of 10, not one every 5.5 s (109)",
            listOf(5_000L, 10_500L, 16_000L, 305_000L, 310_500L, 316_000L),
            opens.filter { it < 600_000L }
        )
    }

    @Test
    fun `a long call reopens after 5 s each time its session reaches the time limit`() {
        val plan = plan()
        for (set in 0..5) {
            plan.opened(set, 1)
            assertTrue(plan.started(set, 0))
            now += 3 * 60 * 60 * 1_000L
            assertEquals(next(5_000, SttCapacity.Shown.Reconnecting), plan.ended(SttCapacity.End.Dropped))
            now += 5_000
        }
    }

    @Test
    fun `before captions first go live a busy refusal says Starting, a drop Connecting, and a refused stream gives up at once`() {
        val plan = plan()
        plan.granted("assemblyai")
        assertEquals(SttCapacity.Shown.Starting, plan.queued())
        assertEquals(next(2_000, SttCapacity.Shown.Starting), plan.ended(SttCapacity.End.Busy))
        assertEquals(next(5_000, SttCapacity.Shown.Connecting), plan.ended(SttCapacity.End.Dropped))
        assertEquals(next(4_000, SttCapacity.Shown.Starting), plan.ended(SttCapacity.End.Busy))
        assertEquals(next(15_000, SttCapacity.Shown.Connecting), plan.ended(SttCapacity.End.Dropped))
        assertEquals("the third failure in a row", next(30_000, SttCapacity.Shown.Unavailable), plan.ended(SttCapacity.End.Dropped))
        assertEquals(
            "a refused key, balance or account: no more tries",
            next(null, SttCapacity.Shown.Unavailable),
            plan.ended(SttCapacity.End.Refused)
        )
        assertFalse(plan.quiet())
    }

    /**
     * Once captions went live, AssemblyAI and Soniox both busy for the rest of the call never leave the bubble saying
     * reconnecting for ever: a busy end is a failure as a drop is (the desktop's), unavailable from the third in a row and
     * no more tries after the last wait.
     */
    @Test
    fun `once captions went live a busy refusal is a failure, unavailable from the third and no more after the fourth wait`() {
        val plan = plan()
        plan.granted("assemblyai")
        plan.opened(1, 1)
        plan.started(1, 0)
        assertEquals(SttCapacity.Shown.Connecting, plan.queued())
        assertEquals(
            listOf(
                next(5_000, SttCapacity.Shown.Reconnecting),
                next(15_000, SttCapacity.Shown.Reconnecting),
                next(30_000, SttCapacity.Shown.Unavailable),
                next(60_000, SttCapacity.Shown.Unavailable),
                next(null, SttCapacity.Shown.Unavailable)
            ),
            List(5) { plan.ended(SttCapacity.End.Busy) }
        )
        assertTrue("the busy ends still ask for Soniox", plan.fallback())

        // Busy and dropped ends count together; a set that starts again clears them.
        plan.opened(2, 1)
        assertTrue(plan.started(2, 0))
        plan.ended(SttCapacity.End.Dropped)
        plan.ended(SttCapacity.End.Busy)
        assertEquals(next(30_000, SttCapacity.Shown.Unavailable), plan.ended(SttCapacity.End.Busy))
    }

    /**
     * Before captions first went live, a provider busy for the whole call never leaves the bubble on "Starting…": a
     * minute after its first busy refusal it says captions aren't available, while the tries (and the server's queue) go
     * on, and a set that starts takes the line away.
     */
    @Test
    fun `before going live a busy provider says Starting for a minute from its first refusal, then unavailable as it tries on`() {
        val plan = plan()
        now = 500_000
        plan.granted("assemblyai")
        plan.ended(SttCapacity.End.Dropped)
        now += 90_000
        assertEquals("a drop starts no busy minute", SttCapacity.Shown.Starting, plan.queued())
        assertEquals(next(2_000, SttCapacity.Shown.Starting), plan.ended(SttCapacity.End.Busy))
        now += SttCapacity.BUSY_UNAVAILABLE_AFTER_MS - 1
        assertEquals(next(4_000, SttCapacity.Shown.Starting), plan.ended(SttCapacity.End.Busy))
        assertEquals(SttCapacity.Shown.Starting, plan.queued())
        now += 1
        assertEquals("a minute since the first busy refusal", next(8_000, SttCapacity.Shown.Unavailable), plan.ended(SttCapacity.End.Busy))
        assertEquals("the server's queue says so too", SttCapacity.Shown.Unavailable, plan.queued())
        assertEquals("the tries go on", next(15_000, SttCapacity.Shown.Unavailable), plan.ended(SttCapacity.End.Busy))

        plan.opened(7, 2)
        assertFalse(plan.started(7, 0))
        assertTrue("captions came live", plan.started(7, 1))
        assertTrue(plan.quiet())
        assertEquals(SttCapacity.Shown.Connecting, plan.queued())
    }

    @Test
    fun `the refusals clear only once every stream of the set has started, never on one channel's start or an older set's`() {
        val plan = plan()
        repeat(3) {
            plan.granted("assemblyai")
            plan.ended(SttCapacity.End.Busy)
        }
        plan.opened(4, 2)
        assertFalse("an older set's stream", plan.started(3, 0))
        assertFalse("one channel of two", plan.started(4, 1))
        assertFalse("the same channel again", plan.started(4, 1))
        assertFalse(plan.quiet())
        assertTrue(plan.fallback())
        assertTrue("both channels", plan.started(4, 2))
        assertTrue(plan.quiet())
        assertFalse(plan.fallback())
        assertFalse("said once", plan.started(4, 2))
        assertEquals("live now", SttCapacity.Shown.Reconnecting, plan.ended(SttCapacity.End.Busy).shown)
    }

    @Test
    fun `how a stream ended, as the desktop reads it`() {
        assertEquals(SttCapacity.End.Busy, SttCapacity.endOf(1008, "Unauthorized Connection: Too many concurrent sessions"))
        assertEquals(SttCapacity.End.Busy, SttCapacity.endOf(null, SttCapacity.sonioxError(429, "Too many requests.")))
        assertEquals(SttCapacity.End.Busy, SttCapacity.endOf(null, SttCapacity.sonioxError(503, "Unavailable.")))
        assertEquals(SttCapacity.End.Refused, SttCapacity.endOf(null, SttCapacity.sonioxError(401, "Invalid API key.")))
        assertEquals(SttCapacity.End.Refused, SttCapacity.endOf(1008, "Insufficient funds"))
        assertEquals(SttCapacity.End.Dropped, SttCapacity.endOf(null, SttCapacity.sonioxError(408, "Request timeout.")))
        assertEquals(SttCapacity.End.Dropped, SttCapacity.endOf(3005, "Unauthorized Connection: Signature has expired"))
        assertEquals(SttCapacity.End.Dropped, SttCapacity.endOf(1000, ""))
        assertEquals(408, SttCapacity.sonioxCode(SttCapacity.sonioxError(408, "x")))
    }

    @Test
    fun `the server's queue is waited out as it says, retry_after_ms before Retry-After, between a second and a minute`() {
        fun busy(seconds: Long?, ms: Long?) = ApiException(
            429,
            "Live captions are starting. Please wait a moment.",
            "streaming_busy",
            retryAfterSeconds = seconds,
            body = buildJsonObject { ms?.let { put("retry_after_ms", JsonPrimitive(it)) } }
        )
        assertEquals(4_500L, SttCapacity.queueWaitMs(busy(5, 4_500)))
        assertEquals(5_000L, SttCapacity.queueWaitMs(busy(5, null)))
        assertEquals(2_000L, SttCapacity.queueWaitMs(busy(null, null)))
        assertEquals(1_000L, SttCapacity.queueWaitMs(busy(null, 120)))
        assertEquals(60_000L, SttCapacity.queueWaitMs(busy(600, null)))
    }

    /** MA-01: from 15 January 2027 Soniox refuses a key sent only in the first message. */
    @Test
    fun `a Soniox grant gives one key for the connection, its own first, and no frame keeps one`() {
        val withKey = Json.parseToJsonElement("""{"api_key":"temp:old","model":"stt-rt-v6","sample_rate":16000}""")
        val without = Json.parseToJsonElement("""{"model":"stt-rt-v6","sample_rate":16000}""")
        fun grant(protocol: String, init: List<JsonElement>, key: String? = null) =
            Grant(channel = "me", transport = "websocket", protocol = protocol, initMessages = init, apiKey = key)

        // A grant of API 2.0.0-ck: its key, and frames as they are.
        val current = grant(SttCapacity.SONIOX_HEADER, listOf(without), "snx_temp_a")
        assertEquals("snx_temp_a" to listOf(without), SttCapacity.sonioxOpening(current))
        // An older server's: the key out of its first message.
        assertEquals("temp:old" to listOf(without), SttCapacity.sonioxOpening(grant(SttCapacity.SONIOX, listOf(withKey))))
        // Both: the grant's own key, and still none in a frame.
        val both = grant(SttCapacity.SONIOX_HEADER, listOf(withKey), "snx_temp_a")
        assertEquals("snx_temp_a" to listOf(without), SttCapacity.sonioxOpening(both))
        // Neither: no key to send.
        val (none, frames) = SttCapacity.sonioxOpening(grant(SttCapacity.SONIOX, listOf(without)))
        assertNull(none)
        assertEquals(listOf(without), frames)
        // Both names stream from Soniox; the phone says first that it sends the key with the connection.
        assertTrue(SttCapacity.isSoniox("soniox_rt_header") && SttCapacity.isSoniox("soniox_rt") && !SttCapacity.isSoniox("assemblyai_v3"))
        assertEquals(listOf("soniox_rt_header", "soniox_rt"), SttCapacity.PROTOCOLS)
    }

    /** Two streams at a full engine while the server has another one: it takes over at once and is told who refused. */
    @Test
    fun `a full engine is left at once for another one, twice a minute at most, and named once`() {
        val plan = plan()
        plan.granted("assemblyai", otherEngine = true)
        assertEquals(0L, plan.ended(SttCapacity.End.Busy).waitMs)
        assertFalse("the server chooses, not the phone", plan.fallback())
        assertEquals("assemblyai", plan.refused())
        assertEquals("nobody answered: it is said again", "assemblyai", plan.refused())

        now += 1_000
        plan.granted("soniox", otherEngine = true)
        assertEquals("the server has heard it", null, plan.refused())
        assertEquals(0L, plan.ended(SttCapacity.End.Busy).waitMs)
        assertEquals("soniox", plan.refused())

        now += 1_000
        plan.granted("assemblyai", otherEngine = true)
        val third = plan.ended(SttCapacity.End.Busy).waitMs!!
        assertTrue("never round and round: $third", third >= 2_000)
        assertEquals("the server hears that this one is full too", "assemblyai", plan.refused())

        now += SttCapacity.CHANGE_WINDOW_MS
        plan.granted("assemblyai", otherEngine = true)
        assertEquals("a minute later it may again", 0L, plan.ended(SttCapacity.End.Busy).waitMs)
    }

    @Test
    fun `without another engine, or for a dropped line, the waits are as always`() {
        val alone = plan()
        alone.granted("assemblyai")
        assertEquals(2_000L, alone.ended(SttCapacity.End.Busy).waitMs)
        assertEquals(null, alone.refused())

        val nobodyElse = plan()
        nobodyElse.granted("soniox", otherEngine = false)
        assertEquals("nobody takes over right now", 2_000L, nobodyElse.ended(SttCapacity.End.Busy).waitMs)
        assertEquals("but the server hears who refused", "soniox", nobodyElse.refused())

        val dropped = plan()
        dropped.granted("assemblyai", otherEngine = true)
        assertTrue(dropped.ended(SttCapacity.End.Dropped).waitMs!! > 0)
        assertEquals(null, dropped.refused())
        // The answer of the token before says nothing about the next one.
        assertTrue(dropped.ended(SttCapacity.End.Busy).waitMs!! > 0)
    }

    /** Lost before it began, or refused for good (its key, its credit): the engine behind it is asked for at once. */
    @Test
    fun `a start that is lost goes to the engine behind it at once, whatever ended it`() {
        for (end in listOf(SttCapacity.End.Dropped, SttCapacity.End.Refused)) {
            val plan = plan()
            plan.granted("soniox", otherEngine = true, fallsBack = true)
            plan.opened(set = 1, streams = 2)
            plan.started(set = 1, stream = 1)
            assertEquals("one side of two: $end", 0L, plan.ended(end).waitMs)
            assertEquals("it is not full: $end", null, plan.refused())

            // Nothing stands behind the engine that took over.
            plan.granted("assemblyai", otherEngine = true)
            plan.opened(set = 2, streams = 2)
            assertTrue("$end", plan.ended(SttCapacity.End.Dropped).waitMs!! > 0)
            assertEquals("$end", SttCapacity.Next(null, SttCapacity.Shown.Unavailable), plan.ended(SttCapacity.End.Refused))
        }
    }

    @Test
    fun `an engine that refuses for good in the middle of a call gives way like a lost line`() {
        val plan = plan()
        plan.granted("soniox", otherEngine = true, fallsBack = true)
        plan.opened(set = 1, streams = 1)
        assertTrue(plan.started(set = 1, stream = 1))
        val next = plan.ended(SttCapacity.End.Refused)
        assertEquals(SttCapacity.Shown.Reconnecting, next.shown)
        assertTrue("it waits as for any lost line: ${next.waitMs}", next.waitMs!! > 0)
    }

    @Test
    fun `a line that is gone for good never goes round and round`() {
        val plan = plan()
        val waits = List(3) { nth ->
            plan.granted("soniox", otherEngine = true, fallsBack = true)
            plan.opened(set = nth, streams = 1)
            plan.ended(SttCapacity.End.Dropped).waitMs!!
        }
        assertEquals(listOf(0L, 0L), waits.take(2))
        assertTrue("$waits", waits[2] > 0)
    }

    @Test
    fun `the engine that refused is named until the server has heard it, through a network that is away`() {
        val plan = plan()
        plan.granted("soniox", otherEngine = true)
        plan.ended(SttCapacity.End.Busy)
        assertEquals("soniox", plan.refused())
        // The one question that named it found no network.
        assertTrue(plan.ended(SttCapacity.End.Dropped).waitMs!! > 0)
        assertEquals("soniox", plan.refused())
        // The server heard it and has nobody with room: named again and again, that engine would be kept out for ever.
        plan.queued(full = true)
        assertEquals(null, plan.refused())
    }

    @Test
    fun `no engine with room is said as it is, whether captions were live or not`() {
        assertEquals(SttCapacity.Shown.NoRoom, plan().queued(full = true))
        assertEquals(SttCapacity.Shown.Starting, plan().queued())
    }

    @Test
    fun `sound that waits for room is the newest minute, and is given away once`() {
        val held = HeldSound(keepMs = 100)
        assertTrue(held.add(ByteArray(1_600) { 1 }))
        assertTrue(held.add(ByteArray(1_600) { 2 }))
        assertTrue(held.add(ByteArray(1_600) { 3 }))
        assertEquals(listOf<Byte>(2, 3), held.take().toList().chunked(1_600).map { it.first() })
        assertFalse("from now on it is for the stream", held.add(ByteArray(1_600) { 4 }))
        assertEquals(0, held.take().size)
    }
}
