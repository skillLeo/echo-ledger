package com.echoledger.mobile.core

import com.echoledger.mobile.data.AppSettings

/**
 * The recording notice: in some places everyone on a call must agree to be recorded. Asked once before calls are
 * recorded (Remind me to tell them, the default, or I'll handle it myself), then, with Remind me, "Tell them you're
 * recording" as each call recording starts, on the start banner. Settings › Privacy & data › Recording notice changes it.
 */
object RecordingNotice {
    /** A reminder as each call recording starts (the default). */
    const val REMIND = "remind"

    /** No reminder: the person handles it. */
    const val OFF = "off"

    /** The setting as it stands: anything unknown reads as the default. */
    fun of(s: AppSettings): String = if (s.recordingNotice == OFF) OFF else REMIND

    fun reminds(s: AppSettings): Boolean = of(s) == REMIND

    /** The one-time question shows: this phone can record calls and the person hasn't answered it yet. */
    fun asks(s: AppSettings, canRecordCalls: Boolean): Boolean = canRecordCalls && !s.recordingNoticeAsked

    /** The person's answer to the question ([remind]: Remind me to tell them). */
    fun answer(s: AppSettings, remind: Boolean): AppSettings =
        s.copy(recordingNotice = if (remind) REMIND else OFF, recordingNoticeAsked = true)

    /**
     * The reminder banner is due for this recording: an automatic call recording that has connected, with Remind me, not
     * reminded yet, and no start banner showing instead (that one carries the reminder itself).
     */
    fun due(s: AppSettings, fromCall: Boolean, connected: Boolean, reminded: Boolean, startBannerDue: Boolean): Boolean =
        fromCall && connected && !reminded && !startBannerDue && reminds(s)
}
