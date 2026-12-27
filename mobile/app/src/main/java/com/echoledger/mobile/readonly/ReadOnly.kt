package com.echoledger.mobile.readonly

/**
 * "Read only, keep nothing": the captions of a call run and nothing of it is saved. This file is its rules only (no
 * screen, no clock, no network, no microphone): what is on, what each event does, and what is refused meanwhile. The
 * same rules as the computer's (desktop/src-tauri/src/read_only.rs). The app carries the [Step]s out, in their order.
 *
 * The order at the start never changes, and each step waits for the one before: everybody said yes, the server opened a
 * call that keeps nothing, the captions are there, and only then the sound. So whatever fails or is taken back on the
 * way, nobody was heard. At the end it is the other way round: the sound first.
 *
 * Answers come late. Each start has a number ([run]) and each answer says which start it is for; one that nobody waits
 * for any more is undone, never used.
 */
data class ReadOnly(
    val state: State = State.OFF,
    /** The number of the newest start. */
    val run: Long = 0,
    /** The server's id of the call that is open now. */
    val call: String? = null,
    /** The call on the phone that is read; null until the phone sees it. */
    private val reads: Seen? = null,
    /** The call that was read only and may still go on. */
    private val before: Seen? = null,
    /** A pause was pressed while the captions or the sound were still opening: it pauses as soon as they are there. */
    val pausing: Boolean = false,
    /**
     * The phone hung up while this call was read: who is on it next may be somebody else, who was not asked. It stands
     * still until the person says once more that everybody said yes ([yes]).
     */
    val asks: Boolean = false
) {
    enum class State {
        OFF,

        /** Chosen; the person has not yet said that everybody agreed. */
        WAITING_FOR_YES,

        /** Waits for the server, to open a call that keeps nothing. */
        OPENING_CALL,

        /** Waits for the captions' streams. */
        OPENING_CAPTIONS,

        /** Waits for the helper or the microphone. */
        OPENING_SOUND,

        /** The captions run. */
        READING,

        /** The sound is closed until the person goes on. */
        PAUSED
    }

    /** What the app has to do, in this order. */
    sealed interface Step {
        /** The step before a call: "Everybody said yes". */
        data class AskForYes(val run: Long) : Step

        /** `POST /api/sessions` with `keep: "nothing"`; answered by [callOpened] or [callRefused]. */
        data class OpenCall(val run: Long) : Step

        /**
         * Writes down that this call is open on the server (its id and the pairing, nothing else), so it is ended there
         * at the next start of the app even after a crash.
         */
        data class NoteCall(val call: String) : Step

        /** The captions of the call; answered by [captionsOpen] or [captionsRefused]. */
        data class OpenCaptions(val run: Long, val call: String) : Step

        /** Both sides' sound, if [wantsSound] still says so; answered by [soundOpen] or [soundFailed]. */
        data class OpenSound(val run: Long) : Step

        data class CloseSound(val run: Long) : Step

        /** The captions stay ready through a pause; they hear nothing. */
        data class HoldCaptions(val run: Long) : Step

        data class CloseCaptions(val run: Long) : Step

        /** Every word of the call leaves the screen and the memory. */
        data object ForgetWords : Step

        /** `DELETE /api/sessions/{call}`; the note of [NoteCall] goes once the server says that it is gone (204 or 404). */
        data class EndCall(val call: String) : Step

        data class Say(val why: Why) : Step
    }

    /** Why it did not start, or ended by itself. The words are the screen's. */
    enum class Why {
        /** A call that is recorded cannot become one that keeps nothing. */
        RECORDING,

        /** The Call Assistant is on, and keeps what it hears. */
        ASSISTANT_ON,

        /** This phone hears only its owner in this call (known before, or found out in it): half a call is not read. */
        ONE_SIDE,

        /** Turned off for this person or by the admin. */
        TURNED_OFF,

        /** This server does not know it. */
        SERVER_TOO_OLD,
        NO_CONNECTION,

        /** The server refused it for another reason. */
        REFUSED,

        /** No captions: refused at the start, or gone for good. */
        NO_CAPTIONS,

        /** The helper or the microphone did not open, or stopped for good. */
        NO_SOUND
    }

    /** What runs when the person chooses it. */
    data class Running(val recording: Boolean = false, val assistant: Boolean = false, val oneSide: Boolean = false)

    /** The answer to a recording that wants to start. */
    enum class Record {
        GO,

        /** A person asked: "Stop reading and record?" first, once. */
        ASK_FIRST,

        /** It starts by itself: it does not, and nothing is said. */
        STAY_QUIET
    }

    /** A call the phone saw in [app] ([NO_NAME]: nobody can say which); [freeSinceMs]: since when it does not see it. */
    data class Seen(val app: String = NO_NAME, val freeSinceMs: Long? = null) {
        /** What the next look, at a call in [now] (null: at none), leaves of it; null: it is over. */
        fun next(now: String?, nowMs: Long): Seen? = when {
            now != null && !isAnother(now) -> Seen(app.ifEmpty { now })
            freeSinceMs == null -> copy(freeSinceMs = nowMs)
            nowMs - freeSinceMs >= OVER_AFTER_MS -> null
            else -> this
        }

        /** Whether a call in [now] is surely not this one. */
        fun isAnother(now: String): Boolean = app.isNotEmpty() && now.isNotEmpty() && app != now
    }

    /** What an event leaves: the new rules' state, and what the app does now. */
    data class Next(val now: ReadOnly, val steps: List<Step> = emptyList())

    /** From the choice to the end: notes, Ask, screenshots, checks and the Call Assistant are off, and say so. */
    val isOn: Boolean get() = state != State.OFF

    /**
     * Whether nothing may record by itself now: from the choice until that call is over. The app keeps this one yes or no
     * on the phone ([ReadOnlyNote.keepQuiet]) before it carries out an event's steps, and begins with it ([started]): the
     * call goes on when Android ends the app in the middle of it, and auto-record would find a call nobody records.
     */
    val quiet: Boolean get() = isOn || before != null

    /** Asked right before the sound opens: it may have ended while the app was on its way there. */
    fun wantsSound(run: Long): Boolean = this.run == run && state == State.OPENING_SOUND

    /** The person chose "Read only". */
    fun choose(running: Running): Next = when {
        isOn -> Next(this)
        running.recording -> Next(this, listOf(Step.Say(Why.RECORDING)))
        running.assistant -> Next(this, listOf(Step.Say(Why.ASSISTANT_ON)))
        running.oneSide -> Next(this, listOf(Step.Say(Why.ONE_SIDE)))
        else -> Next(copy(state = State.WAITING_FOR_YES, run = run + 1), listOf(Step.AskForYes(run + 1)))
    }

    /** Everybody said yes, in the step of start [run], or once more after the phone hung up ([asks]): then it goes on. */
    fun yes(run: Long): Next = when {
        this.run != run -> Next(this)
        state == State.WAITING_FOR_YES -> Next(copy(state = State.OPENING_CALL), listOf(Step.OpenCall(run)))
        asks -> copy(asks = false).goOn()
        else -> Next(this)
    }

    /** Somebody said no. Before the yes nothing runs, and the question stays; after it nobody is heard any more. */
    fun no(): Next = if (state == State.WAITING_FOR_YES) Next(this) else end()

    /**
     * The server opened [call]; [keepsNothing]: its answer says so (`keep: "nothing"`). A server that does not know it
     * opens a normal recording instead, which goes again at once.
     */
    fun callOpened(run: Long, call: String, keepsNothing: Boolean): Next {
        val note = Step.NoteCall(call)
        if (this.run != run || state != State.OPENING_CALL) return Next(this, listOf(note, Step.EndCall(call)))
        if (!keepsNothing) return copy(call = call).endFor(Why.SERVER_TOO_OLD).let { it.copy(steps = listOf(note) + it.steps) }
        return Next(copy(call = call, state = State.OPENING_CAPTIONS), listOf(note, Step.OpenCaptions(run, call)))
    }

    fun callRefused(run: Long, why: Why): Next = if (this.run == run && state == State.OPENING_CALL) endFor(why) else Next(this)

    /** The captions listen. */
    fun captionsOpen(run: Long): Next = when {
        this.run != run || state != State.OPENING_CAPTIONS -> Next(this)
        pausing -> Next(copy(state = State.PAUSED, pausing = false), listOf(Step.HoldCaptions(run)))
        else -> Next(copy(state = State.OPENING_SOUND), listOf(Step.OpenSound(run)))
    }

    /**
     * The captions were refused, or are gone for good (one that connects again by itself is no end): without them nobody
     * has to be heard.
     */
    fun captionsRefused(run: Long): Next = if (this.run == run && call != null) endFor(Why.NO_CAPTIONS) else Next(this)

    /** The sound is open. Were it over meanwhile, or a pause pressed, it closes again. */
    fun soundOpen(run: Long): Next = when {
        !wantsSound(run) -> Next(this, listOf(Step.CloseSound(run)))
        pausing -> Next(copy(state = State.PAUSED, pausing = false), listOf(Step.CloseSound(run)))
        else -> Next(copy(state = State.READING))
    }

    /** The sound did not open, or stopped for good. */
    fun soundFailed(run: Long): Next {
        val ours = wantsSound(run) || (this.run == run && state == State.READING)
        return if (ours) endFor(Why.NO_SOUND) else Next(this)
    }

    /** The other side gave no sound at all while I talked ([ReadOnlySound]): this phone does not hear it. */
    fun oneSideOnly(run: Long): Next = if (this.run == run && state == State.READING) endFor(Why.ONE_SIDE) else Next(this)

    /** From here on nobody is heard, also when it is pressed while the captions or the sound come back after a pause. */
    fun pause(): Next = when (state) {
        State.READING -> Next(copy(state = State.PAUSED), listOf(Step.CloseSound(run), Step.HoldCaptions(run)))
        State.OPENING_CAPTIONS -> Next(copy(pausing = true))
        State.OPENING_SOUND -> if (pausing) Next(this) else Next(copy(pausing = true), listOf(Step.HoldCaptions(run)))
        else -> Next(this)
    }

    /** Goes on after a pause, in the order of the start: the captions, then the sound. After a hang-up it asks first. */
    fun goOn(): Next = when {
        asks -> Next(this, listOf(Step.AskForYes(run)))
        state == State.PAUSED && call != null -> Next(copy(state = State.OPENING_CAPTIONS), listOf(Step.OpenCaptions(run, call)))
        state == State.OPENING_CALL || state == State.OPENING_CAPTIONS -> Next(copy(pausing = false))
        else -> Next(this)
    }

    /**
     * The phone hung up (its audio mode is back to normal after a call). A yes is for one call: from here on nobody is
     * heard, also not the person in an empty room, until everybody said yes again. Were it only a moment of the same call,
     * the person says so with the same press.
     */
    fun hungUp(): Next = when (state) {
        State.OFF, State.WAITING_FOR_YES -> Next(this)
        State.OPENING_CALL -> Next(copy(pausing = true, asks = true))
        else -> pause().let { it.copy(now = it.now.copy(asks = true)) }
    }

    /** It ends, from wherever it is: the person ends it, somebody said no, the call is over, the pairing goes. */
    fun end(): Next {
        if (!isOn) return Next(this)
        val steps = buildList {
            if (state == State.OPENING_SOUND || state == State.READING) add(Step.CloseSound(run))
            if (call != null) addAll(listOf(Step.CloseCaptions(run), Step.ForgetWords, Step.EndCall(call)))
        }
        val over = copy(state = State.OFF, call = null, reads = null, before = Seen(reads?.app ?: NO_NAME), pausing = false, asks = false)
        return Next(over, steps)
    }

    /**
     * [step] threw: no answer to it will come. One that belongs to a start ends that start, so nobody waits for it and nothing
     * stays half open; after one that closes something there is nothing more to do.
     */
    fun couldNot(step: Step): Next = when (step) {
        is Step.AskForYes -> if (step.run == run && (state == State.WAITING_FOR_YES || asks)) endFor(Why.REFUSED) else Next(this)
        is Step.OpenCall -> callRefused(step.run, Why.REFUSED)
        is Step.NoteCall -> if (step.call == call) endFor(Why.REFUSED) else Next(this)
        is Step.OpenCaptions -> captionsRefused(step.run)
        is Step.OpenSound -> soundFailed(step.run)
        else -> Next(this)
    }

    private fun endFor(why: Why): Next = end().let { it.copy(steps = it.steps + Step.Say(why)) }

    /**
     * Something wants to record a call in [app]; [byItself]: no person pressed (auto-record, its backup). While a call is
     * read only nothing does; and once that has ended nothing records the rest of the same call by itself, also after "Stop
     * reading and record?" ([end]), where everybody is asked first; a call in another app is recorded as always. A person
     * can, always: this forgets that the call was read only.
     */
    fun record(byItself: Boolean, app: String = NO_NAME): Pair<ReadOnly, Record> = when {
        byItself -> this to if (state == State.OFF && before?.isAnother(app) != false) Record.GO else Record.STAY_QUIET

        // Nothing runs yet: recording is the other choice in the same step.
        state == State.OFF || state == State.WAITING_FOR_YES -> copy(state = State.OFF, before = null) to Record.GO

        else -> this to Record.ASK_FIRST
    }

    /**
     * Which app the phone is in a call with, each time the app looks (null: in none, [NO_NAME]: nobody can say; [nowMs]: any
     * clock that only goes on). A yes is for one call: when the one that is read is over, the reading ends too, and at once
     * when another app has the call. Where no call was ever seen, only the person ends it.
     */
    fun callsSeen(app: String?, nowMs: Long): Next {
        val now = copy(before = before?.next(app, nowMs))
        if (state == State.OFF || state == State.WAITING_FOR_YES) return Next(now)
        if (reads == null) return Next(if (app != null) now.copy(reads = Seen(app)) else now)
        // The one that was read may only be on hold: the rest of it is still not recorded by itself.
        if (app != null && reads.isAnother(app)) return end().let { it.copy(now = it.now.callsSeen(app, nowMs).now) }
        val still = reads.next(app, nowMs) ?: return end().let { it.copy(now = it.now.copy(before = null)) }
        return Next(now.copy(reads = still))
    }

    companion object {
        /**
         * How long no call is seen before the one that is or was read only is over: an app lets the microphone go for a
         * moment too (muted, another headset). Until then nothing records that call by itself.
         */
        const val OVER_AFTER_MS = 15_000L

        /** An app nobody can name: its call may be any. */
        const val NO_NAME = ""

        /**
         * At a start of the app; [quiet]: what the last run left ([ReadOnly.quiet]). Nothing is read any more, and the
         * rest of that call is still not recorded by itself.
         */
        fun started(quiet: Boolean): ReadOnly = ReadOnly(before = if (quiet) Seen() else null)
    }
}
