package com.echoledger.mobile.assist

import android.content.Context
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.ui.v2.shell.UiFlags
import java.time.Instant
import java.time.ZoneOffset
import kotlinx.coroutines.CoroutineScope

/**
 * "Help on every call automatically" (as the desktop's): a call recorded by itself starts Call Assistant on that
 * recording, with no prep, while Live Assist is on for the person. It waits out the 5 s "Recording this call" banner, and
 * a call stopped meanwhile gets nothing, nor one chosen to be deleted. A month whose minutes the server said are used
 * (`402 budget_exhausted`), or whose plan has no Call Assistant on calls (`403 feature_not_in_plan`), starts nothing
 * more, no captions and no session, and says so once; so does a phone where the card can't show over the call or live
 * captions are off. The call records all the same.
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

    /** Why a call that would get it gets nothing on this phone (said once): the card can't show, or captions are off. */
    enum class Blocked { Overlay, CaptionsOff }

    /**
     * What stops it before anything starts (pure): the card shows over the call only with Display over other apps, and
     * the session hears the call through its live captions, which Settings may have turned off. Null: nothing does.
     */
    fun blocked(overlays: Boolean, captionsOn: Boolean): Blocked? = when {
        !overlays -> Blocked.Overlay
        !captionsOn -> Blocked.CaptionsOff
        else -> null
    }

    /**
     * One call's start, its steps given (the recording service's, or a test's). The captions start for it first; once
     * the recording's server session is known, Call Assistant starts on it. The captions it started stop again, their
     * usage reported, unless the person opened them meanwhile ([Steps.dropCaptions] knows): at once when nothing
     * starts (refused, busy elsewhere, no session in time, the call gone, the card no longer allowed), else when the
     * session on them ends before the call does; a session the person started themselves meanwhile keeps them until
     * it ends.
     */
    suspend fun help(steps: Steps) {
        steps.captions()
        val recording = steps.recordingSession()
        when {
            recording == null || !steps.wanted() -> steps.dropCaptions()

            steps.sessionRuns() -> {
                steps.sessionEnds()
                steps.dropCaptions()
            }

            !steps.cardShows() -> {
                steps.dropCaptions()
                steps.blocked(Blocked.Overlay)
            }

            else -> when (val result = steps.start()) {
                is AssistHub.Start.Started -> {
                    steps.started(result)
                    steps.sessionEnds()
                    steps.dropCaptions()
                }

                else -> {
                    steps.dropCaptions()
                    steps.notStarted(result)
                }
            }
        }
    }

    /**
     * The automatic start itself: no prep of its own (one armed for this call is used, its arm read from the server
     * again after a restart), the style and thinking level last chosen on the card ([keep] keeps a new pick), and with
     * card v2 the same session the person's own start makes: its key words marked, and the upgrade line shown by the
     * card itself, so on Free its Go deeper stays and brings the plan's line.
     */
    suspend fun start(api: ApiClient, settings: AppSettings, scope: CoroutineScope, keep: (AssistChoice) -> Unit): AssistHub.Start {
        AssistHub.rearmFromServer(api)
        return AssistHub.start(
            api,
            settings.relayPins,
            scope,
            remembered = AssistChoice.of(settings.assistHintLevel, settings.assistThinking),
            cardV2 = UiFlags.cardV2(settings.uiFlags),
            onChosen = keep
        )
    }

    /** What [help] does on this phone, step by step. */
    class Steps(
        /** Starts the recording's captions for it, when they aren't on yet. */
        val captions: suspend () -> Unit,
        /** Waits for the recording's server session (at most [SESSION_WAIT_MS]); null when it didn't come. */
        val recordingSession: suspend () -> String?,
        /** The call still gets it ([wanted]). */
        val wanted: () -> Boolean,
        /** A session runs already (the person started one meanwhile). */
        val sessionRuns: () -> Boolean,
        /** The card may still show over other apps. */
        val cardShows: () -> Boolean,
        val start: suspend () -> AssistHub.Start,
        /** Waits until no session runs any more. */
        val sessionEnds: suspend () -> Unit,
        /** Stops the captions it started, unless the person opened them. */
        val dropCaptions: () -> Unit,
        val started: (AssistHub.Start.Started) -> Unit,
        val notStarted: (AssistHub.Start) -> Unit,
        val blocked: (Blocked) -> Unit
    )

    /**
     * The month the server refused automatic starts for (`402 budget_exhausted`, or `403 feature_not_in_plan`: no Call
     * Assistant on calls in the plan), kept on this phone: they wait for the next month and the notice is said once. A
     * session that starts, or a plan that says minutes are left, clears it. [Blocked] reasons are said once too, until a
     * session starts.
     */
    class Budget(private val read: (String) -> String?, private val write: (String, String?) -> Unit) {
        fun mayStart(month: String): Boolean = read(SPENT) != month

        /** A refused automatic start: whether its notice is said (not when this month's refusal was already known). */
        fun refused(code: String?, month: String): Boolean {
            if (code !in KEPT) return true
            val first = mayStart(month)
            write(SPENT, month)
            return first
        }

        /** The plan says minutes are left (time was added, or the plan changed). */
        fun minutesLeft() = write(SPENT, null)

        /** Whether [why] is said now: the first time since a session last started. */
        fun tellOnce(why: Blocked): Boolean {
            if (read(TOLD + why.name) != null) return false
            write(TOLD + why.name, "1")
            return true
        }

        /** A session started on this phone: minutes are left, and whatever blocked it is said again next time. */
        fun started() {
            write(SPENT, null)
            Blocked.entries.forEach { write(TOLD + it.name, null) }
        }

        /** Somebody else is here: what was refused was refused to the last person, and the next one hears of theirs. */
        fun forget() = started()

        companion object {
            private const val PREFS = "assist_every_call"
            private const val SPENT = "spent_month"
            private const val TOLD = "told_"

            /** The refusals kept for the month: the minutes used, and a plan without Call Assistant on calls. */
            private val KEPT = setOf("budget_exhausted", "feature_not_in_plan")

            fun of(context: Context): Budget {
                val prefs = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
                return Budget({ prefs.getString(it, null) }, { key, value -> prefs.edit().putString(key, value).apply() })
            }
        }
    }
}
