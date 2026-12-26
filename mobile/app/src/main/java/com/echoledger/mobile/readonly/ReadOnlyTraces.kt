package com.echoledger.mobile.readonly

import android.content.Context
import android.os.SystemClock
import com.echoledger.mobile.calls.CallSightings
import com.echoledger.mobile.recording.CallJournal
import com.echoledger.mobile.recording.CaptureLog

/**
 * What this phone writes down about every call, silent about one that is read only: the capture log and the helper's last
 * complaint, the journal of the calls, the calls seen in notifications, the search for missed recordings and for the Phone
 * app's own. Each of them asks here. They hold no words of a call, but they say which app it was in, when and for how long,
 * and the search would report it to the server as a recording that is missing.
 */
object ReadOnlyTraces {
    /** No call lasts longer: what an app that Android ended left on the phone says nothing after this ([appStarts]). */
    const val MOST_MS = 12 * 60 * 60_000L

    /** The capture log hears of a call a moment before its journal does. */
    private const val LOG_BEFORE_MS = 2_000L

    /**
     * From the choice until that call is over ([ReadOnly.quiet]). It never lapses by itself: only [over] writes down until
     * when nobody looks for a recording, and without that this call would be one that is missing.
     */
    @Volatile var quiet = false
        private set

    /**
     * At the start of the app, before anything else is written. A call that the last run read may still go on; one from
     * before the phone's own start does not, nor one of half a day ago: nobody was there to see its end.
     */
    fun appStarts(context: Context, nowMs: Long = System.currentTimeMillis(), upMs: Long = SystemClock.elapsedRealtime()) {
        val note = ReadOnlyNote.of(context)
        quiet = false
        if (!note.wasQuiet()) return
        if (note.isRecent(nowMs, upMs)) quiet = true else over(context, nowMs)
    }

    /** "Read only" was chosen: what stands there already of the call that goes on now goes too. */
    fun begin(context: Context, nowMs: Long = System.currentTimeMillis()): Boolean {
        if (!ReadOnlyNote.of(context).keepQuiet(true)) return false
        quiet = true
        CallJournal.update(context, nowMs) { book ->
            val open = book.calls.filter { it.endedAtMs == null }
            open.minOfOrNull { it.atMs }?.let { CaptureLog.forgetSince(context, it - LOG_BEFORE_MS) }
            book.copy(calls = book.calls - open.toSet())
        }
        CallSightings.update(context) { seen -> seen.filter { it.endMs != null } }
        return true
    }

    /** That call is over. From here on everything is written as always, and nobody looks for a recording from before. */
    fun over(context: Context, nowMs: Long = System.currentTimeMillis()): Boolean {
        CallJournal.update(context, nowMs) { it.copy(quietUntil = nowMs) }
        if (!ReadOnlyNote.of(context).keepQuiet(false)) return false
        quiet = false
        return true
    }
}
