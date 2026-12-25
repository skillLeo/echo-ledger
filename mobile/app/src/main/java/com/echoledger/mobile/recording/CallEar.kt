package com.echoledger.mobile.recording

import android.util.Log

/** Takes the sound of one call beside its recording, for the call's checks. The recording never waits for it. */
internal interface CallEar {
    /**
     * On the recorder's thread, after the recording has it: [stereo] (48 kHz, me and them in turn) is to be copied at once
     * and never changed. The recording now has [recordedFrames]; [pipedFrames] came from the capture helper so far.
     */
    fun put(stereo: ShortArray, recordedFrames: Long, pipedFrames: Long)

    /** The capture has ended, in whatever way. Nothing more comes. */
    fun over()
}

/** The [CallEar] of one capture: asked for with the first sound that is kept. A fault in it ends it, not the recording. */
internal class CaptureEar(private val ask: () -> CallEar?) {
    private var asked = false

    @Volatile private var ear: CallEar? = null

    /** The recorder's thread. */
    fun put(stereo: ShortArray, recordedFrames: Long, pipedFrames: Long) = guarded {
        if (!asked) {
            asked = true
            ear = ask()
        }
        ear?.put(stereo, recordedFrames, pipedFrames)
    }

    /** When the recorder's thread has gone. */
    fun over() = guarded {
        val it = ear
        ear = null
        it?.over()
    }

    private inline fun guarded(work: () -> Unit) {
        try {
            work()
        } catch (e: Throwable) {
            val broken = ear
            ear = null
            // Only the kind of it: its words could hold anything.
            runCatching { Log.e("CallEar", "the checks lost this call's sound: ${e.javaClass.simpleName}") }
            runCatching { broken?.over() }
        }
    }
}
