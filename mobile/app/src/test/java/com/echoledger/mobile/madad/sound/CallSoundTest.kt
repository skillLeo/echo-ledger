package com.echoledger.mobile.madad.sound

import com.echoledger.mobile.madad.keeper.MadadLibrary
import com.echoledger.mobile.madad.relay.CallNews
import com.echoledger.mobile.madad.relay.CallPolicy
import com.echoledger.mobile.madad.relay.CallRelay
import com.echoledger.mobile.madad.relay.CallTicket
import com.echoledger.mobile.madad.relay.PretendRelay
import com.echoledger.mobile.madad.relay.PretendTalk
import com.echoledger.mobile.madad.relay.TicketAnswer
import com.echoledger.mobile.madad.sound.CallSound.Hole
import java.util.concurrent.CopyOnWriteArrayList
import kotlin.math.PI
import kotlin.math.abs
import kotlin.math.pow
import kotlin.math.sin
import kotlin.math.sqrt
import kotlin.random.Random
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/** The sound of a call from the recorder to the relay's ear (MA-15c), through the real library: every word at its place. */
class CallSoundTest {
    private val tap = SoundTap()
    private lateinit var sound: CallSound
    private var ear = 0L

    @Before
    fun setUp() {
        MadadLibrary.need()
        ear = SoundEar.create()
        sound = CallSound(tap, steadyMs = { nowMs })
    }

    @After
    fun tearDown() {
        if (ear == 0L) return
        sound.close()
        SoundEar.close(ear)
    }

    /** What the capture helper has sent: it goes on during a pause, the recording does not. */
    private var piped = 0L
    private var recorded = 0L
    private val nowMs get() = piped / 48

    /** Where the recording's sound comes from: from this frame of it on, that far ahead in what was sent. */
    private val moved = mutableListOf(0L to 0L)

    /** Each side is a voice that nobody has: what a speaker says at this moment of the call. */
    private fun said(side: Int, frame: Long): Short = VOICES[side].let { it[(frame % it.size).toInt()] }

    private fun stereo(frames: Int) = ShortArray(2 * frames) { said(it % 2, piped + it / 2) }

    /** The recorder writes [ms] of sound, then hands it on; [without]: a side the helper had nothing of. */
    private fun record(ms: Int, without: Int? = null) {
        val pcm = stereo(ms * 48)
        if (without != null) for (at in without until pcm.size step 2) pcm[at] = 0
        piped += ms * 48
        recorded += ms * 48
        tap.put(pcm, recorded, piped)
    }

    private fun pause(ms: Int) {
        piped += ms * 48
        moved += recorded to piped - recorded
    }

    /** A connection that takes what there is; the codes of the ear that are not a side. */
    private fun send(flush: Boolean = false): List<Int> =
        generateSequence { sound.take(flush) }.map { SoundEar.hears(ear, it) }.filter { it !in 0..1 }.toList()

    private fun recordAndSend(ms: Int, without: Int? = null) {
        for (piece in 0 until ms / 100) {
            record(100, without)
            assertEquals("the relay takes all of it", emptyList<Int>(), send())
        }
    }

    private fun heard(side: Int, fromMs: Long, toMs: Long) = SoundEar.heard(ear, side, fromMs, toMs)

    /** That second of the recording is there, and no more than 1 ms beside its place. */
    private fun assertInPlace(side: Int, fromMs: Long, toMs: Long = fromMs + 500) {
        val got = heard(side, fromMs, toMs)
        assertNotNull("side $side is missing somewhere between $fromMs and $toMs", got)
        val (lag, likeness) = place(side, fromMs, got!!)
        assertTrue("side $side at $fromMs: ${lag / 16.0} ms beside its place", abs(lag) <= 16)
        assertTrue("side $side at $fromMs: only $likeness like what was said", likeness > 0.9)
    }

    /** Where [got] fits best, in samples beside its place, up to 40 ms, and how well. */
    private fun place(side: Int, fromMs: Long, got: ShortArray): Pair<Int, Double> {
        val reach = 640
        val ahead = moved.last { it.first <= fromMs * 48 }.second
        val said = DoubleArray(got.size + 2 * reach) { sample ->
            // Three frames of the recording are one sample here.
            (0..2).sumOf { said(side, fromMs * 48 + ahead + (sample - reach) * 3L + it).toInt() } / 3.0
        }
        val loud = sqrt(got.sumOf { it.toDouble() * it })
        return (-reach..reach).map { lag ->
            var both = 0.0
            var own = 0.0
            for (i in got.indices) {
                val s = said[i + reach + lag]
                both += got[i] * s
                own += s * s
            }
            lag to both / (loud * sqrt(own) + 1e-9)
        }.maxBy { it.second }
    }

    @Test
    fun `ten minutes stand at the recording's own places - after a call that rang, a pause and three seconds alone`() {
        // It rang for 40 seconds; that part comes in one go when the call is answered.
        record(40_000)
        assertEquals(emptyList<Int>(), send())
        assertEquals("what was thrown away here was never on its way", 0, sound.thrownMs())
        recordAndSend(2_000)
        for (side in 0..1) {
            assertNull("before the last five seconds nothing went", heard(side, 34_000, 34_500))
            for (at in 35_500L..41_000 step 500) assertInPlace(side, at)
        }

        recordAndSend(60_000)
        for (at in listOf(60_000L, 90_000)) for (side in 0..1) assertInPlace(side, at)
        pause(25_000)
        recordAndSend(60_000)
        // The pause was at 102 s of the recording. No clip lies over it: there the sound jumps. The ear keeps 90 seconds.
        for (at in listOf(75_000L, 90_000, 101_300, 102_100, 102_700, 140_000, 161_000)) {
            for (side in 0..1) assertInPlace(side, at)
        }

        // No connection for 3 s: all of it waits, and goes when the connection is back.
        repeat(30) { record(100) }
        assertTrue("${sound.waitingMs()}", sound.waitingMs() in 2_900..3_100)
        assertEquals(emptyList<Int>(), send())
        recordAndSend(1_000)
        for (side in 0..1) for (at in 161_500L..165_000 step 500) assertInPlace(side, at)
        assertEquals(0, sound.thrownMs())

        while (recorded < 600L * 48_000) {
            recordAndSend(30_000)
            for (side in 0..1) for (back in listOf(29_000L, 15_000, 1_000)) assertInPlace(side, recorded / 48 - back)
        }
    }

    @Test
    fun `a break of twenty seconds keeps the last five, says so, and the rest stays at its place`() {
        recordAndSend(5_000)
        repeat(200) { record(100) }
        assertEquals(emptyList<Int>(), send())
        recordAndSend(1_000)
        assertTrue("${sound.thrownMs()}", sound.thrownMs() in 14_900..15_100)
        for (side in 0..1) {
            assertInPlace(side, 4_000)
            assertNull(heard(side, 10_000, 10_500))
            for (at in listOf(20_500L, 23_000, 25_200)) assertInPlace(side, at)
        }
    }

    @Test
    fun `muted my side is missing, not silent, and the other goes on`() {
        recordAndSend(3_000)
        tap.muted = true
        recordAndSend(3_000)
        tap.muted = false
        recordAndSend(3_000)
        send(flush = true)
        assertInPlace(0, 2_300)
        assertNull(heard(0, 3_500, 4_000))
        assertInPlace(0, 6_200)
        for (at in 1_000L..8_000 step 1_000) assertInPlace(1, at)
    }

    @Test
    fun `where the helper had no sound of a side is a gap, and never silence`() {
        recordAndSend(3_000)
        sound.hole(Hole.read("hole 1 $piped open")!!)
        val from = piped
        recordAndSend(1_000, without = 1)
        sound.hole(Hole.read("hole 1 $from $piped")!!)
        recordAndSend(3_000)
        // The word comes a moment after the sound it is about.
        val late = piped
        record(100, without = 1)
        assertEquals(emptyList<Int>(), send())
        sound.hole(Hole(1, late, null))
        recordAndSend(400, without = 1)
        sound.hole(Hole(1, late, piped))
        recordAndSend(3_000)
        send(flush = true)

        assertInPlace(1, 2_300)
        assertNull(heard(1, 3_200, 3_700))
        assertInPlace(1, 4_100)
        assertInPlace(1, 6_300)
        assertNull(heard(1, 7_000, 7_100))
        assertNull(heard(1, 7_200, 7_400))
        assertInPlace(1, 7_600)
        for (at in 1_000L..9_500 step 500) assertInPlace(0, at)
    }

    @Test
    fun `a word of the helper that is none about a hole is none`() {
        assertEquals(Hole(1, 48_000, 57_600), Hole.read("hole 1 48000 57600"))
        assertEquals(Hole(0, 48_000, null), Hole.read("hole 0 48000 open"))
        val sides = listOf("", "hole", "hole 2 1 2", "Hole 1 5 6")
        val places = listOf("hole 1 -5 9", "hole 1 5", "hole 1 5 6 7", "hole 1 99999999999999999999 open")
        for (word in sides + places) assertNull(word, Hole.read(word))
    }

    @Test
    fun `forgotten sound never goes, and the next begins at its own place`() {
        recordAndSend(2_000)
        repeat(10) { record(100) }
        sound.forget()
        assertTrue("nothing is left in the queue", tap.blank)
        assertEquals(0, tap.waitingMs)
        // On hold: nobody asks for sound, so not one sample is taken.
        repeat(20) { record(100) }
        assertTrue(tap.blank)
        assertNull("the first question opens it again", sound.take(flush = true))
        recordAndSend(1_000)
        send(flush = true)
        for (side in 0..1) {
            assertNull(heard(side, 2_200, 2_700))
            assertNull(heard(side, 4_000, 4_500))
            assertInPlace(side, 5_100)
        }
    }

    @Test
    fun `after the stop nothing goes any more, whatever comes`() {
        recordAndSend(1_000)
        repeat(5) { record(100) }
        sound.stop()
        assertTrue(tap.blank)
        assertNull(sound.take(flush = true))
        assertFalse("the queue stays closed", tap.wanted)
        repeat(5) { record(100) }
        assertNull(sound.take(flush = true))
        assertEquals(0, sound.waitingMs())
        assertTrue(tap.blank)
        assertNull(heard(1, 1_000, 1_400))
    }

    @Test
    fun `over a real connection that breaks twice the ear has every second beside the breaks`() {
        val relay = PretendRelay()
        val news = CopyOnWriteArrayList<CallNews>()
        // Android's own clocks stand still in a test without Android.
        val steady = { System.nanoTime() / 1_000_000 }
        val call = CallRelay(
            tickets = { TicketAnswer.Here(CallTicket(relay.url, "t", 900_000, emptyList())) },
            talk = PretendTalk(),
            sound = sound,
            networks = { AutoCloseable {} },
            policy = CallPolicy(backoffMs = listOf(10, 20, 40), ticketRetryMs = 50, notYetMs = 10, pingMs = 2_000),
            clock = steady,
            awake = steady
        ) { news += it }
        fun waitFor(what: () -> String, check: () -> Boolean) {
            val until = System.nanoTime() + 10_000_000_000
            while (!check() && System.nanoTime() < until) Thread.sleep(20)
            assertTrue(what(), check())
        }
        call.start()
        try {
            val cuts = listOf(4_000L, 8_000L)
            // Four times as fast as a call.
            for (at in 0L until 12_000 step 100) {
                if (at in cuts) relay.cut()
                record(100)
                call.wake()
                Thread.sleep(25)
            }
            fun all() = relay.connections.flatMap { it.sounds }
            // 240 pieces, less what was on its way when the cable was cut.
            waitFor({ "240 pieces, less what was cut, not ${relay.connections.map { it.sounds.size }}" }) { all().size >= 225 }
            Thread.sleep(200)
            assertEquals(3, relay.connections.size)
            val refused = all().map { SoundEar.hears(ear, it.toByteArray()) }.filter { it !in 0..1 }
            assertEquals("nothing twice, nothing broken", emptyList<Int>(), refused)
            for (at in listOf(500L, 1_500, 3_000, 5_000, 6_500, 7_300, 9_000, 10_500, 11_200)) for (side in 0..1) assertInPlace(side, at)
        } finally {
            call.leave()
            // The library's sound may be closed only when the connection's thread has gone.
            waitFor({ "the end" }) { news.lastOrNull() is CallNews.Ended }
            relay.close()
        }
    }

    private companion object {
        /** Longer than any two places a test compares, and no two of a length. */
        val VOICES = listOf(voice(seed = 1, ms = 13_700), voice(seed = 2, ms = 11_300))

        /**
         * Syllables of 60 to 220 ms, each with its own pitch and vowel, some of them hissed (services/madad-sound,
         * tests/common): the packer is made for a voice, and no two places sound alike. At the recording's 48 kHz.
         */
        fun voice(seed: Int, ms: Int): ShortArray {
            val random = Random(seed)
            val out = ShortArray(ms * 48)
            var phase = 0.0
            var next = 0
            while (next < out.size) {
                val length = random.nextInt(60, 220) * 48
                val pitch = random.nextDouble(90.0, 230.0)
                val glide = random.nextDouble(-0.2, 0.2)
                val first = random.nextDouble(300.0, 800.0)
                val second = random.nextDouble(900.0, 2_400.0)
                val loud = random.nextDouble(3_000.0, 9_000.0)
                val hiss = if (random.nextInt(4) == 0) 0.6 else 0.03
                val vowel = DoubleArray(20) {
                    val at = pitch * (it + 1)
                    1 / (1 + ((at - first) / 120).pow(2)) + 0.6 / (1 + ((at - second) / 160).pow(2))
                }
                for (n in 0 until minOf(length, out.size - next)) {
                    val along = n.toDouble() / length
                    phase += 2 * PI * pitch * (1 + glide * along) / 48_000
                    val tone = vowel.withIndex().sumOf { (harmonic, strong) -> strong * sin(phase * (harmonic + 1)) }
                    val noise = hiss * random.nextDouble(-1.0, 1.0)
                    out[next++] = (loud * sqrt(sin(PI * along)) * (tone + noise)).toInt().toShort()
                }
            }
            return out
        }
    }
}
