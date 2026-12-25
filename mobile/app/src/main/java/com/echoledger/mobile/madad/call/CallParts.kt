package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.keeper.CallTime
import com.echoledger.mobile.madad.keeper.KeptCall
import com.echoledger.mobile.madad.keeper.Leaves
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.madad.keeper.ToRelay
import com.echoledger.mobile.madad.keeper.Watcher
import com.echoledger.mobile.madad.sound.SoundTap

/** The first ear of a call: what both sides say, word by word. It lives from [CallParts.ear] to [leave]. */
internal interface Ear {
    /**
     * The recorder's thread: [stereo] (48 kHz, me and them in turn) was just written to the recording, which now has
     * [recordedFrames]. It copies and goes on; it never waits.
     */
    fun put(stereo: ShortArray, recordedFrames: Long)

    /** The recording stands still, or goes on. */
    fun pause(on: Boolean)

    /** I am muted in the call app: nobody there hears me, so nothing I say belongs to the call. */
    fun mute(on: Boolean)

    /** The recording is over. What was said before that still comes. */
    fun finish()

    /** At once: no more sound goes out, and no more words come. */
    fun leave()
}

/** What the first ear says. From any thread. */
internal interface Heard {
    /**
     * Words, a finished line or a line taken back: [input] as the rules take it (services/madad-record/README.md).
     * [line] is its number of the line: one count for both sides, and a new line always has a higher one.
     */
    fun words(line: Long, input: String)

    /** Everything that belongs to no line: its connection broke. */
    fun says(input: String)

    /** `on` or `reconnecting`. */
    fun captions(now: String)
}

/** The way of one record to the relay: its tickets, its connection, its texts and the sound of its tap. */
internal interface Way {
    /** The next thing for the relay. The call's thread: it must not wait. False: the relay can't be reached now. */
    fun give(at: CallTime, leaves: Leaves): Boolean

    /** New sound waits in the tap. The recorder's thread: it must not wait. */
    fun wake()

    /** The record has said its last. What waits here still goes, then the relay is told that the call is over. */
    fun stop()

    /** Nobody may have it any more: nothing that waits here goes. */
    fun leave()
}

/** What a way brings back. From any thread. */
internal interface FromRelay {
    /** A result, as the rules take it. */
    fun result(result: String)

    /** The relay is `on`, `away`, or back without this call (`new`). */
    fun relayIs(now: String)
}

/** The parts of a call, each made by its own hands. A test gives its own. */
internal interface CallParts {
    /** The record with its rules, on a thread of its own. */
    fun record(first: Recorded, recordedMs: () -> Long, relay: ToRelay, watcher: Watcher): KeptCall

    /** Begins to hear. Its lines count from [firstLine] on. Null: nobody can. */
    fun ear(firstLine: Long, heard: Heard): Ear?

    /** The way of the record [call]. It fetches the sound from [tap]. Null: there is no relay for this phone. */
    fun way(call: String, tap: SoundTap, back: FromRelay): Way?
}
