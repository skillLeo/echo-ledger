package com.echoledger.mobile.recording

import java.util.Random
import java.util.TreeMap
import java.util.zip.CRC32
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test

class SlotPairerTest {
    private val rate = 1_000 // 1 frame = 1 ms, so times read as frames
    private val ms = 1_000_000L

    private fun ramp(from: Int, count: Int) = ShortArray(count) { (from + it).toShort() }

    private fun left(stereo: ShortArray) = ShortArray(stereo.size / 2) { stereo[2 * it] }

    private fun right(stereo: ShortArray) = ShortArray(stereo.size / 2) { stereo[2 * it + 1] }

    @Test
    fun `two sides delivered out of step are paired by capture time`() {
        val p = SlotPairer(rate)
        // My side arrives in 10 ms reads, the other side in one late 40 ms burst that started at the same time.
        p.push(0, 0, ramp(1, 10))
        p.push(0, 10 * ms, ramp(11, 10))
        p.push(0, 20 * ms, ramp(21, 10))
        p.push(0, 30 * ms, ramp(31, 10))
        p.push(1, 0, ramp(101, 40))
        val out = p.drain()
        assertEquals(40, out.size / 2)
        assertArrayEquals(ramp(1, 40), left(out))
        assertArrayEquals(ramp(101, 40), right(out))
    }

    @Test
    fun `only whole 20 ms slots are released while both sides keep up`() {
        val p = SlotPairer(rate)
        p.push(0, 0, ramp(1, 30))
        p.push(1, 0, ramp(1, 25))
        assertEquals(20, p.drain().size / 2)
        assertEquals(0, p.drain().size)
        assertEquals(10, p.flush().size / 2)
    }

    @Test
    fun `a gap in one side is filled with silence and the sides stay in sync`() {
        val p = SlotPairer(rate)
        p.push(0, 0, ramp(1, 80))
        p.push(1, 0, ramp(1, 20))
        p.push(1, 60 * ms, ramp(61, 20)) // 40 ms of the other side never came
        val out = p.drain()
        val r = right(out)
        assertEquals(80, r.size)
        assertArrayEquals(ramp(1, 20), r.copyOfRange(0, 20))
        assertTrue(r.copyOfRange(20, 60).all { it.toInt() == 0 })
        assertArrayEquals(ramp(61, 20), r.copyOfRange(60, 80))
        assertArrayEquals(ramp(1, 80), left(out))
        assertEquals(40, p.gapMs(1))
    }

    @Test
    fun `a clock jump beyond 2 s is not believed and memory stays small`() {
        val p = SlotPairer(rate)
        p.push(0, 0, ramp(1, 20))
        p.push(1, 0, ramp(1, 20))
        p.push(0, 3_600_000 * ms, ramp(21, 20)) // a glitch: an hour later
        p.push(1, 20 * ms, ramp(21, 20))
        val out = p.drain()
        assertArrayEquals(ramp(1, 40), left(out))
        assertArrayEquals(ramp(1, 40), right(out))
        assertEquals(0, p.gapMs(0))
    }

    @Test
    fun `small timing jitter keeps a side's samples back to back`() {
        val p = SlotPairer(rate)
        p.push(0, 0, ramp(1, 20))
        p.push(0, 27 * ms, ramp(21, 20)) // 7 ms late, under the jitter allowance
        p.push(1, 0, ramp(1, 40))
        val l = left(p.drain())
        assertArrayEquals(ramp(1, 40), l)
        assertEquals(0, p.gapMs(0))
    }

    @Test
    fun `a stalled side is written as silence once the other is far enough ahead`() {
        val p = SlotPairer(rate, maxLagMs = 100)
        p.push(1, 0, ramp(1, 10))
        p.push(0, 0, ramp(1, 200))
        val out = p.drain()
        assertEquals(100, out.size / 2)
        assertArrayEquals(ramp(1, 10), right(out).copyOfRange(0, 10))
        assertTrue(right(out).copyOfRange(10, 100).all { it.toInt() == 0 })
        // The stalled side's late samples for slots already written are dropped, never shifted.
        p.push(1, 10 * ms, ramp(11, 100))
        assertEquals(90, p.lateMs(1))
        val rest = p.flush()
        assertArrayEquals(ramp(101, 10), right(rest).copyOfRange(0, 10))
    }

    /** What both sides hear at [at] ms: the same number in both, so the test sees whether they lie beside each other. */
    private fun heard(at: Int) = (at / 10 % 90 + 1).toShort()

    /**
     * A call of 9 s in reads of 10 ms in which [away] gives nothing from 1 s to 4 s, and its clock is [clockMs] wrong when
     * it is back. Both sides as they were written.
     */
    private fun callWithSideAway(away: Int, clockMs: Long = 0): Pair<ShortArray, ShortArray> {
        val p = SlotPairer(rate)
        val out = mutableListOf<Short>()
        for (at in 0 until 9_000 step 10) {
            for (side in 0..1) {
                if (side == away && at in 1_000 until 4_000) continue
                val clock = if (side == away && at >= 4_000) clockMs else 0
                p.push(side, (at + clock) * ms, ShortArray(10) { heard(at) })
            }
            out += p.drain().toList()
        }
        out += p.flush().toList()
        assertEquals("nothing is thrown away as late", 0, p.lateMs(away))
        return left(out.toShortArray()) to right(out.toShortArray())
    }

    @Test
    fun `a side that gave nothing for more than 2 s is heard again, at its own time`() {
        for (away in 0..1) {
            val (l, r) = callWithSideAway(away)
            val (back, other) = if (away == 0) l to r else r to l
            assertEquals(9_000, back.size)
            assertTrue(back.copyOfRange(1_000, 4_000).all { it.toInt() == 0 })
            assertArrayEquals(other.copyOfRange(4_000, 9_000), back.copyOfRange(4_000, 9_000))
            assertArrayEquals(ShortArray(9_000) { heard(it) }, other)
        }
    }

    @Test
    fun `a side that was away and comes back with a wrong clock goes on beside the other one`() {
        val (l, r) = callWithSideAway(away = 1, clockMs = 3_600_000)
        assertTrue("an hour of silence is not written", l.size <= 9_010)
        assertEquals("all of it is kept", 6_000, r.count { it.toInt() != 0 })
        assertArrayEquals(l.copyOfRange(4_100, 8_900), r.copyOfRange(4_110, 8_910))
    }

    @Test
    fun `a microphone whose read stands still for 3 s, and the whole loop with it, is heard again`() {
        for (kept in listOf(0, 500, 1_000, 2_500)) {
            val p = SlotPairer(rate)
            val out = mutableListOf<Short>()
            fun both(from: Int, to: Int) {
                for (at in from until to step 10) {
                    for (side in 0..1) p.push(side, at * ms, ShortArray(10) { heard(at) })
                    out += p.drain().toList()
                }
            }
            both(0, 1_000)
            p.push(0, 4_000 * ms, ShortArray(10) { heard(4_000) })
            // The other side's recorder kept so much of the three seconds.
            p.push(1, 1_000 * ms, ShortArray(kept) { heard(1_000 + it) })
            out += p.drain().toList()
            both(4_010, 9_000)
            out += p.flush().toList()
            val l = left(out.toShortArray())
            val r = right(out.toShortArray())
            val end = l.size - 100
            assertEquals("kept $kept: nothing of mine is thrown away", 6_000, l.count { it.toInt() != 0 })
            val apart = if (kept == 0) 10 else 0
            assertArrayEquals("kept $kept", l.copyOfRange(end - 3_000, end), r.copyOfRange(end - 3_000 - apart, end - apart))
        }
    }

    @Test
    fun `a side that started earlier than the first one seen moves the start back`() {
        val p = SlotPairer(rate)
        p.push(0, 50 * ms, ramp(1, 20))
        p.push(1, 30 * ms, ramp(101, 40)) // captured 20 ms before my first sample
        val out = p.flush()
        assertEquals(40, out.size / 2)
        assertArrayEquals(ramp(101, 40), right(out))
        assertTrue(left(out).copyOfRange(0, 20).all { it.toInt() == 0 })
        assertArrayEquals(ramp(1, 20), left(out).copyOfRange(20, 40))
    }

    @Test
    fun `an hour at 48 kHz never overflows the timeline`() {
        val p = SlotPairer(48_000)
        val hour = 3_600L * 1_000_000_000L
        p.push(0, 0, ShortArray(960))
        p.push(1, 0, ShortArray(960))
        p.drain()
        p.push(0, hour, ShortArray(960) { 7 })
        p.push(1, hour, ShortArray(960) { 9 })
        val out = p.drain()
        assertTrue(out.isNotEmpty())
        assertEquals(7, left(out).last().toInt())
        assertEquals(9, right(out).last().toInt())
    }

    /**
     * The app's end of the pipe. With every block it checks that the words said before it name exactly the sound that is
     * missing in it: no hole untold (but one under 20 ms), and no real sound called missing. Real sound is never 0 here.
     */
    private class Pipe {
        val words = mutableListOf<String>()
        var written = 0L
            private set
        private val ends = List(2) { TreeMap<Long, Long>() }
        private val untold = IntArray(2)

        fun hole(side: Int, from: Long, to: Long) {
            words += SlotPairer.holeWord(side, from, to)
            if (to < written || (from < written && from !in ends[side])) fail("said after its sound was written: ${words.last()}")
            ends[side][from] = to
        }

        fun write(stereo: ShortArray) {
            val anyTold = ends.map { side -> side.values.any { it > written } }
            for (i in stereo.indices) {
                val side = i % 2
                val frame = written + i / 2
                val told = anyTold[side] && ends[side].floorEntry(frame)?.let { frame < it.value } == true
                val missing = stereo[i].toInt() == 0
                if (told && !missing) fail("side $side is heard at $frame and was called missing: $words")
                untold[side] = if (missing && !told) untold[side] + 1 else 0
                if (untold[side] >= 20) fail("side $side is missing at $frame and nobody said so: $words")
            }
            written += stereo.size / 2
            for (side in ends) side.floorKey(written)?.let { side.headMap(it).clear() }
        }

        /** The call was held: what comes now is a new beginning, and a short piece on each side of it is not one hole. */
        fun held() = untold.fill(0)
    }

    /** From [from] to [to] in reads of 10 ms, both sides, but for the reads of which [away] says that they never come. */
    private fun SlotPairer.hear(from: Int, to: Int, pipe: Pipe, away: (side: Int, at: Int) -> Boolean = { _, _ -> false }) {
        for (at in from until to step 10) {
            for (side in 0..1) if (!away(side, at)) push(side, at * ms, ShortArray(10) { heard(at) })
            pipe.write(drain())
        }
    }

    @Test
    fun `the word for a hole has its side and its two ends, and nothing else`() {
        assertEquals("hole 1 48000 57600", SlotPairer.holeWord(1, 48_000, 57_600))
        assertEquals("hole 0 48000 open", SlotPairer.holeWord(0, 48_000, SlotPairer.STILL_OPEN))
    }

    @Test
    fun `a headset that changes leaves one hole, told once before its block`() {
        for (side in 0..1) {
            val pipe = Pipe()
            val p = SlotPairer(rate, onHole = pipe::hole)
            p.hear(0, 3_000, pipe) { s, at -> s == side && at in 1_000 until 1_200 }
            assertEquals(listOf("hole $side 1000 1200"), pipe.words)
            pipe.write(p.flush())
            assertEquals(3_000, pipe.written)
            assertEquals(1, pipe.words.size)
        }
    }

    @Test
    fun `a microphone that is opened again after 600 ms is told when it goes and when it is back, as one hole`() {
        val pipe = Pipe()
        val p = SlotPairer(rate, onHole = pipe::hole)
        p.hear(0, 1_590, pipe) { side, at -> side == 0 && at >= 1_000 }
        assertEquals(listOf("hole 0 1000 open"), pipe.words)
        p.hear(1_590, 3_000, pipe) { side, at -> side == 0 && at < 1_600 }
        assertEquals(listOf("hole 0 1000 open", "hole 0 1000 1600"), pipe.words)
    }

    @Test
    fun `a side that comes too late misses only what was written without it`() {
        val pipe = Pipe()
        val p = SlotPairer(rate, onHole = pipe::hole)
        p.hear(0, 1_600, pipe) { side, at -> side == 1 && at >= 1_000 }
        p.push(1, 1_000 * ms, ShortArray(600) { heard(1_000 + it) }) // all of it at once, 600 ms late
        p.hear(1_600, 3_000, pipe)
        assertEquals(200, p.lateMs(1))
        assertEquals(listOf("hole 1 1000 open", "hole 1 1000 1200"), pipe.words)
    }

    @Test
    fun `a side that is away for 3 s is one hole, and it ends`() {
        for (side in 0..1) {
            val pipe = Pipe()
            SlotPairer(rate, onHole = pipe::hole).hear(0, 9_000, pipe) { s, at -> s == side && at in 1_000 until 4_000 }
            assertEquals(listOf("hole $side 1000 open", "hole $side 1000 4000"), pipe.words)
        }
    }

    @Test
    fun `a microphone that dies is told once, and the recording's end closes the hole`() {
        val pipe = Pipe()
        val p = SlotPairer(rate, onHole = pipe::hole)
        p.hear(0, 60_000, pipe) { side, at -> side == 0 && at >= 1_000 }
        assertEquals(listOf("hole 0 1000 open"), pipe.words)
        pipe.write(p.flush())
        assertEquals(listOf("hole 0 1000 open", "hole 0 1000 60000"), pipe.words)
        assertEquals(0, p.flush().size)
        assertEquals(2, pipe.words.size)
    }

    @Test
    fun `a side that never came is missing from the first frame on`() {
        val pipe = Pipe()
        SlotPairer(rate, onHole = pipe::hole).hear(0, 3_000, pipe) { side, _ -> side == 1 }
        assertEquals(listOf("hole 1 0 open"), pipe.words)
    }

    @Test
    fun `after a hold the holes are counted on from what was written before it`() {
        val pipe = Pipe()
        var p = SlotPairer(rate, onHole = pipe::hole)
        val hold = {
            pipe.write(p.flush())
            pipe.held()
            p = SlotPairer(rate, before = p.writtenFrames, onHole = pipe::hole)
        }
        p.hear(0, 2_000, pipe) { side, at -> side == 1 && at in 500 until 700 }
        hold()
        // A minute later the call is back; then my microphone dies, and a second hold comes on top.
        p.hear(62_000, 65_000, pipe) { side, at -> (side == 1 && at in 62_500 until 62_700) || (side == 0 && at >= 64_000) }
        hold()
        p.hear(90_000, 91_000, pipe) { side, _ -> side == 0 }
        val expected = listOf(
            "hole 1 500 700",
            "hole 1 2500 2700",
            "hole 0 4000 open",
            "hole 0 4000 5000",
            "hole 0 5000 open"
        )
        assertEquals(expected, pipe.words)
    }

    @Test
    fun `silence that is really played, uneven reads and a clock that jumps are no holes`() {
        val words = mutableListOf<String>()
        val p = SlotPairer(rate, onHole = { side, from, to -> words += SlotPairer.holeWord(side, from, to) })
        for (at in 0 until 10_000 step 10) {
            p.push(0, (at + at / 10 % 3 * 9L) * ms, ShortArray(10) { heard(at) })
            // The call app plays zeros from 2 s to 6 s; at 7 s one read has the time of an hour later.
            val time = if (at == 7_000) 3_600_000L else at.toLong()
            p.push(1, time * ms, ShortArray(10) { if (at in 2_000 until 6_000) 0 else heard(at) })
            p.drain()
        }
        p.flush()
        assertEquals(emptyList<String>(), words)
    }

    @Test
    fun `a side that begins later is missing until then, but a few ms are not worth a word`() {
        for ((late, words) in listOf(10 to emptyList(), 19 to emptyList(), 20 to listOf("hole 1 0 20"), 90 to listOf("hole 1 0 90"))) {
            for (laterFirst in listOf(false, true)) {
                val pipe = Pipe()
                val p = SlotPairer(rate, onHole = pipe::hole)
                val sides = listOf({ p.push(0, 0, ramp(1, 200)) }, { p.push(1, late * ms, ramp(1, 200)) })
                for (push in if (laterFirst) sides.reversed() else sides) push()
                pipe.write(p.drain())
                assertEquals(words, pipe.words)
            }
        }
    }

    @Test
    fun `the start moves back under holes that are not told yet`() {
        val pipe = Pipe()
        val p = SlotPairer(rate, onHole = pipe::hole)
        p.push(0, 100 * ms, ramp(1, 10))
        p.push(1, 150 * ms, ramp(1, 60))
        p.push(0, 60 * ms, ramp(1, 10)) // heard 40 ms before the first sample of all
        pipe.write(p.flush())
        assertEquals(150, pipe.written)
        assertEquals(listOf("hole 0 10 40", "hole 0 50 150", "hole 1 0 90"), pipe.words)
    }

    @Test
    fun `sound that comes after all makes its hole smaller`() {
        val all = Pipe()
        SlotPairer(rate, onHole = all::hole).run {
            push(0, 0, ramp(1, 20))
            push(0, 100 * ms, ramp(1, 20))
            push(0, 20 * ms, ramp(1, 80))
            all.write(flush())
        }
        assertEquals(listOf("hole 1 0 120"), all.words)

        val middle = Pipe()
        val p = SlotPairer(rate, onHole = middle::hole)
        p.push(0, 0, ramp(1, 20))
        p.push(0, 200 * ms, ramp(1, 20))
        p.push(1, 0, ramp(1, 60))
        middle.write(p.drain())
        assertEquals(listOf("hole 0 20 200"), middle.words)
        p.push(0, 100 * ms, ramp(1, 20)) // the hole is told by now, but this part of it is not written yet
        p.push(1, 60 * ms, ramp(1, 160))
        middle.write(p.drain())
        assertEquals(listOf("hole 0 20 200", "hole 0 20 100", "hole 0 120 200"), middle.words)
    }

    @Test
    fun `three hours with a hole every second keep no more than the last one`() {
        val pipe = Pipe()
        val p = SlotPairer(rate, onHole = pipe::hole)
        var most = 0
        for (second in 0 until 3 * 3_600) {
            val gone = if (second % 10 == 9) 700 else 100
            p.hear(second * 1_000, (second + 1) * 1_000, pipe) { side, at -> side == second % 2 && at % 1_000 in 200 until 200 + gone }
            most = maxOf(most, p.holesHeld)
        }
        assertTrue("holes kept: $most", most <= 2)
        // One word for a hole of 100 ms, two for one of 700 ms.
        assertEquals(3 * 3_600 / 10 * 11, pipe.words.size)
    }

    /**
     * Two minutes of a call in which everything goes wrong, by dice: reads that never come, that wait and come all at
     * once, that come twice as long ago or from a clock an hour off, and a hold every half minute.
     */
    private fun roughCall(seed: Long, pairer: (before: Long) -> SlotPairer, write: (ShortArray) -> Unit, held: () -> Unit) {
        val dice = Random(seed)
        var before = 0L
        var p = pairer(before)
        val away = IntArray(2)
        val waits = IntArray(2)
        val waiting = List(2) { mutableListOf<Pair<Long, ShortArray>>() }
        for (at in 0 until 120_000 step 10) {
            if (at > 0 && at % 30_000 == 0) {
                write(p.flush())
                held()
                before += p.releasedFrames
                p = pairer(before)
                waiting.forEach { it.clear() }
            }
            for (side in 0..1) {
                when (dice.nextInt(400)) {
                    0 -> away[side] = at + dice.nextInt(3_500)
                    1, 2 -> away[side] = at + dice.nextInt(300)
                    3, 4 -> waits[side] = at + dice.nextInt(900)
                }
                if (at < away[side]) continue
                val clock = when (dice.nextInt(300)) {
                    0 -> 3_600_000
                    1 -> -3_600_000
                    2, 3, 4 -> -40 - dice.nextInt(200)
                    else -> dice.nextInt(15)
                }
                waiting[side] += (at + clock) * ms to ShortArray(10) { (1 + (at + it) % 30_000).toShort() }
                if (at < waits[side]) continue
                for ((time, samples) in waiting[side]) p.push(side, time, samples)
                waiting[side].clear()
            }
            write(p.drain())
        }
        write(p.flush())
    }

    @Test
    fun `whatever goes wrong, every hole is told before its block, and the recording is the same to the byte`() {
        val written = CRC32()
        var words = 0
        for (seed in 1L..40L) {
            val pipe = Pipe()
            val pairer = { before: Long -> SlotPairer(rate, before = before, onHole = pipe::hole) }
            val write = { stereo: ShortArray ->
                written.update(Pcm.toLittleEndianBytes(stereo))
                pipe.write(stereo)
            }
            roughCall(seed, pairer, write, pipe::held)
            words += pipe.words.size
        }
        assertTrue("words: $words", words > 1_000)
        // The sum of these forty recordings as they were written before any hole was told.
        assertEquals(2_882_770_867, written.value)
    }
}

class SilenceWatchTest {
    private val rate = 48_000

    private fun block(ms: Int, me: Int, other: Int) = ShortArray(rate / 1000 * ms * 2) {
        if (it % 2 ==
            0
        ) {
            me.toShort()
        } else {
            other.toShort()
        }
    }

    @Test
    fun `the other side silent while I talk 8 s is reported once`() {
        val w = SilenceWatch(rate)
        repeat(350) { w.feed(block(20, 2000, 0)) }
        assertTrue(!w.farSilent())
        repeat(60) { w.feed(block(20, 2000, 0)) }
        assertTrue(w.farSilent())
        assertTrue(!w.farSilent())
    }

    @Test
    fun `an other side that was heard once is never reported, nor is a quiet me`() {
        val heard = SilenceWatch(rate)
        heard.feed(block(20, 2000, 300))
        repeat(500) { heard.feed(block(20, 2000, 0)) }
        assertTrue(!heard.farSilent())
        val quiet = SilenceWatch(rate)
        repeat(500) { quiet.feed(block(20, 40, 0)) }
        assertTrue(!quiet.farSilent())
    }
}

class CaptureLevelsTest {
    @Test
    fun `levels are per channel in dBFS`() {
        val levels = CaptureLevels(2)
        levels.add(ShortArray(2000) { if (it % 2 == 0) 16384 else 0 })
        assertEquals(-6.0, levels.rmsDb(0), 0.1)
        assertEquals(-6.0, levels.peakDb(0), 0.1)
        assertEquals(-120.0, levels.rmsDb(1), 0.1)
        assertEquals("me rms -6.0 peak -6.0 dBFS; other rms -120.0 peak -120.0 dBFS", levels.describe())
    }

    @Test
    fun `a recording is silent only when every side is digital silence`() {
        val silent = CaptureLevels(2)
        silent.add(ShortArray(4800) { if (it % 7 == 0) 1 else 0 })
        assertTrue(silent.silent())
        val oneSided = CaptureLevels(2)
        oneSided.add(ShortArray(4800) { if (it % 2 == 0) 0 else 900 })
        assertTrue(!oneSided.silent())
    }

    @Test
    fun `a debug WAV header describes 16-bit PCM`() {
        val h = DebugWav.header(9600, 2, 48_000)
        assertEquals(44, h.size)
        assertEquals("RIFF", String(h, 0, 4))
        assertEquals("WAVE", String(h, 8, 4))
        assertEquals("data", String(h, 36, 4))
    }
}
