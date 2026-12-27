package com.echoledger.mobile.captions

import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger
import kotlin.concurrent.thread
import kotlin.random.Random
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** The paint limit against a clock and a scheduler that only move when the test says so. */
class PaintLimitTest {
    /** The time, and the tasks waiting for theirs. [late] makes the scheduler miss it: later, or earlier when below 0. */
    private class Time(private val late: () -> Long = { 0L }) {
        var now = 50_000L
        private val tasks = mutableListOf<Pair<Long, () -> Unit>>()
        val waiting: Int get() = tasks.size

        fun later(delayMs: Long, task: () -> Unit) {
            tasks += maxOf(now, now + delayMs + late()) to task
        }

        fun pass(ms: Long) {
            val end = now + ms
            while (true) {
                val next = tasks.filter { it.first <= end }.minByOrNull { it.first } ?: break
                tasks -= next
                now = maxOf(now, next.first)
                next.second()
            }
            now = end
        }
    }

    /** A window that paints a number: the newest one when it is painted. */
    private class Window(private val time: Time) {
        var newest = 0
        val painted = mutableListOf<Pair<Long, Int>>()
        val limit = PaintLimit({ time.now }, time::later) { painted += time.now to newest }

        fun message() {
            newest++
            limit.changed()
        }

        /** The most paints in any second that starts with a paint. */
        fun busiestSecond(): Int = painted.maxOf { (start, _) -> painted.count { it.first in start until start + 1_000 } }
    }

    @Test
    fun `the first change is painted at once, the ones right after it together`() {
        val time = Time()
        val window = Window(time)
        window.message()
        time.pass(0)
        assertEquals(listOf(50_000L to 1), window.painted)

        repeat(5) {
            window.message()
            time.pass(3)
        }
        assertEquals("one paint waits, not one for each message", 1, time.waiting)
        time.pass(1_000)
        assertEquals(listOf(50_000L to 1, 50_016L to 6), window.painted)

        window.message()
        time.pass(0)
        assertEquals("after a quiet time at once again", 51_015L to 7, window.painted.last())
    }

    /** Both sides at once, a word every [each] ms on each: how long the words wait for their paint, the shortest wait first. */
    private fun waits(each: Long, apart: Long): List<Long> {
        val time = Time()
        val window = Window(time)
        val said = mutableListOf<Long>()
        repeat(60) {
            for (until in listOf(apart, each - apart)) {
                said += time.now
                window.message()
                time.pass(until)
            }
        }
        time.pass(1_000)
        return said.mapIndexed { n, at -> window.painted.first { it.second > n }.first - at }.sorted()
    }

    @Test
    fun `a word waits for no more than a frame while two people talk, also at the same moment`() {
        for (apart in listOf(1L, 5L, 20L, 40L, 80L)) {
            // Three words a second on each side is how fast people talk.
            assertTrue("$apart ms apart", waits(each = 333, apart).last() <= PaintLimit.FRAME_MS)
            // Six on each is all that may be painted in a second.
            assertTrue("$apart ms apart, as fast as can be", waits(each = 167, apart).last() <= 84)
        }
    }

    @Test
    fun `nothing stands still for long when more comes than may be painted`() {
        for (every in listOf(1L, 7L, 16L, 33L, 60L)) {
            val time = Time()
            val window = Window(time)
            repeat((10_000 / every).toInt()) {
                window.message()
                time.pass(every)
            }
            val longest = window.painted.zipWithNext { (one, _), (next, _) -> next - one }.max()
            assertTrue("a message every $every ms: $longest ms between two paints", longest <= 200)
        }
    }

    @Test
    fun `nothing is painted when nothing changed`() {
        val time = Time()
        val window = Window(time)
        time.pass(5_000)
        assertEquals(0, window.painted.size)
        window.message()
        time.pass(5_000)
        assertEquals(1, window.painted.size)
    }

    @Test
    fun `at most 12 paints in any second, however many messages arrive, and the newest state in the end`() {
        for (every in listOf(1L, 3L, 10L, 41L, 80L, 83L, 84L, 85L, 200L)) {
            val time = Time()
            val window = Window(time)
            repeat((10_000 / every).toInt()) {
                window.message()
                time.pass(every)
            }
            time.pass(1_000)
            val busiest = window.busiestSecond()
            println("a message every $every ms: ${window.newest} in 10 s, ${window.painted.size} paints, at most $busiest in a second")
            assertTrue("every $every ms: $busiest paints in a second", busiest <= PaintLimit.PER_SECOND)
            assertEquals("every $every ms", window.newest, window.painted.last().second)
            // Not slower than needed either: with messages all the time the window is painted at every turn.
            if (every == 1L) assertEquals(PaintLimit.PER_SECOND, busiest)
        }
    }

    @Test
    fun `a scheduler that is early or late breaks neither rule`() {
        for (seed in 1..20) {
            val random = Random(seed)
            val time = Time { random.nextLong(-40, 120) }
            val window = Window(time)
            repeat(3_000) {
                window.message()
                time.pass(random.nextLong(0, 30))
            }
            time.pass(5_000)
            assertTrue("seed $seed: ${window.busiestSecond()} paints in a second", window.busiestSecond() <= PaintLimit.PER_SECOND)
            assertEquals("seed $seed", window.newest, window.painted.last().second)
            assertEquals("seed $seed: nothing waits any more", 0, time.waiting)
        }
    }

    @Test
    fun `a change that comes while the window is painted is painted next`() {
        val time = Time()
        var newest = 1
        val painted = mutableListOf<Pair<Long, Int>>()
        lateinit var limit: PaintLimit
        limit = PaintLimit({ time.now }, time::later) {
            painted += time.now to newest
            if (newest == 1) {
                newest = 2
                limit.changed()
            }
        }
        limit.changed()
        time.pass(1_000)
        assertEquals(listOf(50_000L to 1, 50_016L to 2), painted)
    }

    @Test
    fun `a paint that fails does not stop the next ones`() {
        val time = Time()
        var paints = 0
        val limit = PaintLimit({ time.now }, time::later) { if (++paints == 1) error("the window is gone") }
        limit.changed()
        assertTrue(runCatching { time.pass(0) }.isFailure)
        limit.changed()
        time.pass(1_000)
        assertEquals(2, paints)
    }

    @Test
    fun `a clock that goes back does not hold the painting up`() {
        val time = Time()
        val window = Window(time)
        window.message()
        time.pass(0)
        time.now -= 3_600_000
        window.message()
        time.pass(0)
        assertEquals(listOf(1, 2), window.painted.map { it.second })
    }

    /** Both sides' messages come on their own threads; the painting is on one. */
    @Test
    fun `changes from several threads are never lost`() {
        val main = Executors.newSingleThreadScheduledExecutor()
        try {
            val newest = AtomicInteger()
            val painted = AtomicInteger()
            val paints = AtomicInteger()
            val limit = PaintLimit(
                { System.nanoTime() / 1_000_000 },
                { delayMs, task -> main.schedule(task, delayMs, TimeUnit.MILLISECONDS) }
            ) {
                painted.set(newest.get())
                paints.incrementAndGet()
            }
            repeat(3) {
                List(4) {
                    thread {
                        repeat(1_000) {
                            newest.incrementAndGet()
                            limit.changed()
                        }
                    }
                }.forEach { it.join() }
                val giveUp = System.nanoTime() + 20_000_000_000
                while (painted.get() != newest.get() && System.nanoTime() < giveUp) Thread.sleep(5)
                assertEquals(newest.get(), painted.get())
            }
            assertTrue("${paints.get()} paints for 12,000 changes", paints.get() < 1_000)
        } finally {
            main.shutdownNow()
        }
    }
}
