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
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.UsageReport
import java.io.File
import java.io.IOException
import java.util.concurrent.TimeUnit
import kotlinx.serialization.builtins.ListSerializer

/**
 * Streaming minutes waiting to be reported (A5.4): one entry per captions run, kept in no-backup storage and capped
 * at [CAP] so a phone that stays offline never grows the file without bound.
 */
class UsageQueue(private val file: File) {
    @Synchronized
    fun all(): List<UsageReport> = runCatching {
        ApiJson.decodeFromString(ListSerializer(UsageReport.serializer()), file.readText())
    }.getOrDefault(emptyList())

    @Synchronized
    fun add(report: UsageReport) = save((all() + report).takeLast(CAP))

    @Synchronized
    fun remove(reportId: String) = save(all().filterNot { it.reportId == reportId })

    private fun save(items: List<UsageReport>) {
        val tmp = File(file.parentFile, file.name + ".tmp")
        tmp.writeText(ApiJson.encodeToString(ListSerializer(UsageReport.serializer()), items))
        if (!tmp.renameTo(file)) {
            file.delete()
            tmp.renameTo(file)
        }
    }

    companion object {
        const val CAP = 500

        fun of(context: Context) = UsageQueue(File(context.noBackupFilesDir, "usage.json"))
    }
}

/** Sends queued usage reports: 200/201 remove, 403/404/422 drop (a viewer, a v1 server, a report it refuses), else retry later. */
class UsageWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val graph = (applicationContext as EchoLedgerApp).graph
        val api = graph.api() ?: return Result.success() // not paired: nothing can be sent; reports stay queued
        val queue = UsageQueue.of(applicationContext)
        for (report in queue.all()) {
            try {
                api.reportUsage(report)
                queue.remove(report.reportId)
            } catch (e: NotPairedException) {
                return Result.success()
            } catch (e: ApiException) {
                if (e.status == 403 || e.status == 404 || e.status == 422) queue.remove(report.reportId) else return Result.retry()
            } catch (e: IOException) {
                return Result.retry()
            }
        }
        return Result.success()
    }

    companion object {
        /** Queues a report and starts (or keeps) the drain. */
        fun report(context: Context, report: UsageReport) {
            UsageQueue.of(context).add(report)
            val request = OneTimeWorkRequestBuilder<UsageWorker>()
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 60, TimeUnit.SECONDS)
                .build()
            WorkManager.getInstance(context).enqueueUniqueWork("usage-drain", ExistingWorkPolicy.APPEND_OR_REPLACE, request)
        }
    }
}

/** Deletes the server session of a discarded recording (captions opened it): 204 or 404 = done. */
class DiscardWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val sessionId = inputData.getString(KEY_SESSION) ?: return Result.success()
        val api = (applicationContext as EchoLedgerApp).graph.api() ?: return Result.success()
        return try {
            api.deleteSession(sessionId)
            // A discarded call no longer waits on the server: Activity's number is read again (UX-08).
            com.echoledger.mobile.notify.BadgeRefresh.ask()
            Result.success()
        } catch (e: NotPairedException) {
            Result.success()
        } catch (e: ApiException) {
            if (e.status == 404) com.echoledger.mobile.notify.BadgeRefresh.ask()
            if (e.status == 404 || UploadWorker.isPermanent(e.status)) Result.success() else Result.retry()
        } catch (e: IOException) {
            Result.retry()
        }
    }

    /** Whether a server delete was stopped before it ran, or may have run (finished or under way). */
    enum class Stopped { NOT_RUN, MAYBE_RAN }

    companion object {
        const val KEY_SESSION = "session_id"

        /** Stops the delete of [recordingId]'s server session (an Undo, since v1.8.1); says whether it may have run. */
        fun cancelBeforeItRuns(context: Context, recordingId: String): Stopped {
            val work = WorkManager.getInstance(context)
            val states = runCatching {
                work.getWorkInfosForUniqueWork(workName(recordingId)).get().map { it.state }
            }.getOrDefault(emptyList())
            work.cancelUniqueWork(workName(recordingId))
            val ran = states.any { it == androidx.work.WorkInfo.State.SUCCEEDED || it == androidx.work.WorkInfo.State.RUNNING }
            return if (ran) Stopped.MAYBE_RAN else Stopped.NOT_RUN
        }

        fun workName(recordingId: String) = "discard-$recordingId"

        fun enqueue(context: Context, recordingId: String, sessionId: String) {
            val request = OneTimeWorkRequestBuilder<DiscardWorker>()
                .setInputData(androidx.work.workDataOf(KEY_SESSION to sessionId))
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 60, TimeUnit.SECONDS)
                .build()
            WorkManager.getInstance(context).enqueueUniqueWork(workName(recordingId), ExistingWorkPolicy.KEEP, request)
        }
    }
}
