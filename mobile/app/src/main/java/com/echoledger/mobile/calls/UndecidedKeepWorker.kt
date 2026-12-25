package com.echoledger.mobile.calls

import android.content.Context
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.net.LastLinesWorker
import java.time.Instant
import java.util.concurrent.TimeUnit

/**
 * "Undecided calls: keep automatically after 24 h / 3 days / never" (since 1.3.2): an hourly check keeps every call
 * still waiting for Keep or Discard once it is older than the setting, so a forgotten call is never lost. Since v1.5 the
 * same check deletes skipped calls (unanswered, short, silent) a day after they were skipped, and since v1.8.1 a call
 * discarded from the after-call chip whose Undo time is long over. The lines of calls that still wait for the server are
 * looked through too ([com.echoledger.mobile.madad.call.LastLines]).
 */
class UndecidedKeepWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val graph = (applicationContext as EchoLedgerApp).graph
        val hours = graph.settings.current().undecidedKeepHours
        due(graph.recordings.pendingDecisions(), hours, Instant.now()).forEach {
            Decisions.apply(applicationContext, it, keep = true)
        }
        SkippedCalls.expired(graph.recordings.all()).forEach { graph.recordings.delete(it.id) }
        // A call discarded from the after-call chip whose delete never ran (since v1.8.1): it goes now.
        Decisions.discardsDue(graph.recordings.all(), Instant.now()).forEach { Decisions.finishDiscard(applicationContext, it) }
        // The lines of a call go after 14 days, sent or not; the others are asked for again if their job got lost.
        graph.recordings.lines.tidy().forEach { LastLinesWorker.enqueue(applicationContext, it) }
        return Result.success()
    }

    companion object {
        const val WORK = "keep-undecided-calls"

        /** The choices offered in Settings: hours, 0 = never. */
        val CHOICES = listOf(24 to "After 24 hours (default)", 72 to "After 3 days", 0 to "Never")

        /**
         * Ids of the waiting calls that started more than [hours] ago; none when [hours] is 0 (never). A call back from a
         * Delete lost when EchoLedger closed ([LocalRecording.restoredDelete]) is never kept by itself: it waits for the
         * person, as on the desktop.
         */
        fun due(waiting: List<LocalRecording>, hours: Int, now: Instant): List<String> {
            if (hours <= 0) return emptyList()
            val cutoff = now.minusSeconds(hours * 3_600L)
            return waiting.filter { it.state == "pending_decision" && !it.restoredDelete }
                .filter { runCatching { Instant.parse(it.startedAt) }.getOrNull()?.isBefore(cutoff) == true }
                .map { it.id }
        }

        /** The hourly check (kept if already there); never throws. */
        fun schedule(context: Context) {
            runCatching {
                WorkManager.getInstance(context).enqueueUniquePeriodicWork(
                    WORK,
                    ExistingPeriodicWorkPolicy.KEEP,
                    PeriodicWorkRequestBuilder<UndecidedKeepWorker>(1, TimeUnit.HOURS).build()
                )
            }
        }
    }
}
