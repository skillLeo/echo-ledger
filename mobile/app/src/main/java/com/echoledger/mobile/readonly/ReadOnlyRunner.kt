package com.echoledger.mobile.readonly

/**
 * Carries out what the rules of "Read only" say ([ReadOnly]), one event after the other. The app gives the [Hands]: the
 * server, the captions, the helper, the window. The computer's is desktop/src-tauri/src/read_only/run.rs.
 *
 * For each event: the rules change, then whether something may record by itself is kept on the phone
 * ([ReadOnlyNote.keepQuiet]), and only then come the steps. So also when Android ends the app between two of them, nothing
 * records the rest of a call that is read only.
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
        try {
            while (true) carryOut(events.removeFirstOrNull() ?: break)
        } finally {
            busy = false
        }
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

    private fun carryOut(event: ReadOnly.() -> ReadOnly.Next) {
        val before = rules
        var next = before.event()
        if (next.now.quiet != kept) {
            if (hands.keepQuiet(next.now.quiet)) {
                kept = next.now.quiet
            } else if (next.now.quiet) {
                // After a crash the rest of this call would be recorded by itself: so it does not begin. Nobody was asked
                // yet, and the call may be recorded as any other. (Not taken away: it stays quiet, and the next event tries
                // again.)
                next = ReadOnly.Next(ReadOnly(run = next.now.run), listOf(ReadOnly.Step.Say(ReadOnly.Why.REFUSED)))
            }
        }
        rules = next.now
        next.steps.forEach(hands::step)
        if (next.now != before) hands.shows(next.now)
    }
}
