package com.echoledger.mobile.recording

import android.content.Context
import androidx.work.BackoffPolicy
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import java.util.concurrent.TimeUnit

/** Saves a recording that could not be saved when it was stopped (a full phone), again and again until it is. */
class SaveAgainWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result = if (UnfinishedRecordings.keepAll(applicationContext)) Result.success() else Result.retry()

    companion object {
        const val WORK = "save-recording-again"
        private const val FIRST_MINUTES = 1L
        private const val STEP_MINUTES = 5L

        /** The first try in a minute, the next ones 5, 10, 15 minutes and so on after the last. */
        fun schedule(context: Context) {
            val request = OneTimeWorkRequestBuilder<SaveAgainWorker>()
                .setInitialDelay(FIRST_MINUTES, TimeUnit.MINUTES)
                .setBackoffCriteria(BackoffPolicy.LINEAR, STEP_MINUTES, TimeUnit.MINUTES)
                .build()
            WorkManager.getInstance(context).enqueueUniqueWork(WORK, ExistingWorkPolicy.REPLACE, request)
        }
    }
}
