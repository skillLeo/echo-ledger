package com.echoledger.mobile.readonly

import com.echoledger.mobile.readonly.ReadOnly.Record
import com.echoledger.mobile.readonly.ReadOnly.Running
import com.echoledger.mobile.readonly.ReadOnly.State
import com.echoledger.mobile.readonly.ReadOnly.Step
import com.echoledger.mobile.readonly.ReadOnly.Why
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** "Read only, keep nothing" on the phone: nobody is heard too early, and nothing stays (the computer's read_only.rs). */
class ReadOnlyTest {
    private fun ReadOnly.does(steps: List<Step>, event: ReadOnly.() -> ReadOnly.Next): ReadOnly {
        val next = event()
        assertEquals(steps, next.steps)
        return next.now
    }

    /** A look at the phone: a call in [CHAT], or none. */
    private fun ReadOnly.callsSeen(any: Boolean, nowMs: Long) = callsSeen(if (any) CHAT else null, nowMs)

    /** The app looks for a call again and again: whether there is one, and when. Nothing has to be done. */
    private fun ReadOnly.looks(vararg seen: Pair<Boolean, Long>): ReadOnly =
        seen.fold(this) { it, (any, nowMs) -> it.does(emptyList()) { callsSeen(any, nowMs) } }

    /** Reading, with the call "c1". */
    private fun reading(): ReadOnly = ReadOnly()
        .does(listOf(Step.AskForYes(1))) { choose(Running()) }
        .does(listOf(Step.OpenCall(1))) { yes(1) }
        .does(listOf(Step.NoteCall("c1"), Step.OpenCaptions(1, "c1"))) { callOpened(1, "c1", keepsNothing = true) }
        .does(listOf(Step.OpenSound(1))) { captionsOpen(1) }
        .does(emptyList()) { soundOpen(1) }
        .also { assertEquals(State.READING, it.state) }

    @Test
    fun `the end closes the sound first and the server's call last`() {
        val over = reading().does(listOf(Step.CloseSound(1), Step.CloseCaptions(1), Step.ForgetWords, Step.EndCall("c1"))) { end() }
        assertFalse(over.isOn)
        over.does(emptyList()) { end() }
    }

    @Test
    fun `a pause closes the sound and going on opens it last`() {
        reading()
            .does(listOf(Step.CloseSound(1), Step.HoldCaptions(1))) { pause() }
            .does(emptyList()) { pause() }
            .does(listOf(Step.OpenCaptions(1, "c1"))) { goOn() }
            .does(listOf(Step.OpenSound(1))) { captionsOpen(1) }
            .does(emptyList()) { soundOpen(1) }
            .does(listOf(Step.CloseSound(1), Step.HoldCaptions(1))) { pause() }
            // The sound is closed already.
            .does(listOf(Step.CloseCaptions(1), Step.ForgetWords, Step.EndCall("c1"))) { end() }
    }

    @Test
    fun `a pause pressed while it comes back is kept`() {
        val back = reading().pause().now.does(listOf(Step.OpenCaptions(1, "c1"))) { goOn() }
        // While the captions open: the sound does not open at all.
        val early = back.does(emptyList()) { pause() }
        assertTrue(early.pausing)
        assertEquals(State.PAUSED to false, early.does(listOf(Step.HoldCaptions(1))) { captionsOpen(1) }.let { it.state to it.pausing })
        // Pressed again: it goes on.
        early.does(emptyList()) { goOn() }.does(listOf(Step.OpenSound(1))) { captionsOpen(1) }
        // While the sound opens: the captions hear nothing from now on, and it closes as soon as it is there.
        val late = back.captionsOpen(1).now.does(listOf(Step.HoldCaptions(1))) { pause() }.does(emptyList()) { pause() }
        assertEquals(State.PAUSED to false, late.does(listOf(Step.CloseSound(1))) { soundOpen(1) }.let { it.state to it.pausing })
        assertFalse("the end forgets it", late.end().now.pausing)
    }

    @Test
    fun `a call of which only I am heard ends, and says why`() {
        val steps = listOf(Step.CloseSound(1), Step.CloseCaptions(1), Step.ForgetWords, Step.EndCall("c1"), Step.Say(Why.ONE_SIDE))
        assertFalse(reading().does(steps) { oneSideOnly(1) }.isOn)
        reading().does(emptyList()) { oneSideOnly(2) }
        reading().pause().now.does(emptyList()) { oneSideOnly(1) }
    }

    @Test
    fun `it does not begin beside what keeps a call, nor with half of one`() {
        for ((running, why) in listOf(
            Running(recording = true) to Why.RECORDING,
            Running(assistant = true) to Why.ASSISTANT_ON,
            Running(oneSide = true) to Why.ONE_SIDE
        )) {
            assertEquals(ReadOnly(), ReadOnly().does(listOf(Step.Say(why))) { choose(running) })
        }
    }

    @Test
    fun `an older server's recording goes again and nobody was heard`() {
        val asked = ReadOnly().choose(Running()).now.yes(1).now
        val steps = listOf(Step.NoteCall("c1"), Step.CloseCaptions(1), Step.ForgetWords, Step.EndCall("c1"), Step.Say(Why.SERVER_TOO_OLD))
        assertFalse(asked.does(steps) { callOpened(1, "c1", keepsNothing = false) }.isOn)
    }

    @Test
    fun `nothing records while a call is read only, whoever asks`() {
        val waiting = ReadOnly().choose(Running()).now
        val call = waiting.yes(1).now
        val captions = call.callOpened(1, "c1", keepsNothing = true).now
        for (it in listOf(call, captions, captions.captionsOpen(1).now, reading(), reading().pause().now)) {
            assertEquals("asking changes nothing: ${it.state}", it to Record.STAY_QUIET, it.record(byItself = true))
            assertEquals("asking changes nothing: ${it.state}", it to Record.ASK_FIRST, it.record(byItself = false))
        }
        for (byItself in listOf(true, false)) assertEquals("off: as today", Record.GO, ReadOnly().record(byItself).second)
        assertEquals(waiting to Record.STAY_QUIET, waiting.record(byItself = true))
        val (instead, answer) = waiting.record(byItself = false)
        assertEquals("a person who records instead has chosen", Record.GO, answer)
        assertFalse(instead.isOn)
    }

    @Test
    fun `the rest of the call is not recorded by itself, but the next call is`() {
        val over = ReadOnly.OVER_AFTER_MS
        var it = reading().end().now
        assertEquals(Record.STAY_QUIET, it.record(byItself = true).second)
        // The call app lets the microphone go for a moment, and takes it again.
        it = it.looks(false to 1_000, false to 1_000 + over - 1, true to 1_000 + over, false to 90_000)
        assertEquals(Record.STAY_QUIET, it.record(byItself = true).second)
        assertEquals("that call is over", Record.GO, it.looks(false to 90_000 + over).record(byItself = true).second)
        // A person who records the rest wants it: also what starts by itself later.
        val (pressed, answer) = reading().end().now.record(byItself = false)
        assertEquals(Record.GO to Record.GO, answer to pressed.record(byItself = true).second)
        // "Stop reading and record?": everybody is asked first, so what starts by itself waits for the person too.
        val stopped = reading().end()
        assertEquals(Step.EndCall("c1"), stopped.steps.last())
        assertEquals(Record.STAY_QUIET, stopped.now.record(byItself = true).second)
        assertEquals(Record.GO to false, stopped.now.record(byItself = false).let { (now, record) -> record to now.quiet })
    }

    @Test
    fun `a no ends it wherever it is, and before the yes the question stays`() {
        val waiting = ReadOnly().choose(Running()).now
        waiting.does(emptyList()) { no() }.does(listOf(Step.OpenCall(1))) { yes(1) }
        // The server opens the call after the no: it goes again, and nothing opens.
        val asked = waiting.yes(1).now
        val late = asked.does(emptyList()) { no() }
        assertFalse(late.isOn)
        late.does(listOf(Step.NoteCall("c1"), Step.EndCall("c1"))) { callOpened(1, "c1", keepsNothing = true) }
        val captions = asked.callOpened(1, "c1", keepsNothing = true).now
        for (it in listOf(captions, captions.captionsOpen(1).now, reading(), reading().pause().now)) {
            assertEquals("${it.state}", it.end(), it.no())
            val over = it.no().now
            assertEquals("${it.state}", State.OFF to Record.STAY_QUIET, over.state to over.record(byItself = true).second)
            over.does(emptyList()) { captionsOpen(1) }.does(listOf(Step.CloseSound(1))) { soundOpen(1) }
        }
        ReadOnly().does(emptyList()) { no() }
    }

    @Test
    fun `a yes is for one call and ends with it`() {
        val over = ReadOnly.OVER_AFTER_MS
        val captions = ReadOnly().choose(Running()).now.yes(1).now.callOpened(1, "c1", keepsNothing = true).now
        for (it in listOf(captions, captions.captionsOpen(1).now, reading(), reading().pause().now)) {
            // The microphone is free for a moment only: the same call.
            val free = it.looks(true to 0, false to 1_000, true to 1_000 + over, false to 90_000, false to 90_000 + over - 1)
            assertEquals("${it.state}", it.state, free.state)
            val ended = free.callsSeen(false, 90_000 + over)
            assertEquals("${it.state}", it.end().steps, ended.steps)
            assertEquals("the next call: as always", Record.GO to false, ended.now.record(byItself = true).second to ended.now.quiet)
        }
        // A call the phone never saw: only the person ends it.
        assertEquals(State.READING, reading().looks(false to 0, false to 10 * over).state)
        // The next start has a call of its own.
        val next = reading().looks(true to 0).end().now.choose(Running()).now.yes(2).now
        assertTrue(next.looks(false to 0, false to 10 * over).isOn)
    }

    @Test
    fun `an app that Android ended in the middle still does not record the rest of the call by itself`() {
        val over = ReadOnly.OVER_AFTER_MS
        for (it in listOf(ReadOnly().choose(Running()).now, reading(), reading().pause().now, reading().end().now)) {
            assertTrue("${it.state}", it.quiet)
            val next = ReadOnly.started(it.quiet)
            assertFalse("nothing is read after a start", next.isOn)
            assertEquals("${it.state}", next to Record.STAY_QUIET, next.record(byItself = true))
            assertEquals("a person can", Record.GO, next.record(byItself = false).second)
            val later = next.looks(true to 0, false to 5_000)
            assertEquals("the call goes on", Record.STAY_QUIET, later.looks(false to 5_000 + over - 1).record(byItself = true).second)
            val free = later.looks(false to 5_000 + over)
            assertEquals("the next call: as always", Record.GO to false, free.record(byItself = true).second to free.quiet)
        }
        assertFalse(ReadOnly().quiet)
        assertEquals(ReadOnly(), ReadOnly.started(quiet = false))
    }

    @Test
    fun `another app's call ends it at once and is recorded as always, the one on hold is not`() {
        val steps = listOf(Step.CloseSound(1), Step.CloseCaptions(1), Step.ForgetWords, Step.EndCall("c1"))
        val over = reading().looks(true to 0).does(steps) { callsSeen(LINE, 1_000) }
        assertFalse(over.isOn)
        assertEquals("the other call", Record.GO, over.record(byItself = true, app = LINE).second)
        assertEquals("the one that was read", Record.STAY_QUIET, over.record(byItself = true, app = CHAT).second)
        assertEquals("nobody can say which", Record.STAY_QUIET, over.record(byItself = true).second)
        assertTrue(over.quiet)
        val gone = over.callsSeen(LINE, 1_000 + ReadOnly.OVER_AFTER_MS).now
        assertEquals("on hold for so long: it is over", Record.GO to false, gone.record(byItself = true, app = CHAT).second to gone.quiet)
        assertTrue("it comes back before", over.callsSeen(CHAT, 9_000).now.callsSeen(LINE, 17_000).now.quiet)
        // A call nobody can name may be this one, and one that was not named at first gets its name.
        assertTrue(reading().looks(true to 0).does(emptyList()) { callsSeen(ReadOnly.NO_NAME, 1_000) }.isOn)
        val named = reading().does(emptyList()) { callsSeen(ReadOnly.NO_NAME, 0) }.looks(true to 1_000)
        assertFalse(named.callsSeen(LINE, 2_000).now.isOn)
    }

    @Test
    fun `when the phone hangs up nobody is heard until everybody said yes again`() {
        val quiet = reading().looks(true to 0).does(listOf(Step.CloseSound(1), Step.HoldCaptions(1))) { hungUp() }
        assertEquals(State.PAUSED to true, quiet.state to quiet.asks)
        // The next person rings five seconds later, in the same app.
        val rings = quiet.looks(false to 1_000, true to 6_000)
            .does(emptyList()) { hungUp() }
            .does(emptyList()) { pause() }
            .does(listOf(Step.AskForYes(1))) { goOn() }
            .does(emptyList()) { yes(2) }
        assertEquals("nobody else begins it", State.PAUSED, rings.state)
        rings.does(listOf(Step.OpenCaptions(1, "c1"))) { yes(1) }
            .does(listOf(Step.OpenSound(1))) { captionsOpen(1) }
            .does(emptyList()) { soundOpen(1) }
            .also { assertEquals(State.READING to false, it.state to it.asks) }
        assertFalse("somebody said no", rings.does(listOf(Step.CloseCaptions(1), Step.ForgetWords, Step.EndCall("c1"))) { no() }.asks)
        assertFalse("no other call came", quiet.looks(false to 1_000).callsSeen(false, 1_000 + ReadOnly.OVER_AFTER_MS).now.isOn)
        for (it in listOf(ReadOnly(), ReadOnly().choose(Running()).now)) it.does(emptyList()) { hungUp() }
    }

    @Test
    fun `a hang-up on the way there opens nothing for the next person`() {
        // While the server opens the call.
        val call = ReadOnly().choose(Running()).now.yes(1).now.does(emptyList()) { hungUp() }
        val captions = call.does(listOf(Step.NoteCall("c1"), Step.OpenCaptions(1, "c1"))) { callOpened(1, "c1", keepsNothing = true) }
        assertEquals(State.PAUSED, captions.does(listOf(Step.HoldCaptions(1))) { captionsOpen(1) }.state)
        // While the captions open: pressed on, it asks; said yes, it goes on.
        val asked = captions.does(listOf(Step.AskForYes(1))) { goOn() }
        asked.does(emptyList()) { yes(1) }.does(listOf(Step.OpenSound(1))) { captionsOpen(1) }
        // While the sound opens.
        val sound = reading().pause().now.goOn().now.captionsOpen(1).now.does(listOf(Step.HoldCaptions(1))) { hungUp() }
        val open = sound.does(listOf(Step.CloseSound(1))) { soundOpen(1) }
        assertEquals(State.PAUSED to true, open.state to open.asks)
    }

    private enum class Wait { CALL, CAPTIONS, SOUND, END }

    /**
     * A small world that carries the steps out as the app does. Each answer can come at any time, or for a start that is
     * long over, and can be good or bad; the walk visits every world that can come of it.
     */
    private data class World(
        val it: ReadOnly = ReadOnly(),
        /** The starts whose step got a yes. */
        val yes: Set<Long> = emptySet(),
        val sound: Set<Long> = emptySet(),
        val captions: Set<Long> = emptySet(),
        val held: Boolean = false,
        /** The person's last press was a pause. */
        val paused: Boolean = false,
        /** The phone hung up, and nobody has said since that everybody said yes. */
        val unasked: Boolean = false,
        val words: Boolean = false,
        /** The calls open on the server (each named by its start), those that keep nothing, and those written down. */
        val server: Set<Long> = emptySet(),
        val keepsNothing: Set<Long> = emptySet(),
        val noted: Set<Long> = emptySet(),
        val waits: Set<Pair<Wait, Long>> = emptySet()
    ) {
        private fun named(call: String) = call.removePrefix("c").toLong()

        fun after(next: ReadOnly.Next): World {
            var w = copy(it = next.now)
            for (step in next.steps) {
                w = when (step) {
                    is Step.AskForYes, is Step.Say -> w

                    is Step.OpenCall -> w.copy(waits = w.waits + (Wait.CALL to step.run))

                    is Step.NoteCall -> w.copy(noted = w.noted + named(step.call))

                    is Step.OpenCaptions -> w.copy(waits = w.waits + (Wait.CAPTIONS to step.run))

                    is Step.OpenSound -> w.copy(waits = w.waits + (Wait.SOUND to step.run))

                    is Step.CloseSound -> w.copy(sound = w.sound - step.run)

                    is Step.HoldCaptions -> w.copy(held = true)

                    is Step.CloseCaptions -> w.copy(captions = w.captions - step.run, held = false)

                    Step.ForgetWords -> {
                        assertTrue("the sound closes before the words go, or new ones come", w.sound.isEmpty())
                        w.copy(words = false)
                    }

                    is Step.EndCall -> w.copy(waits = w.waits + (Wait.END to named(step.call)))
                }
            }
            // The captions hear only while they are not held, and only what the sound gives them.
            val hears = !w.held && w.captions.any { it in w.sound }
            assertFalse("heard after a pause was pressed", hears && w.paused)
            assertFalse("the next person is heard and was not asked", hears && w.unasked)
            return if (hears) w.copy(words = true) else w
        }

        /** Every world that can come next, and what happened. */
        fun next(): List<Pair<String, World>> = buildList {
            if (it.run < 2) add("choose" to copy(paused = paused && it.isOn, unasked = unasked && it.isOn).after(it.choose(Running())))
            val agreed =
                if (it.state == State.WAITING_FOR_YES) copy(yes = yes + it.run) else copy(paused = paused && !unasked, unasked = false)
            add("yes" to agreed.after(it.yes(it.run)))
            add("the phone hangs up" to copy(unasked = it.isOn && it.state != State.WAITING_FOR_YES).after(it.hungUp()))
            val pauses = it.state in listOf(State.OPENING_CAPTIONS, State.OPENING_SOUND, State.READING, State.PAUSED)
            add("pause" to copy(paused = pauses).after(it.pause()))
            val goesOn = !it.asks && (it.state == State.PAUSED || it.state == State.OPENING_CAPTIONS)
            add("go on" to copy(paused = paused && !goesOn).after(it.goOn()))
            add("end" to after(it.end()))
            add("somebody says no" to after(it.no()))
            add("the call is seen" to after(it.callsSeen(CHAT, 0)))
            add("another app has the call" to after(it.callsSeen(LINE, 0)))
            add("the call is over" to after(it.callsSeen(null, 0).now.callsSeen(null, ReadOnly.OVER_AFTER_MS)))
            for (run in 1..it.run) add("the captions of $run are gone" to copy(captions = captions - run).after(it.captionsRefused(run)))
            for (wait in waits) {
                val (what, run) = wait
                val answered = copy(waits = waits - wait)
                when (what) {
                    Wait.CALL -> {
                        for (keeps in listOf(true, false)) {
                            val nothing = if (keeps) keepsNothing + run else keepsNothing
                            val opened = answered.copy(server = server + run, keepsNothing = nothing)
                            add("call $run opened, keeps nothing: $keeps" to opened.after(it.callOpened(run, "c$run", keeps)))
                        }
                        add("call $run refused" to answered.after(it.callRefused(run, Why.NO_CONNECTION)))
                    }

                    Wait.CAPTIONS -> {
                        // Nothing opens for a start that is over.
                        val wanted = it.run == run && it.isOn
                        val open = if (wanted) answered.copy(captions = captions + run, held = false) else answered
                        add("captions $run open" to open.after(it.captionsOpen(run)))
                    }

                    Wait.SOUND -> {
                        // It ended between the app's last look and the opening: the worst case.
                        add("sound $run open" to answered.copy(sound = sound + run).after(it.soundOpen(run)))
                        add("sound $run failed" to answered.after(it.soundFailed(run)))
                    }

                    Wait.END -> {
                        val gone = answered.copy(server = server - run, keepsNothing = keepsNothing - run, noted = noted - run)
                        add("the server ended $run" to gone)
                        add("no connection to end $run" to answered)
                    }
                }
            }
        }

        /** What must be true in every world. */
        fun check(way: String) {
            for (run in sound) {
                assertTrue("heard without a yes: $way", run in yes)
                assertTrue("heard with no call that keeps nothing: $way", run in keepsNothing)
                assertTrue("heard with no captions to read: $way", run in captions)
                assertEquals("the sound is open: $way", State.READING, it.state)
            }
            assertTrue("a call on the server that a crash would leave there: $way", noted.containsAll(server))
            if (!it.isOn) assertTrue("something stayed: $way", captions.isEmpty() && !words)
            if (it.isOn) assertEquals("killed here: $way", Record.STAY_QUIET, ReadOnly.started(it.quiet).record(byItself = true).second)
            if (it.state != State.OFF && it.state != State.WAITING_FOR_YES) {
                for (byItself in listOf(true, false)) assertNotEquals("by itself $byItself: $way", Record.GO, it.record(byItself).second)
            }
        }
    }

    @Test
    fun `in every order of events nobody is heard too early and nothing stays`() {
        val seen = HashSet<World>()
        val open = ArrayDeque(listOf(World() to ""))
        while (open.isNotEmpty()) {
            val (world, way) = open.removeLast()
            for ((what, next) in world.next()) {
                val here = "$way › $what"
                next.check(here)
                if (seen.add(next)) open.addLast(next to here)
            }
        }
        // The walk went somewhere: two starts, and worlds in which something was read.
        assertTrue("${seen.size} worlds", seen.size > 500 && seen.count { it.words } > 50)
        assertTrue(seen.any { it.it.run == 2L && it.it.state == State.READING })
    }

    private companion object {
        /** Two apps that can have a call. */
        const val CHAT = "whatsapp"
        const val LINE = "phone"
    }
}
