package com.echoledger.mobile.ui.v2.library

import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.data.ImproveJobDto
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.ui.MainViewModel
import kotlinx.coroutines.delay

/**
 * One recording's Improve (RTX-01), the same on the recording page and the classic one: the job as the server last said,
 * whether the page saw it wait or run (so its end is said there), Start, Try again and Cancel. [language] is the
 * recording's own language, read when Try again has no job to repeat.
 */
@Stable
class ImproveTracker(private val vm: MainViewModel, val sessionId: String, private val language: () -> String?) {
    /** The recording's newest Improve; null when there is none. */
    var job by mutableStateOf<ImproveJobDto?>(null)

    /** The page saw it wait or run, so "Better transcript ready" or the failure is said there whenever it ended. */
    var watched by mutableStateOf(false)

    /** The plan minutes an Improve would use, as the server counts them; null = nothing is billed (the sheet says nothing). */
    var estimateMinutes by mutableStateOf<Int?>(null)

    /** Whether the engine it would run on takes a speakers hint (the sheet hides Speakers when not). */
    var speakersSupported by mutableStateOf(true)

    /** Why the last Cancel did not stop it (an error code, or [OFFLINE]); null when it did or none was asked. */
    var cancelProblem by mutableStateOf<String?>(null)

    /** A Cancel on this page stopped it: TalkBack hears so, as the line goes back to the quick offer or away. */
    var stopped by mutableStateOf(false)

    /** The page started, tried again or stopped an Improve itself, so TalkBack hears it from its first word. */
    var acted by mutableStateOf(false)
        private set

    /** The page's own changes of [job] (Start, Try again, Cancel), so an answer asked for before one does not undo it. */
    private var changes = 0

    /** The starts asked for here, so each refusal is a job of its own (TalkBack hears a second one too). */
    private var starts = 0

    /**
     * Starts an Improve (or takes the one already running). A refusal or a request that does not arrive reads as a failed
     * job with the reason's code ([OFFLINE] when the server could not be asked).
     */
    suspend fun start(language: String?, speakers: Int?) {
        cancelProblem = null
        stopped = false
        acted = true
        changes++
        starts++
        job = vm.improve(sessionId, language, speakers).getOrElse { problem ->
            ImproveJobDto(
                id = "$REFUSED$starts",
                sessionId = sessionId,
                status = "failed",
                language = language,
                speakers = speakers,
                errorCode = codeOf(problem)
            )
        }
        watched = true
    }

    /**
     * Try again after a failure: the same language (Auto stays Auto) and speakers as the job that failed, or as the
     * request that was refused; the recording's own language when there is neither.
     */
    suspend fun again() {
        val last = job?.takeIf { it.status == "failed" || it.status == "cancelled" }
        start(if (last != null) last.language else language(), last?.speakers)
    }

    /**
     * Asks the server for the newest job and its estimate; an answer that does not arrive keeps what the page has. One
     * asked for before the page started or stopped a job (the one sent as the page opens) keeps the page's job unless
     * it names a newer one.
     */
    suspend fun refresh() {
        val asked = changes
        val answer = vm.improveStatus(sessionId) ?: return
        answer.job?.takeIf { asked == changes || newer(it, job) }?.let { taken ->
            // Another Improve (started elsewhere) is not the one this page stopped.
            if (taken.id != job?.id) stopped = false
            job = taken
        }
        if (job?.active != true) cancelProblem = null
        estimateMinutes = answer.estimateMinutes
        speakersSupported = answer.speakersSupported
    }

    /** Stops the running Improve; the transcript stays as it was. When it cannot, [cancelProblem] says why. */
    suspend fun cancel() {
        vm.cancelImprove(sessionId).fold(
            onSuccess = { answer ->
                changes++
                acted = true
                answer?.let { job = it }
                // A run that finished before the stop is not stopped: it says it is ready instead.
                stopped = job?.status == "cancelled"
                cancelProblem = null
            },
            onFailure = { cancelProblem = codeOf(it) }
        )
    }

    /** The line to show over the transcript [shownId], which is or is not a quick one. */
    fun line(quick: Boolean, shownId: String?): ImproveLines.Line? = ImproveLines.of(job, quick, watched, shownId = shownId)

    companion object {
        /** How often a page asks how far an Improve is while it runs. */
        const val POLL_MS = 3_000L

        /** The reason of a request that did not reach the server. */
        const val OFFLINE = "offline"

        /** The reason of a server answer with no error code, or a failure that is not the connection's. */
        const val UNKNOWN = "unknown"

        /** The id's start of a refusal the page made up (the server never saw it): "start-1", "start-2"… */
        const val REFUSED = "start-"

        /**
         * [job] started after [than]: both are the server's jobs (their ids are ULIDs, which sort by time), not a refusal
         * the page made up.
         */
        fun newer(job: ImproveJobDto, than: ImproveJobDto?): Boolean =
            than == null || (fromServer(job) && fromServer(than) && job.id.compareTo(than.id, ignoreCase = true) > 0)

        private fun fromServer(job: ImproveJobDto) = job.id.isNotEmpty() && !job.id.startsWith(REFUSED)

        /** The server's error code of a refusal; [OFFLINE] when the server was not reached; else [UNKNOWN]. */
        fun codeOf(problem: Throwable): String = when {
            problem is ApiException -> problem.code ?: UNKNOWN
            Problems.isOffline(problem) -> OFFLINE
            else -> UNKNOWN
        }
    }
}

/**
 * The newest job when the page opens, then how far it is every [ImproveTracker.POLL_MS] while it runs; once one the page
 * watched is done, [onDone] reads the better transcript.
 */
@Composable
fun FollowImprove(tracker: ImproveTracker, onDone: suspend () -> Unit) {
    val sessionId = tracker.sessionId
    LaunchedEffect(sessionId) { tracker.refresh() }
    val running = tracker.job?.active == true
    LaunchedEffect(sessionId, running) {
        if (!running) return@LaunchedEffect
        tracker.watched = true
        while (true) {
            delay(ImproveTracker.POLL_MS)
            tracker.refresh()
        }
    }
    LaunchedEffect(sessionId, tracker.job?.status) {
        if (tracker.job?.status == "done" && tracker.watched) onDone()
    }
}
