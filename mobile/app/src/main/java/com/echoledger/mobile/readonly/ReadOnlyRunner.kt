package com.echoledger.mobile.readonly

/**
 * Carries out what the rules of "Read only" say ([ReadOnly]), one event after the other. The app gives the [Hands]: the
 * server, the captions, the helper, the window. The computer's is desktop/src-tauri/src/read_only/run.rs.
 *
 * For each event: the rules change, then whether something may record by itself is kept on the phone
 * ([ReadOnlyNote.keepQuiet]), and only then come the steps. So also when Android ends the app between two of them, nothing
 * records the rest of a call that is read only.
 *
 * A step that throws takes nothing with it: the steps after it are still done, among them the ones that close the sound and
 * end the call, and a start that it belongs to is over ([ReadOnly.couldNot]). [does] throws the first fault once all is done.
 *
 * Events come on one thread (the app's main one). Every thread may read [rules].
 */
class ReadOnlyRunner(
    private val hands: Hands,
    /** What the last run of the app left ([ReadOnlyNote.wasQuiet]). */
    quiet: Boolean
) {
    /** What the app does for the rules. An answer comes as an event of its own ([does]), also from within a step. */
    interface Hands {
        /** [ReadOnlyNote.keepQuiet]; false when it could not be kept. */
        fun keepQuiet(on: Boolean): Boolean

        fun step(step: ReadOnly.Step)

        /** Where it stands now, for the window: after the steps of each event that changed something. */
        fun shows(now: ReadOnly)
    }

    @Volatile
    var rules: ReadOnly = ReadOnly.started(quiet)
        private set

    /** What stands on the phone of [ReadOnly.quiet]. */
    private var kept = quiet

    private val events = ArrayDeque<ReadOnly.() -> ReadOnly.Next>()
    private var busy = false

    /** An event: `does { yes(run) }`. Its steps are all carried out before the next one is looked at. */
    fun does(event: ReadOnly.() -> ReadOnly.Next) {
        events += event
        if (busy) return
        busy = true
        val faults = mutableListOf<Throwable>()
        try {
            while (true) faults += carryOut(events.removeFirstOrNull() ?: break)
        } finally {
            busy = false
        }
        faults.firstOrNull()?.let { throw it }
    }

    /** Whether a recording in [app] may start now ([ReadOnly.record]). */
    fun record(byItself: Boolean, app: String = ReadOnly.NO_NAME): ReadOnly.Record {
        var answer = ReadOnly.Record.STAY_QUIET
        does {
            val (now, record) = record(byItself, app)
            answer = record
            ReadOnly.Next(now)
        }
        return answer
    }

    /** What went wrong on the way. */
    private fun carryOut(event: ReadOnly.() -> ReadOnly.Next): List<Throwable> {
        val faults = mutableListOf<Throwable>()
        val before = rules
        var next = before.event()
        if (next.now.quiet != kept) {
            if (runCatching { hands.keepQuiet(next.now.quiet) }.onFailure(faults::add).getOrDefault(false)) {
                kept = next.now.quiet
            } else if (next.now.quiet) {
                // After a crash the rest of this call would be recorded by itself: so it does not begin. Nobody was asked
                // yet, and the call may be recorded as any other. (Not taken away: it stays quiet, and the next event tries
                // again.)
                next = ReadOnly.Next(ReadOnly(run = next.now.run), listOf(ReadOnly.Step.Say(ReadOnly.Why.REFUSED)))
            }
        }
        rules = next.now
        val undone = next.steps.filter { step -> runCatching { hands.step(step) }.onFailure(faults::add).isFailure }
        if (next.now != before) runCatching { hands.shows(next.now) }.onFailure(faults::add)
        // Before an answer that a step may have given ahead of its fault.
        events.addAll(0, undone.map { step -> { couldNot(step) } })
        return faults
    }
}
