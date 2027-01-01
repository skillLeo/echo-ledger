package com.echoledger.mobile.notify

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import androidx.core.content.ContextCompat
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.NetworkType
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.core.Activity
import com.echoledger.mobile.core.NotifyCategory
import java.io.File
import java.util.concurrent.TimeUnit

/**
 * The activity centre on the phone (B18): every 15 minutes, when online, new notifications from the server become
 * phone notifications that open the recording. Never twice, nothing from before the first run, nothing in the quiet
 * hours. WorkManager batches it with other work; there is no wake lock or polling of our own.
 */
class ActivityWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val graph = (applicationContext as EchoLedgerApp).graph
        // Whose activity this is: what comes after they have signed out is said to nobody.
        val signIn = graph.settings.current().signIns
        val api = graph.api() ?: return Result.success()
        val asked = RetryAllRuns.owner(graph)
        val answer = runCatching { api.activity(20) }.getOrElse { return Result.success() }
        // A Retry all pressed on another device or the console runs here once, even while the app is closed (UX-08).
        runCatching { RetryAllRuns.follow(graph, answer.retryRequestedAt, asked) }
        // Storage freed elsewhere (STO-C): the storage alert is resolved, so what waits on this phone goes now.
        storageResolved(applicationContext, answer.data)
        val fresh = seen(applicationContext).fresh(answer.data)
        val canPost =
            ContextCompat.checkSelfPermission(applicationContext, Manifest.permission.POST_NOTIFICATIONS) ==
                PackageManager.PERMISSION_GRANTED
        if (!canPost || fresh.isEmpty()) return Result.success()
        // Each kind has its own switch and Android channel (since v1.5); quiet hours hold back all but critical ones.
        val app = applicationContext as EchoLedgerApp
        // A recording someone asked about with "Notify me when ready" was already announced (since v1.6).
        val announced = ReadyWatchWorker.notified(applicationContext).toSet()
        // This phone's own missed recordings were said on the phone already (since v1.8): not a second time.
        val mine = com.echoledger.mobile.calls.MissedRecordingStore.all(applicationContext).mapNotNull { it.serverId }.toSet()
        val shown = fresh.filter {
            NotifyGate.allowed(app, NotifyCategory.forActivity(it.kind)) &&
                !(NotifyCategory.forActivity(it.kind) == NotifyCategory.TRANSCRIPTION && it.sessionId in announced) &&
                it.missedRecordingId !in mine
        }
        val texts = Activity.notificationText(shown)
        // The answer to a page after a call opens in the app while the switch is on (md_page).
        val pages = com.echoledger.mobile.madad.after.WhatNow.isOn(graph.settings.current())
        if (texts.size == 1 && shown.size > 1) {
            val kind = summaryKind(shown.map { NotifyCategory.forActivity(it.kind) }) { Notifications.allows(applicationContext, it) }
            val (title, body) = texts.single()
            Notifications.activity(applicationContext, "activity-summary", title, body, null, category = kind, signIn = signIn)
        } else {
            shown.zip(texts).forEach { (item, text) ->
                Notifications.activity(
                    applicationContext,
                    item.id,
                    text.first,
                    text.second,
                    item.sessionId,
                    category = NotifyCategory.forActivity(item.kind),
                    // A storage alert opens Settings › Storage (STO-C).
                    opens = com.echoledger.mobile.MainActivity.OPEN_STORAGE.takeIf { item.kind == STORAGE_ALERT }
                        ?: item.agreementId?.takeIf { pages }?.let { com.echoledger.mobile.MainActivity.OPEN_PAGE_ANSWER_PREFIX + it },
                    signIn = signIn
                )
            }
        }
        return Result.success()
    }

    companion object {
        private const val NAME = "activity-poll"
        const val STORAGE_ALERT = "storage_alert"

        /**
         * The kind of the one line said for several items ([kinds], each let through): theirs when they share one, else
         * Other, or the first one's when Other is not allowed ([allowed]), so the line is never held back as a whole.
         */
        internal fun summaryKind(kinds: List<NotifyCategory>, allowed: (NotifyCategory) -> Boolean): NotifyCategory {
            val distinct = kinds.distinct()
            return distinct.singleOrNull() ?: NotifyCategory.OTHER.takeIf(allowed) ?: distinct.first()
        }

        /**
         * A storage alert newly resolved (once per alert and time) runs the storage watch at once, when recordings are
         * held on this phone for storage.
         */
        internal fun storageResolved(context: Context, items: List<com.echoledger.mobile.data.ActivityItemDto>) {
            val alert = items.firstOrNull { it.kind == STORAGE_ALERT && it.resolved } ?: return
            val key = "${alert.id}@${alert.at}"
            val prefs = context.getSharedPreferences("storage_alerts", Context.MODE_PRIVATE)
            if (prefs.getString("resolved", null) == key) return
            if (com.echoledger.mobile.net.StorageWatch.held(context).isEmpty()) return
            prefs.edit().putString("resolved", key).apply()
            com.echoledger.mobile.net.StorageResumeWorker.runNow(context)
        }

        fun seen(context: Context) = Activity.SeenStore(File(context.noBackupFilesDir, "activity_seen.json"))

        /** Starts (or keeps) the 15-minute poll while online. */
        fun schedule(context: Context) {
            val request = PeriodicWorkRequestBuilder<ActivityWorker>(15, TimeUnit.MINUTES)
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .build()
            WorkManager.getInstance(context).enqueueUniquePeriodicWork(NAME, ExistingPeriodicWorkPolicy.KEEP, request)
        }
    }
}
