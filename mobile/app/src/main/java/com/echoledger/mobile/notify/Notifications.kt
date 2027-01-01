package com.echoledger.mobile.notify

import android.Manifest
import android.annotation.SuppressLint
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.widget.RemoteViews
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.R
import com.echoledger.mobile.account.asSeenHere
import com.echoledger.mobile.account.isReadableHere
import com.echoledger.mobile.calls.DecisionTimeoutWorker
import com.echoledger.mobile.calls.SaveDecisionReceiver
import com.echoledger.mobile.core.NotifyCategory
import com.echoledger.mobile.core.ReadyProblem
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.recording.RunningCall
import com.echoledger.mobile.ui.formatDuration

/**
 * Notification channels and builders. Calm by default: the recording/armed notifications are low-importance and
 * silent; the post-call "Save this recording?" prompt appears only after a call and never makes sound.
 */
object Notifications {
    const val CHANNEL_RECORDING = "recording"

    /** Heads-up channel for the post-call question. Replaces the old "decisions" channel, whose importance could not be raised. */
    const val CHANNEL_DECISIONS = "decisions_headsup"
    private const val OLD_CHANNEL_DECISIONS = "decisions"

    /** An empty "Status" channel of earlier versions: nothing was ever posted to it (removed in v1.3). */
    const val OLD_CHANNEL_STATUS = "status"

    /** Activity of earlier versions in one channel; since v1.5 each kind has its own ([NotifyCategory]). */
    const val CHANNEL_ACTIVITY = NotifyCategory.OLD_ACTIVITY_CHANNEL

    /** Call capture & readiness (critical): recording calls stopped working (since v1.5, Phase 1C). */
    val CHANNEL_READINESS = NotifyCategory.READINESS.channelId
    const val ID_FOREGROUND = 1001

    /**
     * One channel per kind of notification ([NotifyCategory], since v1.5), plus the question after a call, which is part
     * of Recording but pops up. The old "Transcripts ready" channel is gone: what it carried has a channel of its own.
     * A kind switched off in the app's Settings → Notifications has no channel (since v2.1, P-133), so Android's own
     * settings never offer it as on; switched on again it comes back with the same id, and Android gives it back the
     * settings it had. Recording and Live Translate keep theirs ([channelFollowsSwitch]).
     *
     * One at a time with [followSwitches] and [switchKind]: channels being made again in the background (the first save,
     * a new language) never change one halfway through the person's switch.
     */
    @Synchronized
    fun createChannels(context: Context) {
        val manager = context.getSystemService(NotificationManager::class.java)
        val oldActivityBlocked = manager.getNotificationChannel(CHANNEL_ACTIVITY)?.importance == NotificationManager.IMPORTANCE_NONE
        removeChannel(manager, OLD_CHANNEL_DECISIONS)
        removeChannel(manager, OLD_CHANNEL_STATUS)
        removeChannel(manager, CHANNEL_ACTIVITY)
        val serverKinds = setOf(
            NotifyCategory.TRANSCRIPTION,
            NotifyCategory.ENHANCEMENT,
            NotifyCategory.UPLOADS,
            NotifyCategory.SHARING,
            NotifyCategory.ACCOUNT,
            NotifyCategory.USAGE,
            NotifyCategory.OTHER
        )
        // In the app language (re-made when it changes: Android keeps each channel's settings, only its name changes).
        val words = com.echoledger.mobile.notify.AppWords.resources(context)
        val settings = liveSettings(context)
        settings?.let { rememberOff(context, it.notifyOff.toSet()) }
        val goes = channelsOff(settings?.notifyOff?.toSet() ?: rememberedOff(context))
        // A channel Android refuses to delete (a foreground service still uses it) stays, and is tried again next time.
        val gone = NotifyCategory.entries.filter { it.key in goes && removeChannel(manager, it.channelId) }
        rememberDeleted(context, gone.map { it.key }.toSet())
        val channels = (NotifyCategory.entries - gone.toSet()).map { category ->
            // Someone who had switched off the old channel in Android's settings keeps those kinds off.
            channel(words, category, blocked = oldActivityBlocked && category in serverKinds)
        } + NotificationChannel(
            CHANNEL_DECISIONS,
            words.getString(R.string.c_decisions),
            NotificationManager.IMPORTANCE_HIGH
        ).apply {
            description = words.getString(R.string.c_decisions_d)
            setSound(null, null)
            enableVibration(false)
            lockscreenVisibility = Notification.VISIBILITY_PRIVATE
        }
        manager.createNotificationChannels(channels)
        // "After a call" (v2.1) only while its flag is on: it never shows in Android's settings for anyone else. Before
        // the settings have been read once it is left as it is; the first after-call notification makes it if needed.
        val flags = (context.applicationContext as? com.echoledger.mobile.EchoLedgerApp)?.graph?.liveSettings?.value
        when {
            flags == null -> Unit
            com.echoledger.mobile.calls.CallChoice.notifies(flags) -> manager.createNotificationChannel(AfterCallNotice.channel(words))
            else -> removeChannel(manager, AfterCallNotice.CHANNEL)
        }
    }

    /**
     * Deletes channel [id]; false when Android refused (a SecurityException while a foreground service's notification
     * is on it). Every channel the app deletes goes through here.
     */
    internal fun removeChannel(manager: NotificationManager, id: String): Boolean =
        runCatching { manager.deleteNotificationChannel(id) }.isSuccess

    /** [category]'s Android channel, named in [words]' language. */
    private fun channel(words: android.content.res.Resources, category: NotifyCategory, blocked: Boolean = false): NotificationChannel {
        val (name, line) = com.echoledger.mobile.notify.NoticeWords.channel(words, category)
        val importance = when (category.level) {
            NotifyCategory.Level.LOW -> NotificationManager.IMPORTANCE_LOW
            NotifyCategory.Level.DEFAULT -> NotificationManager.IMPORTANCE_DEFAULT
            NotifyCategory.Level.HIGH -> NotificationManager.IMPORTANCE_HIGH
        }
        return NotificationChannel(category.channelId, name, if (blocked) NotificationManager.IMPORTANCE_NONE else importance).apply {
            description = line
            lockscreenVisibility = Notification.VISIBILITY_PRIVATE
            if (category == NotifyCategory.RECORDING || category == NotifyCategory.LIVE_TRANSLATE) setShowBadge(false)
        }
    }

    /**
     * Whether the app's switch for [category] takes its Android channel away when off. Not Recording (it has no switch,
     * and the recording notification Android requires is on it) nor Live Translate (its running notification, which
     * Android requires too, is on its channel): their notices are still held back by [allows].
     */
    fun channelFollowsSwitch(category: NotifyCategory): Boolean =
        category != NotifyCategory.RECORDING && category != NotifyCategory.LIVE_TRANSLATE

    private const val CHANNEL_PREFS = "notify_channels"
    private const val OFF_KEYS = "off"
    private const val DELETED_KEYS = "deleted"

    private fun prefs(context: Context) = context.getSharedPreferences(CHANNEL_PREFS, Context.MODE_PRIVATE)

    /**
     * Every kind switched off in the app as last seen (Live Translate's too, whose channel stays): what [allows] holds
     * back before the settings have been read in this process.
     */
    private fun rememberedOff(context: Context): Set<String> = runCatching { prefs(context).getStringSet(OFF_KEYS, null)?.toSet() }
        .getOrNull().orEmpty()

    private fun rememberOff(context: Context, off: Set<String>) {
        runCatching { prefs(context).edit().putStringSet(OFF_KEYS, off).apply() }
    }

    /** The kinds whose channels the app has deleted, and Android let it. */
    private fun deletedChannels(context: Context): Set<String> = runCatching { prefs(context).getStringSet(DELETED_KEYS, null)?.toSet() }
        .getOrNull().orEmpty()

    private fun rememberDeleted(context: Context, kinds: Set<String>) {
        runCatching { prefs(context).edit().putStringSet(DELETED_KEYS, kinds).apply() }
    }

    /** Of the kinds switched off ([off]), those whose channels go. */
    private fun channelsOff(off: Set<String>): Set<String> =
        NotifyCategory.entries.filter { it.key in off && channelFollowsSwitch(it) }.map { it.key }.toSet()

    /**
     * The switches as read or saved ([settings]): every kind switched off is remembered for the next start, and the
     * channels are put in step with them when they are not (a delete Android refused is tried again here). Android is
     * asked too: channels being made again meanwhile (a new language, the first save) can bring one of them back.
     */
    @Synchronized
    fun followSwitches(context: Context, settings: com.echoledger.mobile.data.AppSettings) {
        val off = settings.notifyOff.toSet()
        rememberOff(context, off)
        val goes = channelsOff(off)
        val manager = context.getSystemService(NotificationManager::class.java)
        val back = NotifyCategory.entries.any { it.key in goes && manager.getNotificationChannel(it.channelId) != null }
        if (back || deletedChannels(context) != goes) createChannels(context)
    }

    /**
     * The person flipped [category]'s switch in the app to [on]: its channel goes or comes back at once (the settings are
     * saved after). Returns Android's page of the channel when it is to be on but Android still blocks it there: an app
     * can't unblock its own channel, the person can.
     */
    @Synchronized
    fun switchKind(context: Context, category: NotifyCategory, on: Boolean): Intent? {
        val manager = context.getSystemService(NotificationManager::class.java) ?: return null
        val off = (liveSettings(context)?.notifyOff?.toSet() ?: rememberedOff(context)).let {
            if (on) {
                it - category.key
            } else {
                it +
                    category.key
            }
        }
        rememberOff(context, off)
        if (channelFollowsSwitch(category)) {
            val deleted = deletedChannels(context)
            if (!on) {
                if (removeChannel(manager, category.channelId)) rememberDeleted(context, deleted + category.key)
            } else {
                // Android gives a channel made again with its id the settings it had, blocked ones too.
                if (manager.getNotificationChannel(category.channelId) == null) {
                    manager.createNotificationChannel(channel(com.echoledger.mobile.notify.AppWords.resources(context), category))
                }
                rememberDeleted(context, deleted - category.key)
            }
        }
        return if (on && !channelOn(context, category)) channelSettings(context, category) else null
    }

    /** The settings this process already holds (null before the first read, or with no app graph yet); never waits. */
    private fun liveSettings(context: Context): com.echoledger.mobile.data.AppSettings? {
        val app = context.applicationContext as? com.echoledger.mobile.EchoLedgerApp ?: return null
        val graph = runCatching { app.graph }.getOrNull() ?: return null
        // Never reads the store itself: the app reads the settings once, a moment after it starts (EchoLedgerApp).
        return graph.liveSettings.value
    }

    /**
     * Whether a notice of [category] may be posted now: [NotifyGate]'s rule (the kind's switch in Settings →
     * Notifications, and quiet hours unless it is critical) on the settings this process already holds, so it never
     * waits on the store and is safe on the main thread. Before they were ever read, only a kind remembered as switched
     * off is held back. Every notice of a kind with a switch is posted through here ([postAs]); Recording's are not
     * (it has no switch).
     */
    fun allows(context: Context, category: NotifyCategory, now: java.time.LocalTime = java.time.LocalTime.now()): Boolean {
        val settings = liveSettings(context) ?: return category.key !in rememberedOff(context)
        return NotifyGate.allowed(settings, category, now)
    }

    /** Whether [category]'s channel is gone, or is going (switched off a moment ago, its delete not run yet). */
    private fun channelGoing(context: Context, category: NotifyCategory): Boolean {
        val gone = context.getSystemService(NotificationManager::class.java)?.getNotificationChannel(category.channelId) == null
        return gone || category.key in channelsOff(liveSettings(context)?.notifyOff?.toSet() ?: rememberedOff(context))
    }

    /** Posts notice [id] of [category] when Android lets the app post and [allows] says so; false when it was not. */
    @SuppressLint("MissingPermission") // checked by canPost() first
    fun postAs(context: Context, category: NotifyCategory, id: Int, notification: () -> Notification): Boolean {
        if (!canPost(context) || !allows(context, category)) return false
        return runCatching { NotificationManagerCompat.from(context).notify(id, notification()) }.isSuccess
    }

    /** Whether Android shows [category] (the person may have switched its channel off in Android's own settings). */
    fun channelOn(context: Context, category: NotifyCategory): Boolean {
        val manager = context.getSystemService(NotificationManager::class.java) ?: return false
        if (!manager.areNotificationsEnabled()) return false
        return manager.getNotificationChannel(category.channelId)?.importance != NotificationManager.IMPORTANCE_NONE
    }

    /** Android's own page of one channel, where sound, vibration and pop-up are set. */
    fun channelSettings(context: Context, category: NotifyCategory): Intent =
        Intent(android.provider.Settings.ACTION_CHANNEL_NOTIFICATION_SETTINGS)
            .putExtra(android.provider.Settings.EXTRA_APP_PACKAGE, context.packageName)
            .putExtra(android.provider.Settings.EXTRA_CHANNEL_ID, category.channelId)
            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)

    fun canPost(context: Context): Boolean = Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU ||
        ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED

    /**
     * Whether a call's decision notification (its question, a choice's line, "Deleted · Undo") is really seen: allowed
     * (Android 13+), the app's notifications not switched off (any version), and its channel not blocked. Only then may
     * an Undo live there; otherwise it belongs on a screen of this process.
     */
    fun decisionsShow(context: Context, channel: String = CHANNEL_DECISIONS): Boolean {
        if (!canPost(context)) return false
        val manager = context.getSystemService(NotificationManager::class.java) ?: return false
        if (!manager.areNotificationsEnabled()) return false
        return manager.getNotificationChannel(channel)?.importance != NotificationManager.IMPORTANCE_NONE
    }

    /** Settings → Notifications → Test: one notification of that kind, marked as a test. */
    @SuppressLint("MissingPermission") // checked by canPost() first
    fun test(context: Context, category: NotifyCategory): Boolean {
        if (!canPost(context)) return false
        val (title, body) = com.echoledger.mobile.notify.NoticeWords.test(
            com.echoledger.mobile.notify.AppWords.resources(context),
            category
        )
        val builder = NotificationCompat.Builder(context, category.channelId)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(title)
            .setContentText(body)
            .setSubText(com.echoledger.mobile.notify.NoticeWords.say(context, "Test"))
            .setAutoCancel(true)
            .setContentIntent(openApp(context))
            .setTimeoutAfter(TEST_TIMEOUT_MS)
        return runCatching { NotificationManagerCompat.from(context).notify(TEST_ID + category.ordinal, builder.build()) }.isSuccess
    }

    private const val TEST_ID = 7_500
    private const val TEST_TIMEOUT_MS = 60_000L
    private const val READINESS_ID = 7_440

    /**
     * The critical alert (since v1.5, Phase 1C A3): recording calls just stopped working. It pops up with sound, comes
     * through in quiet hours, says what broke, and its button is the one-tap fix (it opens the Ready check).
     */
    fun readinessAlert(context: Context, problem: ReadyProblem) {
        // In the app language: Setup & health's words for the problem (English: the Ready check's own).
        val (title, text, fix) = com.echoledger.mobile.notify.NoticeWords.readiness(context, problem)
        val builder = NotificationCompat.Builder(context, CHANNEL_READINESS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(title)
            .setContentText(text)
            .setStyle(NotificationCompat.BigTextStyle().bigText(text))
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setCategory(NotificationCompat.CATEGORY_ERROR)
            .setOnlyAlertOnce(true)
            .setAutoCancel(true)
            .setContentIntent(openReady(context))
        problem.fix?.let { builder.addAction(0, fix ?: it.label, openReady(context, it.name)) }
        postAs(context, NotifyCategory.READINESS, READINESS_ID) { builder.build() }
    }

    /** A5: a kept call recorded only your voice; says why, and opens the Ready check. */
    fun onlyYourVoice(context: Context, why: String) {
        val builder = NotificationCompat.Builder(context, CHANNEL_READINESS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, "Only your voice was recorded"))
            .setContentText(com.echoledger.mobile.notify.NoticeWords.say(context, why))
            .setStyle(NotificationCompat.BigTextStyle().bigText(com.echoledger.mobile.notify.NoticeWords.say(context, why)))
            .setAutoCancel(true)
            .setContentIntent(openReady(context))
        postAs(context, NotifyCategory.READINESS, ONE_SIDED_ID) { builder.build() }
    }

    private const val ONE_SIDED_ID = 7_441

    /**
     * "Help on every call automatically" couldn't start Call Assistant on a call: said once, calmly, with why ([line]);
     * the call records all the same.
     */
    fun everyCallOff(context: Context, line: String) {
        val words = com.echoledger.mobile.notify.AppWords.resources(context)
        val title = com.echoledger.mobile.notify.NoticeWords.drawn(words, words.getString(R.string.ca_every_call_off))
        val text = com.echoledger.mobile.notify.NoticeWords.drawn(words, line)
        val builder = NotificationCompat.Builder(context, NotifyCategory.USAGE.channelId)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(title)
            .setContentText(text)
            .setStyle(NotificationCompat.BigTextStyle().bigText(text))
            .setAutoCancel(true)
            .setContentIntent(openApp(context))
            .ofAccount()
        postAs(context, NotifyCategory.USAGE, EVERY_CALL_ID) { builder.build() }
    }

    private const val EVERY_CALL_ID = 7_451

    fun cancelReadinessAlert(context: Context) {
        NotificationManagerCompat.from(context).cancel(READINESS_ID)
    }

    /** Opens the Ready check; with [fix], the app runs that fix as it opens. */
    private fun openReady(context: Context, fix: String? = null): PendingIntent = PendingIntent.getActivity(
        context,
        if (fix == null) 40 else 41,
        Intent(context, MainActivity::class.java)
            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
            .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_READY)
            .apply { fix?.let { putExtra(MainActivity.EXTRA_FIX, it) } },
        PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
    )

    private fun openApp(context: Context): PendingIntent = PendingIntent.getActivity(
        context,
        0,
        Intent(context, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP),
        PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
    )

    /** Notification-action start of the recording service: a guaranteed background-start exemption for mic FGS. */
    fun serviceAction(context: Context, action: String, requestCode: Int): PendingIntent = PendingIntent.getForegroundService(
        context,
        requestCode,
        RecordingService.intent(context, action, from = "notification"),
        PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
    )

    /**
     * The recording notification mirrors the control pill (since v1.3): "Recording call with Omar" with a running clock,
     * and Pause · Stop · Captions · Discard (four buttons, so they sit in a custom row; Android shows three actions).
     * A tap opens the Live view in the app. [discarding]: the 8-second undo of Discard now is running.
     */
    fun recording(
        context: Context,
        /** "Recording call with Omar"; drawn without the name while somebody else is here than it began under ([RunningCall]). */
        title: String,
        detail: String,
        paused: Boolean = false,
        startedAtMs: Long? = null,
        discarding: Boolean = false,
        /** A call recording: no delete button (the app asks first), only Undo while a delete runs; else Discard. */
        call: Boolean = false,
        /** The Call Assistant's one action by its state (V23-10), on its own row; null: none. */
        assist: com.echoledger.mobile.assist.AssistQuickStart.NoticeAction? = null
    ): Notification {
        @Suppress("NAME_SHADOWING") // the name is left out of everything below
        val title = if (title.startsWith(CALL_WITH) && !RunningCall.namesCaller.value) CALL else title
        // A call's recording is deleted only in the app, after a question (one tap from Stop here was too easy); while
        // a delete runs, its Undo shows here too. A recording by hand keeps Discard, with its Undo.
        val deleteShown = !call || discarding
        val deleteWord = com.echoledger.mobile.notify.AppWords.resources(context).let {
            if (call) {
                com.echoledger.mobile.notify.NoticeWords.drawn(
                    it,
                    it.getString(if (discarding) R.string.cc_undo else R.string.cc_pill_stop_delete)
                )
            } else {
                com.echoledger.mobile.notify.NoticeWords.say(context, if (discarding) "Undo discard" else "Discard")
            }
        }
        val buttons = RemoteViews(context.packageName, R.layout.notification_recording_actions).apply {
            setTextViewText(R.id.rec_title, com.echoledger.mobile.notify.NoticeWords.say(context, if (paused) "Paused · $title" else title))
            setTextViewText(R.id.rec_detail, com.echoledger.mobile.notify.NoticeWords.say(context, detail))
            setTextViewText(R.id.rec_pause, com.echoledger.mobile.notify.NoticeWords.say(context, if (paused) "Resume" else "Pause"))
            setOnClickPendingIntent(
                R.id.rec_pause,
                serviceAction(context, if (paused) RecordingService.ACTION_RESUME else RecordingService.ACTION_PAUSE, 14)
            )
            setTextViewText(R.id.rec_stop, com.echoledger.mobile.notify.NoticeWords.say(context, "Stop"))
            setTextViewText(R.id.rec_captions, com.echoledger.mobile.notify.NoticeWords.say(context, "Captions"))
            setOnClickPendingIntent(R.id.rec_stop, serviceAction(context, RecordingService.ACTION_STOP, 11))
            setOnClickPendingIntent(R.id.rec_captions, serviceAction(context, RecordingService.ACTION_CAPTIONS, 16))
            setTextViewText(
                R.id.rec_discard,
                deleteWord
            )
            setOnClickPendingIntent(
                R.id.rec_discard,
                serviceAction(context, if (discarding) RecordingService.ACTION_UNDO_DISCARD else RecordingService.ACTION_DISCARD_NOW, 17)
            )
            if (!deleteShown) setViewVisibility(R.id.rec_discard, android.view.View.GONE)
            if (assist != null) {
                val res = com.echoledger.mobile.notify.AppWords.resources(context)
                val words = res.getString(
                    if (assist == com.echoledger.mobile.assist.AssistQuickStart.NoticeAction.ShowCard) {
                        R.string.cv2_notify_show_card
                    } else {
                        R.string.cv2_notify_get_help
                    }
                )
                setTextViewText(R.id.rec_assist, com.echoledger.mobile.notify.NoticeWords.drawn(res, words))
                setOnClickPendingIntent(R.id.rec_assist, assistAction(context))
                setViewVisibility(R.id.rec_assist, android.view.View.VISIBLE)
            }
        }
        // This view is the app's own layout: its text follows Settings › Appearance's text size (Android's own templates
        // can't; they keep the phone's).
        // In sp, so the phone's own font size still applies when the shade draws it (a later font change too).
        recordingTextSize(context)?.let { scale ->
            recordingTextSp(context).forEach { (id, sp) ->
                buttons.setTextViewTextSize(
                    id,
                    android.util.TypedValue.COMPLEX_UNIT_SP,
                    sp * scale
                )
            }
        }
        // In Urdu the view reads right to left on any phone: the title and detail at the right, Pause on the right.
        if (com.echoledger.mobile.notify.NoticeWords.isUrdu(com.echoledger.mobile.notify.AppWords.resources(context))) {
            buttons.setInt(R.id.rec_root, "setLayoutDirection", android.view.View.LAYOUT_DIRECTION_RTL)
        }
        return NotificationCompat.Builder(context, CHANNEL_RECORDING)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, if (paused) "Paused · $title" else title))
            .setContentText(com.echoledger.mobile.notify.NoticeWords.say(context, detail))
            .setStyle(NotificationCompat.DecoratedCustomViewStyle())
            .setCustomBigContentView(buttons)
            .setCustomHeadsUpContentView(buttons)
            .apply {
                // A running clock while recording (the system ticks it; nothing is re-posted every second).
                if (startedAtMs != null && !paused) {
                    setWhen(startedAtMs)
                    setShowWhen(true)
                    setUsesChronometer(true)
                }
            }
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .setCategory(NotificationCompat.CATEGORY_SERVICE)
            .setForegroundServiceBehavior(NotificationCompat.FOREGROUND_SERVICE_IMMEDIATE)
            .setContentIntent(openLive(context))
            .addAction(
                0,
                com.echoledger.mobile.notify.NoticeWords.say(context, if (paused) "Resume" else "Pause"),
                serviceAction(context, if (paused) RecordingService.ACTION_RESUME else RecordingService.ACTION_PAUSE, 14)
            )
            .addAction(
                0,
                com.echoledger.mobile.notify.NoticeWords.say(context, "Stop"),
                serviceAction(context, RecordingService.ACTION_STOP, 11)
            )
            .apply {
                if (deleteShown) {
                    addAction(
                        0,
                        deleteWord,
                        serviceAction(
                            context,
                            if (discarding) RecordingService.ACTION_UNDO_DISCARD else RecordingService.ACTION_DISCARD_NOW,
                            17
                        )
                    )
                }
            }
            .build()
    }

    private const val CALL = "Recording call"
    private const val CALL_WITH = "$CALL with "

    /**
     * Somebody else is here than the person a call that still runs began under: its notice loses the caller's name at once, and
     * nothing else of it changes. The recording service, which is not asked, draws it without the name from then on.
     */
    internal fun recordingNamesNobody(context: Context) {
        val pill = RecordingService.pillState.value
        if (pill.who == null) return
        runCatching {
            val manager = context.getSystemService(NotificationManager::class.java)
            val notice = manager.activeNotifications.firstOrNull { it.id == ID_FOREGROUND }?.notification ?: return
            val title = com.echoledger.mobile.notify.NoticeWords.say(context, if (pill.paused) "Paused · $CALL" else CALL)
            notice.extras.putCharSequence(NotificationCompat.EXTRA_TITLE, title)
            @Suppress("DEPRECATION")
            listOfNotNull(notice.bigContentView, notice.headsUpContentView).forEach { it.setTextViewText(R.id.rec_title, title) }
            manager.notify(ID_FOREGROUND, notice)
        }
    }

    /**
     * The Call Assistant's action: the service starts it (or shows its card) over the call, which needs the card's
     * permission to draw over other apps; without it the Assistant page opens, where the person allows it.
     */
    internal fun assistAction(context: Context): PendingIntent = if (android.provider.Settings.canDrawOverlays(context)) {
        serviceAction(context, RecordingService.ACTION_ASSIST, 19)
    } else {
        PendingIntent.getActivity(
            context,
            20,
            Intent(context, MainActivity::class.java)
                .setFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
                .putExtra(MainActivity.EXTRA_OPEN, com.echoledger.mobile.shortcuts.AppShortcuts.OPEN_ASSIST),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )
    }

    /** The recording view's texts, each scaled by the person's text size. */
    internal val RECORDING_TEXT_IDS =
        listOf(R.id.rec_title, R.id.rec_detail, R.id.rec_pause, R.id.rec_stop, R.id.rec_captions, R.id.rec_discard, R.id.rec_assist)

    private class TextSp(val config: android.content.res.Configuration, val sp: Map<Int, Float>)

    @Volatile private var textSp: TextSp? = null

    /**
     * The recording view's text sizes in sp as its layout's styles give them (the notification styles): the layout
     * inflated once per configuration and read, never assumed; at font size 1, as Android adds the phone's font size again.
     */
    internal fun recordingTextSp(context: Context): Map<Int, Float> {
        val config = context.resources.configuration
        textSp?.takeIf { it.config == config }?.let { return it.sp }
        // Read at the phone's font size 1 (sp = px / density there; Android scales larger fonts non-linearly).
        val plain = context.createConfigurationContext(android.content.res.Configuration(config).apply { fontScale = 1f })
        val view = android.view.LayoutInflater.from(plain).inflate(R.layout.notification_recording_actions, null)
        val density = plain.resources.displayMetrics.density
        val sp = RECORDING_TEXT_IDS.associateWith { view.findViewById<android.widget.TextView>(it).textSize / density }
        textSp = TextSp(android.content.res.Configuration(config), sp)
        return sp
    }

    /** Settings › Appearance's text size for the recording view; null at the phone's own size (the layout's styles stay). */
    internal fun recordingTextSize(context: Context): Float? {
        val size = (context.applicationContext as? com.echoledger.mobile.EchoLedgerApp)?.graph?.liveSettings?.value?.textSize
        return com.echoledger.mobile.ui.v2.shell.AppLook.scale(size ?: "system").takeIf { it != 1f }
    }

    /** Opens the app on the Live view of the recording in progress (the Record tab). */
    private fun openLive(context: Context): PendingIntent = PendingIntent.getActivity(
        context,
        18,
        Intent(context, MainActivity::class.java)
            .setFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
            .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_LIVE),
        PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
    )

    /** Auto-record on; [ready] false: the capture helper is not running, so calls would not be recorded. */
    fun armed(
        context: Context,
        ready: Boolean = true,
        /** After each call ([com.echoledger.mobile.calls.CallChoice]): Don't record calls says that nothing is recorded. */
        afterEachCall: String = com.echoledger.mobile.calls.CallChoice.ASK
    ): Notification {
        val off = afterEachCall == com.echoledger.mobile.calls.CallChoice.OFF
        return NotificationCompat.Builder(context, CHANNEL_RECORDING)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(
                com.echoledger.mobile.notify.NoticeWords.say(
                    context,
                    when {
                        // Since 2.0.5: Don't record calls never reads as if calls were being recorded.
                        off -> "Automatic call recording is off"

                        ready -> "Ready to record WhatsApp calls"

                        else -> "Call capture isn't ready — tap to fix"
                    }
                )
            )
            .setContentText(
                com.echoledger.mobile.notify.NoticeWords.say(
                    context,
                    when {
                        off -> "After each call: Don't record calls."

                        !ready -> "Start Shizuku (or run the setup command), then open Setup."

                        afterEachCall == com.echoledger.mobile.calls.CallChoice.ASK ->
                            "Calls are recorded automatically; you decide after each call."

                        else -> "Calls are recorded and kept automatically."
                    }
                )
            )
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .setSilent(true)
            .setCategory(NotificationCompat.CATEGORY_SERVICE)
            .setForegroundServiceBehavior(NotificationCompat.FOREGROUND_SERVICE_IMMEDIATE)
            .setContentIntent(openApp(context))
            .addAction(
                0,
                com.echoledger.mobile.notify.NoticeWords.say(context, "Record now"),
                serviceAction(context, RecordingService.ACTION_TOGGLE, 12)
            )
            .addAction(
                0,
                com.echoledger.mobile.notify.NoticeWords.say(context, "Turn off"),
                serviceAction(context, RecordingService.ACTION_DISARM, 13)
            )
            .build()
    }

    /**
     * The after-call question when the card cannot be drawn (A2.7; words since 2.0.5 from docs/v2/copy/call-choice.md):
     * Transcribe, Save audio only and Delete, with the same preview as the desktop review card. Never shown before or
     * during a call. Nobody choosing keeps the audio only after [DecisionTimeoutWorker.WINDOW_SECONDS].
     */
    fun showSaveDecision(context: Context, call: LocalRecording, clientName: String?) {
        val rec = call.asSeenHere(context)
        fun decision(keep: Boolean, transcribe: Boolean?, code: Int) = PendingIntent.getBroadcast(
            context,
            code,
            Intent(context, SaveDecisionReceiver::class.java)
                .setAction(if (keep) SaveDecisionReceiver.ACTION_KEEP else SaveDecisionReceiver.ACTION_DISCARD)
                .putExtra(SaveDecisionReceiver.EXTRA_ID, rec.id)
                .apply { transcribe?.let { putExtra(SaveDecisionReceiver.EXTRA_TRANSCRIBE, it) } },
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
        )
        // In the app language; the person's own words (names, the project) go in as they are.
        val words = com.echoledger.mobile.notify.AppWords.resources(context)
        val project = clientName?.takeIf { call.isReadableHere(context) }
        val text = com.echoledger.mobile.notify.NoticeWords.drawn(words, decisionText(words, rec, project))
        fun choice(id: Int) = com.echoledger.mobile.notify.NoticeWords.drawn(words, words.getString(id))
        val public = NotificationCompat.Builder(context, CHANNEL_DECISIONS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, "Save this recording?"))
            .build()
        val builder = NotificationCompat.Builder(context, CHANNEL_DECISIONS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, "Save this recording?"))
            .setContentText(text)
            .setCategory(NotificationCompat.CATEGORY_REMINDER)
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
            .setPublicVersion(public)
            .setOnlyAlertOnce(true)
            .setSilent(true)
            .setAutoCancel(true)
            .setContentIntent(openPending(context))
            .addAction(0, choice(R.string.cc_transcribe), decision(true, true, rec.id.hashCode()))
            .addAction(0, choice(R.string.cc_save_audio_only), decision(true, false, rec.id.hashCode() + 3))
            .addAction(0, choice(R.string.cc_delete), decision(false, null, rec.id.hashCode() + 1))
        firstCaptionLine(words, rec.liveSegments)?.let { line ->
            builder.setStyle(NotificationCompat.BigTextStyle().bigText("$text\n$line"))
        }
        builder.setTimeoutAfter(DecisionTimeoutWorker.WINDOW_SECONDS * 1000).ofAccount()
        // Android 13+ needs the notification permission; without it the question is in the app's Record tab only.
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) {
            return
        }
        runCatching { NotificationManagerCompat.from(context).notify(rec.id.hashCode(), builder.build()) }
    }

    /**
     * "Saved · Call with Omar · 4:12" with Undo (since v1.5, a call kept automatically, when the chip cannot be shown):
     * quiet, gone after the same 6 s the upload waits.
     */
    fun savedWithUndo(context: Context, call: LocalRecording) {
        val rec = call.asSeenHere(context)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) {
            return
        }
        val undo = PendingIntent.getBroadcast(
            context,
            rec.id.hashCode() + 2,
            Intent(context, SaveDecisionReceiver::class.java)
                .setAction(SaveDecisionReceiver.ACTION_UNDO)
                .putExtra(SaveDecisionReceiver.EXTRA_ID, rec.id),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
        )
        val duration = com.echoledger.mobile.ui.formatDuration(rec.durationMs).ifEmpty { "0:00" }
        val builder = NotificationCompat.Builder(context, CHANNEL_DECISIONS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            // The title as the person named it, or the app's words for the call, in the app language.
            .setContentTitle(
                com.echoledger.mobile.notify.AppWords.resources(context).let {
                    com.echoledger.mobile.notify.NoticeWords.drawn(it, it.getString(R.string.n_saved, recordingTitle(it, rec), duration))
                }
            )
            .setCategory(NotificationCompat.CATEGORY_STATUS)
            .setPriority(NotificationCompat.PRIORITY_DEFAULT)
            .setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
            .setPublicVersion(
                NotificationCompat.Builder(
                    context,
                    CHANNEL_DECISIONS
                ).setSmallIcon(
                    R.drawable.ic_stat_rec
                ).setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, "Call saved")).build()
            )
            .setSilent(true)
            .setAutoCancel(true)
            .setTimeoutAfter(com.echoledger.mobile.overlay.DecisionPopup.DONE_MS)
            .setContentIntent(openApp(context))
            .addAction(0, com.echoledger.mobile.notify.NoticeWords.say(context, "Undo"), undo)
            .ofAccount()
        runCatching { NotificationManagerCompat.from(context).notify(rec.id.hashCode(), builder.build()) }
    }

    /**
     * "Deleted · Call with Omar · 4:12" with Undo (since v1.8.1, bug P-006), in place of the question after its
     * Delete: quiet, gone after the 5 s the file waits for ([com.echoledger.mobile.calls.Decisions.discardLater]).
     * False when it could not be posted (no permission, or Android refused it): then nobody can see this Undo.
     */
    @SuppressLint("MissingPermission") // checked by canPost() first
    fun discardedWithUndo(
        context: Context,
        call: LocalRecording,
        /** How long it stays: the time its file waits, less the delete's slack. */
        timeoutMs: Long = com.echoledger.mobile.overlay.DecisionPopup.DISCARDED_MS,
        /** The channel of the notification it replaces (v2.1: "After a call" for the after-call notification's Delete). */
        channel: String = CHANNEL_DECISIONS
    ): Boolean {
        if (!decisionsShow(context, channel)) return false
        val rec = call.asSeenHere(context)
        val undo = PendingIntent.getBroadcast(
            context,
            rec.id.hashCode() + 3,
            Intent(context, SaveDecisionReceiver::class.java)
                .setAction(SaveDecisionReceiver.ACTION_UNDO_DISCARD)
                .putExtra(SaveDecisionReceiver.EXTRA_ID, rec.id),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
        )
        val duration = com.echoledger.mobile.ui.formatDuration(rec.durationMs).ifEmpty { "0:00" }
        val builder = NotificationCompat.Builder(context, channel)
            .setSmallIcon(R.drawable.ic_stat_rec)
            // The title as the person named it, or the app's words for the call, in the app language.
            .setContentTitle(
                com.echoledger.mobile.notify.AppWords.resources(context).let {
                    com.echoledger.mobile.notify.NoticeWords.drawn(
                        it,
                        it.getString(R.string.n_discarded, recordingTitle(it, rec), duration)
                    )
                }
            )
            .setCategory(NotificationCompat.CATEGORY_STATUS)
            .setPriority(NotificationCompat.PRIORITY_DEFAULT)
            .setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
            .setPublicVersion(
                NotificationCompat.Builder(
                    context,
                    channel
                ).setSmallIcon(
                    R.drawable.ic_stat_rec
                ).setContentTitle(
                    com.echoledger.mobile.notify.AppWords.resources(context).let {
                        com.echoledger.mobile.notify.NoticeWords.drawn(it, it.getString(R.string.cc_done_deleted))
                    }
                ).build()
            )
            .setSilent(true)
            .setAutoCancel(true)
            .setTimeoutAfter(timeoutMs)
            .setContentIntent(openApp(context))
            .addAction(0, com.echoledger.mobile.notify.NoticeWords.say(context, "Undo"), undo)
            .ofAccount()
        return runCatching { NotificationManagerCompat.from(context).notify(rec.id.hashCode(), builder.build()) }.isSuccess
    }

    /**
     * A choice made on the after-call card, confirmed in place of the call's after-call notification when the app is not
     * on screen (v2.1, I-05; never a floating window): "Transcribing…" or "Saved as audio" (with Transcribe), the call
     * and its length, and Undo, which asks about the call again. Quiet, and gone after [timeoutMs]: the time its upload
     * waits, so Undo always finds the call. False when it could not be posted.
     */
    @SuppressLint("MissingPermission") // checked by canPost() first
    fun choiceLine(context: Context, call: LocalRecording, transcribe: Boolean, timeoutMs: Long): Boolean {
        if (!decisionsShow(context)) return false
        val rec = call.asSeenHere(context)
        val words = com.echoledger.mobile.notify.AppWords.resources(context)
        fun said(id: Int) = com.echoledger.mobile.notify.NoticeWords.drawn(words, words.getString(id))
        val undo = PendingIntent.getBroadcast(
            context,
            rec.id.hashCode() + 4,
            Intent(context, SaveDecisionReceiver::class.java)
                .setAction(SaveDecisionReceiver.ACTION_UNDO_CHOICE)
                .putExtra(SaveDecisionReceiver.EXTRA_ID, rec.id),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
        )
        val title = said(if (transcribe) R.string.cc_done_transcribing else R.string.cc_done_audio)
        val duration = com.echoledger.mobile.ui.formatDuration(rec.durationMs).ifEmpty { "0:00" }
        val line = words.getString(R.string.n_call_line, recordingTitle(words, rec), duration)
        val publicLine = NotificationCompat.Builder(context, CHANNEL_DECISIONS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(title)
            .build()
        val builder = NotificationCompat.Builder(context, CHANNEL_DECISIONS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(title)
            // The title as the person named it, or the app's words for the call, in the app language.
            .setContentText(com.echoledger.mobile.notify.NoticeWords.drawn(words, line))
            .setCategory(NotificationCompat.CATEGORY_STATUS)
            .setPriority(NotificationCompat.PRIORITY_DEFAULT)
            .setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
            // On the lock screen only what happened, never who the call was with.
            .setPublicVersion(publicLine)
            .setSilent(true)
            .setAutoCancel(true)
            .setTimeoutAfter(timeoutMs)
            .setContentIntent(openApp(context))
            .ofAccount()
        if (!transcribe) {
            val transcribeNow = PendingIntent.getBroadcast(
                context,
                rec.id.hashCode() + 5,
                Intent(context, SaveDecisionReceiver::class.java)
                    .setAction(SaveDecisionReceiver.ACTION_KEEP)
                    .putExtra(SaveDecisionReceiver.EXTRA_ID, rec.id)
                    .putExtra(SaveDecisionReceiver.EXTRA_TRANSCRIBE, true),
                PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
            )
            builder.addAction(0, said(R.string.cc_transcribe), transcribeNow)
        }
        builder.addAction(0, said(R.string.cc_undo), undo)
        return runCatching { NotificationManagerCompat.from(context).notify(rec.id.hashCode(), builder.build()) }.isSuccess
    }

    /**
     * Back-to-back calls kept together as audio only, when the app is not on screen (v2.1, I-05): "3 calls saved as
     * audio" with Review (the Library), one notification for the whole group, updated in place as calls join it, gone
     * after [timeoutMs].
     */
    @SuppressLint("MissingPermission") // checked by canPost() first
    fun groupedLine(context: Context, count: Int, timeoutMs: Long): Boolean {
        if (!decisionsShow(context)) return false
        val words = com.echoledger.mobile.notify.AppWords.resources(context)
        val title = com.echoledger.mobile.notify.NoticeWords.drawn(words, words.getString(R.string.cc_grouped_audio, count))
        val review = openLibrary(context)
        val builder = NotificationCompat.Builder(context, CHANNEL_DECISIONS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(title)
            .setCategory(NotificationCompat.CATEGORY_STATUS)
            .setPriority(NotificationCompat.PRIORITY_DEFAULT)
            .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
            .setOnlyAlertOnce(true)
            .setSilent(true)
            .setAutoCancel(true)
            .setTimeoutAfter(timeoutMs)
            .setContentIntent(review)
            .addAction(0, com.echoledger.mobile.notify.NoticeWords.drawn(words, words.getString(R.string.cc_grouped_review)), review)
            .ofAccount()
        return runCatching { NotificationManagerCompat.from(context).notify(GROUPED_ID, builder.build()) }.isSuccess
    }

    fun cancelGrouped(context: Context) {
        NotificationManagerCompat.from(context).cancel(GROUPED_ID)
    }

    /** The grouped calls' notification: one for the group, whichever calls are in it. */
    const val GROUPED_ID = 7_442

    private fun openLibrary(context: Context): PendingIntent = PendingIntent.getActivity(
        context,
        42,
        Intent(context, MainActivity::class.java)
            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
            .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_LIBRARY),
        PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
    )

    /** A call started while the capture helper is not running: say so during the call, with the way to fix it. */
    fun captureNotReady(context: Context) {
        val text = "This call is not being recorded because the capture helper is not running. Tap to open Setup and start it."
        val builder = NotificationCompat.Builder(context, CHANNEL_READINESS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, "Call capture isn't ready — tap to fix"))
            .setContentText(com.echoledger.mobile.notify.NoticeWords.say(context, text))
            .setStyle(NotificationCompat.BigTextStyle().bigText(com.echoledger.mobile.notify.NoticeWords.say(context, text)))
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setAutoCancel(true)
            .setContentIntent(openSetup(context))
        postAs(context, NotifyCategory.READINESS, NOT_READY_ID) { builder.build() }
    }

    /**
     * A recording that captured no sound is dropped: tell the person why, and where to look. [reason]: what the capture
     * helper reported, when it said anything (shown so the cause can be fixed).
     */
    fun noAudio(context: Context, reason: String? = null, callNotRecorded: Boolean = false) {
        // Each sentence in the app language (they are joined by a space, not said as one line).
        val first = if (callNotRecorded) "This call could not be recorded." else "The recording had no sound, so it was not kept."
        val text = listOfNotNull(first, reason?.let { "Reason: $it" }, "Open Setup, Call capture and restart the helper, then test a call.")
            .joinToString(" ") { com.echoledger.mobile.notify.NoticeWords.say(context, it) }
        val builder = NotificationCompat.Builder(context, CHANNEL_READINESS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(
                com.echoledger.mobile.notify.NoticeWords.say(context, if (callNotRecorded) "Call not recorded" else "No audio was captured")
            )
            .setContentText(com.echoledger.mobile.notify.NoticeWords.say(context, text))
            .setStyle(NotificationCompat.BigTextStyle().bigText(com.echoledger.mobile.notify.NoticeWords.say(context, text)))
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setAutoCancel(true)
            .setContentIntent(openSetup(context))
        postAs(context, NotifyCategory.READINESS, NO_AUDIO_ID) { builder.build() }
    }

    private const val NO_AUDIO_ID = 7_431

    /** A recording could not be saved when it was stopped (a full phone, usually): its sound is kept and tried again. */
    fun notSavedYet(context: Context) {
        val text = com.echoledger.mobile.notify.NoticeWords.say(
            context,
            "This phone may be full. The sound is kept on it, and EchoLedger tries again by itself."
        )
        val builder = NotificationCompat.Builder(context, CHANNEL_READINESS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, "Recording not saved yet"))
            .setContentText(text)
            .setStyle(NotificationCompat.BigTextStyle().bigText(text))
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setAutoCancel(true)
            .setContentIntent(openLibrary(context))
        postAs(context, NotifyCategory.READINESS, NOT_SAVED_ID) { builder.build() }
    }

    /** Every recording that waited is saved: the notice goes. */
    fun savedAfterAll(context: Context) {
        runCatching { NotificationManagerCompat.from(context).cancel(NOT_SAVED_ID) }
    }

    private const val NOT_SAVED_ID = 7_444

    /** A recording ended by itself (the microphone, the helper or the phone gave up): what it has is kept. */
    fun stoppedEarly(context: Context) = recordingEnded(
        context,
        "Recording stopped early",
        "The sound stopped coming in. What was recorded until then is kept. To go on, start a new recording.",
        openLibrary(context)
    )

    /** This phone could not write any of a recording's sound: there is nothing to keep. */
    fun nothingRecorded(context: Context) = recordingEnded(
        context,
        "Nothing was recorded",
        "This phone could not write the sound. Restart the phone, then try again.",
        openSetup(context)
    )

    private fun recordingEnded(context: Context, title: String, words: String, opens: PendingIntent) {
        val text = com.echoledger.mobile.notify.NoticeWords.say(context, words)
        val builder = NotificationCompat.Builder(context, CHANNEL_READINESS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, title))
            .setContentText(text)
            .setStyle(NotificationCompat.BigTextStyle().bigText(text))
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setAutoCancel(true)
            .setContentIntent(opens)
        postAs(context, NotifyCategory.READINESS, RECORDING_ENDED_ID) { builder.build() }
    }

    private const val RECORDING_ENDED_ID = 7_445

    /**
     * The Phone app recorded a call, but the phone does not say which app made the file (since v1.8, 0.3): it waits for
     * the person in Settings, where they import it or not. Quiet; a tap opens that page.
     */
    fun phoneAppRecordingToCheck(context: Context, callAtMs: Long) {
        val time = java.time.format.DateTimeFormatter.ofPattern("HH:mm").withZone(java.time.ZoneId.systemDefault())
            .format(java.time.Instant.ofEpochMilli(callAtMs))
        val text = "Your call at $time: the phone doesn't say which app made its recording file. " +
            "Open Settings to import it if it is that call's."
        val open = PendingIntent.getActivity(
            context,
            TO_CHECK_ID,
            Intent(context, MainActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
                .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_SETTINGS_PREFIX + "calls"),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
        )
        val builder = NotificationCompat.Builder(context, CHANNEL_READINESS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, "Import the Phone app's recording?"))
            .setContentText(com.echoledger.mobile.notify.NoticeWords.say(context, text))
            .setStyle(NotificationCompat.BigTextStyle().bigText(com.echoledger.mobile.notify.NoticeWords.say(context, text)))
            .setAutoCancel(true)
            .setContentIntent(open)
        postAs(context, NotifyCategory.READINESS, TO_CHECK_ID) { builder.build() }
    }

    private const val TO_CHECK_ID = 7_437

    /**
     * Call recordings brought in from the Phone app without the after-call card (since v1.8 0.3: a call or recording was
     * live, or the calls ended a while ago): one quiet notification, adding up while it is still showing. They are kept:
     * on "Ask me" one nobody answers is kept 10 s later (the rule for an unanswered question), and none is asked here.
     */
    @SuppressLint("MissingPermission") // checked by canPost() first
    fun phoneAppImported(context: Context, count: Int) {
        if (!canPost(context) || count <= 0) return
        val prefs = context.getSharedPreferences("phone_app_recordings", Context.MODE_PRIVATE)
        val showing = runCatching {
            context.getSystemService(android.app.NotificationManager::class.java).activeNotifications.any { it.id == IMPORTED_ID }
        }.getOrDefault(false)
        val total = count + if (showing) prefs.getInt(IMPORTED_COUNT, 0) else 0
        prefs.edit().putInt(IMPORTED_COUNT, total).apply()
        val title = if (total == 1) "Call recording brought in" else "$total call recordings brought in"
        val text = "From the Phone app. They're in your Library."
        val builder = NotificationCompat.Builder(context, NotifyCategory.RECORDING.channelId)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, title))
            .setContentText(com.echoledger.mobile.notify.NoticeWords.say(context, text))
            .setCategory(NotificationCompat.CATEGORY_STATUS)
            .setPriority(NotificationCompat.PRIORITY_LOW)
            .setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
            .setSilent(true)
            .setAutoCancel(true)
            .setContentIntent(openApp(context))
        runCatching { NotificationManagerCompat.from(context).notify(IMPORTED_ID, builder.build()) }
    }

    private const val IMPORTED_ID = 7_438

    /**
     * The Phone app's two-sided copy of a call EchoLedger already kept with your voice only (since v1.8 0.3): it waits in
     * Record for the person, quietly, so the call is never transcribed twice by itself.
     */
    @SuppressLint("MissingPermission") // checked by canPost() first
    fun phoneAppCopyWaiting(context: Context, callAtMs: Long) {
        if (!canPost(context)) return
        val time = java.time.format.DateTimeFormatter.ofPattern("HH:mm").withZone(java.time.ZoneId.systemDefault())
            .format(java.time.Instant.ofEpochMilli(callAtMs))
        val text = "Your call at $time was kept with your voice only. Keep or discard the Phone app's copy in Record."
        val builder = NotificationCompat.Builder(context, NotifyCategory.RECORDING.channelId)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, "The Phone app's copy has both sides"))
            .setContentText(com.echoledger.mobile.notify.NoticeWords.say(context, text))
            .setStyle(NotificationCompat.BigTextStyle().bigText(com.echoledger.mobile.notify.NoticeWords.say(context, text)))
            .setPriority(NotificationCompat.PRIORITY_LOW)
            .setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
            .setSilent(true)
            .setAutoCancel(true)
            .setContentIntent(openApp(context))
        runCatching { NotificationManagerCompat.from(context).notify(COPY_WAITING_ID, builder.build()) }
    }

    private const val COPY_WAITING_ID = 7_439
    private const val IMPORTED_COUNT = "quiet_imports"

    /**
     * A SIM call EchoLedger could not record (the phone line gave no sound, or would not open), when the Phone app's own
     * recording is not on its way (since v1.8 0.3): said once, quietly, with what to do; never the helper advice, which
     * cannot help with a line the phone keeps for its own Phone app. A call that was not recorded is Call capture &
     * readiness's (since v2.1, P-133: its switch holds it back, as the missed-recording notice).
     */
    fun phoneLineNotRecorded(context: Context, text: String) {
        val builder = NotificationCompat.Builder(context, CHANNEL_READINESS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, "Phone call not recorded"))
            .setContentText(com.echoledger.mobile.notify.NoticeWords.say(context, text))
            .setStyle(NotificationCompat.BigTextStyle().bigText(com.echoledger.mobile.notify.NoticeWords.say(context, text)))
            .setPriority(NotificationCompat.PRIORITY_DEFAULT)
            .setSilent(true)
            .setAutoCancel(true)
            .setContentIntent(
                PendingIntent.getActivity(
                    context,
                    NO_AUDIO_ID,
                    Intent(context, MainActivity::class.java)
                        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
                        .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_SETTINGS_PREFIX + "calls"),
                    PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
                )
            )
        postAs(context, NotifyCategory.READINESS, NO_AUDIO_ID) { builder.build() }
    }
    private const val ASK_PHONE_CALL_ID = 7_433

    /** "Record phone calls: Ask each time" (since v1.2): a phone call started; offer to record it. Gone when the call ends. */
    fun askRecordPhoneCall(context: Context) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) {
            return
        }
        val text = "Tell the other person before you record."
        val builder = NotificationCompat.Builder(context, CHANNEL_DECISIONS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, "Record this phone call?"))
            .setContentText(com.echoledger.mobile.notify.NoticeWords.say(context, text))
            .setCategory(NotificationCompat.CATEGORY_CALL)
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setOnlyAlertOnce(true)
            .setSilent(true)
            .setAutoCancel(true)
            .addAction(
                0,
                com.echoledger.mobile.notify.NoticeWords.say(context, "Record"),
                serviceAction(context, RecordingService.ACTION_RECORD_PHONE_CALL, 16)
            )
        runCatching { NotificationManagerCompat.from(context).notify(ASK_PHONE_CALL_ID, builder.build()) }
    }

    fun cancelAskRecordPhoneCall(context: Context) {
        NotificationManagerCompat.from(context).cancel(ASK_PHONE_CALL_ID)
    }

    /** "WhatsApp call · 4:12 · Acme", "Call with Omar Khan · 2:05" or "Voice note · 0:42". */
    fun decisionText(rec: LocalRecording, clientName: String?): String = decisionText(null, rec, clientName)

    /**
     * The same in [res]'s language (null: English, as it always read). The caller's name, the app's name and the
     * project are the person's own words: they go in as they are.
     */
    fun decisionText(res: android.content.res.Resources?, rec: LocalRecording, clientName: String?): String {
        val app = SourceApp.from(rec.sourceApp)
        val caller = (rec.callerName ?: rec.callerNumber)?.takeIf { it.isNotBlank() && app != SourceApp.VOICE_NOTE }
        val what = when {
            caller != null -> res?.getString(R.string.n_call_with, caller) ?: "Call with $caller"
            app == SourceApp.VOICE_NOTE -> res?.getString(R.string.n_voice_note) ?: app.label
            app == SourceApp.PHONE_CALL -> res?.getString(R.string.n_phone_call) ?: app.label
            else -> res?.getString(R.string.n_app_call, app.label) ?: "${app.label} call"
        }
        return listOfNotNull(what, formatDuration(rec.durationMs), clientName?.takeIf { it.isNotBlank() }).joinToString(" · ")
    }

    /**
     * A recording's title for the saved and discarded lines: the person's own title as it is, else the app's words for
     * the call in [res]'s language ("Call with Omar", "WhatsApp call"), as [com.echoledger.mobile.overlay.DecisionPopup.title].
     */
    fun recordingTitle(res: android.content.res.Resources, rec: LocalRecording): String = rec.title?.takeIf { it.isNotBlank() }
        ?: rec.callerName?.takeIf { it.isNotBlank() }?.let { res.getString(R.string.n_call_with, it) }
        ?: rec.callerNumber?.takeIf { it.any(Char::isDigit) }?.let { res.getString(R.string.n_call_with, it) }
        ?: SourceApp.from(rec.sourceApp).let {
            if (it == SourceApp.PHONE_CALL) res.getString(R.string.n_phone_call) else res.getString(R.string.n_app_call, it.label)
        }

    /** The first caption turn as "Me: …" or "Client: …", at most 140 characters. */
    fun firstCaptionLine(segments: List<SegmentDto>): String? = firstCaptionLine(null, segments)

    /** The same with the speaker in [res]'s language; what was said stays as it was said. */
    fun firstCaptionLine(res: android.content.res.Resources?, segments: List<SegmentDto>): String? {
        val first = segments.filter { it.text.isNotBlank() }.minWithOrNull(compareBy({ it.startMs }, { it.channel })) ?: return null
        val speaker = when (first.speaker) {
            "Me" -> res?.getString(R.string.n_me)
            "Client" -> res?.getString(R.string.n_client)
            else -> null
        } ?: first.speaker
        val line = "$speaker: ${first.text.trim()}"
        return if (line.length <= 140) line else line.take(139) + "…"
    }

    internal const val NOT_READY_ID = 7_432
    private const val AUTO_RECORD_OFF_ID = 7_434

    /**
     * Auto-record is on in Settings but Android would not let it start by itself (after an update or a restart): a
     * quiet notification whose tap turns it back on. The tap starts the service, never a screen.
     */
    fun autoRecordOff(context: Context) {
        val text = "Android stopped auto-record, so calls are not being recorded. Tap to turn it back on."
        val builder = NotificationCompat.Builder(context, CHANNEL_READINESS)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, "Auto-record is off — tap to turn it on"))
            .setContentText(com.echoledger.mobile.notify.NoticeWords.say(context, text))
            .setStyle(NotificationCompat.BigTextStyle().bigText(com.echoledger.mobile.notify.NoticeWords.say(context, text)))
            .setSilent(true)
            .setOnlyAlertOnce(true)
            .setAutoCancel(true)
            .setContentIntent(serviceAction(context, RecordingService.ACTION_ARM, 30))
        postAs(context, NotifyCategory.READINESS, AUTO_RECORD_OFF_ID) { builder.build() }
    }

    fun cancelAutoRecordOff(context: Context) {
        NotificationManagerCompat.from(context).cancel(AUTO_RECORD_OFF_ID)
    }

    /** Opens Setup (call capture). */
    private fun openSetup(context: Context): PendingIntent = PendingIntent.getActivity(
        context,
        3,
        Intent(context, MainActivity::class.java)
            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
            .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_SETUP),
        PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
    )

    /** Opens the app on the Record tab's list of recordings waiting for a decision. */
    private fun openPending(context: Context): PendingIntent = PendingIntent.getActivity(
        context,
        1,
        Intent(context, MainActivity::class.java)
            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
            .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_PENDING),
        PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
    )

    private const val OF_ACCOUNT = "com.echoledger.of_account"

    /** Marks a notice that speaks of somebody's recordings or account: it goes with that person ([forgetAccount]). */
    internal fun NotificationCompat.Builder.ofAccount(): NotificationCompat.Builder =
        addExtras(android.os.Bundle().apply { putBoolean(OF_ACCOUNT, true) })

    /** Held while a notice of the account is posted, and while they all go. */
    private val shade = Any()

    /**
     * Nobody else reads in the shade what the last person's recordings are called, or what was said in them: after a sign-out,
     * and when somebody signs in over them, those notices go. One that says how the phone records, or that a recording runs or
     * waits for its upload, stays.
     */
    fun forgetAccount(context: Context) = synchronized(shade) {
        val manager = context.getSystemService(NotificationManager::class.java) ?: return@synchronized
        runCatching {
            manager.activeNotifications.filter { it.notification.extras.getBoolean(OF_ACCOUNT) }.forEach { manager.cancel(it.tag, it.id) }
        }
        AfterCallNotice.forget(context)
    }

    /**
     * One activity notification; tapping it opens [sessionId] (or the app). Hidden content on the lock screen. Held back
     * when [category]'s switch or quiet hours say so ([allows]), except one the person [asked] for on that recording
     * ("Notify me when ready"): that one comes through, on Recording's channel when its own was switched off in the app.
     */
    @SuppressLint("MissingPermission") // checked by the caller (POST_NOTIFICATIONS)
    fun activity(
        context: Context,
        key: String,
        title: String,
        body: String,
        sessionId: String?,
        silent: Boolean = false,
        category: NotifyCategory = NotifyCategory.OTHER,
        asked: Boolean = false,
        /** Where a tap opens instead of [sessionId] ([MainActivity.OPEN_STORAGE] for a storage alert). */
        opens: String? = null,
        /** The phone's count of sign-ins when it was asked for: nothing is said to whoever has signed in since. */
        signIn: Long? = null
    ) {
        val channel = when {
            allows(context, category) -> category.channelId
            !asked -> return
            channelGoing(context, category) -> CHANNEL_RECORDING
            else -> category.channelId
        }
        val open = PendingIntent.getActivity(
            context,
            key.hashCode(),
            Intent(context, MainActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
                .apply {
                    val where = opens ?: sessionId?.let { MainActivity.OPEN_SESSION_PREFIX + it }
                    where?.let { putExtra(MainActivity.EXTRA_OPEN, it) }
                },
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
        )
        val builder = NotificationCompat.Builder(context, channel)
            .setSmallIcon(if (category == NotifyCategory.STORAGE) R.drawable.ic_stat_storage else R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, title))
            .setContentText(com.echoledger.mobile.notify.NoticeWords.say(context, body))
            .setStyle(NotificationCompat.BigTextStyle().bigText(com.echoledger.mobile.notify.NoticeWords.say(context, body)))
            .setContentIntent(open)
            .setSilent(silent)
            .setAutoCancel(true)
            .setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
            .ofAccount()
        // The Activity storage alert: the same Get more storage (or Upgrade) as the other storage notifications.
        if (opens == MainActivity.OPEN_STORAGE) addGetMore(context, builder, "activity:$key")
        synchronized(shade) {
            if (signIn != null && liveSettings(context)?.signIns != signIn) return
            NotificationManagerCompat.from(context).notify(key.hashCode(), builder.build())
        }
    }

    /**
     * A shared voice note on its way (since v1.6, P5.4): "Transcribing · part 2 of 3", silent, with a bar when the
     * percent is known; a tap opens the note. The "ready" notice (key `shared:<id>`) replaces it.
     */
    fun sharedProgress(context: Context, localId: String, text: String, percent: Int?) {
        if (!canPost(context) || !allows(context, NotifyCategory.UPLOADS)) return
        val open = PendingIntent.getActivity(
            context,
            ("shared:$localId").hashCode(),
            Intent(context, MainActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
                .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_SHARED_PREFIX + localId),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
        )
        val builder = NotificationCompat.Builder(context, NotifyCategory.UPLOADS.channelId)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(context, "Shared voice note"))
            .setContentText(com.echoledger.mobile.notify.NoticeWords.say(context, text))
            .setSilent(true)
            .setOnlyAlertOnce(true)
            .setContentIntent(open)
            .setProgress(100, percent ?: 0, percent == null)
        postAs(context, NotifyCategory.UPLOADS, ("shared:$localId").hashCode()) { builder.build() }
    }

    /**
     * A recording the server refused because the account's storage is full (STO-C), in place of its call's notification:
     * "Not saved to your account: storage full. It's kept on this phone." with Free up space; a tap opens Settings ›
     * Storage. On Storage's channel; its switch holds it back, quiet hours don't (as the after-call notification).
     */
    @SuppressLint("MissingPermission") // canPost() first
    fun storageHeld(context: Context, rec: LocalRecording) {
        val words = com.echoledger.mobile.notify.AppWords.resources(context)
        fun said(id: Int) = com.echoledger.mobile.notify.NoticeWords.drawn(words, words.getString(id))
        // Its call's own id: the after-call notification of that call becomes this one.
        storageNotice(
            context,
            rec.id.hashCode(),
            "held:${rec.id}",
            said(R.string.sto_n_not_saved),
            said(R.string.sto_n_kept),
            MainActivity.OPEN_STORAGE
        )
    }

    /** The id of the safety net's reminder (one at a time: each stage replaces the one before). */
    const val STORAGE_REMINDER_ID = 0x5701

    /**
     * The safety net's reminder (STO-C): [count] recordings have waited [days] days on this phone, or ([over]) longer than
     * the plan keeps them. It opens Free up space. Nothing is ever deleted by itself.
     */
    fun storageReminder(context: Context, count: Int, days: Int, over: Boolean) {
        val words = com.echoledger.mobile.notify.AppWords.resources(context)
        fun said(text: String) = com.echoledger.mobile.notify.NoticeWords.drawn(words, text)
        val title = said(words.getString(R.string.sto_n_still_full))
        val dayWords = words.getQuantityString(R.plurals.sto_days, days, days)
        val text = said(
            if (over) {
                words.getQuantityString(R.plurals.sto_n_over, count, count, dayWords)
            } else {
                words.getQuantityString(R.plurals.sto_n_waited, count, count, dayWords)
            }
        )
        storageNotice(context, STORAGE_REMINDER_ID, "reminder", title, text, MainActivity.OPEN_FREE_UP)
    }

    /** The id of "Not recorded · storage full" (one at a time). */
    const val STORAGE_NOT_RECORDED_ID = 0x5702

    /** A call not recorded because the storage is full and the plan keeps nothing on the phone (STO-C). */
    fun storageNotRecorded(context: Context) {
        val words = com.echoledger.mobile.notify.AppWords.resources(context)
        fun said(id: Int) = com.echoledger.mobile.notify.NoticeWords.drawn(words, words.getString(id))
        storageNotice(
            context,
            STORAGE_NOT_RECORDED_ID,
            "not-recorded",
            said(R.string.sto_not_recorded),
            said(R.string.sto_not_recorded_body),
            MainActivity.OPEN_FREE_UP
        )
    }

    /**
     * One storage notification: on the Storage channel (unless switched off), tapping it [opens] a page; Free up space,
     * and Get more storage (or Upgrade) unless the storage is Unlimited.
     */
    private fun storageNotice(context: Context, id: Int, key: String, title: String, text: String, opens: String) {
        if (!canPost(context)) return
        val off = liveSettings(context)?.notifyOff?.toSet() ?: rememberedOff(context)
        if (NotifyCategory.STORAGE.key in off) return
        val words = com.echoledger.mobile.notify.AppWords.resources(context)
        fun opening(what: String, code: Int) = PendingIntent.getActivity(
            context,
            ("storage:$what:$key").hashCode() + code,
            Intent(context, MainActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
                .putExtra(MainActivity.EXTRA_OPEN, what),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
        )
        val public = NotificationCompat.Builder(context, NotifyCategory.STORAGE.channelId)
            .setSmallIcon(R.drawable.ic_stat_storage)
            .setContentTitle(title)
            .build()
        val builder = NotificationCompat.Builder(context, NotifyCategory.STORAGE.channelId)
            .setSmallIcon(R.drawable.ic_stat_storage)
            .setContentTitle(title)
            .setContentText(text)
            .setStyle(NotificationCompat.BigTextStyle().bigText(text))
            .setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
            .setPublicVersion(public)
            .setCategory(NotificationCompat.CATEGORY_STATUS)
            .setAutoCancel(true)
            .setContentIntent(opening(opens, 0))
        builder.addAction(
            0,
            com.echoledger.mobile.notify.NoticeWords.drawn(words, words.getString(R.string.sto_free_up)),
            opening(MainActivity.OPEN_FREE_UP, 1)
        )
        addGetMore(context, builder, key)
        runCatching { NotificationManagerCompat.from(context).notify(id, builder.build()) }
    }

    /**
     * Get more storage (or Upgrade) on a storage notification: the website's page when the storage answer gives one
     * (STO-D), else the plan's page in the app; none with Unlimited.
     */
    private fun addGetMore(context: Context, builder: NotificationCompat.Builder, key: String) {
        val storage = com.echoledger.mobile.net.StorageWatch.known(context)
        if (storage?.unlimited == true) return
        val words = com.echoledger.mobile.notify.AppWords.resources(context)
        val label = words.getString(
            if (StorageRules.getMore(storage?.addonsAllowed == true) == StorageRules.GetMore.ADD_STORAGE) {
                R.string.sto_get_more
            } else {
                R.string.sto_upgrade
            }
        )
        val page = com.echoledger.mobile.net.GetMoreStorage.link(storage)
        val target = if (page != null) {
            com.echoledger.mobile.net.GetMoreStorage.browser(context, page).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        } else {
            Intent(context, MainActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
                .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_SETTINGS_PREFIX + "plan")
        }
        val getMore = PendingIntent.getActivity(
            context,
            ("storage:more:$key").hashCode() + 2,
            target,
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
        )
        builder.addAction(0, com.echoledger.mobile.notify.NoticeWords.drawn(words, label), getMore)
    }

    fun cancelDecision(context: Context, recordingId: String) {
        NotificationManagerCompat.from(context).cancel(recordingId.hashCode())
    }
}
