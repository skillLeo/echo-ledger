package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.agreed.CardSender
import com.echoledger.mobile.madad.keeper.CallTime
import com.echoledger.mobile.madad.keeper.KeptCall
import com.echoledger.mobile.madad.keeper.KeptMessage
import com.echoledger.mobile.madad.keeper.Leaves
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.madad.keeper.ToRelay
import com.echoledger.mobile.madad.keeper.Watcher
import com.echoledger.mobile.madad.sound.SoundTap

/**
 * The first ear of a call: what both sides say, word by word. It is one for the whole call, from [CallParts.ear] to
 * [leave], and never waits. The captions of before hear the same words, so it goes on for them when the record takes none.
 */
internal interface Ear {
    /**
     * The captions are on, or off: then nothing is heard and no sound goes out. It begins with them off. On while they are
     * on asks for streams again when there were none.
     */
    fun captions(on: Boolean)

    /** The call speaks another language from now on: new streams hear in it. */
    fun language()

    /**
     * The recorder's thread: [stereo] (48 kHz, me and them in turn) was just written to the recording, which now has
     * [recordedFrames]. It copies and goes on.
     */
    fun put(stereo: ShortArray, recordedFrames: Long)

    /** The recording stands still, or goes on. */
    fun pause(on: Boolean)

    /** I am muted in the call app: nobody there hears me, so nothing I say belongs to the call. */
    fun mute(on: Boolean)

    /** The call is on the phone's loudspeaker: my microphone hears the other side too. */
    fun loudspeaker(on: Boolean)

    /** The names of the call, as the record gets them. */
    fun names(input: String)

    /** Whose file our user picked for the call; null: nobody's. */
    fun isWith(file: String?)

    /** The recording is over. What was said before that still comes. */
    fun finish()

    /** At once: no more sound goes out, and no more words come. */
    fun leave()
}

/** What the first ear says. From any thread. */
internal interface Heard {
    /**
     * Words, a finished line or a line taken back: [input] as the rules take it (services/madad-record/README.md).
     * [line] is its number of the line: one count for both sides and the whole call.
     */
    fun words(line: Long, input: String)

    /** Everything that belongs to no line: its connection broke. */
    fun says(input: String)

    /** `on`, `reconnecting`, or `off` when there are none to have. */
    fun captions(now: String)
}

/** The way of one record to the relay: its tickets, its connection, its texts and the sound of its tap. */
internal interface Way {
    /** The next thing for the relay. The call's thread: it must not wait. False: the relay can't be reached now. */
    fun give(at: CallTime, leaves: Leaves): Boolean

    /** The whole call as it is now, which [FromRelay.whole] asked for. The call's thread: it must not wait. */
    fun whole(parts: List<KeptMessage>)

    /** New sound waits in the tap. The recorder's thread: it must not wait. */
    fun wake()

    /** The capture helper's word about a side without sound ("hole 1 48000 open"). */
    fun hole(word: String)

    /** The names of the call, the likeliest first: a list as the contract has it. */
    fun names(json: String)

    /** The server knows more of the file the call is with than the newest ticket says: the next one says it. It must not wait. */
    fun knowsMore() = Unit

    /** Whose file our user picked for the call, right behind the state that says so; null: nobody's. It must not wait. */
    fun isWith(file: String?)

    /** The call speaks another language from now on: the server opens each one alone, and has to hear of it. It must not wait. */
    fun language()

    /** The record has said its last. What waits here still goes, then the relay is told that the call is over. */
    fun stop()

    /** Nobody may have it any more: nothing that waits here goes. Also after [stop], while the rest is still going. */
    fun leave()
}

/** What a way brings back. From any thread. */
internal interface FromRelay {
    /** A result, as the rules take it. */
    fun result(result: String)

    /** The relay is `on`, `away`, or back without this call (`new`), or the call's `language` is not open. */
    fun relayIs(now: String)

    /** Somebody follows the call on a web page and has nothing of it yet. */
    fun whole()
}

/** The parts of a call, each made by its own hands. A test gives its own. */
internal interface CallParts {
    /** The record with its rules, on a thread of its own. */
    fun record(first: Recorded, recordedMs: () -> Long, relay: ToRelay, watcher: Watcher): KeptCall

    /** The ear of the call. It hears nothing before [Ear.captions]. */
    fun ear(heard: Heard): Ear

    /** The way of the record [call]. It fetches the sound from [tap]. Null: there is no relay for this phone. */
    fun way(call: String, tap: SoundTap, back: FromRelay): Way?

    /** The call is over: the last record of every line, as [Watcher.lines] has them. The call's thread. */
    fun lines(contract: String, snapshot: List<String>) = Unit

    /** The recording is deleted: nothing of [lines] stays. */
    fun forget() = Unit

    /**
     * How the two people are spoken to in Arabic and Urdu, as our user has said it: asked of the server beside the call, which
     * never waits for it. [take] gets it as the rules take it, or never. [file]: who the call is with; null: our user alone.
     */
    fun spokenTo(file: String?, take: (String) -> Unit) = Unit

    /** What sends the card of an agreement. Null: nobody can from here. */
    fun card(): CardSender? = null
}
