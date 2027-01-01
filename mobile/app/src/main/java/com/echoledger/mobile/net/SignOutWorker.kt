package com.echoledger.mobile.net

import android.content.Context
import androidx.work.BackoffPolicy
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkInfo
import androidx.work.WorkManager
import androidx.work.WorkQuery
import androidx.work.WorkerParameters
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.calls.AddScreenshotsWorker
import com.echoledger.mobile.data.EndedSignIn
import com.echoledger.mobile.readonly.ReadOnlyEndWorker
import com.echoledger.mobile.util.AppClock
import java.io.IOException
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.flow.first

/**
 * Ends on their servers the sign-ins that are over on this phone ([EndedSignIn]): after Sign out, and after a sign-in in the
 * place of another. Each is told to its own server with its own pins and key, never with the key of the sign-in that is here
 * now, and stays kept until that server has ended it. It carries no data of its own: Android's list of work is not encrypted.
 */
class SignOutWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val settings = (applicationContext as EchoLedgerApp).graph.settings
        var again = false
        var wait: Long? = null
        for (ended in settings.endedSignIns()) {
            val left = ended.endedAt + UPLOAD_MS - AppClock.millis()
            when {
                // The phone's own key is not over: it is never sent.
                ended.key == settings.token() -> settings.forgetEnded(ended)

                left > 0 && goesUp() -> wait = minOf(wait ?: left, left)

                end(ended) -> settings.forgetEnded(ended)

                else -> again = true
            }
        }
        // While something goes up it looks again every minute, and for the last time when its ten minutes are over.
        wait?.let {
            enqueue(applicationContext, ExistingWorkPolicy.APPEND_OR_REPLACE, minOf(it, LOOK_AGAIN_MS))
            return Result.success()
        }
        return if (again) Result.retry() else Result.success()
    }

    /**
     * Whether one of [GOES_UP] is at work, or a Call Assistant session is still to be ended on its server. What began before
     * the sign-out holds the key of then, and goes to its end with it; what begins later has none.
     */
    private suspend fun goesUp(): Boolean {
        if (AssistHub.needsItsKey) return true
        val running = WorkQuery.Builder.fromTags(GOES_UP.map { it.java.name }).addStates(listOf(WorkInfo.State.RUNNING)).build()
        return WorkManager.getInstance(applicationContext).getWorkInfosFlow(running).first().isNotEmpty()
    }

    /** Asks the server of [ended]. False, whatever went wrong on the way: it is to be asked again. */
    private suspend fun end(ended: EndedSignIn): Boolean = try {
        client(ended).signOut()
    } catch (_: IOException) {
        false
    } catch (_: IllegalArgumentException) {
        false // not an address this app may send a key to
    }

    companion object {
        const val NAME = "sign-out"

        /**
         * The jobs that bring to its end what the person has begun or asked for, and that would lose it without the key: a
         * recording, the pictures picked for it, its call's end and last lines, a call that was thrown away or only read, and
         * the minutes that were used. Every other job only reads, or sends what it kept the next time.
         */
        internal val GOES_UP = listOf(
            UploadWorker::class,
            AddScreenshotsWorker::class,
            CallEndWorker::class,
            LastLinesWorker::class,
            DiscardWorker::class,
            ReadOnlyEndWorker::class,
            UsageWorker::class
        )

        /** So long a sign-out waits for what is on its way up at most, and so soon it looks again. */
        const val UPLOAD_MS = 10 * 60_000L
        const val LOOK_AGAIN_MS = 60_000L

        internal fun client(signIn: EndedSignIn) = ApiClient(signIn.serverUrl, signIn.pins, signIn.key)

        /** A sign-in has just ended here: now, or as soon as there is a connection, with the older ones that still wait. */
        suspend fun start(context: Context) = ifAny(context, ExistingWorkPolicy.REPLACE)

        /** At the start of the app. One that waits for its next try goes on waiting: Android starts the app for it, too. */
        suspend fun ifNeeded(context: Context) = ifAny(context, ExistingWorkPolicy.KEEP)

        /** The person opens the app: one that waits for its next try, hours away after a few, goes now. */
        suspend fun soon(context: Context) {
            val jobs = WorkManager.getInstance(context).getWorkInfosForUniqueWorkFlow(NAME).first()
            if (jobs.none { it.state == WorkInfo.State.RUNNING }) ifAny(context, ExistingWorkPolicy.REPLACE)
        }

        private suspend fun ifAny(context: Context, policy: ExistingWorkPolicy) {
            val settings = (context.applicationContext as EchoLedgerApp).graph.settings
            if (settings.endedSignIns().isNotEmpty()) enqueue(context, policy)
        }

        private fun enqueue(context: Context, policy: ExistingWorkPolicy, delayMs: Long = 0) {
            val request = OneTimeWorkRequestBuilder<SignOutWorker>()
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 60, TimeUnit.SECONDS)
                .setInitialDelay(delayMs, TimeUnit.MILLISECONDS)
                .build()
            WorkManager.getInstance(context).enqueueUniqueWork(NAME, policy, request)
        }
    }
}
