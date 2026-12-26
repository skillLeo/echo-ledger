package com.echoledger.mobile.readonly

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
import com.echoledger.mobile.data.UsageAccount
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.UploadWorker
import java.io.IOException
import java.util.concurrent.TimeUnit

/**
 * Ends on the server the read-only calls that are still written down here ([ReadOnlyNote]): the one that was just read, and
 * one that a crash or a lost connection left open. It carries no data of its own, so Android's list of work names no call.
 * (The server ends one by itself after four hours.)
 */
class ReadOnlyEndWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val graph = (applicationContext as EchoLedgerApp).graph
        // Whose they are and who ends them come from the same client: nobody ends a call of somebody who signed out.
        val api = graph.api() ?: return Result.success()
        return if (endAll(ReadOnlyNote.of(applicationContext), api.account, api::deleteSession)) Result.success() else Result.retry()
    }

    companion object {
        private const val NAME = "read-only-end"

        /** False: one could not be ended now, and it is worth asking again. */
        internal suspend fun endAll(note: ReadOnlyNote, account: UsageAccount?, delete: suspend (String) -> Unit): Boolean {
            var done = true
            for (call in note.mine(account).filter { it != ReadOnlyNote.open }) {
                try {
                    delete(call)
                    note.gone(call)
                } catch (e: ApiException) {
                    // 404: it is gone. Any other lasting no stays written down for the next start of the app.
                    if (e.status == 404) {
                        note.gone(call)
                    } else if (!UploadWorker.isPermanent(e.status)) {
                        done = false
                    }
                } catch (_: IOException) {
                    done = false
                }
            }
            return done
        }

        /** Now, or as soon as there is a network. */
        fun enqueue(context: Context) {
            val request = OneTimeWorkRequestBuilder<ReadOnlyEndWorker>()
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 60, TimeUnit.SECONDS)
                .build()
            // One that waits for its next try is replaced: the newest call is ended at once, and the older ones with it.
            WorkManager.getInstance(context).enqueueUniqueWork(NAME, ExistingWorkPolicy.REPLACE, request)
        }

        /** At the start of the app. */
        fun ifNeeded(context: Context) {
            if (!ReadOnlyNote.of(context).isEmpty()) enqueue(context)
        }
    }
}
