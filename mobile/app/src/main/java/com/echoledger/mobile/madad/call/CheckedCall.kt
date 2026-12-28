package com.echoledger.mobile.madad.call

import android.util.Log
import com.echoledger.mobile.madad.CallCommand
import com.echoledger.mobile.madad.agreed.CardSender
import com.echoledger.mobile.madad.keeper.CallTime
import com.echoledger.mobile.madad.keeper.Follower
import com.echoledger.mobile.madad.keeper.KeptCall
import com.echoledger.mobile.madad.keeper.KeptMessage
import com.echoledger.mobile.madad.keeper.Leaves
import com.echoledger.mobile.madad.keeper.Picks
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.madad.keeper.ToRelay
import com.echoledger.mobile.madad.keeper.Watcher
import com.echoledger.mobile.madad.sound.CallSound
import com.echoledger.mobile.madad.sound.SoundTap
import com.echoledger.mobile.recording.CallEar
import com.echoledger.mobile.recording.Pcm
import java.util.UUID
import java.util.concurrent.atomic.AtomicLongArray
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow

/** What the recording has to know of its call. Each comes once, from any thread, and must not keep it. */
internal interface CallNews {
    /** The record takes no words, and the call is still recorded: the captions of before have to show them. */
    fun withoutWords()

    /** Nothing more comes and nothing more goes: the phone may let the app sleep. */
    fun over()
}

/** Why a call has no checks now. The recording goes on whatever stands here. */
internal enum class NoChecks {
    /** The part that checks or the one that hears can't work on this phone, or it broke too often in this call. */
    NOT_HERE,

    /** The person signed out, changed the account or switched the checks off in the middle of it. */
    LET_GO,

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
 * thread; [put] and [over] are for the recorder's.
 */
internal class CheckedCall(
    first: Recorded,
    private val parts: CallParts,
    recordedMs: () -> Long,
    /** Each side has its own track. */
    separate: Boolean,
    private val news: CallNews,
    /** Under the lock: this recording gets no way to the relay any more, however far it is. */
    private var noRelay: Boolean = false
) : CallEar {
    private enum class Stage { RECORDS, FINISHES, OVER }

    /** One record's way to the relay, with a tap of its own: two connections never fetch from the same one. */
    private class Link(val call: String, val tap: SoundTap?, val way: Way?)

    private class Hearing(val ear: Ear, val words: Words)

    private val lock = Any()

    // All of these change under the lock only. The recorder reads the last two without it.
    private var stage = Stage.RECORDS
    private var recorded = first
    private var muted = false
    private var loudspeaker = false
    private var names: String? = null

    /** The newest word about each hole: a record that begins again needs them too. */
    private val holes = LinkedHashMap<String, String>()

    @Volatile
    private var captions = first.captions != "off"
    private val missing = sortedSetOf<NoChecks>()

    @Volatile
    private var hearing: Hearing? = null

    @Volatile
    private var link: Link? = null

    /** The last link while its rest still goes: a recording that is deleted right after its end takes that back too. */
    private var leaving: Link? = null

    /** Since which frame of the helper a side (0 me, 1 them) gives no sound, until somebody was told. */
    private val awaySince = AtomicLongArray(longArrayOf(NOT_AWAY, NOT_AWAY))

    /** Whose file the record named last; null: nobody's. */
    @Volatile
    var picked: String? = null
        private set

    /** What was asked about how the two are spoken to, for which record and which file. Under the lock. */
    private var asked: Pair<String, String?>? = null

    /** The newest answer to it, with its file: a record that begins again needs it too. Under the lock. */
    private var spokenTo: Pair<String?, String>? = null

    /** What the recording had with its last sound. */
    @Volatile
    private var frames = 0L

    @Volatile
    private var complained = false

    private val whyNot = MutableStateFlow<NoChecks?>(null)

    /** Why there are no checks now. Null while there are, and while only the relay is away: the record says that itself. */
    val noChecks: StateFlow<NoChecks?> = whyNot.asStateFlow()

    /** The card of what both sides agree in this call. Made when a screen first asks, never on the recorder's thread. */
    val card: CardSender? by lazy(parts::card)

    private val watcher = object : Watcher {
        override fun noWords() = withoutWords()

        override fun lines(contract: String, snapshot: List<String>) = parts.lines(contract, snapshot)

        override fun over() {
            letGo(restGoes = true)
            news.over()
        }
    }

    private val record: KeptCall

    init {
        // Its thread runs at once and asks for its way: everything above is there by then, and the lock holds it until this
        // is. So it is written under the lock: with `record = synchronized(lock) { … }` the thread could come in between,
        // find none, and a call without checks never said so.
        synchronized(lock) {
            if (!separate) missing += NoChecks.ONE_TRACK
            if (noRelay) missing += NoChecks.LET_GO
            whyNot.value = missing.firstOrNull()
            recorded = changed()
            record = parts.record(recorded, recordedMs, Forth(), watcher)
        }
    }

    init {
        val none = synchronized(lock) {
            if (stage == Stage.RECORDS) hearing = newEar()
            hearing == null
        }
        if (none) withoutWords()
    }

    override fun put(stereo: ShortArray, recordedFrames: Long, pipedFrames: Long) {
        frames = recordedFrames
        looksForSides(pipedFrames)
        link?.let { link ->
            attempt {
                link.tap?.put(stereo, recordedFrames, pipedFrames)
                link.way?.wake()
            }
        }
        hearing?.let { attempt { it.ear.put(stereo, recordedFrames) } }
    }

    /** The recording is over: the last words and results still come. After [forget] this changes nothing. */
    override fun over() = ended(frames * 1_000 / Pcm.CAPTURE_RATE)

    /** The recording stands still, or goes on: the person paused it, or the call is on hold. */
    fun paused(on: Boolean) {
        synchronized(lock) {
            if (stage != Stage.RECORDS || recorded.paused == on) return
            tell(changed(paused = on))
            attempt { hearing?.ear?.pause(on) }
        }
    }

    /** I am muted in the call app: my side goes nowhere until I am not. It holds for the whole recording. */
    fun muted(on: Boolean) {
        // Told under the lock, so that the last word always wins.
        synchronized(lock) {
            muted = on
            link?.tap?.muted = on
            attempt { hearing?.ear?.mute(on) }
        }
    }

    /** The call goes to the phone's loudspeaker, or back to the ear or a headset. */
    fun loudspeaker(on: Boolean) {
        synchronized(lock) {
            if (loudspeaker == on) return
            loudspeaker = on
            attempt { hearing?.ear?.loudspeaker(on) }
        }
    }

    /** The names of this call, the likeliest first: a list as the contract has it. */
    fun names(json: String) {
        val input = """{"in":"names","data":$json}"""
        synchronized(lock) {
            names = json
            attempt { hearing?.ear?.names(input) }
            attempt { link?.way?.names(json) }
        }
        record.app(input)
    }

    /** The capture helper's word about a side that had no sound ("hole 1 48000 open"). */
    fun hole(word: String) {
        val hole = CallSound.Hole.read(word) ?: return
        synchronized(lock) {
            holes[word.substringBeforeLast(' ')] = word
            attempt { link?.way?.hole(word) }
            awaySince[hole.side] = if (hole.to == null) hole.from else NOT_AWAY
            if (hole.to != null) sideGone(mine = hole.side == 0, gone = false)
        }
    }

    /** The recorder's thread, fifty times a second: a side that has given nothing for a while is not heard. */
    private fun looksForSides(pipedFrames: Long) {
        for (side in 0..1) {
            val since = awaySince[side]
            if (since == NOT_AWAY || pipedFrames - since < GONE_FRAMES) continue
            awaySince[side] = NOT_AWAY
            sideGone(mine = side == 0, gone = true)
        }
    }

    /**
     * The person signed out, changed the account, or switched the checks off: this recording gets no other way to the
     * relay, and nothing that waits goes there. Its captions stay.
     */
    fun letGoOfRelay() {
        val gone = synchronized(lock) {
            noRelay = true
            missing(NoChecks.LET_GO, true)
            listOfNotNull(link, leaving).also {
                leaving = null
                link = link?.let { one -> Link(one.call, null, null) }
            }
        }
        gone.forEach(::drop)
    }

    /** One side gives no sound any more, or does again: a dead microphone, a stream that Android took away. */
    fun sideGone(mine: Boolean, gone: Boolean) = synchronized(lock) {
        missing(if (mine) NoChecks.MY_SIDE_GONE else NoChecks.THEIR_SIDE_GONE, gone)
    }

    /** Who the call is with, once that is known. */
    fun isWith(name: String?) = synchronized(lock) { tell(changed(with = name)) }

    /**
     * The captions begin, or the person switched them off. Off: no sound leaves the phone, and nothing is heard. On once
     * more asks again for an ear that got none.
     */
    fun captions(on: Boolean) {
        synchronized(lock) {
            if (stage != Stage.RECORDS) return
            if (captions != on) {
                captions = on
                link?.let(::wantsSound)
                tell(changed(captions = if (on) "on" else "off"))
            }
            attempt { hearing?.ear?.captions(on) }
        }
    }

    /** The call was set to another language: [speaks], null when nobody chose one. */
    fun language(speaks: String?) {
        synchronized(lock) {
            if (stage != Stage.RECORDS || recorded.speaks == speaks) return
            tell(changed(speaks = speaks))
            attempt { hearing?.ear?.language() }
            attempt { link?.way?.language() }
        }
    }

    /** What the person tapped on a screen of the call. */
    fun send(command: CallCommand) {
        val call = synchronized(lock) { link?.call } ?: return
        record.app("""{"in":"command","data":${command.message(call, UUID.randomUUID().toString())}}""")
    }

    /** A name was added to the file of the call: the relay has to read it again. */
    fun knowsMore() {
        val way = synchronized(lock) { link?.way } ?: return
        attempt { way.knowsMore() }
    }

    /** [follower] gets every message from [from] on; without it the call as it is now, with its newest [lines]. */
    fun follow(follower: Follower, from: Long? = null, lines: Int? = null) = record.follow(follower, from, lines)

    fun leave(follower: Follower) = record.leave(follower)

    private fun ended(recMs: Long) {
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
        parts.forget()
    }

    /** For tests. */
    internal fun join(ms: Long) = record.join(ms)

    /** Whether somebody hears this call now: then the captions of before get their words from there. */
    val hears: Boolean get() = hearing != null && captions

    /** Under the lock. It knows how the call stands before the first sound can reach it. */
    private fun newEar(): Hearing? = try {
        val words = Words()
        Hearing(parts.ear(words), words).also {
            it.ear.mute(muted)
            it.ear.loudspeaker(loudspeaker)
            names?.let { names -> it.ear.names("""{"in":"names","data":$names}""") }
            if (recorded.paused) it.ear.pause(true)
            if (captions) it.ear.captions(true)
        }
    } catch (fault: Exception) {
        null.also { complain(fault) }
    }

    /** Under the lock: from here on nothing the ear says counts. The caller lets it go. */
    private fun noHearing(): Hearing? = hearing?.also {
        it.words.left = true
        hearing = null
    }

    /** The record takes no words, or nobody hears any. Then the relay has nothing to hear again: its sound stops. */
    private fun withoutWords() {
        synchronized(lock) {
            if (stage != Stage.RECORDS || NoChecks.NOT_HERE in missing) return
            missing(NoChecks.NOT_HERE, true)
            link?.let(::wantsSound)
        }
        news.withoutWords()
    }

    /** [restGoes]: what waits for the relay still goes there. */
    private fun letGo(restGoes: Boolean) {
        val (links, heard) = synchronized(lock) {
            stage = Stage.OVER
            val links = listOfNotNull(link, leaving)
            leaving = link.takeIf { restGoes }
            link = null
            links to noHearing()
        }
        heard?.let { attempt(it.ear::leave) }
        if (restGoes) links.forEach { link -> link.way?.let { attempt(it::stop) } } else links.forEach(::drop)
    }

    private fun drop(link: Link) {
        link.tap?.forget()
        link.way?.let { attempt(it::leave) }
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
        before?.let(::drop)
        val gone = now.way?.give(at, leaves) ?: false
        Picks.of(leaves)?.let { picks ->
            picked = picks.file
            isWith(now, picks.file)
            asksHowSpokenTo(call, picks.file)
        }
        return gone
    }

    /** The record says whose file it is: the relay opens it only when the newest ticket names the same one. */
    private fun isWith(link: Link, file: String?) {
        attempt { link.way?.isWith(file) }
        attempt { hearing?.ear?.isWith(file) }
    }

    /** Once for each file of each record. The answer comes later, and only while it is still about this file. */
    private fun asksHowSpokenTo(call: String, file: String?) {
        val ask = call to file
        val known = synchronized(lock) {
            if (asked == ask) return
            asked = ask
            spokenTo?.takeIf { it.first == file }?.second
        }
        if (known != null) {
            record.app(known)
            return
        }
        attempt {
            parts.spokenTo(file) { input ->
                val counts = synchronized(lock) { (asked == ask && stage != Stage.OVER).also { if (it) spokenTo = file to input } }
                if (counts) record.app(input)
            }
        }
    }

    private fun newLink(call: String): Link {
        if (noRelay || checksNow() == "off" || NoChecks.NOT_HERE in missing) return Link(call, null, null)
        val tap = SoundTap()
        tap.muted = muted
        val way = try {
            parts.way(call, tap, Back(call))
        } catch (fault: Exception) {
            null.also { complain(fault) }
        }
        names?.let { names -> attempt { way?.names(names) } }
        holes.values.forEach { hole -> attempt { way?.hole(hole) } }
        return Link(call, tap, way).also(::wantsSound)
    }

    private fun wantsSound(link: Link) {
        val wanted = link.way != null && captions && NoChecks.NOT_HERE !in missing
        link.tap?.let { if (wanted) it.want() else it.forget() }
    }

    private fun missing(why: NoChecks, now: Boolean) {
        if (stage != Stage.RECORDS || !(if (now) missing.add(why) else missing.remove(why))) return
        whyNot.value = missing.firstOrNull()
        tell(changed())
    }

    private fun checksNow() = when (missing.firstOrNull()) {
        null -> "on"
        NoChecks.LET_GO, NoChecks.ONE_TRACK -> "off"
        NoChecks.NOT_HERE, NoChecks.MY_SIDE_GONE, NoChecks.THEIR_SIDE_GONE -> "paused"
    }

    private fun changed(
        paused: Boolean = recorded.paused,
        captions: String = recorded.captions,
        speaks: String? = recorded.speaks,
        with: String? = recorded.with
    ) = Recorded(paused, captions, recorded.app, recorded.reads, speaks, with, checksNow())

    private fun tell(now: Recorded) {
        recorded = now
        record.now(now)
    }

    private inner class Words : Heard {
        /** Its ear was let go: what it still says is for nobody. */
        @Volatile
        var left = false

        override fun words(line: Long, input: String) {
            if (!left) record.heard(line, input)
        }

        override fun says(input: String) {
            if (!left) record.app(input)
        }

        override fun captions(now: String) = synchronized(lock) {
            // Switched off they are off, whatever its last words were.
            if (!left && stage == Stage.RECORDS && captions && recorded.captions != now) tell(changed(captions = now))
        }
    }

    private inner class Back(private val call: String) : FromRelay {
        override fun result(result: String) = record.result(call, result)

        override fun relayIs(now: String) = record.relayIs(call, now)

        override fun whole() = record.whole(call)
    }

    /** What the record gives out for the relay. */
    private inner class Forth : ToRelay {
        override fun give(call: String, at: CallTime, leaves: Leaves): Boolean = this@CheckedCall.give(call, at, leaves)

        override fun whole(call: String, parts: List<KeptMessage>) {
            synchronized(lock) { link?.takeIf { stage != Stage.OVER && it.call == call } }?.way?.whole(parts)
        }
    }

    /** A part that fails never takes the call or the recording with it. */
    private inline fun attempt(what: () -> Unit): Boolean = try {
        what()
        true
    } catch (fault: Exception) {
        complain(fault)
        false
    }

    /** Once, because sound comes fifty times a second. Only the kind: the text could hold what was said. */
    private fun complain(fault: Exception) {
        if (complained) return
        complained = true
        Log.w(TAG, "a part of the call failed: ${fault.javaClass.simpleName}")
    }

    private companion object {
        const val TAG = "CheckedCall"

        const val NOT_AWAY = -1L

        /** A short break of a side is no news: the helper opens its microphone again by itself. */
        const val GONE_FRAMES = 3L * Pcm.CAPTURE_RATE
    }
}
