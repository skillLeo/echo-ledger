package com.echoledger.mobile.assist

/**
 * "Check my setup" on the phone (V23-27, as the desktop's `setup_check`): up to [SetupTally.LONGEST_SECONDS] seconds of
 * the microphone's levels say whether the person is heard, and the phone says whether its calls record the other side
 * on a track of their own. Outside a call the phone can't hear the other side (its capture helper records calls only),
 * so that half is the capture's readiness. Local levels only: nothing is recorded, kept or sent, and no minutes are used.
 */
enum class SetupSide {
    /** Voiced long enough. */
    Heard,

    /** Sound came, but too little to count (the person said nothing, or the microphone is far). */
    Quiet,

    /** Nothing but exact silence: not allowed, muted, or another app holds the microphone. */
    Nothing
}

/** Whether this phone's calls give the other side a track of their own, so the card hears them apart from the person. */
enum class CallCapture {
    /** The capture helper runs (Android 14 and later): calls record the other side on their own track. */
    Ready,

    /** This build has call capture, but its helper isn't running: Setup turns it on. */
    NeedsSetup,

    /** Calls are recorded on one track here (a build without call capture, or Android before 14): Help me now works. */
    OneTrack;

    companion object {
        /** Android 14: the first the capture helper records calls on. */
        const val FIRST_SDK = 34

        fun of(inBuild: Boolean, sdk: Int, helperConnected: Boolean): CallCapture = when {
            !inBuild || sdk < FIRST_SDK -> OneTrack
            helperConnected -> Ready
            else -> NeedsSetup
        }
    }
}

/** What the check found: the person's side, the call capture, and whether it was stopped before the end. */
data class SetupResult(val me: SetupSide, val them: CallCapture, val stopped: Boolean = false) {
    /** Nothing to fix before a call. */
    val ready: Boolean get() = me == SetupSide.Heard && them == CallCapture.Ready
}

/**
 * What the microphone said, look by look (pure): each look is one read of the microphone, [LOOK_MS] of audio, with its
 * level; the audio voiced in all (at the speech rule's level, [SpeechConfig.voiceRms]) and whether anything but exact
 * silence came. Counted in audio, not on a clock, so a slow phone counts what it heard.
 */
class SetupTally(private val voiceRms: Float = SpeechConfig().voiceRms) {
    private var signal = false

    /** How long the person was voiced in all. */
    var meMs = 0L
        private set

    /** One look: the microphone's level (RMS 0-1) over [ms] of audio. */
    fun look(mic: Float, ms: Long = LOOK_MS) {
        if (mic > 0f) signal = true
        if (mic >= voiceRms) meMs += ms
    }

    /** The person was voiced well enough to end now. */
    val enough: Boolean get() = meMs >= ME_ENOUGH_MS

    val me: SetupSide get() = when {
        meMs >= ME_HEARD_MS -> SetupSide.Heard
        signal -> SetupSide.Quiet
        else -> SetupSide.Nothing
    }

    fun result(them: CallCapture, stopped: Boolean = false) = SetupResult(me, them, stopped)

    companion object {
        /** The check's longest run. */
        const val LONGEST_SECONDS = 20

        /** The person counts as heard once voiced this long in all (a few words). */
        const val ME_HEARD_MS = 600L

        /** The check ends early once the person was voiced this long. */
        const val ME_ENOUGH_MS = 1_200L

        /** The audio in one look: the microphone test reads 100 ms at a time ([com.echoledger.mobile.recording.CaptureHealth.record]). */
        const val LOOK_MS = 100L
    }
}
