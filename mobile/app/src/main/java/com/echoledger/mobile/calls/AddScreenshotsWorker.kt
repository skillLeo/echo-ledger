package com.echoledger.mobile.calls

import android.content.Context
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import androidx.work.workDataOf
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.notify.AfterCallNotice
import com.echoledger.mobile.recording.RecordingOwner

/**
 * The after-call notification's "Add screenshots" (MOM-03): the pictures picked in the review sheet it opens go to the
 * call's recording once the recording is on the server, in the background. Until then they are remembered
 * ([CallShotsStore.want]), and while somebody else is signed in, or nobody, they wait for the person who picked them.
 */
class AddScreenshotsWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val localId = inputData.getString(KEY_LOCAL) ?: return Result.success()
        val sessionId = inputData.getString(KEY_SESSION) ?: return Result.success()
        // Who is here, then whose the pictures are, then the key of that very sign-in: a sign-in marks what was picked before it,
        // and saves its key only then. Theirs surely, as the words of a recording are ([Owner.mayRead]).
        val graph = (applicationContext as EchoLedgerApp).graph
        val settings = graph.settings.current()
        val wanted = CallShotsStore.wanted(applicationContext, localId) ?: return Result.success()
        val theirs = Owner.mayRead(wanted.owner, settings.reader)
        val api = if (theirs) RecordingOwner(settings).key({ graph.api() }, { graph.settings.current() }) else null
        if (api == null) {
            // No picture is read, none goes, none is lost, and no try is used up: they go when their person is back ([again]).
            CallShotsStore.waits(applicationContext, localId, sessionId)
            return Result.success()
        }
        // Only the pictures counted at the tap, never a new search: one taken since was not the person's choice.
        val added = CallShotsStore.added(applicationContext, sessionId)
        val shots = wanted.shots.filter { it.uri.toString() !in added }
        val sent = ScreenUpload.add(applicationContext, api, sessionId, shots) { CallShotsStore.sent(applicationContext, localId, it) }
        // A picture that could not go this time is tried again, a few times; a plan without screen moments ends it.
        if (sent.failed > 0 && !sent.notInPlan && runAttemptCount < MAX_ATTEMPTS) return Result.retry()
        CallShotsStore.done(applicationContext, localId)
        return Result.success()
    }

    companion object {
        private const val KEY_LOCAL = "local"
        private const val KEY_SESSION = "session"
        private const val MAX_ATTEMPTS = 5

        /** The one job that adds the call [localId]'s pictures (its page watches it, to read its screens again). */
        fun workName(localId: String) = "add-screenshots:$localId"

        fun enqueue(context: Context, localId: String, sessionId: String, policy: ExistingWorkPolicy = ExistingWorkPolicy.REPLACE) {
            val request = OneTimeWorkRequestBuilder<AddScreenshotsWorker>()
                .setInputData(workDataOf(KEY_LOCAL to localId, KEY_SESSION to sessionId))
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .build()
            WorkManager.getInstance(context).enqueueUniqueWork(workName(localId), policy, request)
        }

        /** Somebody has signed in, or the app has started or was opened: pictures that waited for [reader], who is here now, go. */
        fun again(context: Context, reader: Owner?) = CallShotsStore.picks(context).forEach { (localId, pick) ->
            val sessionId = pick.sessionId?.takeIf { Owner.mayRead(pick.owner, reader) }
            sessionId?.let { enqueue(context, localId, it, ExistingWorkPolicy.KEEP) }
        }

        /** The recording [localId] reached the server as [sessionId]: its pictures go now if Add was tapped. */
        fun uploaded(context: Context, localId: String, sessionId: String) {
            CallShotsStore.wentUp(context, localId)
            if (CallShotsStore.wanted(context, localId) != null) enqueue(context, localId, sessionId)
        }

        /** The pictures of [rec] Add can offer now: its own, and the phone's screenshots during it, less those added. */
        fun pictures(context: Context, rec: LocalRecording): List<CallShot> {
            val start = CallScreenshots.epochMs(rec.startedAt) ?: return emptyList()
            val added = rec.serverSessionId?.let { CallShotsStore.added(context, it) }.orEmpty()
            return CallPictures.of(context, rec.id, start, rec.durationMs, added)
        }

        /**
         * Add N in the review sheet the after-call notification's Add opens (MOM-03: nothing goes unseen, a screenshot taken during a call can be anything):
         * only the [chosen] pictures are remembered for [rec], sent once it is on the server (at once when it already
         * is), and the notification says they will be added.
         */
        suspend fun want(context: Context, rec: LocalRecording, chosen: List<CallShot>) {
            val start = CallScreenshots.epochMs(rec.startedAt) ?: return
            if (chosen.isEmpty()) return
            // The call as it is now, not as it was when the sheet opened: sent since (its session), or sent and gone
            // from the phone (the Library's row for it knows the session).
            val graph = (context.applicationContext as EchoLedgerApp).graph
            val now = graph.recordings.get(rec.id)
            CallShotsStore.want(context, rec.id, start, rec.durationMs, chosen, (now ?: rec).owner)
            val session = now?.serverSessionId ?: graph.library.items.value.firstOrNull { it.clientRef == rec.id }?.id
            session?.let { enqueue(context, rec.id, it) }
            // The notification is asked again (to say they will be added) only while the call still waits for its choice.
            if (now?.state == WAITING) {
                AfterCallNotice.ask(context, now, graph.settings.current(), quiet = true)?.let { change -> graph.settings.update(change) }
            }
        }

        private const val WAITING = "pending_decision"
    }
}
