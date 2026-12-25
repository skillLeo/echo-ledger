package com.echoledger.mobile.readonly

import com.echoledger.mobile.readonly.ReadOnly.Record
import com.echoledger.mobile.readonly.ReadOnly.Running
import com.echoledger.mobile.readonly.ReadOnly.State
import com.echoledger.mobile.readonly.ReadOnly.Step
import com.echoledger.mobile.readonly.ReadOnly.Why
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** The rules of "Read only" carried out, with a pretend phone (the computer's read_only/run.rs). */
class ReadOnlyRunnerTest {
    /** What the app was told to do, in its order: the steps, what is kept on the phone, where it stands. */
    private val told = mutableListOf<Any>()
    private var keeps = true
    private lateinit var runner: ReadOnlyRunner

    /** What a step answers at once. */
    private var answers: (Step) -> Unit = {}

    private val hands = object : ReadOnlyRunner.Hands {
        override fun keepQuiet(on: Boolean): Boolean {
            told += "quiet $on"
            return keeps
        }

        override fun step(step: Step) {
            told += step
            answers(step)
        }

        override fun shows(now: ReadOnly) {
            told += now.state
        }
    }

    private fun started(quiet: Boolean = false) = ReadOnlyRunner(hands, quiet).also { runner = it }

    private fun says(vararg what: Any, event: ReadOnly.() -> ReadOnly.Next) {
        told.clear()
        runner.does(event)
        assertEquals(what.toList(), told)
    }

    @Test
    fun `that nothing may record by itself is on the phone before anybody is asked, and leaves with the call`() {
        started()
        says("quiet true", Step.AskForYes(1), State.WAITING_FOR_YES) { choose(Running()) }
        says(Step.OpenCall(1), State.OPENING_CALL) { yes(1) }
        says(Step.NoteCall("c1"), Step.OpenCaptions(1, "c1"), State.OPENING_CAPTIONS) { callOpened(1, "c1", keepsNothing = true) }
        says(Step.CloseCaptions(1), Step.ForgetWords, Step.EndCall("c1"), State.OFF) { no() }
        assertEquals("the rest of the call", Record.STAY_QUIET, runner.record(byItself = true))
        says(State.OFF) { callsSeen(null, 0) }
        says("quiet false", State.OFF) { callsSeen(null, ReadOnly.OVER_AFTER_MS) }
        assertEquals(Record.GO, runner.record(byItself = true))
        says { callsSeen(null, 90_000) }
    }

    @Test
    fun `when that cannot be kept it does not begin`() {
        started()
        keeps = false
        says("quiet true", Step.Say(Why.REFUSED), State.OFF) { choose(Running()) }
        assertFalse(runner.rules.isOn)
        assertEquals("the call may be recorded as any other", Record.GO, runner.record(byItself = true))
        keeps = true
        says("quiet true", Step.AskForYes(2), State.WAITING_FOR_YES) { choose(Running()) }
        // It cannot be taken away: nothing is lost but a recording, and the next look tries again.
        keeps = false
        says("quiet false", State.OFF) { ReadOnly.Next(record(byItself = false).first) }
        keeps = true
        says("quiet false") { callsSeen(null, 0) }
    }

    @Test
    fun `an answer from within a step waits until all steps before it are done`() {
        started()
        answers = { step ->
            when (step) {
                is Step.OpenCall -> runner.does { callOpened(step.run, "c1", keepsNothing = false) }
                is Step.AskForYes -> runner.does { yes(step.run) }
                else -> Unit
            }
        }
        told.clear()
        runner.does { choose(Running()) }
        assertEquals(
            listOf(
                "quiet true",
                Step.AskForYes(1),
                State.WAITING_FOR_YES,
                Step.OpenCall(1),
                State.OPENING_CALL,
                Step.NoteCall("c1"),
                Step.CloseCaptions(1),
                Step.ForgetWords,
                Step.EndCall("c1"),
                Step.Say(Why.SERVER_TOO_OLD),
                State.OFF
            ),
            told
        )
    }

    @Test
    fun `a step that fails does not stop the events after it`() {
        started()
        answers = { error("the phone could not") }
        assertTrue(runCatching { runner.does { choose(Running()) } }.isFailure)
        answers = {}
        says(Step.OpenCall(1), State.OPENING_CALL) { yes(1) }
    }

    @Test
    fun `after a start of the app the rest of the call is still left alone`() {
        started(quiet = true)
        assertEquals(Record.STAY_QUIET, runner.record(byItself = true, app = "whatsapp"))
        told.clear()
        assertEquals("a person can", Record.GO, runner.record(byItself = false))
        assertEquals(listOf<Any>("quiet false", State.OFF), told)
    }
}
