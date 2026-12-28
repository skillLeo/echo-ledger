package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.keeper.CallRecord
import com.echoledger.mobile.madad.keeper.CallTime
import com.echoledger.mobile.madad.keeper.KeeperAnswer
import com.echoledger.mobile.madad.keeper.KeptCall
import com.echoledger.mobile.madad.keeper.KeptMessage
import com.echoledger.mobile.madad.keeper.Leaves
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.madad.keeper.ToRelay
import com.echoledger.mobile.madad.keeper.Watcher
import com.echoledger.mobile.madad.sound.SoundTap
import com.echoledger.mobile.recording.CallEar
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.atomic.AtomicInteger
import java.util.concurrent.atomic.AtomicLong
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test

/** Which recording has a call with checks, and what the recording service tells it ([CallChecks]). */
class CallChecksTest {
    private val steady = AtomicLong(1_000_000)
    private val oneLess = AtomicInteger()
    private val made = CopyOnWriteArrayList<Parts>()
    private val checks = CallChecks<Host>({ host -> Parts(host).also { made += it } }, { oneLess.incrementAndGet() })

    @After
    fun close() = made.forEach { checks.forget(it.host.recording) }

    private fun until(what: String, condition: () -> Boolean) {
        val end = System.nanoTime() + 10_000_000_000
        while (!condition()) {
            assertTrue("waited for $what", System.nanoTime() < end)
            Thread.sleep(5)
        }
    }

    /** The recorder writes 20 ms. */
    private fun sound(ear: CallEar, frames: Long) = ear.put(ShortArray(2 * 960) { 1_000 }, frames, frames)

    @Test
    fun `a recording that nobody announced has no checks, and nothing is made for it`() {
        assertNull(checks.begin("a"))
        assertFalse(checks.captionsOn("a"))
        checks.expects(Host("b"))
        assertNull("another recording", checks.begin("a"))
        checks.helperSays("a", "self_muted")
        checks.paused("a", true)
        checks.forget("a")
        assertTrue(made.isEmpty() && !checks.busy && checks.shown.value == null)
    }

    @Test
    fun `captions that are asked for while it rings come with its first sound`() {
        val host = Host("a", captions = false)
        checks.expects(host)
        // As the service does it: noted first, asked for then.
        host.captions = true
        assertTrue("nobody opens a second stream", checks.captionsOn("a"))
        assertTrue(made.isEmpty())
        assertNotNull(checks.begin("a"))
        assertTrue(made.single().ears.single().on)
        assertTrue(checks.captionsOn("a") && checks.hears("a"))
        checks.captionsOff("a")
        assertFalse(made.single().ears.single().on || checks.hears("a"))
        assertNull("the first sound comes once", checks.begin("a"))
    }

    @Test
    fun `what the helper said before the first sound is known to the call`() {
        checks.expects(Host("a"))
        checks.helperSays("a", "self_muted")
        checks.helperSays("a", "hole 0 0 open")
        checks.helperSays("a", "stats something")
        val ear = checks.begin("a")!!
        val parts = made.single()
        until("the way") { parts.ways.isNotEmpty() }
        assertTrue(parts.ears.single().muted && parts.ways.single().tap.muted)
        assertEquals(listOf("hole 0 0 open"), parts.ways.single().told)
        // My microphone is away for more than 3 seconds of the helper's sound.
        sound(ear, 2 * 48_000L)
        assertNull(checks.shown.value!!.noChecks.value)
        sound(ear, 3 * 48_000L)
        assertEquals(NoChecks.MY_SIDE_GONE, checks.shown.value!!.noChecks.value)
        checks.helperSays("a", "hole 0 0 150000")
        checks.helperSays("a", "self_unmuted")
        assertNull(checks.shown.value!!.noChecks.value)
        assertFalse(parts.ears.single().muted || parts.ways.single().tap.muted)
    }

    @Test
    fun `only the call in which a name was added asks for more, and only while it runs`() {
        checks.expects(Host("a"))
        assertFalse(checks.runs("a"))
        val first = checks.begin("a")!!
        until("the way") { made.single().ways.isNotEmpty() }
        checks.knowsMore("b")
        assertTrue(checks.runs("a") && !checks.runs("b"))
        assertEquals(emptyList<String>(), made.single().ways.single().told)
        checks.knowsMore("a")
        assertEquals(listOf("more"), made.single().ways.single().told)
        first.over()
        // The last results have their time.
        until("its end") {
            steady.addAndGet(1_000)
            !checks.runs("a")
        }
        checks.knowsMore("a")
        assertEquals(listOf("more"), made.single().ways.single().told)
    }

    @Test
    fun `a new call one second after the old one has its own of everything`() {
        checks.expects(Host("a"))
        val first = checks.begin("a")!!
        sound(first, 48_000)
        first.over()
        checks.expects(Host("b"))
        val second = checks.begin("b")!!
        sound(second, 960)
        val (a, b) = made
        assertSame(second, checks.shown.value)
        assertEquals(listOf(48_000L), a.ears.single().frames)
        assertEquals(listOf(960L), b.ears.single().frames)
        checks.paused("b", true)
        assertEquals(listOf(true), b.ears.single().pauses)
        assertTrue(a.ears.single().pauses.isEmpty())
        // The old one's last results have their time, then it is over, once.
        until("the first one's end") {
            steady.addAndGet(1_000)
            a.ears.single().heard.says("tick")
            oneLess.get() == 1
        }
        assertTrue("the second one runs", checks.busy && !b.ears.single().left)
        // Deleted now, it still takes back what waits for the relay.
        assertFalse(a.ways.single().left)
        checks.forget("a")
        assertTrue(a.ways.single().left && !b.ways.single().left)
        assertSame(second, checks.shown.value)
        checks.forget("b")
        until("the second one's end") { !checks.busy }
        assertTrue(b.ears.single().left && b.ways.single().left)
        assertNull(checks.shown.value)
        assertEquals(2, oneLess.get())
    }

    @Test
    fun `a call that is deleted while it rings never begins`() {
        checks.expects(Host("a"))
        checks.forget("a")
        assertNull(checks.begin("a"))
        assertTrue(made.isEmpty())
    }

    @Test
    fun `who signs out takes every call from the relay, also the one that is over`() {
        checks.expects(Host("a"))
        val ear = checks.begin("a")!!
        until("the way") { made.single().ways.isNotEmpty() }
        ear.over()
        until("the end") {
            steady.addAndGet(1_000)
            made.single().ears.single().heard.says("tick")
            oneLess.get() == 1
        }
        checks.letGoOfRelay()
        assertTrue(made.single().ways.single().left)
    }

    /** A call stopped by hand can begin again under its own id while the last results of its first part still come. */
    @Test
    fun `a recording that begins once more keeps its new call when the old one ends`() {
        checks.expects(Host("a"))
        val first = checks.begin("a")!!
        until("the first way") { made[0].ways.isNotEmpty() }
        first.over()
        checks.expects(Host("a"))
        assertNotNull(checks.begin("a"))
        assertTrue("nobody would reach the first one by its id", made[0].ways.single().left)
        until("the second way") { made[1].ways.isNotEmpty() }
        until("the end of the first") {
            steady.addAndGet(1_000)
            made[0].ears.single().heard.says("tick")
            oneLess.get() == 1
        }
        assertTrue(checks.busy && checks.hears("a"))
        checks.helperSays("a", "self_muted")
        until("the mute") { made[1].ears.single().muted }
        assertFalse(made[1].ways.single().left)
        checks.letGoOfRelay()
        assertTrue("a sign-out reaches it", made[1].ways.single().left)
    }

    @Test
    fun `a recording that did not start has no call, and the one before it is left alone`() {
        checks.expects(Host("a"))
        checks.begin("a")
        checks.expects(Host("a"))
        checks.expectsNoMore("a")
        assertNull(checks.begin("a"))
        assertTrue(checks.hears("a"))
    }

    @Test
    fun `who signs out while it rings has a call without the relay, and the next one has it again`() {
        checks.expects(Host("a"))
        checks.letGoOfRelay()
        assertNotNull(checks.begin("a"))
        val call = checks.shown.value!!
        assertEquals(NoChecks.LET_GO, call.noChecks.value)
        assertTrue("its captions stay", checks.hears("a"))
        checks.expects(Host("b"))
        assertNotNull(checks.begin("b"))
        until("the way of the next call") { made[1].ways.isNotEmpty() }
        assertTrue(made[0].ways.isEmpty())
    }

    @Test
    fun `another sign-in, server or workspace is somebody else, and a workspace that gets known is not`() {
        val first = CallOwner("https://one", "d1", 3, null)
        val known = first.copy(workspace = 7)
        assertFalse(first.left(first.copy()) || first.left(known) || known.left(first))
        assertTrue("signed out", known.left(CallOwner(null, null, 3, null)))
        assertTrue("the same install, another person", known.left(known.copy(signIn = 4)))
        assertTrue(known.left(known.copy(workspace = 8)) && known.left(known.copy(server = "https://two")))
    }

    private class Host(override val recording: String, @Volatile var captions: Boolean = true) : CallHost {
        override fun recordedMs() = 0L

        override fun now() = Recorded(false, if (captions) "on" else "off", "WhatsApp", "ur", null, null)

        override fun withoutWords() = Unit
    }

    private inner class Parts(val host: Host) : CallParts {
        val ears = CopyOnWriteArrayList<OneEar>()
        val ways = CopyOnWriteArrayList<OneWay>()

        override fun record(first: Recorded, recordedMs: () -> Long, relay: ToRelay, watcher: Watcher) =
            KeptCall(first, recordedMs, relay, { Quiet() }, {}, steady::get, { "2026-12-22T11:00:00+03:00" }, watcher)

        override fun ear(heard: Heard): Ear = OneEar(heard).also { ears += it }

        override fun way(call: String, tap: SoundTap, back: FromRelay): Way = OneWay(tap).also { ways += it }
    }

    private class OneEar(val heard: Heard) : Ear {
        val frames = CopyOnWriteArrayList<Long>()
        val pauses = CopyOnWriteArrayList<Boolean>()

        @Volatile var on = false

        @Volatile var muted = false

        @Volatile var left = false

        override fun captions(on: Boolean) {
            this.on = on
        }

        override fun language() = Unit

        override fun put(stereo: ShortArray, recordedFrames: Long) {
            frames += recordedFrames
        }

        override fun pause(on: Boolean) {
            pauses += on
        }

        override fun mute(on: Boolean) {
            muted = on
        }

        override fun loudspeaker(on: Boolean) = Unit

        override fun names(input: String) = Unit

        override fun isWith(file: String?) = Unit

        override fun finish() = Unit

        override fun leave() {
            left = true
        }
    }

    private class OneWay(val tap: SoundTap) : Way {
        val told = CopyOnWriteArrayList<String>()

        @Volatile var left = false

        override fun give(at: CallTime, leaves: Leaves) = true

        override fun whole(parts: List<KeptMessage>) = Unit

        override fun wake() = Unit

        override fun hole(word: String) {
            told += word
        }

        override fun names(json: String) = Unit

        override fun knowsMore() {
            told += "more"
        }

        override fun isWith(file: String?) = Unit

        override fun language() = Unit

        override fun stop() = Unit

        override fun leave() {
            left = true
        }
    }

    /** Rules that take everything and say nothing but the state. */
    private class Quiet : CallRecord {
        private val nothing = KeeperAnswer.Given(emptyList(), null)

        override fun open(call: String, at: CallTime, state: String) = KeeperAnswer.Given(
            listOf(KeptMessage(1, "call.state", """{"v":1,"seq":1,"type":"call.state","call":"$call","at_ms":0,"data":$state}""")),
            null
        )

        override fun app(at: CallTime, input: String) = nothing

        override fun relay(at: CallTime, result: String) = nothing

        override fun tick(at: CallTime) = nothing

        override fun catchUp(from: Long?, lines: Int?) = nothing

        override fun counts() = "none"

        override fun close() = Unit
    }
}
