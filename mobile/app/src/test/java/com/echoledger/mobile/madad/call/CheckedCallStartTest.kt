package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.keeper.KeptCall
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.madad.keeper.ToRelay
import com.echoledger.mobile.madad.keeper.Watcher
import com.echoledger.mobile.madad.sound.SoundTap
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicInteger
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** The first moment of a call: its own thread runs before the call is whole. Without the library, so nothing else is needed. */
class CheckedCallStartTest {
    @Test
    fun `a call that takes no words always says so, however fast its thread is`() {
        val silent = (0..<TIMES).filter { Start(it).told() != 1 }
        assertEquals("calls that never said it, of $TIMES", emptyList<Int>(), silent)
    }

    /** One call without rules. Its thread is let loose at the very moment when its record is made. */
    private class Start(private val turn: Int) :
        CallParts,
        CallNews {
        private val said = AtomicInteger()
        private val goes = AtomicBoolean()

        fun told(): Int {
            val call = CheckedCall(Recorded(false, "on", null, "en", null, null), this, { 0L }, separate = true, news = this)
            val answered = CountDownLatch(1)
            call.follow(
                {
                    answered.countDown()
                    false
                },
                lines = 0
            )
            // It says so before it answers anybody.
            assertTrue("the call does not answer", answered.await(20, TimeUnit.SECONDS))
            call.forget()
            call.join(5_000)
            return said.get()
        }

        /**
         * The call's thread asks for the lock just when it is let go. Somebody else waits for it too: whoever lets it go has to
         * wake them first, and that makes the moment long enough to be met.
         */
        override fun record(first: Recorded, recordedMs: () -> Long, relay: ToRelay, watcher: Watcher): KeptCall {
            val other = Thread { relay.whole("nobody's", emptyList()) }.apply { start() }
            while (other.state != Thread.State.BLOCKED) Thread.yield()
            val runs = AtomicBoolean()
            val noRules = {
                runs.set(true)
                while (!goes.get()) Thread.onSpinWait()
                // Each time a little later, so that some of them meet the very moment.
                val end = System.nanoTime() + turn % STEPS * STEP_NS
                while (System.nanoTime() < end) Thread.onSpinWait()
                null
            }
            val call = KeptCall(first, recordedMs, relay, noRules, steadyMs = { 0L }, wall = { "" }, watcher = watcher)
            while (!runs.get()) Thread.yield()
            goes.set(true)
            return call
        }

        override fun ear(heard: Heard): Ear = Deaf

        override fun way(call: String, tap: SoundTap, back: FromRelay): Way? = null

        override fun withoutWords() {
            said.incrementAndGet()
        }

        override fun over() = Unit
    }

    private object Deaf : Ear {
        override fun captions(on: Boolean) = Unit

        override fun language() = Unit

        override fun put(stereo: ShortArray, recordedFrames: Long) = Unit

        override fun pause(on: Boolean) = Unit

        override fun mute(on: Boolean) = Unit

        override fun loudspeaker(on: Boolean) = Unit

        override fun names(input: String) = Unit

        override fun isWith(file: String?) = Unit

        override fun finish() = Unit

        override fun leave() = Unit
    }

    private companion object {
        const val TIMES = 1_000
        const val STEPS = 100
        const val STEP_NS = 200L
    }
}
