package com.echoledger.mobile.madad.ear

import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.net.SttEvent
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The streams of a call around the ear's rules: its clock, the hand-over, a break, one track. No sound here is speech. */
class FirstEarTest {
    private val thread = TestThread()
    private val rules = TestRules()
    private val streams = mutableListOf<TestStream>()
    private val record = mutableListOf<String>()
    private val captions = mutableListOf<String>()
    private val reports = mutableListOf<String>()
    private val scope = CoroutineScope(Dispatchers.Unconfined)

    /** What the server says next, and how often it was asked. */
    private var answer: suspend () -> SttTokenResponse? = { ticket("g${asked - 1}") }
    private var asked = 0
    private var translates: suspend () -> SttTokenResponse = { error("no translation here") }

    private val tickets = EarTickets(
        translated = { translates() },
        plain = {
            asked++
            answer()
        },
        unused = { reports += "${it.grantId} unused" },
        scope = scope,
        steadyMs = { thread.nowMs }
    )

    private fun ear(everybody: Boolean = false, noRoom: () -> Boolean = { false }) = FirstEar(
        everybody = everybody,
        makeRules = { rules },
        door = object : EarDoor {
            override fun heard(line: Long, input: String) {
                record += "$line $input"
            }

            override fun app(input: String) {
                record += input
            }
        },
        tickets = tickets,
        open = { grant, listener -> TestStream(grant, listener).also { streams += it } },
        usage = object : EarUsage {
            override fun opened(token: SttTokenResponse, use: () -> EarUse): () -> Unit =
                { use().let { reports += "${token.grantId} ${it.streams} x ${it.streamedMs} ms" } }

            override fun unused(token: SttTokenResponse) {
                reports += "${token.grantId} unused"
            }
        },
        captions = object : EarCaptions {
            override fun event(side: EarSide, event: SttEvent) {
                captions += "$side $event"
            }

            override fun shown(what: SttCapacity.Shown?) {
                captions += "shown $what"
            }
        },
        recordedMs = { thread.nowMs - START },
        scope = scope,
        steadyMs = { thread.nowMs },
        thread = thread,
        noRoom = noRoom
    )

    /** [ms] of sound of both sides, in pieces of 100 ms, and the time it takes. [loud]: somebody speaks. */
    private fun FirstEar.speak(ms: Long, loud: Boolean = true, sides: List<EarSide> = EarSide.entries) {
        repeat((ms / 100).toInt()) {
            val from = thread.nowMs - START
            sides.forEach { side -> sound(side, piece(from, loud), from) }
            thread.pass(100)
        }
    }

    /** 100 ms of sound that knows where it was: each sample is its place, or a little of nothing. */
    private fun piece(fromMs: Long, loud: Boolean): ByteArray {
        val place = (fromMs / 100).toInt()
        val value = if (loud) 1_000 + place else place % 100
        return ByteArray(3_200) { if (it % 2 == 0) value.toByte() else (value shr 8).toByte() }
    }

    private fun pieces(which: IntRange): ByteArray = which.flatMap { piece(it * 100L, true).toList() }.toByteArray()

    /** All sound of [side] that the streams got, one after the other. */
    private fun got(side: EarSide): ByteArray = streams.filter { it.side == side }.flatMap { it.got }.toByteArray()

    @Test
    fun `each side has its stream, and the times of an engine begin where its first sound was`() {
        val ear = ear()
        thread.pass(700)
        ear.start()
        assertEquals(listOf(EarSide.ME, EarSide.THEM), streams.map { it.side })
        assertTrue(streams.all { it.started })
        ear.speak(300)
        val (me, them) = streams
        them.threwAwayMs = 200
        me.says("a")
        them.says("b")
        assertEquals(
            listOf(
                "start",
                "opened ME 0 soniox_rt_header",
                "opened THEM 0 soniox_rt_header",
                "heard ME 0 from 700: a",
                // The engine never got its first 200 ms, so it counts from behind them.
                "heard THEM 0 from 900: b"
            ),
            rules.steps()
        )
        assertEquals(listOf("1 ME: a", "2 THEM: b"), record)
        assertEquals("both sides' levels", 6, rules.asked.count { it.startsWith("level") })
        // Today's captions hear the same streams, on the recording's clock.
        me.captions(SttEvent.Partial("a"))
        them.captions(SttEvent.Final("b", 50, 90))
        assertEquals(listOf("ME Partial(text=a)", "THEM Final(text=b, startMs=950, endMs=990)"), captions)
    }

    @Test
    fun `before a ticket ends the next streams take over in a pause, and every piece of sound goes to one stream`() {
        val ear = ear()
        ear.start()
        streams.forEach { it.begins() }
        ear.speak(1_000)
        thread.pass(878_900)
        assertEquals("not before it is time", 1, asked)
        ear.speak(200)
        assertEquals("20 seconds before the end", 2, asked)
        val (oldMe, oldThem, me, them) = streams
        assertTrue(me.started && me.got.isEmpty())
        ear.speak(1_000, loud = false)
        assertTrue("a pause before the next streams have started moves nothing", me.got.isEmpty() && !oldMe.stopped)
        me.begins()
        ear.speak(500)
        assertTrue("only one of them has started", me.got.isEmpty())
        them.begins()
        ear.speak(500)
        assertTrue("nobody has paused", me.got.isEmpty())
        // Our user pauses for 200 ms; what the old stream has not sent goes along.
        oldMe.unsent = 640
        ear.speak(200, loud = false, sides = listOf(EarSide.ME))
        ear.speak(100, sides = listOf(EarSide.ME))
        assertTrue(oldMe.stopped && !oldThem.stopped)
        assertEquals("moved ME 0 to 1", rules.steps().last())
        val moved = thread.nowMs - START - 100
        me.says("new")
        oldMe.says("old")
        assertEquals(listOf("heard ME 1 from ${moved - 20}: new", "heard ME 0 from 0: old"), rules.steps().takeLast(2))
        // The old stream's unfinished words would fight the new one's; its last line still comes.
        captions.clear()
        oldMe.captions(SttEvent.Partial("old"))
        oldMe.captions(SttEvent.Final("old.", 100, 200))
        assertEquals(listOf("ME Final(text=old., startMs=100, endMs=200)"), captions)
        oldMe.finishes()
        assertTrue("one report for both of its streams, once both have ended: $reports", reports.isEmpty())
        // The other side never pauses: five seconds before the end its sound moves all the same.
        ear.speak(17_000, sides = listOf(EarSide.THEM))
        assertTrue(oldThem.stopped)
        oldThem.finishes()
        assertEquals(1, reports.size)
        assertTrue(reports[0], reports[0].startsWith("g0 2 x "))
        assertEquals("no side was lost", emptyList<String>(), rules.steps().filter { it.endsWith("lost") })
    }

    @Test
    fun `the sound of a hand-over is whole and in its order`() {
        val ear = ear()
        answer = { ticket("g", seconds = 60) }
        ear.start()
        streams.forEach { it.begins() }
        ear.speak(41_000)
        streams.drop(2).forEach { it.begins() }
        streams[0].unsent = 1_000
        ear.speak(20_000)
        val expected = (0 until 610).flatMap { piece(it * 100L, true).toList() }.toByteArray()
        for (side in EarSide.entries) assertArrayEquals(expected, got(side))
        assertTrue("both had their share", streams.take(4).all { it.got.size > 100_000 })
    }

    /** The server turned the checks off for this person in the middle of the call. */
    private fun turnedOff(then: suspend () -> SttTokenResponse?): FirstEar {
        val ear = ear()
        tickets.languages = EarLanguages(SideLanguages("ur", true, "en"), SideLanguages("en", true, "ur"))
        translates = { ticket("t", seconds = 60) }
        ear.start()
        streams.forEach { it.begins() }
        translates = { throw ApiException(403, "off", code = "turned_off") }
        answer = then
        // The next ticket is asked for 20 s before this one ends.
        ear.speak(41_000)
        assertEquals("nobody translates any more", listOf(true, true), streams.take(2).map { it.stopped })
        return ear
    }

    @Test
    fun `when the checks are turned off nothing translates on, and the captions lose no sound`() {
        val ear = turnedOff { ticket("plain") }
        assertEquals("they need not have started", 4, streams.size)
        streams.drop(2).forEach { it.begins() }
        ear.speak(1_000)
        val expected = (0 until 420).flatMap { piece(it * 100L, true).toList() }.toByteArray()
        for (side in EarSide.entries) assertArrayEquals(expected, got(side))
        assertTrue(streams.drop(2).none { it.stopped })
    }

    @Test
    fun `when the checks are turned off and nobody gives captions, the sound waits for them`() {
        val ear = turnedOff { throw EarTickets.NotNow(0) }
        assertEquals("shown Reconnecting", captions.last())
        streams.forEach { it.finishes() }
        answer = { ticket("plain") }
        ear.speak(6_000)
        assertEquals(4, streams.size)
        assertArrayEquals("from the moment they ended", piece(40_000, true), streams[2].got.take(3_200).toByteArray())
    }

    @Test
    fun `the streams of a paused recording change five seconds before their ticket ends`() {
        val ear = ear()
        ear.start()
        streams.forEach { it.begins() }
        ear.speak(1_000)
        thread.pass(880_000)
        streams.drop(2).forEach { it.begins() }
        thread.pass(13_900)
        assertFalse("there is still time", streams[0].stopped || streams[1].stopped)
        thread.pass(100)
        assertTrue("no sound comes that could move them", streams[0].stopped && streams[1].stopped)
    }

    @Test
    fun `a paused recording moves to the next streams too, and next streams that do not start change nothing`() {
        val ear = ear()
        ear.start()
        streams.forEach { it.begins() }
        ear.speak(1_000)
        thread.pass(880_000)
        assertEquals(4, streams.size)
        streams[2].begins()
        thread.pass(14_500)
        assertFalse("one of the next two has not started: the old ones hear on", streams[0].stopped)
        streams[3].begins()
        assertTrue("the last moment has passed, so at once", streams[0].stopped && streams[1].stopped)
        assertEquals(listOf("moved ME 0 to 1", "moved THEM 0 to 1"), rules.steps().filter { it.startsWith("moved") })

        // Their own next streams break before they start.
        thread.pass(870_000)
        assertEquals(6, streams.size)
        streams[4].breaks(SttCapacity.End.Busy)
        assertTrue("both go, and their ticket is reported", streams[5].stopped)
        streams[5].finishes()
        assertEquals("g2 2 x 0 ms", reports.last())
        ear.speak(100)
        assertEquals("the ones that hear still do", 3_200, streams[2].got.size)
        assertTrue("and the captions say nothing of it", captions.none { it.startsWith("shown R") || it.startsWith("shown U") })
    }

    @Test
    fun `after a break the sound that waited goes first, and the dead streams are reported before the next are asked for`() {
        val ear = ear()
        ear.start()
        streams.forEach { it.begins() }
        ear.speak(5_000)
        val (me, them) = streams.toList()
        them.unsent = 3_200
        them.breaks()
        assertTrue("the ticket is for both sides", me.stopped)
        assertEquals("shown Reconnecting", captions.last())
        assertEquals(listOf("THEM is gone"), record)
        me.says("last words")
        assertEquals("what it still says counts", "1 ME: last words", record.last())
        thread.pass(200)
        me.finishes()
        assertEquals(listOf("g0 2 x 5000 ms"), reports)
        assertEquals(listOf("THEM is gone", "1 ME: last words", "ME is gone"), record)
        ear.speak(4_700)
        assertEquals("five seconds after the break", 1, asked)
        ear.speak(200)
        assertEquals(2, asked)
        val (newMe, newThem) = streams.drop(2)
        newMe.says("m")
        newThem.says("t")
        // Our user's sound was sent up to the break, theirs had 100 ms waiting.
        assertEquals(listOf("heard ME 1 from 5200: m", "heard THEM 1 from 4900: t"), rules.steps().takeLast(2))
        assertEquals("a new start for the rules too", 2, rules.steps().count { it == "start" })
        ear.speak(1_000)
        // Nothing was recorded for 200 ms after the break: silence there, so that no word stands too early.
        val expected = pieces(0 until 50) + ByteArray(6_400) + pieces(52 until (thread.nowMs - START).toInt() / 100)
        assertArrayEquals("each piece once", expected, got(EarSide.THEM))
        newMe.begins()
        newThem.begins()
        assertEquals("shown null", captions.last { it.startsWith("shown") })
    }

    @Test
    fun `after too many breaks the ear waits to be asked`() {
        val ear = ear()
        ear.start()
        streams.forEach { it.begins() }
        ear.speak(1_000)
        // The next ones never start. After the fourth try in a row nobody tries by himself any more.
        repeat(4) { n ->
            streams.takeLast(2).forEach { it.breaks() }
            thread.pass(300_000)
            assertEquals(n + 2, asked)
        }
        streams.takeLast(2).forEach { it.breaks() }
        assertEquals("shown Unavailable", captions.last())
        ear.speak(2_000)
        thread.pass(600_000)
        assertEquals("nobody is asked again by itself", 5, asked)
        ear.start()
        assertEquals("the person asked", 6, asked)
        assertEquals("old sound is not heard later", 0, streams.last().got.size)
    }

    @Test
    fun `a network that is away longer than the first wait is waited for, and the sound of the last ten seconds is heard`() {
        val ear = ear()
        ear.start()
        streams.forEach { it.begins() }
        ear.speak(1_000)
        answer = { throw EarTickets.NotNow(0) }
        streams[0].breaks()
        streams.forEach { it.finishes() }
        ear.speak(6_000)
        assertEquals("nobody answered", 2, asked)
        assertEquals("shown Reconnecting", captions.last())
        assertEquals("the ear only begins again with new streams", 1, rules.steps().count { it == "start" })
        answer = { ticket("g") }
        ear.speak(15_000)
        assertEquals(3, asked)
        val (me, them) = streams.drop(2)
        assertEquals(EarSide.ME to EarSide.THEM, me.side to them.side)
        me.says("m")
        // Asked 5 s and 15 s after the break: what was said until 11 s has given way.
        assertEquals("heard ME 1 from 11000: m", rules.steps().last())
        assertArrayEquals(piece(11_000, true), me.got.take(3_200).toByteArray())
        assertEquals(11_000 * FirstEar.BYTES_PER_MS, me.got.size)
    }

    @Test
    fun `what a broken stream left behind gives way little by little, not all at once`() {
        val ear = ear()
        ear.start()
        streams.forEach { it.begins() }
        ear.speak(9_900)
        // Nothing of it ever left the phone.
        streams[0].unsent = 9_900 * FirstEar.BYTES_PER_MS
        streams[0].breaks()
        streams.forEach { it.finishes() }
        ear.speak(5_000)
        assertEquals("five seconds after the break", 2, asked)
        assertArrayEquals(
            "the newest ten seconds",
            (49 until 149).flatMap {
                piece(it * 100L, true).toList()
            }.toByteArray(),
            streams[2].got.toByteArray()
        )
    }

    @Test
    fun `a hole in the sound that waits is silence, and moves no word`() {
        val ear = ear()
        val late = CompletableDeferred<SttTokenResponse?>()
        answer = { late.await() }
        ear.start()
        ear.speak(1_000)
        // Two seconds of it never came.
        thread.pass(2_000)
        ear.speak(1_000)
        late.complete(ticket("g"))
        assertArrayEquals(pieces(0 until 10) + ByteArray(64_000) + pieces(30 until 40), got(EarSide.ME))
        streams[0].says("m")
        assertEquals("heard ME 0 from 0: m", rules.steps().last())
    }

    @Test
    fun `sound that waits begins anew after a hole longer than all that is kept`() {
        val ear = ear()
        val late = CompletableDeferred<SttTokenResponse?>()
        answer = { late.await() }
        ear.start()
        ear.speak(1_000)
        thread.pass(11_000)
        ear.speak(1_000)
        late.complete(ticket("g"))
        assertArrayEquals(pieces(120 until 130), got(EarSide.ME))
        streams[0].says("m")
        assertEquals("heard ME 0 from 12000: m", rules.steps().last())
    }

    @Test
    fun `a no is asked for once, and a server that names a time is not asked before it`() {
        val ear = ear()
        ear.start()
        streams.forEach { it.begins() }
        answer = { throw EarTickets.NotNow(40_000) }
        streams[0].breaks()
        streams.forEach { it.finishes() }
        thread.pass(5_000)
        assertEquals(2, asked)
        thread.pass(39_000)
        assertEquals("before its time", 2, asked)
        answer = { null }
        thread.pass(1_000)
        assertEquals(3, asked)
        thread.pass(600_000)
        assertEquals("a no", 3, asked)
    }

    @Test
    fun `sound that was let go while the ear was busy moves no word`() {
        val ear = ear()
        ear.start()
        ear.speak(100)
        val pieces = (FirstEar.MOST_SOUND_BYTES / 3_200).toInt() + 21
        // While this runs, everything else of the ear waits.
        thread.run { repeat(pieces) { n -> ear.sound(EarSide.ME, piece(100, true), 100L + n * 100) } }
        ear.sound(EarSide.ME, piece(100, true), 100L + pieces * 100)
        streams[0].says("m")
        assertEquals("twenty pieces of 100 ms are missing", "heard ME 0 from 2000: m", rules.steps().last())
    }

    @Test
    fun `sound that waits longer than ten seconds gives way to newer sound`() {
        val ear = ear()
        val late = CompletableDeferred<SttTokenResponse?>()
        answer = { late.await() }
        ear.start()
        ear.speak(12_000)
        late.complete(ticket("g"))
        val (me, _) = streams.toList()
        assertEquals(10_000 * FirstEar.BYTES_PER_MS, me.got.size)
        me.says("m")
        assertEquals("heard ME 0 from 2000: m", rules.steps().last())
        assertArrayEquals(piece(2_000, true), me.got.take(3_200).toByteArray())
    }

    @Test
    fun `when no engine has room a whole minute waits, and stands where it was said`() {
        val ear = ear(noRoom = { true })
        val late = CompletableDeferred<SttTokenResponse?>()
        answer = { late.await() }
        ear.start()
        ear.speak(61_000)
        late.complete(ticket("g"))
        val (me, _) = streams.toList()
        assertEquals(60_000 * FirstEar.BYTES_PER_MS, me.got.size)
        me.says("m")
        assertEquals("heard ME 0 from 1000: m", rules.steps().last())
    }

    @Test
    fun `with one track there is one stream, and nobody compares two sides`() {
        val ear = ear(everybody = true)
        answer = { ticket("g", sides = listOf("me")) }
        ear.start()
        ear.speak(500, sides = listOf(EarSide.ME))
        assertEquals(1, streams.size)
        assertEquals(16_000, streams[0].got.size)
        assertEquals("no levels", emptyList<String>(), rules.asked.filter { it.startsWith("level") })
        streams[0].breaks()
        assertEquals("ended ME 0 lost", rules.steps().last())
        assertEquals("g 1 x 500 ms", reports.single())
    }

    @Test
    fun `switched off and on again it is the same ear, and the old streams finish first`() {
        val ear = ear()
        ear.start()
        streams.forEach { it.begins() }
        ear.speak(1_000)
        ear.stop()
        ear.start()
        assertEquals("their last words are still to come", 1, asked)
        streams[0].says("one")
        streams[0].finishes()
        // The other stream says nothing more, not even that it is done.
        thread.pass(2_900)
        assertEquals(1, asked)
        thread.pass(200)
        assertEquals(2, asked)
        assertEquals(listOf("g0 2 x 1000 ms"), reports)
        streams[2].says("two")
        assertEquals("numbers go on", listOf("1 ME: one", "2 ME: two"), record)
        assertFalse(rules.closed)
        ear.close()
        streams[2].says("three")
        assertEquals("3 ME: three", record.last())
        thread.pass(3_100)
        assertTrue(rules.closed && thread.closed)
        assertEquals(2, reports.size)
        assertEquals("nothing was lost", 1, rules.steps().count { it == "ended ME 0" })
    }

    @Test
    fun `a stream that never got through is not paid for`() {
        for ((through, report) in listOf(1 to "g 1 x 1000 ms", 0 to "g 2 x 0 ms")) {
            streams.clear()
            reports.clear()
            answer = { ticket("g") }
            val ear = ear()
            ear.start()
            streams.drop(through).forEach { it.getsThrough = false }
            ear.speak(1_000)
            ear.stop()
            streams.forEach { it.finishes() }
            assertEquals(listOf(report), reports)
        }
    }

    @Test
    fun `a ticket that comes after the end opens nothing and is given back`() {
        val ear = ear()
        val late = CompletableDeferred<SttTokenResponse?>()
        answer = { late.await() }
        ear.start()
        ear.stop()
        late.complete(ticket("late"))
        assertEquals(emptyList<TestStream>(), streams)
        assertEquals(listOf("late unused"), reports)
        // The server has none to give: it is not asked again and again.
        answer = { null }
        ear.start()
        ear.speak(5_000)
        assertEquals(2, asked)
        assertTrue(streams.isEmpty())
    }

    @Test
    fun `a ticket that comes when the ear has gone is given back too`() {
        val ear = ear()
        val late = CompletableDeferred<SttTokenResponse?>()
        answer = { late.await() }
        ear.start()
        ear.close()
        ear.loudspeaker(true)
        assertEquals("nobody asks rules that are gone", emptyList<String>(), rules.steps())
        late.complete(ticket("late"))
        assertEquals(listOf("late unused"), reports)
        assertTrue(streams.isEmpty() && thread.closed)
    }

    @Test
    fun `of a deleted recording nothing more goes into the record`() {
        val ear = ear()
        ear.start()
        streams[0].says("one")
        ear.forget()
        streams[0].says("two")
        thread.pass(5_000)
        assertEquals(listOf("1 ME: one"), record)
        assertTrue("its cost is reported all the same", reports.size == 1 && rules.closed)
    }

    @Test
    fun `the rules are asked again when they want to be, and told about names and the loudspeaker`() {
        val ear = ear()
        ear.names("the names")
        ear.start()
        ear.loudspeaker(true)
        rules.dueMs = thread.nowMs + 1_500
        streams[0].says("one")
        thread.pass(1_400)
        assertFalse("tick" in rules.steps())
        thread.pass(200)
        assertEquals(1, rules.steps().count { it == "tick" })
        thread.pass(60_000)
        assertEquals(1, rules.steps().count { it == "tick" })
        assertEquals("names the names", rules.steps().first())
        assertTrue("loudspeaker true" in rules.steps())
    }

    @Test
    fun `what still waits when the last stream has ended is told before the rules go`() {
        val ear = ear()
        ear.start()
        rules.dueMs = thread.nowMs + 60_000
        streams[0].says("one")
        ear.close()
        thread.pass(5_000)
        assertEquals("tick", rules.steps().last())
        assertTrue(rules.closed)
    }

    @Test
    fun `without the library the captions go on`() {
        val heard = mutableListOf<SttEvent>()
        val ear = FirstEar(
            everybody = false,
            makeRules = { throw UnsatisfiedLinkError() },
            door = object : EarDoor {
                override fun heard(line: Long, input: String): Unit = error("no words without rules")

                override fun app(input: String): Unit = error("nothing without rules")
            },
            tickets = tickets,
            open = { grant, listener -> TestStream(grant, listener).also { streams += it } },
            usage = object : EarUsage {
                override fun opened(token: SttTokenResponse, use: () -> EarUse): () -> Unit = {}

                override fun unused(token: SttTokenResponse) = Unit
            },
            captions = object : EarCaptions {
                override fun event(side: EarSide, event: SttEvent) {
                    heard += event
                }

                override fun shown(what: SttCapacity.Shown?) = Unit
            },
            recordedMs = { 0 },
            scope = scope,
            steadyMs = { thread.nowMs },
            thread = thread
        )
        ear.start()
        streams[0].says("one")
        streams[0].captions(SttEvent.Partial("one"))
        assertEquals(listOf<SttEvent>(SttEvent.Partial("one")), heard)
    }

    @Test
    fun `how loud a piece of sound is`() {
        assertEquals(0f, FirstEar.rms(ByteArray(0)), 0f)
        assertEquals(0f, FirstEar.rms(ByteArray(640)), 0f)
        // -16,384 and 16,384: half of the most.
        assertEquals(0.5f, FirstEar.rms(byteArrayOf(0, -64, 0, 64)), 0.0001f)
        assertNull(EarAnswer.read(byteArrayOf()).broke)
    }

    private companion object {
        const val START = 5_000_000L
    }
}
