package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.recording.CallEar
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow

/** A recording that gets checks, as its service knows it. */
internal interface CallHost {
    /** Its own id. */
    val recording: String

    fun recordedMs(): Long

    /** How it stands. Read when its first sound comes, on the recorder's thread. */
    fun now(): Recorded

    /** [CallNews.withoutWords] of its call. */
    fun withoutWords()
}

/**
 * The calls with checks of this phone, for the recording service: which recording has one, and what happens to it. It is
 * made for the first recording that begins while the call window is switched on; without that nothing of it exists.
 *
 * A recording [expects] its call as it begins, and gets it with its first kept sound: while it rings nobody hears it. Two
 * can be here at the same time, the one that runs and the one before, whose last results still come.
 */
internal class CallChecks<H : CallHost>(
    private val parts: (H) -> CallParts,
    /** Another call is over: maybe the service has nothing left to do ([busy]). From any thread. */
    private val oneLess: () -> Unit
) {
    private val lock = Any()

    // Under the lock.
    private var waits: H? = null
    private var waitsLetGo = false
    private var mutedEarly = false
    private val holesEarly = mutableListOf<String>()
    private val calls = LinkedHashMap<String, CheckedCall>()

    /** The last call that is over: its recording can still be deleted, and then its rest is taken back. */
    private var last: Pair<String, CheckedCall>? = null

    private val newest = MutableStateFlow<CheckedCall?>(null)

    /** The call a screen shows: the one that began last. Null before the first, and when its recording was deleted. */
    val shown: StateFlow<CheckedCall?> = newest.asStateFlow()

    /** Whether a call still has something to say or to send. */
    val busy: Boolean get() = synchronized(lock) { calls.isNotEmpty() }

    /** A call begins to be recorded, each side in its own track. */
    fun expects(host: H) = synchronized(lock) {
        waits = host
        waitsLetGo = false
        mutedEarly = false
        holesEarly.clear()
    }

    /** [recording] did not start, or both voices are in one track. */
    fun expectsNoMore(recording: String) = synchronized(lock) {
        if (waits?.recording == recording) waits = null
    }

    /** The recorder's thread, with the first sound that is kept. Null: this recording has no checks. */
    fun begin(recording: String): CallEar? {
        var older: CheckedCall? = null
        val new = synchronized(lock) {
            val host = waits?.takeIf { it.recording == recording } ?: return null
            waits = null
            var made: CheckedCall? = null
            val news = object : CallNews {
                override fun withoutWords() = host.withoutWords()

                override fun over() = isOver(recording) { made }
            }
            val call = CheckedCall(host.now(), parts(host), host::recordedMs, separate = true, news, noRelay = waitsLetGo)
            made = call
            if (mutedEarly) call.muted(true)
            holesEarly.forEach(call::hole)
            older = calls.put(recording, call)
            newest.value = call
            call
        }
        // The same recording began once more while the last results of its first part still came. Nobody reaches that part
        // by the recording's id any more, so it must not stay with the relay.
        older?.letGoOfRelay()
        return new
    }

    /**
     * The captions of [recording] are wanted. True: its call hears for them, now or with its first sound. False: the
     * captions of before have to open their own streams.
     */
    fun captionsOn(recording: String): Boolean {
        val call = synchronized(lock) {
            if (waits?.recording == recording) return true
            calls[recording]
        } ?: return false
        call.captions(true)
        return call.hears
    }

    fun captionsOff(recording: String) = with(recording) { it.captions(false) }

    /** Whether the words of [recording] come from its call: its last ones need a moment after the end. */
    fun hears(recording: String): Boolean = synchronized(lock) { calls[recording] }?.hears == true

    fun paused(recording: String, on: Boolean) = with(recording) { it.paused(on) }

    fun language(recording: String, speaks: String?) = with(recording) { it.language(speaks) }

    fun isWith(recording: String, name: String?) = with(recording) { it.isWith(name) }

    /** Whose file our user picked for [recording], also when its call is just over; null: nobody's. */
    fun pickedFor(recording: String): String? =
        synchronized(lock) { calls[recording] ?: last?.takeIf { it.first == recording }?.second }?.picked

    /** Whether [recording] is a call that still runs. */
    fun runs(recording: String): Boolean = synchronized(lock) { calls[recording] } != null

    /** The server knows more of the file [recording] is with. */
    fun knowsMore(recording: String) = with(recording) { it.knowsMore() }

    fun loudspeaker(recording: String, on: Boolean) = with(recording) { it.loudspeaker(on) }

    /** What the capture helper says about [recording]: my own mute in the call app, and sides that gave no sound. */
    fun helperSays(recording: String, state: String) {
        val call = synchronized(lock) {
            if (waits?.recording == recording) {
                if (state == MUTED || state == UNMUTED) mutedEarly = state == MUTED
                if (state.startsWith(HOLE)) holesEarly += state
                return
            }
            calls[recording]
        } ?: return
        when {
            state == MUTED -> call.muted(true)
            state == UNMUTED -> call.muted(false)
            state.startsWith(HOLE) -> call.hole(state)
        }
    }

    /**
     * The person signed out, changed the account or lost the checks: no call of theirs goes to the relay any more, also
     * not the one that still waits for its first sound.
     */
    fun letGoOfRelay() = synchronized(lock) {
        waitsLetGo = waits != null
        calls.values + listOfNotNull(last?.second)
    }.forEach { it.letGoOfRelay() }

    /** [recording] is deleted: its call says nothing more and nothing more of it leaves, also when it is over already. */
    fun forget(recording: String) {
        val call = synchronized(lock) {
            if (waits?.recording == recording) waits = null
            val call = calls[recording] ?: last?.takeIf { it.first == recording }?.second
            if (call != null && newest.value === call) newest.value = null
            if (last?.first == recording) last = null
            call
        }
        call?.forget()
    }

    private fun isOver(recording: String, which: () -> CheckedCall?) {
        synchronized(lock) {
            val call = which()
            // Not another call that has the same recording by now.
            if (call != null && calls[recording] === call) {
                calls.remove(recording)
                last = recording to call
            }
        }
        oneLess()
    }

    private fun with(recording: String, what: (CheckedCall) -> Unit) {
        synchronized(lock) { calls[recording] }?.let(what)
    }

    private companion object {
        const val MUTED = "self_muted"
        const val UNMUTED = "self_unmuted"
        const val HOLE = "hole "
    }
}
