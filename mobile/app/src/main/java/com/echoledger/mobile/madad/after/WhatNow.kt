package com.echoledger.mobile.madad.after

import android.Manifest
import android.app.NotificationManager
import android.content.Context
import android.content.pm.PackageManager
import android.content.res.Resources
import androidx.annotation.StringRes
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import androidx.work.workDataOf
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.R
import com.echoledger.mobile.core.NotifyCategory
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.madad.people.Trouble
import com.echoledger.mobile.madad.people.peopleLanguage
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.notify.NoticeWords
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.notify.NotifyGate
import com.echoledger.mobile.notify.ReadyWatchWorker
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.ui.v2.shell.UiFlags
import java.io.IOException
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.SharedFlow

/** What the phone itself keeps about "What now?": when it may ask, and the calls it asked about or our user kept. */
class AfterMemory(context: Context) : AskChoice {
    private val kept = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE)

    override var asks: Asks
        get() = kept.getString(ASKS, null).let { name -> Asks.entries.firstOrNull { it.name == name } } ?: Asks.WithPrice
        set(value) = kept.edit().putString(ASKS, value.name).apply()

    fun isDone(session: String): Boolean = session in done()

    fun done(session: String) {
        val all = (done() - session + session).takeLast(KEEP)
        kept.edit().putString(DONE, all.joinToString(",")).apply()
    }

    private fun done(): List<String> = kept.getString(DONE, null)?.split(',').orEmpty()

    private companion object {
        const val PREFS = "after_call_page"
        const val ASKS = "asks"
        const val DONE = "done"
        const val KEEP = 100
    }
}

/** What to do with a call that was just read again. */
internal enum class Turn { Ask, Later, Never }

/**
 * "What now?" by itself, once for each call, imported file or voice note (behind md_page): a notice, and the page itself where
 * the app is open in front and our user is in the middle of nothing. Whether a call is worth it the server says. The notice is
 * read on lock screens: it has no name, no price and no day, and it never comes while something is recorded.
 */
object WhatNow {
    private val coming = MutableSharedFlow<String>(extraBufferCapacity = 1)

    /** The calls whose page may open now. Only who looks at this moment gets one; the notice stays for everybody else. */
    val comes: SharedFlow<String> get() = coming

    /** The upload [localId] is on the server as [session], and is written down there. Costs the recording nothing. */
    fun uploaded(context: Context, localId: String, session: String) {
        val settings = (context.applicationContext as? EchoLedgerApp)?.graph?.liveSettings?.value ?: return
        if (isOn(settings) && AfterMemory(context).asks != Asks.Never) WhatNowWorker.enqueue(context, session, localId)
    }

    fun isOn(settings: AppSettings): Boolean = settings.paired && settings.uiFlags[UiFlags.CALL_PAGE] == true

    internal fun turn(page: CallPage, asks: Asks): Turn = when {
        asks == Asks.Never -> Turn.Never

        page.asks -> if (asks == Asks.Always || page.hasPrice) Turn.Ask else Turn.Never

        // Nobody has read the call yet.
        page.later -> Turn.Later

        else -> Turn.Never
    }

    /** [signIn]: the phone's count of sign-ins when the server was asked about the call. */
    internal fun ask(context: Context, session: String, localId: String?, isCall: Boolean, allowed: Boolean, signIn: Long? = null) {
        AfterMemory(context).done(session)
        if (allowed && canPost(context)) {
            // It takes the place of "Transcript ready" for the same recording: one notice for one call.
            val notices = NotificationManagerCompat.from(context)
            for (old in listOfNotNull(localId, localId?.let { "shared:$it" }, "ready:$session")) notices.cancel(old.hashCode())
            ReadyWatchWorker.markNotified(context, session)
            Notifications.activity(
                context,
                key(session),
                say(context, R.string.md_af_now),
                say(context, R.string.md_af_now_text),
                session,
                silent = true,
                category = NotifyCategory.TRANSCRIPTION,
                opens = MainActivity.OPEN_WHAT_NOW_PREFIX + session,
                signIn = signIn
            )
        }
        if (isCall) coming.tryEmit(session)
    }

    /** Its notice about [session] is there now, so "Transcript ready" for the same recording says nothing new. */
    fun stands(context: Context, session: String): Boolean =
        context.getSystemService(NotificationManager::class.java)?.activeNotifications.orEmpty().any { it.id == key(session).hashCode() }

    /** The page is open, so its notice has nothing more to say. */
    fun opened(context: Context, session: String) = NotificationManagerCompat.from(context).cancel(key(session).hashCode())

    private fun key(session: String) = "what-now:$session"

    private fun canPost(context: Context) =
        ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED

    private fun say(context: Context, @StringRes line: Int): String =
        if (language(context) == "ar") AfterArabic.LINES.getValue(line) else AppWords.resources(context).getString(line)

    /** The language of the pages after a call, where no page is drawn. */
    internal fun language(context: Context): String {
        val settings = (context.applicationContext as? EchoLedgerApp)?.graph?.liveSettings?.value
        val app = if (NoticeWords.isUrdu(AppWords.resources(context))) "ur" else "en"
        val phone = Resources.getSystem().configuration.locales[0]?.language.orEmpty()
        return peopleLanguage(app, phone, settings != null && languageChosen(settings))
    }

    internal fun languageChosen(settings: AppSettings): Boolean =
        if (settings.paired) settings.accountLanguage != null else settings.appLanguage != "system"
}

/** Looks whether an uploaded call is read by now, and asks "What now?" once when it is worth it. */
class WhatNowWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val app = applicationContext as EchoLedgerApp
        val session = inputData.getString(KEY_SESSION) ?: return Result.success()
        val local = inputData.getString(KEY_LOCAL)
        val round = inputData.getInt(KEY_ROUND, 0)
        val memory = AfterMemory(applicationContext)
        val settings = app.graph.settings.current()
        if (!WhatNow.isOn(settings) || memory.isDone(session)) return Result.success()
        // The next recording goes first: no notice and no page while it runs.
        if (RecordingService.live.value.active) {
            enqueue(applicationContext, session, local, round, RECORDING_SECONDS)
            return Result.success()
        }
        val page = try {
            ServerAfter(WhatNow.language(applicationContext)) { app.graph.api() }.call(session)
        } catch (e: IOException) {
            // It is in no project, it was deleted, or this account has no such page.
            if (Trouble.of(e) == Trouble.Gone || Trouble.of(e) == Trouble.ReadOnly) return Result.success()
            null
        }
        // Signed out while the server answered: the call is nobody's here.
        if (app.graph.settings.current().signIns != settings.signIns) return Result.success()
        when (page?.let { WhatNow.turn(it, memory.asks) } ?: Turn.Later) {
            // Started while the server answered.
            Turn.Ask -> if (RecordingService.live.value.active) {
                enqueue(applicationContext, session, local, round, RECORDING_SECONDS)
            } else {
                WhatNow.ask(
                    applicationContext,
                    session,
                    local,
                    isCall = page?.call?.isCall == true,
                    allowed = NotifyGate.allowed(app, NotifyCategory.TRANSCRIPTION),
                    signIn = settings.signIns
                )
            }

            Turn.Later -> if (round + 1 < MAX_ROUNDS) {
                enqueue(applicationContext, session, local, round + 1, if (round < QUICK_ROUNDS) QUICK_SECONDS else SLOW_SECONDS)
            }

            Turn.Never -> Unit
        }
        return Result.success()
    }

    companion object {
        private const val KEY_SESSION = "session"
        private const val KEY_LOCAL = "local"
        private const val KEY_ROUND = "round"
        private const val QUICK_SECONDS = 20L
        private const val SLOW_SECONDS = 60L
        private const val RECORDING_SECONDS = 120L
        private const val QUICK_ROUNDS = 15

        /** About three quarters of an hour: a long call is written down by then. */
        private const val MAX_ROUNDS = 55

        fun name(session: String) = "what-now:$session"

        fun enqueue(context: Context, session: String, localId: String?, round: Int = 0, seconds: Long = QUICK_SECONDS) {
            val request = OneTimeWorkRequestBuilder<WhatNowWorker>()
                .setInputData(workDataOf(KEY_SESSION to session, KEY_LOCAL to localId, KEY_ROUND to round))
                .setInitialDelay(seconds, TimeUnit.SECONDS)
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .build()
            WorkManager.getInstance(context).enqueueUniqueWork(name(session), ExistingWorkPolicy.REPLACE, request)
        }
    }
}
