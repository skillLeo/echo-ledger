package com.echoledger.mobile.madad.call

import android.util.Log
import com.echoledger.mobile.madad.CallCommand
import com.echoledger.mobile.madad.keeper.CallTime
import com.echoledger.mobile.madad.keeper.Follower
import com.echoledger.mobile.madad.keeper.Leaves
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.madad.keeper.Watcher
import com.echoledger.mobile.madad.sound.SoundTap
import java.util.UUID
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow

/** What the recording has to know of its call. Each comes once, from any thread, and must not keep it. */
internal interface CallNews {
    /** Nobody hears words for this call any more, and it is still recorded: the captions of before have to. */
    fun withoutWords()

    /** Nothing more comes and nothing more goes: the phone may let the app sleep. */
    fun over()
}

/** Why a call has no checks now. The recording goes on whatever stands here. */
internal enum class NoChecks {
    /** The part that checks or the one that hears can't work on this phone, or it broke too often in this call. */
    NOT_HERE,

    /** Both voices are in one track: nobody can say who gave a number. */
    ONE_TRACK,

    /** My microphone gives nothing. */
    MY_SIDE_GONE,

    /** The other side can't be heard. */
    THEIR_SIDE_GONE
}

/**
 * One recorded call with its checks: what hears it, its record, its sound for the relay and the way there. This is the
 * one place where they begin, stand still and end, and they do all of it together. The computer's is
 * desktop/src-tauri/src/madad/call.rs.
 *
 * It belongs to one recording and lives a little longer: after [ended] the last words come for 2 seconds and the last
 * results for 10, then the record says `ended`, the relay is told, and [CallNews.over] comes. The next call can begin
 * meanwhile with its own. [forget] is the other end: the person deleted the recording, and nothing more leaves.
 *
 * **The recording never waits for anything here**, and a fault here never reaches it. Everything may be called from any
 * thread; [put] is for the recorder's.
 */
internal class CheckedCall(
    first: Recorded,
    private val parts: CallParts,
    recordedMs: () -> Long,
    /** Each side has its own track. */
    separate: Boolean,
    private val news: CallNews
) {
    private enum class Stage { RECORDS, FINISHES, OVER }

    /** One record's way to the relay, with a tap of its own: two connections never fetch from the same one. */
    private class Link(val call: String, val tap: SoundTap?, val way: Way?)

    private class Hearing(val ear: Ear, val words: Words)

    private val lock = Any()

    // All of these change under the lock only. The recorder reads the last two without it.
    private var stage = Stage.RECORDS
    private var recorded = first
    private var muted = false
    private var captions = true
    private var newestLine = 0L
    private val missing = sortedSetOf<NoChecks>()

    @Volatile
    private var hearing: Hearing? = null

    @Volatile
    private var link: Link? = null

    private val whyNot = MutableStateFlow<NoChecks?>(null)

    /** Why there are no checks now. Null while there are, and while only the relay is away: the record says that itself. */
    val noChecks: StateFlow<NoChecks?> = whyNot.asStateFlow()

    private val watcher = object : Watcher {
        override fun noWords() = withoutWords()

        override fun over() {
            letGo(restGoes = true)
            news.over()
        }
    }

    // Its thread runs at once and asks for its way: everything above is there by then, and the lock holds it until this is.
    private val record = synchronized(lock) {
        if (!separate) missing += NoChecks.ONE_TRACK
        whyNot.value = missing.firstOrNull()
        recorded = changed()
        parts.record(recorded, recordedMs, ::give, watcher)
    }

    init {
        listen()
    }

    /**
     * The recorder's thread: [stereo] (48 kHz, me and them in turn) was just written to the recording, which now has
     * [recordedFrames].
     */
    fun put(stereo: ShortArray, recordedFrames: Long) {
        link?.let { link ->
            attempt {
                link.tap?.put(stereo, recordedFrames)
                link.way?.wake()
            }
        }
        // An ear that fails is no use any more: the captions of before take its place.
        hearing?.let { if (!attempt { it.ear.put(stereo, recordedFrames) }) withoutWords() }
    }

    /** The recording stands still, or goes on: the person paused it, or the call is on hold. */
    fun paused(on: Boolean) {
        val ear = synchronized(lock) {
            if (stage != Stage.RECORDS || recorded.paused == on) return
            tell(changed(paused = on))
            hearing?.ear
        }
        attempt { ear?.pause(on) }
    }

    /** I am muted in the call app: my side goes nowhere until I am not. It holds for the whole recording. */
    fun muted(on: Boolean) {
        val ear = synchronized(lock) {
            muted = on
            link?.tap?.muted = on
            hearing?.ear
        }
        attempt { ear?.mute(on) }
    }

    /** One side gives no sound any more, or does again: a dead microphone, a stream that Android took away. */
    fun sideGone(mine: Boolean, gone: Boolean) = synchronized(lock) {
        missing(if (mine) NoChecks.MY_SIDE_GONE else NoChecks.THEIR_SIDE_GONE, gone)
    }

    /** Who the call is with, once that is known. */
    fun isWith(name: String?) = synchronized(lock) { tell(changed(with = name)) }

    /** The person switched the captions off in the middle of the call, or on again. Off: no sound leaves the phone. */
    fun captions(on: Boolean) {
        val gone = synchronized(lock) {
            if (stage != Stage.RECORDS || captions == on || NoChecks.NOT_HERE in missing) return
            captions = on
            link?.tap?.let { if (on) it.want() else it.forget() }
            tell(changed(captions = if (on) "on" else "off"))
            if (on) null else noHearing()
        }
        if (on) listen() else gone?.let { attempt(it.ear::leave) }
    }

    /** What the person tapped on a screen of the call. */
    fun send(command: CallCommand) {
        val call = synchronized(lock) { link?.call } ?: return
        record.app("""{"in":"command","data":${command.message(call, UUID.randomUUID().toString())}}""")
    }

    /** [follower] gets every message from [from] on; without it the call as it is now, with its newest [lines]. */
    fun follow(follower: Follower, from: Long? = null, lines: Int? = null) = record.follow(follower, from, lines)

    fun leave(follower: Follower) = record.leave(follower)

    /** The recording is over and has [recMs]. */
    fun ended(recMs: Long) {
        val ear = synchronized(lock) {
            if (stage != Stage.RECORDS) return
            stage = Stage.FINISHES
            hearing?.ear
        }
        attempt { ear?.finish() }
        record.ended(recMs)
    }

    /** The recording was deleted: everything stops at once, and nothing more leaves. */
    fun forget() {
        letGo(restGoes = false)
        record.forget()
    }

    /** For tests. */
    internal fun join(ms: Long) = record.join(ms)

    /** Begins to hear, at the start and when the captions come on again. */
    private fun listen() {
        val none = synchronized(lock) {
            if (stage != Stage.RECORDS || !captions || hearing != null || NoChecks.NOT_HERE in missing) return
            val words = Words()
            val ear = try {
                parts.ear(newestLine + 1, words)
            } catch (fault: Exception) {
                null.also { complain(fault) }
            }
            hearing = ear?.let { Hearing(it, words) }
            if (muted) attempt { ear?.mute(true) }
            if (recorded.paused) attempt { ear?.pause(true) }
            ear == null
        }
        if (none) withoutWords()
    }

    /** Under the lock: from here on nothing the ear says counts. The caller lets it go. */
    private fun noHearing(): Hearing? = hearing?.also {
        it.words.left = true
        hearing = null
    }

    /** Nobody hears this call any more. Then the relay has nothing to hear again: its sound stops too. */
    private fun withoutWords() {
        val gone = synchronized(lock) {
            if (stage != Stage.RECORDS || NoChecks.NOT_HERE in missing) return
            missing(NoChecks.NOT_HERE, true)
            link?.tap?.forget()
            noHearing()
        }
        gone?.let { attempt(it.ear::leave) }
        news.withoutWords()
    }

    /** [restGoes]: what waits for the relay still goes there. */
    private fun letGo(restGoes: Boolean) {
        val (last, heard) = synchronized(lock) {
            stage = Stage.OVER
            (link to noHearing()).also { link = null }
        }
        heard?.let { attempt(it.ear::leave) }
        if (last == null) return
        if (!restGoes) last.tap?.forget()
        last.way?.let { attempt(if (restGoes) it::stop else it::leave) }
    }

    /** The call's thread: the next thing of the record [call]. A record that begins again gets a new way. */
    private fun give(call: String, at: CallTime, leaves: Leaves): Boolean {
        var before: Link? = null
        val now = synchronized(lock) {
            if (stage == Stage.OVER) return false
            link?.takeIf { it.call == call } ?: newLink(call).also {
                before = link
                link = it
            }
        }
        before?.let { old ->
            old.tap?.forget()
            old.way?.let { attempt(it::leave) }
        }
        return now.way?.give(at, leaves) ?: false
    }

    private fun newLink(call: String): Link {
        if (NoChecks.NOT_HERE in missing || NoChecks.ONE_TRACK in missing) return Link(call, null, null)
        val tap = SoundTap()
        tap.muted = muted
        val way = try {
            parts.way(call, tap, Back(call))
        } catch (fault: Exception) {
            null.also { complain(fault) }
        }
        if (way != null && captions) tap.want()
        return Link(call, tap, way)
    }

    private fun missing(why: NoChecks, now: Boolean) {
        if (stage != Stage.RECORDS || !(if (now) missing.add(why) else missing.remove(why))) return
        whyNot.value = missing.firstOrNull()
        tell(changed())
    }

    private fun checksNow() = when (missing.firstOrNull()) {
        null -> "on"
        NoChecks.ONE_TRACK -> "off"
        NoChecks.NOT_HERE, NoChecks.MY_SIDE_GONE, NoChecks.THEIR_SIDE_GONE -> "paused"
    }

    private fun changed(paused: Boolean = recorded.paused, captions: String = recorded.captions, with: String? = recorded.with) =
        Recorded(paused, captions, recorded.app, recorded.reads, recorded.speaks, with, checksNow())

    private fun tell(now: Recorded) {
        recorded = now
        record.now(now)
    }

    private inner class Words : Heard {
        /** Its ear was let go: what it still says is for nobody. */
        @Volatile
        var left = false

        override fun words(line: Long, input: String) {
            if (left) return
            synchronized(lock) { newestLine = maxOf(newestLine, line) }
            record.heard(line, input)
        }

        override fun says(input: String) {
            if (!left) record.app(input)
        }

        override fun captions(now: String) = synchronized(lock) {
            if (!left && stage == Stage.RECORDS && recorded.captions != now) tell(changed(captions = now))
        }
    }

    private inner class Back(private val call: String) : FromRelay {
        override fun result(result: String) = record.result(call, result)

        override fun relayIs(now: String) = record.relayIs(call, now)
    }

    /** A part that fails never takes the call or the recording with it. */
    private inline fun attempt(what: () -> Unit): Boolean = try {
        what()
        true
    } catch (fault: Exception) {
        complain(fault)
        false
    }

    /** Only the kind: the text could hold what was said. */
    private fun complain(fault: Exception) {
        Log.w(TAG, "a part of the call failed: ${fault.javaClass.simpleName}")
    }

    private companion object {
        const val TAG = "CheckedCall"
    }
}
