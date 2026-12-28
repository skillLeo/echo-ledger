package com.echoledger.mobile.madad.relay

/** What may happen to a call's sound now. */
enum class Sound {
    Goes,

    /** Not yet: the relay has not heard on this connection that the call is being recorded. */
    Waits,

    /** Nobody may have it: what waits is thrown away, and what comes too. */
    Unwanted
}

/** The text that goes next. */
enum class Next {
    Nothing,
    Text,

    /** It says that the recording stands still or is over: the sound from before that goes first. */
    AfterSound,

    /**
     * Another part of the whole call, for a web page; the first one is a [Text]. It is long, and nothing in the call waits for it: every sound and every
     * other text goes first, and one part at a time is on its way, or a slow line would be full of them.
     */
    Part
}

/**
 * The text beside the sound, both ways: which message goes first, what is too late, and whose result it is. The rules
 * stand in Rust, the same for the computer and the phone; no copy of them is written in Kotlin.
 *
 * Everything here is called on the connection's own thread and must not wait. Whoever changes one of the first three
 * answers from another thread calls [CallRelay.wake] after it.
 */
interface Talk {
    fun sound(): Sound

    fun next(): Next

    /** Takes the text that [next] spoke of. */
    fun take(): String?

    /** The relay's `ready`: a connection is open. What has to go first is there when this returns. */
    fun ready(message: String)

    /** Everything else that the relay says. */
    fun heard(message: String)

    /** A newer ticket is there, and the relay is still connected with the old one. */
    fun ticket(token: String)

    /** The connection is over. What still waits here was for that one. */
    fun lost()

    /** The server gives this call no ticket, because its language is not open: our user is told why nothing is checked. */
    fun notOpen()
}

/**
 * The sound of both sides that waits for the relay, cut into its messages. The recording puts sound in on its own
 * thread and calls [CallRelay.wake] after it; the four below are called on the connection's thread. Neither may wait for
 * the other for longer than it takes to copy 20 ms.
 *
 * It keeps the last 5 seconds of each side, and the oldest go.
 */
interface SoundOut {
    /**
     * The next message, the oldest sound of the two sides first; null when there is none yet. A message is 100 ms of one
     * side. A shorter one goes when a gap follows it, when its side has been quiet for 200 ms, or with [flush]: nothing
     * more comes, or what comes next must not overtake it.
     */
    fun take(flush: Boolean): ByteArray?

    /** How much waits, in milliseconds: of the side that has more. */
    fun waitingMs(): Long

    /** How much had to be thrown away since the call began because it waited for too long, in milliseconds. */
    fun thrownMs(): Long

    /** Nobody may have what waits here: it is overwritten. The next sound starts a new message at its own place. */
    fun forget()
}
