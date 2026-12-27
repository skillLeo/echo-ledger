package com.echoledger.mobile.recording

import com.echoledger.mobile.net.SttEvent

/**
 * Where a caption stream's sound stands in the recording. An engine counts from the first sound it gets, and every stream
 * begins anew: without this the words after a change of engine would stand at the start of the call.
 *
 * [recordedMs]: how much the recording holds now, the piece that goes to the stream among it.
 */
class SoundPlace(private val recordedMs: () -> Long) {
    /** Sound from before the stream, that another stream or nobody had heard, which goes to it first. */
    @Volatile var carriedMs: Long = 0

    /** Sound the stream let go before it started: the engine never got it. */
    @Volatile var letGoMs: () -> Long = { 0 }

    @Volatile private var fromMs: Long? = null

    /** A piece of [ms] goes to the stream now; the first one says where it begins. */
    fun starts(ms: Long) {
        if (fromMs == null) fromMs = (recordedMs() - ms).coerceAtLeast(0)
    }

    /** [event] with the recording's times instead of the stream's. */
    fun place(event: SttEvent): SttEvent {
        if (event !is SttEvent.Final) return event
        val base = ((fromMs ?: recordedMs()) - carriedMs + letGoMs()).coerceAtLeast(0)
        return event.copy(startMs = event.startMs?.plus(base), endMs = event.endMs?.plus(base))
    }
}
