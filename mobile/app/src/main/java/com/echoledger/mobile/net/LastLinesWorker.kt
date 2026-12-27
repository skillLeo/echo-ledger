package com.echoledger.mobile.net

import android.content.Context
import androidx.work.BackoffPolicy
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import androidx.work.workDataOf
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.madad.call.LastLines
import com.echoledger.mobile.madad.call.Whose
import com.echoledger.mobile.ui.v2.shell.UiFlags
import java.io.IOException
import java.util.concurrent.TimeUnit

/**
 * Sends the lines of a call that is over ([LastLines]) once, when its recording and its live captions are on the server:
 * `PUT /api/madad/calls/{session}/lines` (docs/MADAD_API.md). It waits for a connection, survives a restart and comes
 * again, first after a minute and then slower, until the server has them, says that it never will, or 14 days are over. As
 * another account or in another workspace nothing is sent, and nothing is thrown away.
 */
class LastLinesWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val session = inputData.getString(KEY_SESSION) ?: return Result.success()
        val graph = (applicationContext as EchoLedgerApp).graph
        val lines = graph.recordings.lines
        val kept = try {
            lines.waiting(session)
        } catch (fault: Exception) {
            // The phone's keys or its storage: that says nothing about the lines.
            LastLines.failed("read", fault)
            return Result.retry()
        } ?: return Result.success()
        val api = graph.api() ?: return Result.retry()
        val settings = graph.settings.current()
        if (settings.uiFlags[UiFlags.CALL_WINDOW] != true || !kept.whose.mayGoAs(Whose.now(settings))) return Result.retry()
        try {
            api.callLines(session, kept.body)
        } catch (e: ApiException) {
            // Read again: the workspace can have changed while they were on their way.
            val home = kept.whose.isHomeOf(Whose.now(graph.settings.current()))
            if (!isLast(e.status, e.code, home)) return later(session, e.retryAfterSeconds ?: 0)
        } catch (e: IOException) {
            // No connection, or signed out.
            return Result.retry()
        }
        lines.done(session)
        return Result.success()
    }

    /** Not before the server's `Retry-After`, when that is longer than the next pause. */
    private fun later(session: String, seconds: Long): Result {
        val pause = PAUSE_S shl runAttemptCount.coerceAtMost(10)
        if (seconds <= pause) return Result.retry()
        enqueue(applicationContext, session, seconds.coerceAtMost(LONGEST_S))
        return Result.success()
    }

    companion object {
        const val KEY_SESSION = "session_id"
        private const val PAUSE_S = 60L
        private const val LONGEST_S = 6 * 3_600L

        /**
         * The table of docs/MADAD_API.md: whether a refusal is the last word about the lines. In another workspace than
         * theirs a recording is not found, or nobody may add to it, and it is still there: [home] says that this phone is
         * in theirs.
         */
        internal fun isLast(status: Int, code: String?, home: Boolean): Boolean = when (status) {
            409 -> code == "keep_nothing" || code == "audio_only"

            413, 422 -> true

            403 -> home && code == "not_allowed"

            404 -> home && code == "session_not_found"

            // Too many at once, a fault of the server.
            else -> false
        }

        fun workName(session: String) = "last-lines-$session"

        /** Queues the lines of [session]: one job a session. [afterSeconds]: a job that runs asks for the next one. */
        fun enqueue(context: Context, session: String, afterSeconds: Long = 0) {
            val request = OneTimeWorkRequestBuilder<LastLinesWorker>()
                .setInputData(workDataOf(KEY_SESSION to session))
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, PAUSE_S, TimeUnit.SECONDS)
                .setInitialDelay(afterSeconds, TimeUnit.SECONDS)
                .build()
            val policy = if (afterSeconds > 0) ExistingWorkPolicy.APPEND_OR_REPLACE else ExistingWorkPolicy.KEEP
            WorkManager.getInstance(context).enqueueUniqueWork(workName(session), policy, request)
        }
    }
}
