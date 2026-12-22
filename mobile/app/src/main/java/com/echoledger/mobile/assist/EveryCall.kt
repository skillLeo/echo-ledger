package com.echoledger.mobile.assist

import android.content.Context
import java.time.Instant
import java.time.ZoneOffset

/**
 * "Help on every call automatically" (as the desktop's): a call recorded by itself starts Call Assistant on that
 * recording, with no prep, while Live Assist is on for the person. It waits out the 5 s "Recording this call" banner, and
 * a call stopped meanwhile gets nothing, nor one chosen to be deleted. A month whose minutes the server said are used
 * (`402 budget_exhausted`) starts nothing more, no captions and no session, and says so once; the call records all the
 * same.
 */
object EveryCall {
    /** How long a start waits for the recording's server session (its captions' start) before it gives up. */
    const val SESSION_WAIT_MS = 60_000L

    /** Whether a call that has just started gets Call Assistant by itself: recorded by itself, the setting on, Live Assist on. */
    fun assists(auto: Boolean, setting: Boolean, liveAssist: Boolean): Boolean = auto && setting && liveAssist

    /**
     * Whether it is time to start (pure): the call has connected, and the start banner, when it asks at the start, was
     * tried and its [bannerMs] are over ([bannerAtMs]: when it was tried, on the same clock as [nowMs]).
     */
    fun due(answered: Boolean, bannerAsks: Boolean, bannerAtMs: Long?, nowMs: Long, bannerMs: Long): Boolean = when {
        !answered -> false
        !bannerAsks -> true
        bannerAtMs == null -> false
        else -> nowMs - bannerAtMs >= bannerMs
    }

    /** The call still gets it after its banner: the same recording, still running, not chosen to be deleted. */
    fun wanted(sameCall: Boolean, running: Boolean, discarded: Boolean): Boolean = sameCall && running && !discarded

    /** The month a refusal is kept for (UTC, "YYYY-MM", as the server's month). */
    fun month(nowMs: Long): String = Instant.ofEpochMilli(nowMs).atOffset(ZoneOffset.UTC).let { "%04d-%02d".format(it.year, it.monthValue) }

    /**
     * The month whose minutes are used (`402 budget_exhausted`), kept on this phone: automatic starts wait for the next
     * month and the notice is said once. A session that starts clears it (the plan changed, time was added).
     */
    class Budget(private val spent: () -> String?, private val keep: (String?) -> Unit) {
        fun mayStart(month: String): Boolean = spent() != month

        /** A refused automatic start: whether its notice is said (not when this month's minutes were already known used). */
        fun refused(code: String?, month: String): Boolean {
            if (code != "budget_exhausted") return true
            val first = mayStart(month)
            keep(month)
            return first
        }

        fun minutesLeft() = keep(null)

        companion object {
            private const val PREFS = "assist_every_call"
            private const val SPENT = "spent_month"

            fun of(context: Context): Budget {
                val prefs = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
                return Budget({ prefs.getString(SPENT, null) }, { prefs.edit().putString(SPENT, it).apply() })
            }
        }
    }
}
