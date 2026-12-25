package com.echoledger.mobile.madad.sound

import com.echoledger.mobile.madad.sound.SoundPiece.Companion.SIDE_SAMPLES
import com.echoledger.mobile.recording.Pcm
import java.util.concurrent.CountDownLatch
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicLong
import java.util.concurrent.atomic.AtomicReference
import kotlin.concurrent.thread
import kotlin.random.Random
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The way of a call's sound to the relay (MA-15c): the right sound at the right place, and never in the recorder's way. */
class SoundTapTest {
    private val rate = Pcm.CAPTURE_RATE

    /** Pieces that must come through while three threads work at once. */
    private val enough = 1_000L

    /** A sound that says where it is: every sample at 16 kHz has a value of its own for a second and more, each side another. */
    private fun mine(sample: Long): Short = (1 + sample % 30_011).toShort()

    private fun theirs(sample: Long): Short = (-1 - sample % 29_989).toShort()

    private fun stereo(startFrame: Long, frames: Int) = ShortArray(2 * frames) {
        val sample = (startFrame + it / 2) / 3
        if (it % 2 == 0) mine(sample) else theirs(sample)
    }

    /** The recorder: what it writes is on the recording's clock, and only then given to the tap. */
    private inner class Recorder(val tap: SoundTap) {
        var frames = 0L

        fun write(count: Int) {
            val sound = stereo(frames, count)
            frames += count
            tap.put(sound, frames)
        }

        fun writeMs(ms: Int, chunk: Int = 960) {
            var left = ms * (rate / 1_000)
            while (left > 0) {
                write(minOf(chunk, left))
                left -= minOf(chunk, left)
            }
        }
    }

    private class Got(val startMs: Long, val me: Boolean, val mine: ShortArray, val theirs: ShortArray)

    private fun SoundTap.next(): Got? {
        var got: Got? = null
        take { piece ->
            val sound = piece.bytes.asShortBuffer()
            val both = ShortArray(2 * SIDE_SAMPLES) { sound[it] }
            got = Got(piece.startMs, piece.me, both.copyOf(SIDE_SAMPLES), both.copyOfRange(SIDE_SAMPLES, 2 * SIDE_SAMPLES))
        }
        return got
    }

    private fun SoundTap.all(): List<Got> = generateSequence { next() }.toList()

    private fun assertInPlace(got: Got) {
        val first = got.startMs * 16
        assertArrayEquals("mine at ${got.startMs}", ShortArray(SIDE_SAMPLES) { mine(first + it) }, got.mine)
        assertArrayEquals("theirs at ${got.startMs}", ShortArray(SIDE_SAMPLES) { theirs(first + it) }, got.theirs)
    }

    @Test
    fun `ten minutes in pieces of any length arrive whole, each at its own place`() {
        val tap = SoundTap().apply { want() }
        val recorder = Recorder(tap)
        val random = Random(15)
        val got = mutableListOf<Long>()
        while (recorder.frames < 600L * rate) {
            recorder.write(random.nextInt(1, 4_000))
            if (random.nextInt(8) == 0) got += tap.all().onEach { assertInPlace(it) }.map { it.startMs }
        }
        got += tap.all().onEach { assertInPlace(it) }.map { it.startMs }
        assertEquals((0 until recorder.frames / 960).map { it * 20 }, got)
        assertEquals(0, tap.lostMs)
    }

    @Test
    fun `it is the sound the live captions get`() {
        val tap = SoundTap().apply { want() }
        val random = Random(4)
        val sound = ShortArray(2 * 960) { random.nextInt(-32_768, 32_768).toShort() }
        val before = sound.copyOf()
        tap.put(sound, 960)
        val (me, them) = Pcm.deinterleave(sound)
        val got = tap.next()!!
        assertArrayEquals(Pcm.downsample48To16(me), got.mine)
        assertArrayEquals(Pcm.downsample48To16(them), got.theirs)
        assertArrayEquals("the recorder's own sound is not touched", before, sound)
    }

    @Test
    fun `three seconds without a connection lose nothing, a minute keeps the last five`() {
        val tap = SoundTap().apply { want() }
        val recorder = Recorder(tap)
        recorder.writeMs(3_000)
        assertEquals(3_000, tap.waitingMs)
        assertEquals(150, tap.all().onEach { assertInPlace(it) }.size)
        assertEquals(0, tap.lostMs)

        recorder.writeMs(60_000)
        assertEquals(5_000, tap.waitingMs)
        val got = tap.all().onEach { assertInPlace(it) }
        assertEquals(250, got.size)
        assertEquals(58_000, got.first().startMs)
        assertEquals(55_000, tap.lostMs)
        assertEquals(0, tap.waitingMs)
    }

    @Test
    fun `a call that rang arrives in one go, and only its last five seconds are kept`() {
        val tap = SoundTap().apply { want() }
        val recorder = Recorder(tap)
        recorder.write(90 * rate + 500)
        assertEquals(4_980, tap.waitingMs)
        recorder.writeMs(20)
        val got = tap.all().onEach { assertInPlace(it) }
        assertEquals(85_020, got.first().startMs)
        assertEquals(90_000, got.last().startMs)
        assertEquals("it was never on its way, so it is not lost", 0, tap.lostMs)
    }

    @Test
    fun `nothing is taken before it is wanted and after it is forgotten`() {
        val tap = SoundTap()
        val recorder = Recorder(tap)
        recorder.writeMs(1_000)
        assertFalse(tap.wanted)
        assertNull(tap.next())
        assertTrue(tap.blank)

        tap.want()
        recorder.write(1_500)
        assertFalse(tap.blank)
        tap.forget()
        assertTrue("the piece just begun goes too", tap.blank)
        assertEquals(0, tap.waitingMs)
        recorder.writeMs(1_000)
        assertNull(tap.next())
        assertTrue(tap.blank)

        // Wanted again in the middle of a piece: it starts with the next whole one, at its own place.
        tap.want()
        recorder.writeMs(100)
        val got = tap.all().onEach { assertInPlace(it) }
        assertEquals(2_040, got.first().startMs)
        assertEquals("what was forgotten is not lost", 0, tap.lostMs)
    }

    @Test
    fun `while I am muted my side is missing and the other goes on`() {
        val tap = SoundTap().apply { want() }
        val recorder = Recorder(tap)
        recorder.writeMs(20)
        recorder.write(480)
        tap.muted = true
        recorder.write(480)
        recorder.writeMs(20)
        tap.muted = false
        recorder.writeMs(20)
        val got = tap.all()
        assertEquals("a piece in which it began counts as muted", listOf(true, false, false, true), got.map { it.me })
        assertTrue(got[1].mine.all { it == 0.toShort() })
        for (piece in got) assertEquals(theirs(piece.startMs * 16), piece.theirs[0])
    }

    @Test
    fun `a piece is overwritten after its use, also when that fails`() {
        val tap = SoundTap().apply { want() }
        val recorder = Recorder(tap)
        recorder.writeMs(40)
        assertTrue(runCatching { tap.take { error("the packer refused it") } }.isFailure)
        assertInPlace(tap.next()!!)
        assertTrue(tap.blank)
    }

    @Test
    fun `recorder, connection and a delete at the same time never mix two sounds`() {
        val tap = SoundTap(keep = 3)
        val done = AtomicBoolean()
        val failure = AtomicReference<Throwable?>()
        val ready = CountDownLatch(3)

        fun run(work: () -> Unit) = thread {
            ready.countDown()
            ready.await()
            runCatching(work).onFailure { failure.compareAndSet(null, it) }
        }
        val taken = AtomicLong()
        val connection = run {
            var last = -1L
            while (!done.get()) {
                val got = tap.next() ?: continue
                assertInPlace(got)
                assertTrue("${got.startMs} after $last", got.startMs > last)
                last = got.startMs
                taken.incrementAndGet()
            }
        }
        val person = run {
            val random = Random(7)
            while (!done.get()) {
                tap.want()
                Thread.sleep(0, random.nextInt(1, 400_000))
                tap.forget()
            }
        }
        val recorder = run {
            val it = Recorder(tap)
            val random = Random(8)
            // As long as it takes for enough pieces to come through: a busy machine needs longer, never a lower bar.
            val end = System.nanoTime() + 60_000_000_000
            while (taken.get() < enough && failure.get() == null && System.nanoTime() < end) it.write(random.nextInt(1, 6_000))
        }
        recorder.join()
        done.set(true)
        connection.join()
        person.join()
        failure.get()?.let { throw it }
        assertTrue("only $taken pieces came through", taken.get() >= enough)
        tap.forget()
        assertTrue(tap.blank)
    }

    @Test
    fun `the recorder is held for less than a fifth of a millisecond`() {
        val tap = SoundTap().apply { want() }
        val sound = stereo(0, 960)
        val took = LongArray(20_000)
        for (i in took.indices) {
            val start = System.nanoTime()
            tap.put(sound, (i + 1) * 960L)
            took[i] = System.nanoTime() - start
        }
        took.sort()
        assertTrue("99 of 100 in ${took[took.size * 99 / 100]} ns", took[took.size * 99 / 100] < 200_000)
    }
}
