package com.echoledger.mobile.net

import android.content.Context
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import java.util.concurrent.TimeUnit

/**
 * Recordings kept on this phone for storage upload by themselves once space is freed elsewhere (the website, another
 * device), with the app closed: this reads `GET /api/v1/storage` and sends again what the release rule lets go
 * ([StorageWatch.take], [com.echoledger.mobile.core.StorageRules.mayRelease]). It runs every [EVERY_HOURS] hours with a
 * network while anything is held (and is gone once nothing is), and at once when Activity's storage alert is resolved.
 * It also posts the safety net's reminders that are due.
 */
class StorageResumeWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val context = applicationContext
        if (StorageWatch.held(context).isEmpty()) {
            stop(context)
            return Result.success()
        }
        runCatching { StorageWatch.refresh(context) }
        runCatching { com.echoledger.mobile.notify.StorageReminders.post(context) }
        StorageWatch.ensureWatch(context)
        return Result.success()
    }

    companion object {
        const val EVERY_HOURS = 2L
        const val PERIODIC = "storage-resume"
        const val NOW = "storage-resume-now"

        private fun online() = Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()

        /** The watch every couple of hours, kept while it exists. */
        fun schedule(context: Context) {
            runCatching {
                val request = PeriodicWorkRequestBuilder<StorageResumeWorker>(EVERY_HOURS, TimeUnit.HOURS).setConstraints(online()).build()
                WorkManager.getInstance(context).enqueueUniquePeriodicWork(PERIODIC, ExistingPeriodicWorkPolicy.KEEP, request)
            }
        }

        fun stop(context: Context) {
            runCatching { WorkManager.getInstance(context).cancelUniqueWork(PERIODIC) }
        }

        /** Once, as soon as there's a network (Activity said the storage alert is resolved). */
        fun runNow(context: Context) {
            runCatching {
                val request = OneTimeWorkRequestBuilder<StorageResumeWorker>().setConstraints(online()).build()
                WorkManager.getInstance(context).enqueueUniqueWork(NOW, ExistingWorkPolicy.REPLACE, request)
            }
        }
    }
}
