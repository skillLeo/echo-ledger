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
import kotlinx.serialization.builtins.MapSerializer
import kotlinx.serialization.builtins.serializer

/**
 * Streaming minutes waiting to be reported (A5.4): one entry per captions run, kept in no-backup storage and capped
 * at [CAP] so a phone that stays offline never grows the file without bound. One report a report id: a report added
 * again with its id takes the place of the first. Every queue, and the live streams' checkpoints next to it
 * ([StreamingCheckpoints]), read and write under one [LOCK], so a stream's end can move its report from one file to
 * the other in one step.
 */
class UsageQueue(private val file: File) {
    fun all(): List<UsageReport> = synchronized(LOCK) {
        runCatching {
            ApiJson.decodeFromString(ListSerializer(UsageReport.serializer()), file.readText())
        }.getOrDefault(emptyList())
    }

    fun add(report: UsageReport) = addAll(listOf(report))

    fun addAll(reports: List<UsageReport>) = synchronized(LOCK) {
        if (reports.isEmpty()) return@synchronized
        val ids = reports.mapTo(HashSet()) { it.reportId }
        save((all().filterNot { it.reportId in ids } + reports).takeLast(CAP))
    }

    fun remove(reportId: String) = synchronized(LOCK) { save(all().filterNot { it.reportId == reportId }) }

    private fun save(items: List<UsageReport>) {
        writeAtomically(file, ApiJson.encodeToString(ListSerializer(UsageReport.serializer()), items))
    }

    companion object {
        const val CAP = 500

        /** The one lock of the usage files (this queue and [StreamingCheckpoints]), whichever object reads them. */
        val LOCK = Any()

        fun of(context: Context) = UsageQueue(File(context.noBackupFilesDir, "usage.json"))

        /** Writes [text] to a file beside [file], then puts it in [file]'s place: a crash leaves the old file or the new. */
        internal fun writeAtomically(file: File, text: String) {
            val tmp = File(file.parentFile, file.name + ".tmp")
            tmp.writeText(text)
            if (!tmp.renameTo(file)) {
                file.delete()
                tmp.renameTo(file)
            }
        }
    }
}

/**
 * The live streams' checkpoints (API 2.0.0-bx), next to the usage queue in no-backup storage (`streaming.json`), keyed
 * by report id: each running stream's usage report as it would be sent now (the report id its final report will have,
 * the time streamed so far, ended now, its grant). A stream that ends queues its final report and drops its checkpoint in
 * one step ([finish]). One left when the app starts again is from a run a crash or a kill ended: [recover] moves it into
 * the queue as it was last saved, so the server counts what that run streamed instead of charging its grant. Read and
 * written under [UsageQueue.LOCK], each write whole, as the queue's.
 */
class StreamingCheckpoints(private val file: File, private val queue: UsageQueue) {
    fun all(): Map<String, UsageReport> = synchronized(UsageQueue.LOCK) { read() }

    /** Saves [report] as its stream's checkpoint, in place of the one before. */
    fun save(report: UsageReport) = synchronized(UsageQueue.LOCK) { write(read() + (report.reportId to report)) }

    /** A stream's final [report] (or one no stream ran for): queued, and its checkpoint dropped, in one step. */
    fun finish(report: UsageReport) = synchronized(UsageQueue.LOCK) {
        // The queue first: a crash between the two leaves both under one report id, never neither.
        queue.add(report)
        val left = read()
        if (report.reportId in left) write(left - report.reportId)
    }

    /**
     * Moves every checkpoint into the queue, except those of [running] (streams of this process, which end by
     * themselves), and returns the reports it queued. A report id the queue holds already (its final report came, the
     * app ended before the checkpoint went) is not queued again: one report id is one report.
     */
    fun recover(running: Set<String> = emptySet()): List<UsageReport> = synchronized(UsageQueue.LOCK) {
        val left = read()
        val ended = left.filterKeys { it !in running }
        if (ended.isEmpty()) return@synchronized emptyList()
        val queued = queue.all().mapTo(HashSet()) { it.reportId }
        val moved = ended.values.filter { it.reportId !in queued }
        queue.addAll(moved)
        write(left - ended.keys)
        moved
    }

    private fun read(): Map<String, UsageReport> = runCatching {
        if (!file.exists()) return emptyMap()
        ApiJson.decodeFromString(MapSerializer(String.serializer(), UsageReport.serializer()), file.readText())
    }.getOrDefault(emptyMap())

    private fun write(items: Map<String, UsageReport>) {
        UsageQueue.writeAtomically(file, ApiJson.encodeToString(MapSerializer(String.serializer(), UsageReport.serializer()), items))
    }

    companion object {
        fun of(context: Context) = StreamingCheckpoints(File(context.noBackupFilesDir, "streaming.json"), UsageQueue.of(context))
    }
}

/**
 * Sends queued usage reports: 200/201 remove, 403/404/422 drop (a viewer, a v1 server, a report it refuses), else retry
 * later. Only the reports of the pairing signed in now go ([UsageReport.goesWith]); another account's wait for it.
 */
class UsageWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val graph = (applicationContext as EchoLedgerApp).graph
        val api = graph.api() ?: return Result.success() // not paired: nothing can be sent; reports stay queued
        val queue = UsageQueue.of(applicationContext)
        for (report in queue.all()) {
            // Another account's (a sign-out came after its token): kept for it, never sent under this one.
            if (!report.goesWith(api.account)) continue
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
        /**
         * Queues a report and starts (or keeps) the drain. A stream's checkpoint with the report's id, if any, goes with it
         * (API 2.0.0-bx, [LiveUsage]).
         */
        fun report(context: Context, report: UsageReport) = LiveUsage.of(context).report(report)

        /** Starts (or keeps) the drain of the queued reports. */
        fun schedule(context: Context) {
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
