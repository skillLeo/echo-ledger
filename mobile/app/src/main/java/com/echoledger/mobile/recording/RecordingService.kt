package com.echoledger.mobile.recording

import android.annotation.SuppressLint
import android.app.ForegroundServiceStartNotAllowedException
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.content.pm.ServiceInfo
import android.media.AudioFormat
import android.media.AudioManager
import android.media.AudioRecord
import android.media.MediaRecorder
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.os.ParcelFileDescriptor
import android.provider.Settings
import android.util.Log
import android.widget.Toast
import androidx.core.app.ServiceCompat
import androidx.lifecycle.LifecycleService
import androidx.lifecycle.lifecycleScope
import com.echoledger.mobile.BuildConfig
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.calls.CallEffect
import com.echoledger.mobile.calls.CallEvent
import com.echoledger.mobile.calls.CallState
import com.echoledger.mobile.calls.CallStateMachine
import com.echoledger.mobile.calls.MissedReason
import com.echoledger.mobile.calls.PhoneCallLog
import com.echoledger.mobile.calls.PostCallPrompt
import com.echoledger.mobile.calls.SkippedCalls
import com.echoledger.mobile.capture.ICallListener
import com.echoledger.mobile.core.CallNotices
import com.echoledger.mobile.core.CallTargets
import com.echoledger.mobile.core.CallerNames
import com.echoledger.mobile.core.Devanagari
import com.echoledger.mobile.core.Languages
import com.echoledger.mobile.core.PhoneCalls
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.core.Speakers
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.CallerDto
import com.echoledger.mobile.data.LanguageMarkDto
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.data.OpenSessionRequest
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.data.UsageReport
import com.echoledger.mobile.madad.CallPerson
import com.echoledger.mobile.madad.call.AppCall
import com.echoledger.mobile.madad.call.AppHost
import com.echoledger.mobile.madad.call.CallBubble
import com.echoledger.mobile.madad.call.CallChecks
import com.echoledger.mobile.madad.call.CallNames
import com.echoledger.mobile.madad.call.CallPeople
import com.echoledger.mobile.madad.call.CallUnlock
import com.echoledger.mobile.madad.call.PeopleHost
import com.echoledger.mobile.madad.ear.EarSide
import com.echoledger.mobile.madad.ear.EarTickets
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.CallEndWorker
import com.echoledger.mobile.net.CaptionTokens
import com.echoledger.mobile.net.DiscardWorker
import com.echoledger.mobile.net.HeldSound
import com.echoledger.mobile.net.LiveUsage
import com.echoledger.mobile.net.NotPairedException
import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.net.SttEvent
import com.echoledger.mobile.net.SttStreamer
import com.echoledger.mobile.net.UploadWorker
import com.echoledger.mobile.net.UsageWorker
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.overlay.CaptionFeed
import com.echoledger.mobile.overlay.CaptionLine
import com.echoledger.mobile.overlay.CaptionPanel
import com.echoledger.mobile.overlay.ControlPill
import com.echoledger.mobile.ui.Method
import com.echoledger.mobile.ui.formatDuration
import com.echoledger.mobile.ui.lockAvailability
import com.echoledger.mobile.widget.WidgetStateStore
import java.time.Instant
import java.util.UUID
import java.util.concurrent.ConcurrentHashMap
import kotlin.concurrent.thread
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch

/**
 * Foreground service for all capture.
 * - **Armed** (Android 14+, helper connected): special-use FGS, no mic access in this process. The shell-UID helper
 *   detects WhatsApp calls and streams both channels through a pipe, so a call that happens while the app is in the
 *   background can still be saved (a mic FGS cannot be started from the background).
 * - **Manual** (in-app button, notification action, widget, QS tile): records via the helper when available, else
 *   the local mic (mic-type FGS; started only from these exempt entry points).
 * After a call the user is asked "Save this recording?" via a notification — never during the call.
 *
 * Every start arrives through startForegroundService, so every exit path calls startForeground first: stopping a
 * service that never went foreground crashes the app.
 */
class RecordingService : LifecycleService() {
    companion object {
        const val ACTION_ARM = "com.echoledger.mobile.ARM"
        const val ACTION_DISARM = "com.echoledger.mobile.DISARM"
        const val ACTION_TOGGLE = "com.echoledger.mobile.TOGGLE"

        /** Starts Record now and never stops one (v2.1 UX-24, the app shortcut's Record): nothing when one is running. */
        const val ACTION_START = "com.echoledger.mobile.START"

        /** Where a start came from that opens the app when it cannot record (the shortcut, the tile and the widget). */
        private val OPENS_THE_APP = setOf(com.echoledger.mobile.shortcuts.AppShortcuts.FROM, "Quick Settings tile", "home-screen widget")
        const val ACTION_STOP = "com.echoledger.mobile.STOP"
        const val ACTION_PAUSE = "com.echoledger.mobile.PAUSE"
        const val ACTION_RESUME = "com.echoledger.mobile.RESUME"
        const val ACTION_MARK = "com.echoledger.mobile.MARK"
        const val ACTION_TAG_LAST = "com.echoledger.mobile.TAG_LAST"
        const val ACTION_UNDO_MARK = "com.echoledger.mobile.UNDO_MARK"

        /** "Record" on the "Record this phone call?" notification (Record phone calls: Ask each time, since v1.2). */
        const val ACTION_RECORD_PHONE_CALL = "com.echoledger.mobile.RECORD_PHONE_CALL"

        /** The language chip (bubble, Record tab): [EXTRA_LANGUAGE] is the new code, absent for automatic. */
        const val ACTION_LANGUAGE = "com.echoledger.mobile.LANGUAGE"
        const val EXTRA_TAG = "tag"
        const val EXTRA_LANGUAGE = "language"
        private const val TAG = "EchoLedgerRec"

        /** The logcat tag of the one line per SIM call (v1.8 0.3). */
        const val SIM_TAG = "EchoLedgerSim"
        private const val TICK_MS = 1_000L

        /** The languages a call's record can be read in (madad). */
        private val READ = setOf("ar", "ur", "en")

        @Volatile private var forgetChecks: (String) -> Unit = {}

        /** [recordingId] is being deleted, after its call too: its checks send nothing more, whatever Undo brings back. */
        internal fun deleted(recordingId: String) = forgetChecks(recordingId)

        /** An "incoming call" notice this recent means the call that just started is that call, answered. */
        private const val INCOMING_LOOKBACK_MS = 60_000L
        private const val WATCHDOG_MS = 5_000L

        /**
         * The call to say "Call capture isn't ready" about, while the helper is missing, or null (P-133). Only a call
         * EchoLedger would record: a SIM call ([AudioManager.MODE_IN_CALL]) when Record phone calls is not off, or an
         * app call ([AudioManager.MODE_IN_COMMUNICATION]) whose call notice named the app ([noticeApp]) and whose
         * auto-record switch is on. Any other app in that mode (a game's voice chat) is not a call, and a call whose
         * app can't be told is not warned about. Nothing is when After each call is Don't record calls.
         *
         * [noticeApp] comes from a call notification still showing and posted since the last call ended, so a call that
         * ended a minute ago never names a game's voice chat of now.
         *
         * Limits: an app call is named only by its call notification while it is showing ([CallNotices.callOn]), so
         * without notification access there is no app-call warning here, and none for a helper lost more than
         * [CallNotices.KEEP_MS] (3 minutes) into a call, whose notice is gone by then. The readiness alert
         * ([ReadinessWatch]) still says the helper stopped in both cases.
         */
        internal fun callToWarn(mode: Int, noticeApp: SourceApp?, settings: AppSettings): SourceApp? {
            if (!com.echoledger.mobile.calls.CallChoice.recordsCallsAutomatically(settings)) return null
            return when (mode) {
                AudioManager.MODE_IN_CALL -> SourceApp.PHONE_CALL.takeIf { PhoneCalls.mode(settings.phoneCalls) != PhoneCalls.OFF }

                AudioManager.MODE_IN_COMMUNICATION -> noticeApp?.takeIf {
                    it != SourceApp.PHONE_CALL && it != SourceApp.VOICE_NOTE && AutoRecordRules.records(it, settings.autoRecordApps)
                }

                else -> null
            }
        }

        /** How long a refused start waits for the helper's words, which come from its process a moment after its answer. */
        private const val PROBLEM_WAIT_MS = 500L

        /** After a call's sound has ended: how long its end may take to be said (the helper looks every half second). */
        private const val CALL_END_WAIT_MS = 1_500L

        /** A recorder that fails this many reads in a row has stopped for good (about half a second of failures). */
        private const val MAX_FAILED_MIC_READS = 50

        @Volatile var isRecording = false
            private set

        /** The pill of the recording under way is the v2 one (`ui_v2.recording_controls`, read when it started). */
        @Volatile var pillV2 = false
            private set

        /** The id of the recording under way; null when none (a screenshot's answer checks it is not being deleted). */
        @Volatile var liveId: String? = null
            private set

        /** A recording just stopped is still being saved (the missed-recording detector waits for it, since v1.8). */
        @Volatile var isSaving = false
            private set

        /** Auto-record is armed in this process (the app re-arms it on opening when the setting is on but this is not). */
        @Volatile var isArmed = false
            internal set

        /** What the Record tab shows while recording: pause state, timer, meters, bookmarks and the far-side warning. */
        val live = MutableStateFlow(LiveRecording())

        /** The control pill (since v1.3): the overlay draws it and the Live view mirrors it. */
        val pillState = MutableStateFlow(PillState(mode = PillState.Mode.HIDDEN))

        /** Live captions of the recording in progress, for the caption panel and the Live view. */
        val captionFeed = MutableStateFlow(CaptionFeed())

        /** Caption lines kept for the Live view (the oldest go first). */
        private const val MAX_CAPTION_LINES = 500

        /** Each recording's captions ride out a busy provider with their own plan (CA-A9; tests shorten its waits). */
        @androidx.annotation.VisibleForTesting
        @Volatile
        internal var capacityPlan: () -> com.echoledger.mobile.net.SttCapacity.Plan = { com.echoledger.mobile.net.SttCapacity.Plan() }

        /**
         * Asked when the helper's pipe ends: that is the end of its sound. Only tests say otherwise: Robolectric's pipe is a
         * file, and a file ends as soon as what is in it has been read, however long the call still goes on.
         */
        @androidx.annotation.VisibleForTesting
        @Volatile
        internal var pipeEndEndsRecording: () -> Boolean = { true }

        const val ACTION_CAPTIONS = "com.echoledger.mobile.CAPTIONS"
        const val ACTION_DISCARD_NOW = "com.echoledger.mobile.DISCARD_NOW"
        const val ACTION_UNDO_DISCARD = "com.echoledger.mobile.UNDO_DISCARD"
        const val ACTION_SHOW_CONTROLS = "com.echoledger.mobile.SHOW_CONTROLS"

        /** The notification's Get help on this call or Show assistant card (V23-10, card v2). */
        const val ACTION_ASSIST = "com.echoledger.mobile.ASSIST"

        /** The switches that bring that action. */
        private val ASSIST_FLAGS = listOf(
            com.echoledger.mobile.ui.v2.shell.UiFlags.CARD_V2,
            com.echoledger.mobile.ui.v2.shell.UiFlags.LIVE_ASSIST
        )

        /** Where a Stop or Record tap came from (notification, widget, tile, app), for the capture log. */
        const val EXTRA_FROM = "from"

        /**
         * What came of Take a screenshot on the pill ([com.echoledger.mobile.screenshot.Screenshots.tell]):
         * [EXTRA_SHOT_OUTCOME] saved, failed or cancelled, for the recording [EXTRA_SHOT_RECORDING].
         */
        const val ACTION_SCREENSHOT = "com.echoledger.mobile.SCREENSHOT"
        const val EXTRA_SHOT_OUTCOME = "shot_outcome"
        const val EXTRA_SHOT_RECORDING = "shot_recording"

        /** The answer is screen help's look (V23-28): the pill says nothing of it, the card does. */
        const val EXTRA_SHOT_LOOK = "shot_look"

        /** The look's press number ([com.echoledger.mobile.assist.ScreenLooks]): its answer is for that press alone. */
        const val EXTRA_SHOT_PRESS = "shot_press"

        /**
         * Screen help's Look at screen on the card (V23-28): one picture through Android's own dialog, with every floating
         * window off the screen, for the card's screen help in memory ([com.echoledger.mobile.assist.ScreenLooks]).
         */
        const val ACTION_SCREEN_LOOK = "com.echoledger.mobile.SCREEN_LOOK"

        /** [ACTION_SCREEN_LOOK]'s press number, carried to Android's dialog and back (0: none). */
        const val EXTRA_LOOK_PRESS = "look_press"

        /** The floating windows come back by then even when no answer came (the dialog left open, the activity lost). */
        internal const val SHOT_TIMEOUT_MS = 60_000L

        /** The service exists in this process (a screenshot's answer is sent only then: nothing else waits for it). */
        @Volatile var running = false
            private set

        /**
         * One recording at a time (PILL-01): a call the capture helper can record takes over from a voice note recorded by hand,
         * which is saved first. Anything else (a recording of a call, no capture helper) goes on as it is.
         */
        internal fun givesWayToCall(sourceApp: String, fromCall: Boolean, helperReady: Boolean): Boolean =
            helperReady && !fromCall && sourceApp == SourceApp.VOICE_NOTE.wire

        /**
         * A voice note's choice on the pill as its stored transcribe flag: Transcribe true, Save audio only false; null
         * (as before: transcribed) with no choice or for anything but a voice note. Calls keep their own path.
         */
        internal fun voiceNoteTranscribe(sourceApp: String, pick: com.echoledger.mobile.calls.CallChoice.Pick?): Boolean? = when {
            sourceApp != SourceApp.VOICE_NOTE.wire -> null
            pick == com.echoledger.mobile.calls.CallChoice.Pick.TRANSCRIBE -> true
            pick == com.echoledger.mobile.calls.CallChoice.Pick.AUDIO -> false
            else -> null
        }

        fun intent(context: Context, action: String, from: String? = null) =
            Intent(context, RecordingService::class.java).setAction(action).apply { from?.let { putExtra(EXTRA_FROM, it) } }
    }

    private val graph get() = (application as EchoLedgerApp).graph
    private val main = Handler(Looper.getMainLooper())

    /** Whether calls play in headphones, kept on the main thread for Live Assist (the capture thread only reads it). */
    private val headphones by lazy { com.echoledger.mobile.assist.HeadphonesWatch(this) }

    /** The caption streams' client: a set time for a provider to take the connection and answer it. */
    @androidx.annotation.VisibleForTesting
    internal val wsClient by lazy { com.echoledger.mobile.net.SttStreamer.client() }
    private var callState: CallState = CallState.Idle
    private var armed = false
    private var inForeground = false
    private var finalizing = 0
        set(value) {
            field = value
            isSaving = value > 0
        }
    private var destroyed = false

    /** Who takes the sound of a call for its checks, asked once a call when its first sound is kept; null: nobody. */
    internal var callEar: (recordingId: String) -> CallEar? = { checks?.begin(it) }

    /** The checks of the calls (madad). Null until a call begins while the call window is switched on. */
    @Volatile private var checks: CallChecks<CheckedRecording>? = null

    /** Who the call of this recording can be with. It outlives the bubble, so a picked name is known when it opens again. */
    private var callPeople: CallPeople? = null
    private var callNames: CallNames? = null

    // The helper's thread reads it too.
    @Volatile private var capture: Capture? = null
        set(value) {
            field = value
            liveId = value?.id
            // Call Assistant can start on it from now on, whether captions were ever opened or not.
            AssistHub.recordingUnderWay(value?.let { AssistHub.Recording(it.id, call = !it.voiceNote) })
        }
    private var pill: ControlPill? = null
    private var panel: CaptionPanel? = null

    /** Latest settings, kept warm so nothing reads DataStore synchronously. */
    @Volatile private var settings = AppSettings()

    private val callListener = object : ICallListener.Stub() {
        override fun onCallStarted(packageName: String?) {
            val app = SourceApp.fromPackage(packageName) ?: SourceApp.OTHER
            lastCallPackage = packageName
            CaptureLog.add(this@RecordingService, "call started", app.label)
            main.post { onCallEvent(CallEvent.CallStarted(app, UUID.randomUUID().toString(), System.currentTimeMillis())) }
        }

        override fun onCallEnded() {
            CaptureLog.add(this@RecordingService, "call ended")
            main.post { onCallEvent(CallEvent.CallEnded(System.currentTimeMillis())) }
        }

        override fun onError(message: String?) {
            Log.w(TAG, "helper: $message")
            message?.let {
                CaptureProblems.record(this@RecordingService, it)
                CaptureLog.add(this@RecordingService, "helper", it)
            }
        }

        override fun onCaptureState(state: String?) {
            state ?: return
            CaptureLog.add(this@RecordingService, "capture", state)
            // At once: the helper says where a side has no sound before it gives the sound that comes after.
            capture?.let { checks?.helperSays(it.id, state) }
            main.post { onHelperState(state) }
        }
    }

    override fun onCreate() {
        super.onCreate()
        running = true
        stoppedCall = StoppedCall.kept(this)
        AssistHub.captions = captionsForStart
        headphones.start()
        lifecycleScope.launch {
            graph.settings.settings.collect {
                // The capture journal keeps what the person chose, so a call found later is judged by the choices of then.
                CallJournal.choices(this@RecordingService, CallJournal.choicesOf(it))
                // The call-app list reaches the helper as soon as it is edited.
                if (it.extraCallApps != settings.extraCallApps) graph.helper.setCallApps(CallTargets.packages(it.extraCallApps))
                if (ownerOf(settings).left(ownerOf(it)) || !callWindow(it)) checks?.letGoOfRelay()
                // Picked games: their mixes are armed before the game plays, and they are never call apps.
                graph.helper.setGames(it.liveTranslate.game.games.toSet())
                val notice = com.echoledger.mobile.calls.CallChoice.setting(it) != com.echoledger.mobile.calls.CallChoice.setting(settings)
                val assistFlags = ASSIST_FLAGS.any { flag -> it.uiFlags[flag] != settings.uiFlags[flag] }
                settings = it
                // After each call changed while armed and idle: the notification says what happens to calls now.
                if (notice && armed && capture == null) goForeground(mic = false, title = "", detail = "")
                // The recording notification's Call Assistant action comes and goes with the new card (V23-10).
                if (assistFlags) capture?.let { session -> refresh(session) }
            }
        }
        // ... and says Show assistant card while a session runs, Get help on this call while none does.
        lifecycleScope.launch {
            AssistHub.active.collect { running ->
                capture?.let { session -> refresh(session) }
                // API 2.0.0-ch: a plan without live captions gives them during the person's own session only. Captions
                // refused before it started (for the plan, or for now) are asked for once more now; a second refusal stands.
                if (running != null && !running.practice) {
                    capture?.let { session ->
                        if (session.assistCaptions.sessionStarted() && session.active && session.captionsStarted) {
                            session.quietRefusal = null
                            CaptureLog.add(this@RecordingService, "captions", "asked again: Call Assistant started")
                            lifecycleScope.launch { startCaptions(session, session.clientId) }
                        }
                    }
                }
                // A session started on a call: minutes are left, so Help on every call tries again.
                if (running != null && !running.practice) com.echoledger.mobile.assist.EveryCall.Budget.of(this@RecordingService).started()
            }
        }
        // Game translate starts with a picked game's voice chat and stops a minute after the game has gone (plan B3).
        lifecycleScope.launch(kotlinx.coroutines.Dispatchers.IO) {
            val watch = com.echoledger.mobile.translate.GameWatch()
            var startedByUs = false
            while (true) {
                kotlinx.coroutines.delay(com.echoledger.mobile.translate.GameWatch.POLL_MS)
                val game = settings.liveTranslate.game
                if (graph.helper.helper == null) continue
                if (game.games.isEmpty()) continue
                val running =
                    com.echoledger.mobile.translate.LiveTranslateService.running.value == com.echoledger.mobile.translate.TranslateMode.GAME
                if (!running) startedByUs = false
                // An answer the helper could not give is not "the game has gone" (since v1.8): this look is skipped.
                val answer = graph.helper.players()
                if (answer.problem != null) continue
                val players = answer.players
                when (
                    val action = watch.decide(
                        players,
                        game.games,
                        game.autoStart,
                        running,
                        startedByUs,
                        android.os.SystemClock.elapsedRealtime()
                    )
                ) {
                    is com.echoledger.mobile.translate.GameWatch.Action.Start -> {
                        startedByUs = startTranslate(action.packageName)
                    }

                    com.echoledger.mobile.translate.GameWatch.Action.Stop -> {
                        com.echoledger.mobile.translate.LiveTranslateService.stop(this@RecordingService)
                        startedByUs = false
                    }

                    com.echoledger.mobile.translate.GameWatch.Action.None -> Unit
                }
            }
        }
    }

    /**
     * Starts Game translate for [pkg] from this (foreground) service. If Android refuses a start from here, a quiet
     * notification offers it in one tap instead; nothing ever opens over the game.
     */
    private fun startTranslate(pkg: String): Boolean = runCatching {
        startForegroundService(
            com.echoledger.mobile.translate.LiveTranslateService.startIntent(this, com.echoledger.mobile.translate.TranslateMode.GAME, pkg)
        )
        CaptureLog.add(this, "translate", "game translate started for $pkg")
        true
    }.getOrElse {
        CaptureLog.add(this, "translate", "game translate could not start by itself: ${it.javaClass.simpleName}")
        com.echoledger.mobile.translate.LiveTranslateService.createChannel(this)
        val tap = android.app.PendingIntent.getActivity(
            this,
            41,
            com.echoledger.mobile.translate.TranslateToggleActivity.intent(
                this,
                com.echoledger.mobile.translate.TranslateMode.GAME,
                pkg,
                startOnly = true
            ),
            android.app.PendingIntent.FLAG_IMMUTABLE or android.app.PendingIntent.FLAG_UPDATE_CURRENT
        )
        // Live Translate's notice: its switch in Settings → Notifications and quiet hours hold it back.
        if (!Notifications.allows(this, com.echoledger.mobile.core.NotifyCategory.LIVE_TRANSLATE)) return@getOrElse false
        getSystemService(android.app.NotificationManager::class.java).notify(
            com.echoledger.mobile.translate.LiveTranslateService.NOTIFICATION_PROBLEM_ID,
            androidx.core.app.NotificationCompat.Builder(this, com.echoledger.mobile.translate.LiveTranslateService.CHANNEL)
                .setSmallIcon(com.echoledger.mobile.R.drawable.ic_stat_rec)
                .setContentTitle(com.echoledger.mobile.notify.NoticeWords.say(this@RecordingService, "Game translate"))
                .setContentText(
                    com.echoledger.mobile.notify.NoticeWords.say(
                        this@RecordingService,
                        "Your game's voice chat started. Tap to translate it."
                    )
                )
                .setContentIntent(tap)
                .setAutoCancel(true)
                .setSilent(true)
                .build()
        )
        false
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        super.onStartCommand(intent, flags, startId)
        when (intent?.action) {
            ACTION_ARM -> lifecycleScope.launch {
                settings = graph.settings.current()
                arm()
            }

            ACTION_DISARM -> disarm()

            ACTION_TOGGLE -> if (capture != null) {
                stopByHand("record button (${intent.getStringExtra(EXTRA_FROM) ?: "unknown"})")
            } else {
                val from = intent.getStringExtra(EXTRA_FROM)
                lifecycleScope.launch {
                    settings = graph.settings.current()
                    if (capture == null) startManual(from)
                }
            }

            ACTION_START -> if (capture != null) {
                settle()
            } else {
                val from = intent.getStringExtra(EXTRA_FROM)
                lifecycleScope.launch {
                    settings = graph.settings.current()
                    if (capture == null) startManual(from)
                }
            }

            ACTION_STOP -> if (capture != null) {
                stopByHand("Stop (${intent.getStringExtra(EXTRA_FROM) ?: "unknown"})")
            } else {
                settle()
            }

            ACTION_PAUSE -> capture?.let { pause(it) } ?: settle()

            ACTION_RESUME -> capture?.let { resume(it) } ?: settle()

            ACTION_MARK -> capture?.let { mark(it, intent.getStringExtra(EXTRA_TAG)) } ?: settle()

            ACTION_TAG_LAST -> capture?.let { session ->
                session.notes.tagLast(intent.getStringExtra(EXTRA_TAG))
                refresh(session)
            } ?: settle()

            ACTION_UNDO_MARK -> capture?.let { session ->
                session.notes.undo()
                refresh(session)
            } ?: settle()

            ACTION_LANGUAGE -> capture?.let { setLanguage(it, Languages.canonical(intent.getStringExtra(EXTRA_LANGUAGE))) } ?: settle()

            ACTION_RECORD_PHONE_CALL -> recordAskedPhoneCall()

            // The notification mirrors the control pill (since v1.3).
            ACTION_CAPTIONS -> if (capture != null) onPillEvent(PillEvent.ToggleCaptions) else settle()

            ACTION_DISCARD_NOW -> if (capture != null) onPillEvent(PillEvent.DiscardNow(System.currentTimeMillis())) else settle()

            ACTION_UNDO_DISCARD -> if (capture != null) onPillEvent(PillEvent.Undo) else settle()

            ACTION_SHOW_CONTROLS -> if (capture != null) {
                showControls()
                onPillEvent(PillEvent.ShowControls)
            } else {
                settle()
            }

            ACTION_ASSIST -> if (capture != null) assist() else settle()

            ACTION_SCREENSHOT -> screenshotAnswered(
                com.echoledger.mobile.screenshot.Screenshots.Outcome.of(intent.getStringExtra(EXTRA_SHOT_OUTCOME)),
                intent.getStringExtra(EXTRA_SHOT_RECORDING),
                look = intent.getBooleanExtra(EXTRA_SHOT_LOOK, false),
                press = intent.getIntExtra(EXTRA_SHOT_PRESS, 0)
            )

            ACTION_SCREEN_LOOK -> {
                val press = intent.getIntExtra(EXTRA_LOOK_PRESS, 0)
                capture?.let { captureScreen(it, look = true, press = press) } ?: run {
                    // No recording runs (the session ended meanwhile): nothing is taken, and the card is told.
                    com.echoledger.mobile.assist.ScreenLooks.current()?.shotEnded(
                        taken = false,
                        cancelled = false,
                        press = press.takeIf {
                            it >
                                0
                        }
                    )
                    settle()
                }
            }

            else -> settle()
        }
        return START_NOT_STICKY
    }

    /** Enters (or updates) the foreground state. Returns false when the system refuses; never crashes. */
    private fun goForeground(mic: Boolean, title: String, detail: String): Boolean {
        val notification = if (!mic && capture == null) {
            Notifications.armed(
                this,
                ready = helperAlive(),
                afterEachCall = com.echoledger.mobile.calls.CallChoice.setting(settings)
            )
        } else {
            Notifications.recording(
                this,
                callTitle(title),
                detail,
                paused = capture?.paused == true,
                // The clock shows recorded time (paused stretches left out).
                startedAtMs = capture?.let { System.currentTimeMillis() - it.recordedMs() },
                discarding = pillState.value.discarding,
                call = capture?.fromCall == true,
                assist = assistAction()
            )
        }
        val type = when {
            mic -> ServiceInfo.FOREGROUND_SERVICE_TYPE_MICROPHONE
            Build.VERSION.SDK_INT >= 34 && BuildConfig.CAPTURE_HELPER -> ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE
            else -> ServiceInfo.FOREGROUND_SERVICE_TYPE_MICROPHONE
        }
        return try {
            ServiceCompat.startForeground(this, Notifications.ID_FOREGROUND, notification, type)
            inForeground = true
            true
        } catch (e: Exception) {
            // Background start without an exemption, or mic type while not eligible (Android 14+).
            if ((Build.VERSION.SDK_INT >= 31 && e is ForegroundServiceStartNotAllowedException) || e is SecurityException) {
                Log.w(TAG, "foreground start not allowed: ${e.message}")
                false
            } else {
                throw e
            }
        }
    }

    /** The notification's Call Assistant action for the recording under way, by the state (V23-10). */
    private fun assistAction(): com.echoledger.mobile.assist.AssistQuickStart.NoticeAction? {
        val session = capture ?: return null
        return com.echoledger.mobile.assist.AssistQuickStart.noticeAction(
            settings,
            voiceNote = session.voiceNote,
            running = AssistHub.active.value != null
        )
    }

    /**
     * Get help on this call: Call Assistant starts on the recording under way and its card shows over the call; while
     * a session runs, the card comes back. What stopped a start is said in a toast (Android keeps a notification's tap
     * from opening the app from here).
     */
    private fun assist() {
        AssistHub.active.value?.let { running ->
            com.echoledger.mobile.overlay.AssistCardWindow.show(this, running)
            return
        }
        // A second tap while a start is on its way does nothing (the server would refuse a second start as busy).
        assistStart.run(lifecycleScope) {
            val result = com.echoledger.mobile.assist.AssistQuickStart.start(application as com.echoledger.mobile.EchoLedgerApp)
            CaptureLog.add(this@RecordingService, "assist", "notification start: ${result::class.simpleName}")
            if (result is AssistHub.Start.Started) {
                com.echoledger.mobile.overlay.AssistCardWindow.show(this@RecordingService, result.assist)
            } else {
                val res = com.echoledger.mobile.notify.AppWords.resources(this@RecordingService)
                com.echoledger.mobile.assist.AssistQuickStart.failureWords(res, result)?.let {
                    android.widget.Toast.makeText(this@RecordingService, it, android.widget.Toast.LENGTH_LONG).show()
                }
            }
        }
    }

    /** Get help on this call's start, one at a time. */
    private val assistStart = com.echoledger.mobile.assist.AssistQuickStart.OneAtATime()

    /** "Recording call with Omar" once the call app's notification named the caller (since v1.3), else [title]. */
    private fun callTitle(title: String): String {
        val session = capture ?: return title
        val name = whoNow(session)
        return if (name != null && session.channels == 2) "Recording call with $name" else title
    }

    /**
     * Who [session] is with, as far as is known during it: the name a WhatsApp call's notification shows. A SIM call's
     * number and contact come from the call log, which is written only when the call ends, so there is none yet.
     */
    private fun whoNow(session: Capture): String? =
        CallerNames.forCall(session.sourceApp, session.startedAt.toEpochMilli(), System.currentTimeMillis())

    /** Leaves the service in the right state once nothing is recording or being saved. */
    private fun settle() {
        // The last results of a call come up to 12 seconds after it.
        if (capture != null || finalizing > 0 || destroyed || checks?.busy == true) return
        if (armed && goForeground(mic = false, title = "", detail = "")) return
        armed = false
        if (!inForeground) goForeground(mic = false, title = "", detail = "")
        ServiceCompat.stopForeground(this, ServiceCompat.STOP_FOREGROUND_REMOVE)
        inForeground = false
        stopSelf()
    }

    // ---- Armed mode (auto-record WhatsApp calls) ----------------------------------------------------------------

    /**
     * Auto-record on. Without the helper (after a reboot, or it was stopped) it stays on in a "not ready" state that
     * says so and keeps trying to reconnect (Shizuku), instead of turning itself off without a word.
     */
    private fun arm() {
        // The Google Play build has no capture helper (since v1.5), so auto-record stays off there; a viewer records nothing.
        if (Build.VERSION.SDK_INT < 34 || !BuildConfig.CAPTURE_HELPER || settings.plan.viewer) {
            Log.w(TAG, "auto-record needs Android 14+ and the capture helper")
            CallJournal.mark(this, CallJournal.State.REFUSED, if (settings.plan.viewer) "plan" else "android")
            persistArmed(false)
            settle()
            return
        }
        armed = true
        lookAtStoppedCall()
        graph.helper.setCallListener(callListener)
        // The voice-call mix is armed now (and again whenever the helper restarts), before any call's voice track exists.
        graph.helper.setCallApps(CallTargets.packages(settings.extraCallApps))
        graph.helper.setArmed(true)
        if (graph.helper.helper == null) graph.helper.bindShizuku()
        if (capture == null && !goForeground(mic = false, title = "", detail = "")) {
            // Android refused a start from the background: the setting stays on (the next check tries again) and a
            // quiet notification offers to turn it back on, instead of auto-record going off without a word.
            armed = false
            graph.helper.setArmed(false)
            graph.helper.setCallListener(null)
            CaptureLog.add(this, "auto-record could not start", "Android did not allow it from the background")
            CallJournal.mark(this, CallJournal.State.REFUSED, "background")
            Notifications.autoRecordOff(this)
            settle()
            return
        }
        Notifications.cancelAutoRecordOff(this)
        val ready = if (helperAlive()) "helper ready" else "helper not running"
        CaptureLog.add(this, "auto-record on", ready)
        CallJournal.mark(this, CallJournal.State.ARMED, ready)
        isArmed = true
        AutoRecordKeeper.keepChecking(this)
        persistArmed(true)
        main.removeCallbacks(watchdog)
        main.postDelayed(watchdog, WATCHDOG_MS)
    }

    private fun disarm() {
        // Its question goes with it: without auto-record nobody would hear the end of the call.
        Notifications.cancelAskRecordPhoneCall(this)
        armed = false
        isArmed = false
        main.removeCallbacks(watchdog)
        graph.helper.setArmed(false)
        graph.helper.setCallListener(null)
        persistArmed(false)
        AutoRecordKeeper.stopChecking(this)
        CaptureLog.add(this, "auto-record off")
        CallJournal.mark(this, CallJournal.State.DISARMED)
        settle()
    }

    private fun helperAlive(): Boolean =
        graph.helper.helper?.asBinder()?.let { b -> runCatching { b.pingBinder() }.getOrDefault(false) } == true

    private var lastReady: Boolean? = null
    private var warnedThisCall = false

    /** Whether the watchdog's last look found the phone in a call's audio mode. */
    private var wasInCall = false

    /** The journal's entry for the call the helper has reported, until it ends. */
    private var journalCallId: String? = null

    /** The journal's entry for a call seen in the audio mode while the helper was missing. */
    private var audioCallId: String? = null

    /**
     * A call going on while the helper is missing (the watchdog's audio mode): into the journal as not recorded, so the
     * missed-recording detector knows why. Only a call it can name: a SIM call, or an app call whose call notification
     * just showed (another app's voice chat in that mode is not a call).
     */
    private fun journalUnseenCall(app: SourceApp) {
        val id = UUID.randomUUID().toString()
        audioCallId = id
        CallJournal.seen(this, id, app.wire, CallJournal.Seen.AUDIO)
        CallJournal.fail(this, id, MissedReason.HELPER_NOT_ARMED.wire, MissedReason.HELPER_NOT_ARMED.detail)
    }

    /** When the watchdog last saw a call end (the audio mode back to normal); 0 before any. */
    private var callEndedAtMs = 0L

    /**
     * The app whose call notice says a call is on (answered or ringing out) just now, whichever it is; null for none. A
     * notice from before the last call ended belongs to that call, even if its notification's removal was never seen.
     */
    private fun noticedCallApp(): SourceApp? {
        val since = maxOf(System.currentTimeMillis() - CallNotices.KEEP_MS, callEndedAtMs + 1)
        return CallNotices.callOn(since)?.let { SourceApp.fromPackage(it.pkg) }
    }

    /**
     * While auto-record is on: reconnects a helper that went away (Shizuku), keeps the "ready / not ready" notice
     * true, and when a call starts while the helper is missing says "Call capture isn't ready — tap to fix" at once.
     */
    private val watchdog = object : Runnable {
        override fun run() {
            if (!armed || destroyed) return
            var ready = helperAlive()
            if (!ready) {
                graph.helper.bindShizuku()
                ready = helperAlive()
            }
            if (ready != lastReady) {
                lastReady = ready
                CaptureLog.add(this@RecordingService, "helper", if (ready) "ready" else "not running")
                CallJournal.mark(this@RecordingService, if (ready) CallJournal.State.HELPER_READY else CallJournal.State.HELPER_LOST)
                if (capture == null) goForeground(mic = false, title = "", detail = "")
            }
            val mode = (getSystemService(AUDIO_SERVICE) as AudioManager).mode
            val inCall = PhoneCalls.inCall(mode)
            // Only a call EchoLedger would record (P-133): another app's voice chat in that mode (a game's) says nothing.
            val call = if (inCall && !ready && !warnedThisCall) callToWarn(mode, noticedCallApp(), settings) else null
            if (call != null) {
                warnedThisCall = true
                CaptureLog.add(this@RecordingService, "call seen without the helper", call.wire)
                journalUnseenCall(call)
                Notifications.captureNotReady(this@RecordingService)
            }
            // The helper says when a call ends, but one that stopped during it never does, and the next call would be taken
            // for this one. No call at two looks in a row, and none being recorded: it is over. Another call that rings takes
            // the audio mode from this one: only a quiet phone is in no call.
            if (mode == AudioManager.MODE_NORMAL && !wasInCall && capture == null && callState is CallState.InCall) {
                CaptureLog.add(this@RecordingService, "call ended", "seen by the phone's audio mode")
                onCallEvent(CallEvent.CallEnded(System.currentTimeMillis()))
            }
            if (!inCall) {
                if (wasInCall) callEndedAtMs = System.currentTimeMillis()
                warnedThisCall = false
                audioCallId?.let {
                    CallJournal.ended(this@RecordingService, it)
                    com.echoledger.mobile.calls.MissedRecordingWorker.soon(this@RecordingService)
                }
                audioCallId = null
            }
            wasInCall = inCall
            lookAtStoppedCall()
            // Only while the phone is in a call: a helper that came back after the call never says that it ended.
            if (inCall) backupIfMissed(ready)
            main.postDelayed(this, WATCHDOG_MS)
        }
    }

    private fun persistArmed(value: Boolean) {
        lifecycleScope.launch {
            graph.settings.update { it.copy(autoRecordArmed = value) }
            WidgetStateStore.refresh(this@RecordingService)
        }
    }

    /**
     * The helper's capture states (since v1.3): a SIM call holding the app call being recorded (paused until it is
     * back), an other side or phone line that gives no sound (its reason is kept for the after-call card), and my own
     * mute in the call app.
     */
    private fun onHelperState(state: String) {
        val session = capture ?: return
        when (state) {
            "suspended" -> {
                session.held = true
                checks?.paused(session.id, true)
                pillState.value = PillMachine.reduce(pillState.value, PillEvent.Held(true)).first
                refresh(session, "Paused while a phone call holds this call")
            }

            "resumed" -> {
                session.held = false
                checks?.paused(session.id, session.paused)
                pillState.value = PillMachine.reduce(pillState.value, PillEvent.Held(false)).first
                refresh(session)
            }

            "far_silent", "line_silent" -> {
                session.warning = CaptureProblems.recent(this) ?: "The other side of this call gave no sound."
                pillState.value = PillMachine.reduce(pillState.value, PillEvent.Warning(session.warning)).first
                refresh(session, "Not hearing the other side")
            }

            // The call app's own mute: not a fault, so it is only shown while it lasts.
            "self_muted" -> refresh(session, "You muted yourself in the call")

            "self_unmuted" -> refresh(session)

            // The phone line's sources the helper tried and which opened (since v1.8, 0.3): for the SIM call's summary.
            else -> if (state.startsWith("line ")) {
                session.line = state.removePrefix("line ")
            } else if (state.startsWith("stats ")) {
                CaptureLog.add(this, "helper", state)
            }
        }
    }

    /** A phone call is ringing on the "Record this phone call?" notification (Ask each time). */
    private var phoneCallAsked = false

    /** The package of the last call the helper reported (its call notifications tell when it was answered). */
    @Volatile private var lastCallPackage: String? = null

    /** "Record" was tapped on the ask notification: the call is on, so nothing waits for an answer. */
    private var recordingAskedCall = false

    /** The journal's entry for the phone call the ask notification is about. */
    private var askedCallId: String? = null

    /** The call the backup start already tried, so a helper that refuses is not asked again every 5 s. */
    private var backupTried: String? = null

    /** The call whose recording the person ended while it goes on ([StoppedCall]); in a new process, the last one's. */
    private var stoppedCall: StoppedCall.Mark? = null

    /** The recordings the helper has begun: another one never takes the id of any, so what is saved is not written over. */
    private val begun = mutableSetOf<String>()

    /** The person ended [session] while its call goes on: from now on nothing records that call by itself ([StoppedCall]). */
    private fun leaveAlone(session: Capture) {
        if (!armed) return
        val call = callState as? CallState.InCall
        // A voice note from before the call is not a recording of the call.
        if (call != null && !session.fromCall && session.startedAt.toEpochMilli() < call.startedAtMs) return
        // One by hand during a call nobody reported; not when it went on after that call.
        val app = call?.app?.wire ?: session.sourceApp.takeIf { session.viaHelper && inCallNow() } ?: return
        stoppedCall = StoppedCall.Mark(app)
        StoppedCall.keep(this, app)
    }

    /** A look at the phone's audio mode: whether the call that is left alone has ended. */
    private fun lookAtStoppedCall() {
        val mark = stoppedCall ?: return
        val mode = (getSystemService(AUDIO_SERVICE) as AudioManager).mode
        stoppedCall = StoppedCall.look(mark, mode, System.currentTimeMillis())
        if (stoppedCall != null) return
        StoppedCall.over(this)
        // A helper that went away never said the end: the next call must not be taken for this one.
        if (capture == null && callState is CallState.InCall) callState = CallState.Idle
    }

    private fun isLeftAlone(app: SourceApp): Boolean {
        lookAtStoppedCall()
        return stoppedCall?.let { StoppedCall.same(it, app) } == true
    }

    /**
     * A5 (since v1.5): a call was detected but nothing records it 5 s later (a missed start, a helper that came back
     * late): recording starts by itself, and the pill says "Recording started (backup)".
     */
    private fun backupIfMissed(helperReady: Boolean) {
        var call = callState as? CallState.InCall ?: return
        if (isLeftAlone(call.app)) return
        val due = com.echoledger.mobile.core.AfterCallCheck.backupDue(
            call.startedAtMs,
            System.currentTimeMillis(),
            recording = capture != null || finalizing > 0,
            helperReady = helperReady,
            alreadyTried = backupTried == call.recordingId
        )
        if (!due) return
        val id = com.echoledger.mobile.core.AfterCallCheck.backupId(call.recordingId, begun)
        if (id != call.recordingId) {
            call = call.copy(recordingId = id)
            callState = call
            journalCallId = call.recordingId
            CallJournal.seen(this, call.recordingId, call.app.wire, CallJournal.Seen.HELPER)
        }
        backupTried = call.recordingId
        CaptureLog.add(this, "backup start", "${call.app.wire}: call seen without a recording")
        startHelperCapture(call.app.wire, call.recordingId, fromCall = true, note = "backup start")
        capture?.let { refresh(it, "Recording started (backup)") }
    }

    private fun onCallEvent(event: CallEvent) {
        if (event is CallEvent.CallStarted && isLeftAlone(event.app)) {
            CaptureLog.add(this, "call left alone", "${event.app.wire}: its recording was ended by hand")
            return
        }
        if (event is CallEvent.CallStarted && callState !is CallState.InCall) {
            // The capture journal (since v1.8): the helper saw a call while auto-record was armed.
            journalCallId = event.recordingId
            CallJournal.seen(this, event.recordingId, event.app.wire, CallJournal.Seen.HELPER)
            CallJournal.stage(this, event.recordingId, CallJournal.Stage.ARMED, "helper ready")
        }
        if (event is CallEvent.CallEnded) {
            journalCallId?.let { CallJournal.ended(this, it) }
            // A SIM call EchoLedger never got to record: the Phone app's own recording of it is looked for once it has
            // been saved (since v1.8, 0.3), and the detector waits for it. One being recorded is decided when it is
            // saved (a silent, one-sided or lost recording looks for it too).
            (callState as? CallState.InCall)?.takeIf { it.app == SourceApp.PHONE_CALL && capture?.id != it.recordingId }?.let {
                com.echoledger.mobile.calls.PhoneAppRecordings.schedule(this, it.startedAtMs, System.currentTimeMillis())
            }
            // The missed-recording detector looks at this call once its recording is saved.
            com.echoledger.mobile.calls.MissedRecordingWorker.soon(this)
        }
        if (event is CallEvent.CallStarted && !com.echoledger.mobile.calls.CallChoice.recordsCallsAutomatically(settings)) {
            // After each call: Don't record calls (since 2.0.5). Record and the pill still record a call by hand.
            CallJournal.finish(this, event.recordingId, CallJournal.Result.NOT_WANTED, CallJournal.NotWanted.CALLS_OFF)
            return
        }
        if (event is CallEvent.CallStarted && !com.echoledger.mobile.net.StorageWatch.recordsCalls(this)) {
            // Storage full with the safety net off (STO-C, full_device_days 0): calls aren't recorded until there's space.
            // Record and the pill still record by hand; a recording refused mid-way is still kept on the phone.
            CallJournal.finish(this, event.recordingId, CallJournal.Result.NOT_WANTED, CallJournal.NotWanted.STORAGE_FULL)
            CaptureLog.add(this, "call not recorded", "storage full")
            Notifications.storageNotRecorded(this)
            com.echoledger.mobile.overlay.StartBanner.showNotRecorded(this, settings.themeMode) {
                runCatching {
                    startActivity(
                        Intent(this, com.echoledger.mobile.MainActivity::class.java)
                            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
                            .putExtra(com.echoledger.mobile.MainActivity.EXTRA_OPEN, com.echoledger.mobile.MainActivity.OPEN_FREE_UP)
                    )
                }
            }
            return
        }
        if (event is CallEvent.CallStarted && event.app == SourceApp.PHONE_CALL) {
            // SIM calls follow "Record phone calls" (since v1.2): off, ask each time, or always.
            when (PhoneCalls.mode(settings.phoneCalls)) {
                PhoneCalls.OFF -> {
                    CallJournal.finish(this, event.recordingId, CallJournal.Result.NOT_WANTED, CallJournal.NotWanted.PHONE_CALLS_OFF)
                    return
                }

                PhoneCalls.ASK -> {
                    phoneCallAsked = true
                    askedCallId = event.recordingId
                    CaptureLog.add(this, "phone call", "asked whether to record")
                    Notifications.askRecordPhoneCall(this)
                    return
                }
            }
        } else if (event is CallEvent.CallStarted && !AutoRecordRules.records(event.app, settings.autoRecordApps)) {
            // A call in an app whose auto-record switch is off is not recorded (B1); recording by hand still works.
            CallJournal.finish(this, event.recordingId, CallJournal.Result.NOT_WANTED, CallJournal.NotWanted.autoRecordOff(event.app.label))
            return
        }
        if (event is CallEvent.CallEnded && phoneCallAsked) {
            phoneCallAsked = false
            askedCallId?.let { CallJournal.finish(this, it, CallJournal.Result.NOT_WANTED, CallJournal.NotWanted.RECORD_NOT_CHOSEN) }
            askedCallId = null
            Notifications.cancelAskRecordPhoneCall(this)
        }
        reduceCall(event)
        if (event is CallEvent.CallEnded) lookAtStoppedCall()
    }

    /**
     * "Record" on the ask notification: the phone call still going on is recorded from now, and a voice note gives way to it
     * ([startCallCapture]). The question never closes without a word: a recording that can't start says so.
     */
    private fun recordAskedPhoneCall() {
        Notifications.cancelAskRecordPhoneCall(this)
        if (phoneCallAsked) return recordPhoneCallNow()
        // The app was started again since the question. Auto-record comes back first: it is what hears the call's end.
        lifecycleScope.launch {
            settings = graph.settings.current()
            val inCall = { getSystemService(AudioManager::class.java)?.mode == AudioManager.MODE_IN_CALL }
            if (settings.autoRecordArmed && !armed && inCall()) arm()
            if (armed && inCall()) recordPhoneCallNow() else settle()
        }
    }

    private fun recordPhoneCallNow() {
        if (capture?.fromCall == true) return settle()
        phoneCallAsked = false
        CaptureLog.add(this, "phone call", "recording (asked)")
        recordingAskedCall = true
        // The journal's entry for this call becomes the recording's; the one of an app that was closed since is over.
        val id = askedCallId ?: UUID.randomUUID().toString().also {
            journalCallId = it
            CallJournal.seen(this, it, SourceApp.PHONE_CALL.wire, CallJournal.Seen.BY_HAND)
        }
        askedCallId = null
        reduceCall(CallEvent.CallStarted(SourceApp.PHONE_CALL, id, System.currentTimeMillis()))
        recordingAskedCall = false
    }

    private fun reduceCall(event: CallEvent) {
        val (next, effects) = CallStateMachine.reduce(callState, event)
        callState = next
        for (effect in effects) {
            when (effect) {
                is CallEffect.StartCapture -> startCallCapture(effect)
                is CallEffect.StopCaptureAndAsk -> stopCapture(fromCall = true, reason = "call ended")
                is CallEffect.Discard -> discardCapture(effect.recordingId, "shorter than 3 s")
                is CallEffect.Keep -> UploadWorker.enqueue(this, effect.recordingId)
            }
        }
    }

    /**
     * One recording at a time (PILL-01): a call that begins during a voice note recorded by hand saves the voice note
     * ("a call began") and records the call, in the same pill, which says "Voice note saved" for a moment. Without the
     * capture helper the call can't be recorded, so the voice note goes on as before.
     */
    private fun startCallCapture(effect: CallEffect.StartCapture) {
        val current = capture
        val switching = current != null && givesWayToCall(current.sourceApp, current.fromCall, graph.helper.helper != null)
        if (switching) {
            CaptureLog.add(this, "voice note saved", "a call began (${effect.app.label})")
            stopCapture(fromCall = false, reason = "a call began", keepPill = true)
        }
        startHelperCapture(effect.app.wire, effect.recordingId, fromCall = true)
        if (!switching) return
        if (capture != null) {
            onPillEvent(PillEvent.Note(PillState.Notice.VOICE_NOTE_SAVED))
        } else {
            // The call could not be recorded after all: the voice note is saved, and its pill goes.
            CaptureLog.add(this, "voice note saved", "the call that began could not be recorded")
            hideControls()
        }
    }

    // ---- Capture ------------------------------------------------------------------------------------------------

    /**
     * The record button: during a call it records both sides through the helper (as before); otherwise it is a voice
     * note from the phone's own microphone (since 1.3.2: it went through the call path, whose pairer waits for the
     * other side, so the timer stayed at 0:00, the voice was quiet and the note was filed as "other").
     */
    private fun startManual(from: String? = null) {
        // Since v1.5: a viewer records nothing (the server would refuse the upload too).
        if (settings.plan.viewer) {
            Toast.makeText(this, com.echoledger.mobile.core.PlanState.viewerText(settings.plan.workspace), Toast.LENGTH_LONG).show()
            settle()
            return
        }
        val id = UUID.randomUUID().toString()
        if (Build.VERSION.SDK_INT >= 34 && graph.helper.helper != null && inCallNow()) {
            startHelperCapture(SourceApp.OTHER.wire, id, fromCall = false, from = from)
        } else {
            startMicCapture(id, SourceApp.VOICE_NOTE.wire, from = from)
        }
    }

    /**
     * A Record now from the app shortcut, the tile or the widget ([from]) that cannot record: without the microphone
     * permission ([noMic]) the app opens on the Ready check, which asks for it; when Android refuses the start, on the
     * voice note page, which says why (v2.1 UX-24). Never for anything else (an automatic call has no [from]). Best effort.
     */
    private fun openTheAppIfAsked(from: String?, noMic: Boolean = false) {
        if (from !in OPENS_THE_APP) return
        if (noMic) {
            com.echoledger.mobile.tile.TileTrampolineActivity.openApp(
                this,
                com.echoledger.mobile.MainActivity.OPEN_READY,
                fix = com.echoledger.mobile.core.ReadyFix.MICROPHONE
            )
        } else {
            com.echoledger.mobile.tile.TileTrampolineActivity.openApp(this, com.echoledger.mobile.shortcuts.AppShortcuts.OPEN_VOICE_NOTE)
        }
    }

    /** A call is going on (an app call or the phone line), so the record button should take both sides. */
    private fun inCallNow(): Boolean {
        val mode = getSystemService(android.media.AudioManager::class.java)?.mode
        return callState is CallState.InCall || mode == android.media.AudioManager.MODE_IN_CALL ||
            mode == android.media.AudioManager.MODE_IN_COMMUNICATION
    }

    private fun startHelperCapture(sourceApp: String, id: String, fromCall: Boolean, note: String? = null, from: String? = null) {
        if (capture != null) return
        val helper = graph.helper.helper
        if (helper == null) {
            // A call detected without the helper cannot fall back to the mic from the background.
            if (fromCall) {
                journalFailed(id, MissedReason.HELPER_NOT_ARMED)
                // The person has just said Record: the answer is said now, not after the call.
                if (recordingAskedCall) Notifications.captureNotReady(this)
                settle()
            } else {
                startMicCapture(id, from = from)
            }
            return
        }
        if (!fromCall) CallJournal.seen(this, id, sourceApp, CallJournal.Seen.BY_HAND)
        val phone = sourceApp == SourceApp.PHONE_CALL.wire
        val session = Capture(id, sourceApp, channels = 2, fromCall = fromCall, clientId = settings.clientId)
        session.title = if (phone) "Recording phone call" else "Recording call"
        session.detail = "Both sides recorded"
        capture = session
        session.keepSafe()
        // A practice hears the microphone alone: it ends before the recording's own microphone opens (V23-24).
        AssistHub.recordingStarting()
        if (!goForeground(mic = false, title = session.title, detail = session.detail)) {
            session.cancel()
            capture = null
            journalFailed(id, MissedReason.PERMISSION, "Android did not let the recording start in the background.")
            if (recordingAskedCall) Notifications.noAudio(this, callNotRecorded = true)
            openTheAppIfAsked(from)
            settle()
            return
        }
        val pipe = ParcelFileDescriptor.createPipe()
        val micSource = if (settings.micSource == "mic") MediaRecorder.AudioSource.MIC else MediaRecorder.AudioSource.VOICE_COMMUNICATION
        // Only what the helper says about this start counts (an older problem is from another capture).
        val askedAt = System.currentTimeMillis()
        // Before the helper starts: it can say in the same moment that a side has no sound.
        if (callWindow(settings)) expectChecks(session)
        val started = runCatching {
            if (phone) {
                helper.startPhoneCapture(
                    pipe[1],
                    Pcm.CAPTURE_RATE,
                    micSource
                )
            } else {
                helper.startCapture(pipe[1], Pcm.CAPTURE_RATE, micSource)
            }
        }
            .onFailure { CaptureProblems.record(this, "Call capture could not start: ${it.message ?: it.javaClass.simpleName}") }
            .getOrDefault(false)
        CaptureLog.add(
            this,
            "capture start",
            if (started) "helper recording" else "helper refused: ${CaptureProblems.since(this, askedAt) ?: "no reason given yet"}"
        )
        pipe[1].close()
        if (!started) {
            pipe[0].close()
            session.cancel()
            capture = null
            checks?.expectsNoMore(id)
            if (fromCall) {
                // A call that could not be recorded is said so at once, with the helper's reason (its words come a
                // moment after its answer from the other process), never silently skipped.
                whenProblemSince(askedAt) { problem ->
                    val (reason, detail) = MissedReason.ofProblem(problem)
                    journalFailed(id, reason, detail)
                    if (phone) simCallSummary("nothing opened: ${problem ?: "no reason given"}")
                    if (phone && detail == MissedReason.PHONE_LINE) {
                        // The line the phone keeps for its own Phone app: never the helper advice (since v1.8 0.3).
                        com.echoledger.mobile.calls.PhoneAppRecordings.lineNotice(applicationContext, settings)
                            ?.let { Notifications.phoneLineNotRecorded(applicationContext, it) }
                    } else {
                        // Any other reason (the microphone busy, a permission) keeps its own words and the Setup button.
                        Notifications.noAudio(applicationContext, problem, callNotRecorded = true)
                    }
                }
                settle()
            } else {
                val (reason, detail) = MissedReason.ofProblem(CaptureProblems.since(this, askedAt))
                journalFailed(id, reason, detail)
                startMicCapture(id)
            }
            return
        }
        begun += id
        // A phone line that gives both voices on one track is recorded as one channel (speakers told apart later); so
        // is an app call below Android 14, which holds only your voice.
        session.channels = runCatching { helper.captureChannels() }.getOrDefault(2).coerceIn(1, 2)
        if (session.channels == 1) {
            val what = if (phone) "Both voices on one track" else "Your voice only"
            session.detail = what
            checks?.expectsNoMore(id)
        }
        CaptureLog.add(
            this,
            "capture channels",
            if (session.channels ==
                2
            ) {
                "both sides apart"
            } else if (phone) {
                "one track"
            } else {
                "your voice only"
            }
        )
        CallJournal.stage(
            this,
            id,
            CallJournal.Stage.STARTED,
            listOfNotNull(
                note,
                if (session.channels ==
                    2
                ) {
                    null
                } else if (phone) {
                    "one track"
                } else {
                    "your voice only"
                }
            ).joinToString(", ").ifEmpty { null }
        )
        if (fromCall && !recordingAskedCall) waitForAnswer(session, phone)
        session.readerThread = thread(name = "el-pipe-reader") {
            val failure = runCatching {
                java.io.DataInputStream(ParcelFileDescriptor.AutoCloseInputStream(pipe[0])).use { input ->
                    // Whole 20 ms stereo frames only, so the two channels never swap when a read ends mid-frame.
                    val block = ByteArray(Pcm.CAPTURE_RATE / 50 * 4)
                    while (session.active) {
                        val n = runCatching {
                            input.readFully(block)
                            block.size
                        }.getOrElse { 0 }
                        if (n <= 0) break
                        if (session.channels == 1) {
                            val left = Pcm.deinterleave(Pcm.fromLittleEndianBytes(block, n)).first
                            val bytes = Pcm.toLittleEndianBytes(left)
                            session.consume(bytes, bytes.size)
                        } else {
                            session.consume(block, n)
                        }
                    }
                }
            }.exceptionOrNull()
            if (failure != null || pipeEndEndsRecording()) soundEnded(session, failure)
        }
        session.helperStop = { runCatching { helper.stopCapture() } }
        session.viaHelper = true
        afterStart(session)
    }

    /**
     * Since v1.5 an automatic call recording waits for the answer ([ConnectGate]): an answered incoming call (its
     * notification rang in) or a call whose timer already runs opens at once; a later "answered" notice opens the gate
     * at the timer's base; otherwise the audio decides, or a SIM call's talk time at the end.
     */
    private fun waitForAnswer(session: Capture, sim: Boolean) {
        val gate = ConnectGate(session.channels)
        session.gate = gate
        session.callPackage = if (sim) null else lastCallPackage
        val startMs = session.startedAt.toEpochMilli()
        fun apply(notice: CallNotices.Notice) {
            // The twin app's notice (WhatsApp for WhatsApp Business): the call is in that app.
            if (!sim && notice.pkg != session.callPackage) {
                CaptureLog.add(this, "call app corrected", "${session.callPackage} → ${notice.pkg}")
                session.callPackage = notice.pkg
            }
            when (notice.kind) {
                CallNotices.Kind.INCOMING -> gate.openAt(0, "incoming call answered")
                CallNotices.Kind.ANSWERED -> gate.openAt((notice.answeredAtMs ?: startMs) - startMs, "call notification timer")
                CallNotices.Kind.RINGING_OUT -> Unit
            }
        }
        CallNotices.latest(session.callPackage, sim, sinceMs = startMs - INCOMING_LOOKBACK_MS)?.let(::apply)
        CallNotices.onNotice = { notice -> if (CallNotices.matches(notice, session.callPackage, sim)) apply(notice) }
        session.detailAfterAnswer = session.detail
        session.detail = "Waiting for an answer · the recording starts when the call is picked up"
        CaptureLog.add(this, "waiting for the answer", if (sim) "phone call" else session.callPackage ?: "call")
    }

    @SuppressLint("MissingPermission")
    private fun startMicCapture(id: String, sourceApp: String = SourceApp.OTHER.wire, from: String? = null) {
        if (capture != null) return
        if (checkSelfPermission(android.Manifest.permission.RECORD_AUDIO) != PackageManager.PERMISSION_GRANTED) {
            Log.w(TAG, "RECORD_AUDIO not granted")
            openTheAppIfAsked(from, noMic = true)
            settle()
            return
        }
        CallJournal.seen(this, id, sourceApp, CallJournal.Seen.BY_HAND)
        val session = Capture(id, sourceApp, channels = 1, fromCall = false, clientId = settings.clientId)
        session.micFgs = true
        session.title = if (sourceApp == SourceApp.VOICE_NOTE.wire) "Voice note" else "Recording"
        session.detail = "Microphone"
        capture = session
        session.keepSafe()
        // A practice hears the microphone alone: it ends before the recording's own microphone opens (V23-24).
        AssistHub.recordingStarting()
        if (!goForeground(mic = true, title = session.title, detail = session.detail)) {
            session.cancel()
            capture = null
            journalFailed(id, MissedReason.PERMISSION, "Android did not let the recording start in the background.")
            openTheAppIfAsked(from)
            settle()
            return
        }
        val frames = Pcm.CAPTURE_RATE / 100
        // Since v1.5: phone makers' audio can refuse a recorder in ways Android does not document. It is said and logged
        // (CaptureProblems), never a crash.
        val record = runCatching {
            AudioRecord.Builder()
                .setAudioSource(MediaRecorder.AudioSource.VOICE_RECOGNITION)
                .setAudioFormat(
                    AudioFormat.Builder().setSampleRate(
                        Pcm.CAPTURE_RATE
                    ).setChannelMask(AudioFormat.CHANNEL_IN_MONO).setEncoding(AudioFormat.ENCODING_PCM_16BIT).build()
                )
                // Room for a second of sound: the file is written through to the storage every two seconds, and a slow
                // phone may hold the reader up while it does.
                .setBufferSizeInBytes(
                    maxOf(
                        AudioRecord.getMinBufferSize(Pcm.CAPTURE_RATE, AudioFormat.CHANNEL_IN_MONO, AudioFormat.ENCODING_PCM_16BIT) * 4,
                        Pcm.CAPTURE_RATE * 2
                    )
                )
                .build()
        }.getOrElse { failure ->
            micFailed(session, failure)
            return
        }
        // The chosen microphone while connected (B5); the system's choice otherwise.
        CaptureHealth.preferredDevice(this, settings.inputDevice)?.let { record.setPreferredDevice(it) }
        session.readerThread = thread(name = "el-mic-reader") {
            val shorts = ShortArray(frames * 4)
            var heard = false
            var failed: Throwable? = null
            try {
                record.startRecording()
                if (BluetoothMic.inUse(this@RecordingService, record)) session.bluetoothMic = true
                var failedReads = 0
                while (session.active) {
                    val n = record.read(shorts, 0, shorts.size)
                    if (n > 0) {
                        failedReads = 0
                        heard = true
                        session.consume(Pcm.toLittleEndianBytes(shorts.copyOf(n)), n * 2)
                    } else if (n < 0 && ++failedReads >= MAX_FAILED_MIC_READS) {
                        CaptureProblems.record(
                            this@RecordingService,
                            "The microphone stopped giving sound (error $n). What was recorded until then is kept."
                        )
                        CaptureLog.add(this@RecordingService, "microphone stopped", "read error $n")
                        break
                    }
                }
            } catch (failure: Exception) {
                failed = failure
                // After its first sound the microphone works: what failed is the writing of it.
                if (!heard) {
                    CaptureProblems.record(
                        this@RecordingService,
                        "The microphone could not start: ${failure.message ?: failure.javaClass.simpleName}"
                    )
                    CaptureLog.add(this@RecordingService, "microphone failed", failure.javaClass.simpleName)
                }
            } finally {
                runCatching { record.stop() }
                record.release()
            }
            soundEnded(session, failed)
        }
        afterStart(session)
    }

    /**
     * From a recording's reader: its sound has ended. When nobody stopped it, the microphone or the helper gave up, or
     * this phone could not write the sound ([failure]): what was recorded until then is saved as at Stop, and the person
     * is told, never a recording that goes on with its clock standing still.
     */
    private fun soundEnded(session: Capture, failure: Throwable?) {
        if (!session.active) return
        failure?.let {
            Log.e(TAG, "the recording's sound failed", it)
            CaptureLog.add(this, "sound failed", it.javaClass.simpleName)
            session.writeFailed = true
        }
        // A line goes dead a moment before the phone and the helper say that the call is over.
        main.postDelayed({ endBySound(session) }, if (session.viaHelper) CALL_END_WAIT_MS else 0)
    }

    private fun endBySound(session: Capture) {
        if (capture !== session) return
        // Another call that rings takes the audio mode from the one going on: only a quiet phone is in no call.
        if (session.viaHelper && (getSystemService(AUDIO_SERVICE) as AudioManager).mode == AudioManager.MODE_NORMAL) {
            // The call's own end, as the helper says it; once more from the helper changes nothing.
            if (session.fromCall) onCallEvent(CallEvent.CallEnded(System.currentTimeMillis()))
            if (capture === session) stopCapture(fromCall = session.fromCall, reason = "call ended")
            return
        }
        session.endedEarly = true
        if (session.fromCall) {
            // The call goes on. What the person did not want of it stays unrecorded; else the backup start records the
            // rest, as a recording of its own, once the helper is there (again after a second loss, never in a circle).
            if (session.deleting || session.paused) {
                leaveAlone(session)
            } else if (session.recordedMs() >= com.echoledger.mobile.core.AfterCallCheck.BACKUP_AFTER_MS) {
                backupTried = null
            }
        }
        stopCapture(fromCall = session.fromCall, reason = "its sound ended by itself")
    }

    /** A recorder this phone would not open: said in the log and to the person, and nothing is left running. */
    private fun micFailed(session: Capture, failure: Throwable) {
        val why = failure.message ?: failure.javaClass.simpleName
        CaptureProblems.record(this, "The microphone could not start: $why")
        CaptureLog.add(this, "microphone failed", failure.javaClass.simpleName)
        journalFailed(session.id, if (failure is SecurityException) MissedReason.PERMISSION else MissedReason.MIC_BUSY)
        session.cancel()
        capture = null
        AssistHub.recordingSession(null)
        Notifications.noAudio(this, CaptureProblems.recent(this), callNotRecorded = false)
        settle()
    }

    /**
     * One line per SIM call (since v1.8, 0.3) in the capture log and in logcat (`adb logcat -s EchoLedgerSim`): the
     * phone-line sources the helper tried and which opened, and whether each side had sound. No names or numbers.
     */
    private fun simCallSummary(text: String) {
        CaptureLog.add(this, "sim call", text)
        Log.i(SIM_TAG, "sim call: $text")
    }

    /** "heard (peak -12.0 dBFS)", or "silent" below the silence floor. */
    private fun heard(peakDb: Double): String =
        if (peakDb > com.echoledger.mobile.core.AfterCallCheck.SILENT_PEAK_DB) "heard (peak ${"%.1f".format(peakDb)} dBFS)" else "silent"

    /**
     * What the helper said about the capture asked for at [askedAt], to [then]: at once when its words are here, else a
     * moment later (they come from its own process after its answer); never a problem from an earlier capture.
     */
    private fun whenProblemSince(askedAt: Long, then: (String?) -> Unit) {
        CaptureProblems.since(this, askedAt)?.let { return then(it) }
        val app = applicationContext
        main.postDelayed({ then(CaptureProblems.since(app, askedAt)) }, PROBLEM_WAIT_MS)
    }

    /**
     * The journal: the recording [id] stopped before it was saved, for [reason] (said to the person in [detail], plain
     * words; the reason's own sentence by default).
     */
    private fun journalFailed(id: String, reason: MissedReason, detail: String = reason.detail) {
        CallJournal.fail(this, id, reason.wire, detail)
    }

    private fun afterStart(session: Capture) {
        // A call through a Bluetooth headset: transcripts are less accurate (said on the Record tab, kept in the log).
        if (BluetoothMic.inUse(this)) session.bluetoothMic = true
        if (session.bluetoothMic) CaptureLog.add(this, "bluetooth mic", BluetoothMic.NOTE)
        isRecording = true
        // The Quick Settings tile reads "Recording 0:00" from now on (v2.1 UX-24).
        com.echoledger.mobile.tile.RecordTileService.refresh(this)
        // The pill's look is decided here, at the recording's start, and never changes during it (2.0.0-a); a pill kept
        // from a voice note a call took over stays the pill it was.
        if (pill == null) {
            pillV2 =
                com.echoledger.mobile.ui.v2.shell.UiFlags(
                    settings.uiFlags,
                    settings.uiClassic
                ).isOn(com.echoledger.mobile.ui.v2.shell.UiFlags.RECORDING_CONTROLS)
        }
        // What the pill shows: who (when known), where from, and whether both sides of a call are recorded (Take a screenshot).
        session.who = whoNow(session)
        pillState.value =
            PillState(
                mode = if (settings.pillDot) PillState.Mode.DOT else PillState.Mode.PILL,
                language = Languages.chip(session.language),
                call = session.fromCall,
                who = session.who,
                source = session.sourceApp,
                inCall = session.inCall,
                // "Storage almost full" / "Storage full" (STO-C), as the storage stood when it started.
                storage = com.echoledger.mobile.net.StorageWatch.recordNote(this)
            )
        val oneTrack = callWindow(settings) && session.viaHelper && session.channels == 1 &&
            session.sourceApp == SourceApp.PHONE_CALL.wire
        captionFeed.value = CaptionFeed(noChecks = if (oneTrack) captionWords(R.string.v2_cap_checks_one_track) else null)
        publish(session)
        showControls()
        main.removeCallbacks(ticker)
        main.postDelayed(ticker, TICK_MS)
        lifecycleScope.launch { WidgetStateStore.refresh(this@RecordingService) }
        // Captions are one tap away on the pill; they open by themselves only with "Show captions during calls" on.
        if (settings.captionsDuringCalls) onPillEvent(PillEvent.ToggleCaptions)
    }

    /** The control pill (since v1.3; replaces the click-through caption bubble). Needs "Display over other apps". */
    private fun showControls() {
        if (!Settings.canDrawOverlays(this)) return
        val current = pill ?: ControlPill(
            this,
            pillState,
            v2 = pillV2,
            onEvent = { event -> onPillEvent(event) },
            onMoved = { edge, y, landscape ->
                lifecycleScope.launch {
                    graph.settings.update {
                        if (landscape) it.copy(pillEdge = edge, pillYLandscape = y) else it.copy(pillEdge = edge, pillY = y)
                    }
                }
            },
            edge = settings.pillEdge,
            yFraction = settings.pillY,
            yFractionLandscape = settings.pillYLandscape
        ).also { pill = it }
        current.show()
    }

    /**
     * Takes the recording's floating windows away. [keepPill]: the pill window stays on screen, as it is, for the
     * recording that follows at once (a call taking over from a voice note), so it is never closed and opened again.
     */
    private fun hideControls(keepPill: Boolean = false) {
        com.echoledger.mobile.overlay.StartBanner.hide()
        if (!keepPill) {
            pill?.hide()
            pill = null
        }
        panel?.hide()
        panel = null
        // The recording's call ended: the pill's and the captions' choices end with it, and the next call starts Private
        // (CA-A4, D2).
        com.echoledger.mobile.core.ShareGuard.closed(com.echoledger.mobile.core.LiveWindow.CAPTIONS)
        // A voice note that becomes a call keeps its pill window, yet the call starts Private like any other.
        com.echoledger.mobile.core.ShareGuard.closed(com.echoledger.mobile.core.LiveWindow.PILL)
        if (keepPill) {
            pill?.avoid(null)
        } else {
            pillState.value = PillState(mode = PillState.Mode.HIDDEN)
        }
        captionFeed.value = CaptionFeed()
    }

    /**
     * A tap on the pill, the caption panel, the notification or the Live view; the machine decides, the effects run here.
     * Internal for tests, which tap the pill through it.
     */
    internal fun onPillEvent(event: PillEvent) {
        val before = pillState.value
        val (next, effects) = PillMachine.reduce(before, event)
        pillState.value = next
        // From the tap on, not only once its Undo has run out: the app or the helper may be gone before that.
        if (next.discarding && !before.discarding) capture?.let { leaveAlone(it) }
        if (event is PillEvent.Undo && before.discarding) {
            stoppedCall = null
            StoppedCall.over(this)
        }
        if ((next.mode == PillState.Mode.DOT) != (before.mode == PillState.Mode.DOT) && next.mode != PillState.Mode.HIDDEN) {
            lifecycleScope.launch { graph.settings.update { it.copy(pillDot = next.mode == PillState.Mode.DOT) } }
        }
        val session = capture
        if (session != null && session.deleting != (next.discardAtMs != null)) {
            session.deleting = next.discardAtMs != null
            session.noteNow()
        }
        for (effect in effects) {
            when (effect) {
                PillEffect.Pause -> session?.let { pause(it) }

                PillEffect.Resume -> session?.let { resume(it) }

                PillEffect.ShowCaptions -> showCaptions(session)

                PillEffect.HideCaptions -> closeCaptionPanel()

                PillEffect.NextLanguage -> session?.let { setLanguage(it, Languages.next(it.language)) }

                PillEffect.Stop -> stopByHand("Stop on the recording controls (tapped twice)")

                PillEffect.Discard -> session?.let { discardNow(it) }

                is PillEffect.Chose -> session?.let {
                    it.pick = effect.pick
                    val what = if (it.sourceApp == SourceApp.VOICE_NOTE.wire && !it.fromCall) "voice note choice" else "call choice"
                    CaptureLog.add(this, what, "${effect.pick.wire} (on the pill)")
                }

                PillEffect.CaptureScreen -> session?.let { captureScreen(it) }
            }
        }
        // Not after Stop or Discard: the recording notification must not come back.
        capture?.let { refresh(it) }
    }

    /** The floating windows a Take a screenshot took off the screen, for [recordingId]; they come back with its answer. */
    private class HiddenForShot(
        val recordingId: String,
        val pill: Boolean,
        val panel: Boolean,
        val assist: com.echoledger.mobile.ui.v2.assist.AssistAdapter?,
        /** Screen help's look (V23-28), not the pill's screenshot. */
        val look: Boolean = false,
        /** The look's press number (0: none). */
        val press: Int = 0
    )

    /** A Take a screenshot waiting for its answer (one at a time). */
    private var shot: HiddenForShot? = null

    /** No answer in time (the dialog left open, the activity closed by Android): the windows come back anyway. */
    private val shotTimeout = Runnable {
        shot?.let {
            CaptureLog.add(this@RecordingService, "screenshot", "no answer in time; the windows are back")
            if (it.look) {
                com.echoledger.mobile.assist.ScreenLooks.current()?.shotEnded(
                    taken = false,
                    cancelled = true,
                    press = it.press.takeIf { n ->
                        n >
                            0
                    }
                )
            }
            endShot(it)
        }
    }

    /**
     * Take a screenshot on the pill (a call only): Android asks the person in its own dialog ([ScreenshotActivity]), and
     * every EchoLedger floating window is off the screen until the answer comes, so none is in the picture. The
     * activity starts while the pill still shows: Android 15 lets an app that draws over other apps start an activity
     * from the background only while one of its windows is on screen. Never touches the recording.
     */
    private fun captureScreen(session: Capture, look: Boolean = false, press: Int = 0) {
        if (shot != null) {
            // One picture at a time: a look asked meanwhile is told it wasn't taken.
            if (look) {
                com.echoledger.mobile.assist.ScreenLooks.current()?.shotEnded(
                    taken = false,
                    cancelled = false,
                    press = press.takeIf {
                        it >
                            0
                    }
                )
            }
            return
        }
        val request = com.echoledger.mobile.screenshot.Screenshots.Request(
            session.id,
            session.recordedMs(),
            System.currentTimeMillis(),
            look,
            press
        )
        val asked = runCatching {
            startActivity(com.echoledger.mobile.screenshot.ScreenshotActivity.intent(this, request))
        }
        if (asked.isFailure) {
            CaptureLog.add(this, "screenshot", "could not ask Android: ${asked.exceptionOrNull()?.javaClass?.simpleName}")
            if (look) {
                com.echoledger.mobile.assist.ScreenLooks.current()?.shotEnded(taken = false, cancelled = false, press = request.pressNumber)
            } else {
                main.post { if (capture === session) onPillEvent(PillEvent.Captured(false)) }
            }
            return
        }
        CaptureLog.add(this, "screenshot", "asked ${if (look) "by screen help" else "on the pill"} at ${session.ageMs()} ms")
        shot = hideForShot(session.id, look, press)
        main.removeCallbacks(shotTimeout)
        main.postDelayed(shotTimeout, SHOT_TIMEOUT_MS)
    }

    /** Every EchoLedger floating window off the screen: the pill, captions, the Live Assist card and the start banner. */
    private fun hideForShot(recordingId: String, look: Boolean = false, press: Int = 0): HiddenForShot {
        val hidden = HiddenForShot(
            recordingId,
            pill = pill != null,
            panel = panel != null,
            assist = com.echoledger.mobile.overlay.AssistCardWindow.hideForShot(),
            look = look,
            press = press
        )
        // The pill and the panel keep their objects, so they come back where they were.
        pill?.hide()
        panel?.hide()
        // "Recording this call" lasts 5 s and recording is what it says happens anyway: it is not brought back.
        com.echoledger.mobile.overlay.StartBanner.hide()
        return hidden
    }

    /**
     * The windows [hidden] took away come back: the pill and captions while their recording runs, the Live Assist card
     * while its session runs or its screen help answers keep it (its call may have ended while Android's dialog was up).
     */
    private fun endShot(hidden: HiddenForShot) {
        main.removeCallbacks(shotTimeout)
        if (shot === hidden) shot = null
        if (capture != null) {
            if (hidden.pill) pill?.show()
            if (hidden.panel && pillState.value.captions) panel?.show()
        }
        hidden.assist?.let { com.echoledger.mobile.overlay.AssistCardWindow.backFromShot(this, it) }
    }

    /**
     * The answer to Take a screenshot: the pill says "Screenshot saved" (and counts it) or that it was not taken;
     * Cancel in Android's dialog says nothing. The windows come back in every case.
     */
    private fun screenshotAnswered(
        outcome: com.echoledger.mobile.screenshot.Screenshots.Outcome?,
        recordingId: String?,
        look: Boolean = false,
        press: Int = 0
    ) {
        val hidden = shot
        // An answer that isn't for the picture waiting now (an earlier one's, its dialog left open past the timeout,
        // then accepted): the windows stay away for the picture asked now.
        if (hidden != null && (hidden.look != look || (look && press != 0 && hidden.press != press))) {
            CaptureLog.add(this, "screenshot", "a late answer of an earlier picture")
            return
        }
        try {
            CaptureLog.add(this, "screenshot", outcome?.wire ?: "answer not understood")
            val session = capture
            // Screen help's look: the card says what came of it; the pill says nothing.
            if (session != null && session.id == recordingId && !look) {
                when (outcome) {
                    com.echoledger.mobile.screenshot.Screenshots.Outcome.SAVED -> onPillEvent(PillEvent.Captured(true))

                    com.echoledger.mobile.screenshot.Screenshots.Outcome.FAILED -> onPillEvent(PillEvent.Captured(false))

                    com.echoledger.mobile.screenshot.Screenshots.Outcome.CANCELLED,
                    com.echoledger.mobile.screenshot.Screenshots.Outcome.LOOKED,
                    null -> Unit
                }
            }
        } finally {
            hidden?.let { endShot(it) }
            if (capture == null) settle()
        }
    }

    /** Opens the caption panel and, the first time, the live caption streams (captions cost money, so only on request). */
    private fun showCaptions(session: Capture?) {
        if (Settings.canDrawOverlays(this)) {
            val current = panel ?: CaptionPanel(
                this,
                captionFeed,
                pillState,
                settings.captionStyle,
                onClose = {
                    onPillEvent(PillEvent.CaptionsClosed)
                    closeCaptionPanel()
                },
                onNextLanguage = { onPillEvent(PillEvent.NextLanguage) },
                onMoved = { bottom -> pill?.avoid(bottom) }
            ).also { panel = it }
            checks?.let { current.call = callBubble(it) }
            current.show()
        }
        session ?: return
        if (!settings.captionsEnabled) {
            captionFeed.value = captionFeed.value.noticed(captionWords(R.string.v2_cap_notice_off), calm = false)
            return
        }
        // The person opened them: captions Help on every call started are theirs now, and stay.
        session.everyCallCaptions = false
        if (session.captionsStarted) return
        session.captionsStarted = true
        lifecycleScope.launch { startCaptions(session, session.clientId) }
    }

    /** Closing captions only closes the panel: the recording, and the captions for the Live view, carry on. */
    private fun closeCaptionPanel() {
        panel?.hide()
        panel = null
        // Closed: their choice ends with them, so they open Private again (CA-A4).
        com.echoledger.mobile.core.ShareGuard.closed(com.echoledger.mobile.core.LiveWindow.CAPTIONS)
        pill?.avoid(null)
    }

    /** Discard now, once its 8-second undo has run out: deleted at once, nothing uploaded, the open server session removed. */
    private fun discardNow(session: Capture) {
        if (capture !== session) return
        CaptureLog.add(this, "discarded", "by you during the recording")
        session.serverSessionId?.let { DiscardWorker.enqueue(this, session.id, it) }
        discardCapture(session.id, "by you")
    }

    /**
     * A caption session the server opened after its recording ended (captions waited in the server's queue): after a
     * Discard it is deleted on the server, as one opened during the recording is; after a stop the saved recording keeps
     * it when it has none, so Keep finishes it.
     */
    internal fun lateCaptionSession(recordingId: String, sessionId: String, discarded: Boolean) {
        if (discarded) {
            DiscardWorker.enqueue(this, recordingId, sessionId)
            return
        }
        graph.recordings.update(recordingId) { if (it.serverSessionId == null) it.copy(serverSessionId = sessionId) else it }
    }

    /**
     * The token of [session]'s captions, from the second engine when [secondEngine]. Null: there is none, and the caption
     * bubble says why. [again]: it was refused only because Call Assistant was starting, so it is asked for once more.
     * [notNow] hears, before anybody is told, that nobody said no and when to ask again at the soonest.
     */
    private suspend fun captionTicket(
        session: Capture,
        clientId: String?,
        secondEngine: Boolean,
        notNow: (againMs: Long) -> Unit = {},
        refusedBy: String? = null,
        keepsSound: Boolean = false,
        again: suspend () -> CaptionTokens.Outcome.Token?
    ): CaptionTokens.Outcome.Token? {
        val api = keyFor(session) ?: run {
            AssistHub.recordingNotOpened(com.echoledger.mobile.core.Problems.SIGN_IN)
            return null
        }
        val run = session.captionsRun
        session.captionsAsked++
        val channels = if (session.channels == 2) listOf("me", "client") else listOf("me")
        val open = OpenSessionRequest(session.id, session.sourceApp, clientId, session.startedAt.toString(), session.language)
        // Only while this recording runs: a stop, Discard or the call's end during the server's queue asks for nothing
        // more and leaves no "Connecting…" for the next recording.
        val stillWanted = { session.active && capture === session }
        // Said while these captions run: once they stopped with the start they were turned on for, no line of theirs comes.
        val notice = { words: String, calm: Boolean ->
            main.post { if (stillWanted() && run == session.captionsRun) captionFeed.value = captionFeed.value.noticed(words, calm) }
        }
        // The Call Assistant session's names reach these captions (V23-32): noted before the token is asked for.
        val askedAt = session.assistCaptions.asking()
        var unopened: Exception? = null
        val outcome = CaptionTokens(api, terms = com.echoledger.mobile.net.AssistTerms.shared).fetch(
            settings.serverIsV1_1,
            open,
            channels,
            session.serverSessionId,
            stillWanted = stillWanted,
            // The chip may change while the server queues the start: each request asks in the language chosen now.
            language = { session.language },
            // Kept at once: a stop during the wait saves it, and a Discard deletes it on the server. One that opens
            // after the recording ended is deleted after a Discard, else kept on the saved recording.
            onSession = { id ->
                session.serverSessionId = id
                if (!stillWanted()) thread(name = "el-late-session") { lateCaptionSession(session.id, id, session.discarded) }
                // A Call Assistant start waits for no more than this: a token may still queue on the server.
                if (stillWanted()) AssistHub.recordingSession(id, bothSides = session.channels == 2)
            },
            onUnopened = { unopened = it },
            // The server queuing new live sessions (429 streaming_busy): "Starting…" until it lets this one start, or
            // "Connecting…" for captions that were live already.
            onBusy = { notice(captionWords(CaptionTokens.words(session.capacity.queued())), true) },
            // No engine has room: what is said until one has waits, and goes to it first (Madad's ear keeps its own).
            onFull = {
                session.noRoom = true
                if (keepsSound && run == session.captionsRun) session.soundWaits()
                notice(captionWords(CaptionTokens.words(session.capacity.queued(full = true))), true)
            },
            refusedBy = refusedBy,
            // CA-A9: AssemblyAI refused this recording's start as busy, and its two retries: this token asks for Soniox.
            fallback = secondEngine
        ) {
            graph.settings.update { it.copy(clientId = null) }
        }
        session.serverSessionId = outcome.sessionId
        if (!stillWanted()) {
            // A token that came after the stop opens nothing: 0 ms, so the server closes its grant at nothing.
            (outcome as? CaptionTokens.Outcome.Token)?.let { session.reportUnopened(it.token) }
            return null
        }
        val opened = outcome.sessionId
        if (opened != null) {
            AssistHub.recordingSession(opened, bothSides = session.channels == 2)
        } else if (run == session.captionsRun) {
            AssistHub.recordingNotOpened(com.echoledger.mobile.core.Problems.text(unopened, AssistHub.NOT_STARTED))
        }
        when (outcome) {
            is CaptionTokens.Outcome.Token -> {
                session.assistCaptions.running()
                session.quietRefusal = null
                // A start a busy provider refused, or one after a failure, keeps its line until its streams have started.
                if (session.capacity.quiet()) {
                    main.post { if (captionFeed.value.calm) captionFeed.value = captionFeed.value.noticed(null, calm = false) }
                }
                return outcome
            }

            is CaptionTokens.Outcome.Refused -> {
                outcome.againMs?.let(notNow)
                // Around the person's Call Assistant start (API 2.0.0-ch): a token on its way while its session started is
                // asked for once more, and captions turned on for a start say nothing until its session asks again.
                when (session.assistCaptions.refused(askedAt, forAStart = session.everyCallCaptions)) {
                    com.echoledger.mobile.assist.AssistCaptions.Refusal.ASK_AGAIN -> {
                        CaptureLog.add(this, "captions", "asked again: refused while Call Assistant started")
                        return again()
                    }

                    com.echoledger.mobile.assist.AssistCaptions.Refusal.QUIET -> {
                        // The start failed already and took its captions with it: nothing to say.
                        if (run != session.captionsRun || !session.captionsStarted) return null
                        // "Starting…", as the desktop says while its start is on its way (never See plans while its second
                        // ask may come); said if that start fails.
                        notice(captionWords(R.string.v2_cap_notice_starting), true)
                        when (val least = outcome.againMs) {
                            null -> session.quietRefusal = outcome
                            else -> captionsLater(session, com.echoledger.mobile.net.SttCapacity.End.Dropped, least, quiet = true)
                        }
                        return null
                    }

                    com.echoledger.mobile.assist.AssistCaptions.Refusal.SAY -> Unit
                }
                // Nobody answered, or the server failed for now: a network that is away longer than the first wait must not
                // end the captions for the rest of the call. The plan's next waits follow, and its last word is the same.
                outcome.againMs?.let { least ->
                    if (run == session.captionsRun && session.captionsStarted) {
                        captionsLater(session, com.echoledger.mobile.net.SttCapacity.End.Dropped, least)
                    }
                    return null
                }
                // Captions never stop the recording; the caption panel says why they are missing, as calmly as the
                // desktop when they are only unavailable for now, and for the plan names the plan that has them with
                // See plans, which opens nothing until the person taps it.
                main.post { if (stillWanted()) captionFeed.value = refusalFeed(captionFeed.value, outcome) }
                return null
            }

            is CaptionTokens.Outcome.Abandoned -> return null
        }
    }

    private suspend fun startCaptions(session: Capture, clientId: String?) {
        // A call with checks hears for its captions too: nobody pays for the same words twice.
        if (checks?.captionsOn(session.id) == true) return
        // Captions stopped while this start waited (Help on every call let go of them) start no stream.
        val run = session.captionsRun
        val secondEngine = session.capacity.fallback()
        // What is said while the server chooses an engine, which may take its time: its answer says whether that is needed.
        val fromTheAsk = !session.noRoom && session.soundWaits()
        val given = captionTicket(session, clientId, secondEngine, refusedBy = session.capacity.refused(), keepsSound = true) {
            lifecycleScope.launch { startCaptions(session, clientId) }
            null
        }
        if (fromTheAsk && !session.noRoom && run == session.captionsRun && given?.token?.keepsSound != true) session.soundWaitsNoMore()
        val token = (given ?: return).token
        // A token with no stream for this phone opens nothing; one that names a grant is reported at 0 ms (API 2.0.0-bx).
        if (token.mode != "cloud") {
            session.reportUnopened(token)
            return
        }
        if (run != session.captionsRun || !session.captionsStarted) {
            session.reportUnopened(token)
            return
        }
        session.capacity.granted(token.provider, token.otherEngine, token.fallsBack)
        session.provider = token.provider
        val set = ++session.streamSet
        val grants = token.grants.filter { it.protocol in com.echoledger.mobile.net.SttCapacity.STREAMS }
        // The refusals are over only once every stream of this set has started (CA-A9).
        session.capacity.opened(set, grants.size)
        if (grants.isEmpty()) {
            session.reportUnopened(token)
            return
        }
        val made = grants.map { grant ->
            val channel = if (grant.channel == "client") 2 else 1
            // Only AssemblyAI streams hear the session's names (never ElevenLabs, nor Soniox in a busy AssemblyAI's place).
            val names = given.names?.takeIf { grant.protocol == "assemblyai_v3" }?.forSocket()
            // The engine times its words from the first sound it got: they are the recording's from here on.
            val sound = SoundPlace(session::recordedMs)
            val streamer = SttStreamer(
                grant,
                { event -> onCaption(session, channel, sound.place(event), set) },
                wsClient,
                terms = names,
                onEnd = { end -> captionStreamEnded(session, set, end) }
            )
            sound.letGoMs = streamer::letGoMs
            session.places[streamer] = sound
            channel to streamer
        }
        // One report for the token's streams, under its grant, checkpointed from before they open (API 2.0.0-bx).
        session.track(token, made.map { it.second })
        val replaced = mutableListOf<SttStreamer>()
        for ((channel, streamer) in made) {
            // A stream a busy provider ended hands the audio it held to this one, which sends it first (CA-A9).
            val earlier = session.streamers.put(channel, streamer)
            // Before the first stream there was none that could hold it (no engine had room).
            val waited = earlier?.handOver() ?: session.waitedSound(channel)
            session.places[streamer]?.carriedMs = (waited.size / HeldSound.BYTES_PER_MS).toLong()
            streamer.carry(waited)
            earlier?.let {
                it.stop()
                session.places.remove(it)
                replaced += it
            }
            streamer.start()
        }
        if (replaced.isNotEmpty()) thread(name = "el-captions-busy") { session.reportUsage(replaced) }
    }

    /**
     * A caption stream ended without being stopped (CA-A9, as the desktop's `one_stream`). A busy provider is never a
     * failure: "Starting…" before captions first went live, "Captions paused · reconnecting" after. A dropped stream
     * reconnects after 5, 15, 30 and 60 s, the bubble saying captions aren't available from its third failure in a row;
     * a refused one (a key, a balance) says so at once and isn't tried again. Each new start is a new token for all the
     * recording's streams (Soniox's after a busy refusal and its two retries), the audio they held going to the new ones.
     */
    private fun captionStreamEnded(session: Capture, set: Int, end: com.echoledger.mobile.net.SttCapacity.End) {
        if (capture !== session || !session.active) return
        if (!session.restarting(set)) return
        captionsLater(session, end)
    }

    /**
     * Captions start again after the plan's wait for [end] ([leastMs] at the soonest), the bubble saying so meanwhile
     * ([quiet]: it keeps its line). Whoever asks for them before that, or stops them, takes this start's place.
     */
    private fun captionsLater(session: Capture, end: com.echoledger.mobile.net.SttCapacity.End, leastMs: Long = 0, quiet: Boolean = false) {
        val run = session.captionsRun
        val set = session.streamSet
        val asked = session.captionsAsked
        val next = session.capacity.ended(end)
        val wait = next.waitMs?.coerceAtLeast(leastMs)
        CaptureLog.add(this, "captions", "${end.name.lowercase()}: " + (wait?.let { "starting again in $it ms" } ?: "no more tries"))
        if (!quiet || wait == null) {
            main.post {
                if (capture === session && session.active && run == session.captionsRun) {
                    captionFeed.value = captionFeed.value.noticed(captionWords(CaptionTokens.words(next.shown)), calm = true)
                }
            }
        }
        wait ?: return
        lifecycleScope.launch {
            kotlinx.coroutines.delay(wait)
            if (capture !== session || !session.active || run != session.captionsRun) return@launch
            if (set != session.streamSet || asked != session.captionsAsked) return@launch
            startCaptions(session, session.clientId)
        }
    }

    /**
     * "Help on every call automatically" (as the desktop's): a call recorded by itself, with the setting and Live Assist
     * on, starts Call Assistant on its recording with no prep once its start banner is over. Its captions' stream starts
     * for it (no caption panel opens) and stops again when nothing starts, or when its session ends before the call,
     * unless the person opened captions meanwhile ([EveryCall.help]). A call stopped or chosen to be deleted meanwhile
     * gets nothing. Nothing starts, captions included, while the card can't show over the call or captions are off in
     * Settings, nor in a month whose minutes the server said are used or whose plan has no Call Assistant on calls; each
     * is said once. The call records all the same.
     */
    private fun helpOnEveryCall(session: Capture) {
        val liveAssist = com.echoledger.mobile.ui.v2.shell.UiFlags(settings.uiFlags, settings.uiClassic)
            .isOn(com.echoledger.mobile.ui.v2.shell.UiFlags.LIVE_ASSIST)
        if (!com.echoledger.mobile.assist.EveryCall.assists(session.fromCall, settings.assistEveryCall, liveAssist)) return
        val budget = com.echoledger.mobile.assist.EveryCall.Budget.of(this)
        val month = com.echoledger.mobile.assist.EveryCall.month(System.currentTimeMillis())
        if (!budget.mayStart(month)) return
        val wanted = {
            com.echoledger.mobile.assist.EveryCall.wanted(
                sameCall = capture === session,
                running = session.active,
                discarded = session.discarded || session.pick == com.echoledger.mobile.calls.CallChoice.Pick.DELETE
            )
        }
        if (!wanted()) return
        val blocked = { why: com.echoledger.mobile.assist.EveryCall.Blocked ->
            CaptureLog.add(this, "call assistant", "on every call: not started (${why.name})")
            if (budget.tellOnce(why)) {
                val line = when (why) {
                    com.echoledger.mobile.assist.EveryCall.Blocked.Overlay -> R.string.ca_every_call_no_overlay
                    com.echoledger.mobile.assist.EveryCall.Blocked.CaptionsOff -> R.string.ca_every_call_captions_off
                }
                com.echoledger.mobile.notify.Notifications.everyCallOff(this, AppWords.resources(this).getString(line))
            }
        }
        com.echoledger.mobile.assist.EveryCall.blocked(Settings.canDrawOverlays(this), settings.captionsEnabled)?.let {
            blocked(it)
            return
        }
        CaptureLog.add(this, "call assistant", "on every call: starting")
        lifecycleScope.launch {
            com.echoledger.mobile.assist.EveryCall.help(
                com.echoledger.mobile.assist.EveryCall.Steps(
                    captions = {
                        if (!session.captionsStarted) {
                            session.captionsStarted = true
                            session.everyCallCaptions = true
                            startCaptions(session, session.clientId)
                        }
                    },
                    recordingSession = {
                        kotlinx.coroutines.withTimeoutOrNull(com.echoledger.mobile.assist.EveryCall.SESSION_WAIT_MS) {
                            AssistHub.recordingSessionId.first { it != null }
                        }
                    },
                    wanted = wanted,
                    // The person may have started one during the banner: their session is left alone.
                    sessionRuns = { AssistHub.active.value != null },
                    cardShows = { Settings.canDrawOverlays(this@RecordingService) },
                    start = {
                        val api = keyFor(session)
                        if (api == null) {
                            AssistHub.Start.Failed(com.echoledger.mobile.core.Problems.SIGN_IN)
                        } else {
                            // Card v2's session, as the person's own start makes it (on Free its Go deeper stays).
                            com.echoledger.mobile.assist.EveryCall.start(api, settings, graph.scope) { choice ->
                                graph.scope.launch {
                                    graph.settings.update {
                                        it.copy(assistHintLevel = choice.hintLevel?.wire, assistThinking = choice.thinking?.wire)
                                    }
                                }
                            }
                        }
                    },
                    sessionEnds = { AssistHub.active.first { it == null } },
                    dropCaptions = { dropEveryCallCaptions(session) },
                    started = { result ->
                        if (Settings.canDrawOverlays(this@RecordingService)) {
                            com.echoledger.mobile.overlay.AssistCardWindow.show(this@RecordingService, result.assist)
                        }
                    },
                    notStarted = { result -> everyCallRefused(budget, month, result) },
                    blocked = blocked
                )
            )
        }
    }

    /** Help on every call didn't start: why, in the log, and said once where it matters (the month's minutes, the plan). */
    private fun everyCallRefused(budget: com.echoledger.mobile.assist.EveryCall.Budget, month: String, result: AssistHub.Start) {
        val code = (result as? AssistHub.Start.Refused)?.code
        CaptureLog.add(this, "call assistant", "on every call: not started (${code ?: result.javaClass.simpleName})")
        // A session elsewhere, or the recording gone: nothing to say.
        if (result is AssistHub.Start.Busy || result is AssistHub.Start.NoRecording) return
        if (!budget.refused(code, month)) return
        val words = AppWords.resources(this)
        val line = if (code == "budget_exhausted") {
            words.getString(R.string.ca_every_call_minutes_used)
        } else {
            com.echoledger.mobile.ui.v2.assistant.AssistantWords.startProblem(words, result)
                ?: words.getString(R.string.v2_assist_not_started)
        }
        com.echoledger.mobile.notify.Notifications.everyCallOff(this, line)
    }

    /**
     * The captions started for a session (Help on every call's, or a start's after those stopped) stop, their usage
     * reported; unless the person opened captions meanwhile, or the recording is over. The recording's server session
     * stays: the hub's On a call card stays, and a start on this call turns them on again first ([captionsForStart]).
     */
    private fun dropEveryCallCaptions(session: Capture) {
        val quiet = session.quietRefusal
        session.quietRefusal = null
        if (!session.everyCallCaptions) {
            // The person kept them while the start they were turned on for failed: the refusal held back is said now.
            if (quiet != null && capture === session && session.active) captionFeed.value = refusalFeed(captionFeed.value, quiet)
            return
        }
        session.everyCallCaptions = false
        if (capture !== session || !session.active) return
        session.captionsRun++
        session.captionsStarted = false
        checks?.captionsOff(session.id)
        // Nobody listens any more: what waited for an engine goes to nobody.
        session.soundWaitsNoMore()
        // Their "Starting…" goes with them: nothing starts any more.
        if (captionFeed.value.calm) captionFeed.value = captionFeed.value.noticed(null, calm = false)
        val old = session.streamers.values.toList()
        session.streamers.clear()
        CaptureLog.add(this, "call assistant", "on every call: captions stopped")
        if (old.isEmpty()) return
        thread(name = "el-captions-stop") {
            old.forEach { it.stop() }
            session.reportUsage(old)
        }
    }

    /**
     * A start on the recording now (Get help in the notification or the hub, Start on a prep, the start screen) while its
     * captions are off, because nobody opened them or because they stopped with the session that had them: they start
     * first, as On every call's do, and for that session alone. No caption panel opens and no setting changes; they stop
     * again when nothing starts or its session ends, unless the person opened them meanwhile. With captions off in
     * Settings the session would hear nothing, so the start says so and nothing starts. Nothing changes while they run
     * already or nothing records; ones that could not open the recording's session (no connection then) try once more.
     * Done on the main thread, and never left half done by a start that was cancelled meanwhile (paid captions would run
     * for nobody).
     */
    private val captionsForStart = AssistHub.Captions {
        kotlinx.coroutines.withContext(kotlinx.coroutines.NonCancellable + kotlinx.coroutines.Dispatchers.Main.immediate) {
            val session = capture?.takeIf { it.active } ?: return@withContext AssistHub.ForStart.Running
            val again = AssistHub.openAgain()
            if (session.captionsStarted) {
                if (again) lifecycleScope.launch { startCaptions(session, session.clientId) }
                return@withContext AssistHub.ForStart.Running
            }
            if (!settings.captionsEnabled) return@withContext AssistHub.ForStart.Off
            session.captionsStarted = true
            session.everyCallCaptions = true
            CaptureLog.add(this@RecordingService, "call assistant", "captions started again for a start")
            lifecycleScope.launch { startCaptions(session, session.clientId) }
            AssistHub.ForStart.Started { main.post { dropEveryCallCaptions(session) } }
        }
    }

    /** A caption notice in the app's language (Settings › Appearance), as the caption bubble and the Live view show it. */
    private fun captionWords(id: Int): String = AppWords.resources(this).getString(id)

    /** The caption panel with [refused]'s line in place of captions ([com.echoledger.mobile.overlay.CaptionRefusal]). */
    private fun refusalFeed(feed: CaptionFeed, refused: CaptionTokens.Outcome.Refused): CaptionFeed =
        com.echoledger.mobile.overlay.CaptionRefusal.feed(feed, refused, AppWords.resources(this), settings.plan.offers)

    // ---- The checks of a call (madad/call) -------------------------------------------------------------------------

    private fun callWindow(settings: AppSettings) = settings.uiFlags[com.echoledger.mobile.ui.v2.shell.UiFlags.CALL_WINDOW] == true

    /** The phone's key for what [session] asks the server; none once the sign-in it began under is over. */
    private suspend fun keyFor(session: Capture): ApiClient? = session.owner.key({ graph.api() }, { graph.settings.current() })

    /** Asked once, as the helper is asked to record: the switch holds for the whole recording. */
    private fun expectChecks(session: Capture) {
        val calls = checks ?: CallChecks<CheckedRecording>(
            parts = { host -> AppCall(applicationContext, host, graph.liveUsage, { wsClient }, graph.scope, graph.recordings.lines) },
            oneLess = { main.post { settle() } }
        ).also { made ->
            checks = made
            forgetChecks = made::forget
        }
        val checked = CheckedRecording(session)
        calls.expects(checked)
        session.pickedFile = { calls.pickedFor(session.id) }
        callPeople?.close()
        callPeople = CallPeople(AskedPeople(session, checked::api), graph.scope)
        callNames = CallNames(
            runs = { calls.runs(session.id) },
            with = { calls.pickedFor(session.id) },
            send = { file, name -> (checked.api() ?: throw NotPairedException()).addName(file, name) },
            knowsMore = { calls.knowsMore(session.id) }
        )
    }

    /** What the question who the call is with needs: the app lock, and our user's own files. */
    private inner class AskedPeople(private val session: Capture, private val api: suspend () -> ApiClient?) : PeopleHost {
        override suspend fun unlocked(): Boolean {
            if (!graph.settings.current().appLockEnabled) return true
            // The phone has no lock any more: then the app has none to open either.
            if (lockAvailability(this@RecordingService).method == Method.None) return true
            return CallUnlock.ask(this@RecordingService)
        }

        override suspend fun everybody() = client().clients().data.filter { it.archivedAt == null }.map { CallPerson(it.id, it.name) }

        override suspend fun maybe() = client().callWho(session.who, session.sourceApp)

        override suspend fun add(name: String) = client().createClient(name).let { CallPerson(it.id, it.name) }

        private suspend fun client() = api() ?: throw NotPairedException()
    }

    private fun callBubble(calls: CallChecks<*>) = CallBubble(
        calls.shown,
        language = { readIn() },
        tap = ::onPillEvent,
        mark = { capture?.let { mark(it, null) } },
        people = callPeople,
        names = callNames
    )

    /** The language our user reads: the app's. */
    private fun readIn(): String = AppWords.resources(this).configuration.locales[0]?.language?.takeIf { it in READ } ?: "en"

    /** What the checks of [session] need of it, and what they give the captions of before. */
    private inner class CheckedRecording(private val session: Capture) : AppHost {
        override val recording: String get() = session.id

        override fun recordedMs(): Long = session.recordedMs()

        override fun now() = Recorded(
            paused = session.paused || session.held,
            captions = if (session.captionsStarted) "on" else "off",
            app = SourceApp.entries.firstOrNull { it.wire == session.sourceApp && it != SourceApp.OTHER }?.label,
            reads = readIn(),
            speaks = session.language?.takeIf { '+' !in it },
            with = session.who,
            // The chip of this recording leaves a mark; the language of the settings leaves none.
            picked = synchronized(session.languageMarks) { session.languageMarks.isNotEmpty() }
        )

        override fun session(): String? = session.serverSessionId

        override suspend fun opensSession(): String? {
            session.serverSessionId?.let { return it }
            val api = api()?.takeIf { settings.serverIsV1_1 && session.active } ?: return null
            val open = OpenSessionRequest(session.id, session.sourceApp, session.clientId, session.startedAt.toString(), session.language)
            val id = api.openSession(open).session.id
            session.serverSessionId = id
            // A Call Assistant start waits for no more than this, whoever opened it.
            main.post {
                if (capture === session && session.active) AssistHub.recordingSession(id, bothSides = session.channels == 2)
            }
            if (capture !== session || !session.active) lateCaptionSession(session.id, id, session.discarded)
            return id
        }

        // Read fresh: the last results of a call can come after this service, which then hears of no change any more.
        override suspend fun api() = keyFor(session)

        override fun relayPins(): List<String> = settings.relayPins

        /** On the main thread, as the captions of before ask for theirs. */
        override suspend fun plainTicket(secondEngine: Boolean): SttTokenResponse? =
            kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.Main.immediate) {
                // The ear waits and asks again by itself, and says so.
                val notNow = { againMs: Long -> throw EarTickets.NotNow(againMs) }
                captionTicket(session, session.clientId, secondEngine, notNow) {
                    captionTicket(session, session.clientId, secondEngine, notNow) { null }
                }?.token
            }

        override fun noRoom(): Boolean = session.noRoom

        override suspend fun ticketAfterRefusal(refusedBy: String): SttTokenResponse? =
            kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.Main.immediate) {
                val notNow = { againMs: Long -> throw EarTickets.NotNow(againMs) }
                captionTicket(session, session.clientId, false, notNow, refusedBy) {
                    captionTicket(session, session.clientId, false, notNow) { null }
                }?.token
            }

        override fun said(side: EarSide, event: SttEvent) = onCaption(session, side.number, event, set = 0)

        override fun shows(what: SttCapacity.Shown?) {
            main.post {
                if (capture !== session || !session.active) return@post
                val feed = captionFeed.value
                if (what != null) {
                    captionFeed.value = feed.noticed(captionWords(CaptionTokens.words(what)), calm = true)
                } else if (feed.calm) {
                    captionFeed.value = feed.noticed(null, calm = false)
                }
            }
        }

        override fun withoutWords() {
            CaptureLog.add(this@RecordingService, "checks", "this call has none: captions only")
            // Its ear goes on for the captions. Without one they open their own streams.
            main.post {
                if (capture !== session) return@post
                captionFeed.value = captionFeed.value.copy(noChecks = captionWords(R.string.v2_cap_checks_none))
                if (session.captionsStarted) lifecycleScope.launch { startCaptions(session, session.clientId) }
            }
        }
    }

    // ---- Pause, bookmarks and capture health (B2, B3, B5) ---------------------------------------------------------

    /** Paused audio is dropped: not written, not streamed. The notification and the Record tab follow. */
    private fun pause(session: Capture) {
        session.pause()
        checks?.paused(session.id, true)
        pillState.value = PillMachine.reduce(pillState.value, PillEvent.Paused(true)).first
        refresh(session)
    }

    private fun resume(session: Capture) {
        session.resume()
        checks?.paused(session.id, session.held)
        pillState.value = PillMachine.reduce(pillState.value, PillEvent.Paused(false)).first
        refresh(session)
    }

    /**
     * The language chip during a recording: live captions reconnect in the new language (the old sockets close, a new
     * token is fetched); the capture never stops, so no audio is lost. Keep transcribes in the chip's language.
     */
    private fun setLanguage(session: Capture, language: String?) {
        if (session.language == language) return
        // A timestamped mark: the server cuts the audio here and transcribes each piece in its language; the first
        // change also records the language the recording started with.
        synchronized(session.languageMarks) {
            if (session.languageMarks.isEmpty()) session.languageMarks += LanguageMarkDto(0, session.language)
            session.languageMarks += LanguageMarkDto(session.recordedMs(), language)
        }
        session.language = language
        pillState.value = PillMachine.reduce(pillState.value, PillEvent.Language(Languages.chip(language))).first
        refresh(session, "Language: ${Languages.label(language)}")
        checks?.language(session.id, language)
        if (session.streamers.isEmpty()) return
        val old = session.streamers.values.toList()
        session.streamers.clear()
        thread(name = "el-captions-reconnect") {
            old.forEach { it.stop() }
            session.reportUsage(old)
        }
        lifecycleScope.launch { startCaptions(session, session.clientId) }
    }

    private fun mark(session: Capture, tag: String?) {
        val marker = session.notes.mark(session.recordedMs(), tag)
        refresh(session, if (marker == null) "This recording already has 500 bookmarks." else "Bookmarked ${formatDuration(marker.atMs)}")
    }

    /** Updates the recording notification (with [note] instead of the usual detail) and the Record tab. */
    private fun refresh(session: Capture, note: String? = null) {
        val count = session.notes.count()
        val usual = listOfNotNull(
            session.detail,
            "$count bookmark${if (count == 1) "" else "s"}".takeIf { count > 0 },
            Languages.chip(session.language).takeIf { session.language != null }
        ).joinToString(" · ")
        val warning = session.farSideSeconds?.let { "Not hearing the other side for $it s" }
        goForeground(session.micFgs, session.title, note ?: warning ?: usual)
        publish(session)
    }

    private fun publish(session: Capture?) {
        // A call under way (a voice note is not one): the account's "During calls, keep EchoLedger windows private"
        // changed now applies from the next call (V23-12).
        com.echoledger.mobile.core.ShareGuard.setCall(session != null && !session.voiceNote)
        live.value = if (session == null) {
            LiveRecording()
        } else {
            LiveRecording(
                active = true,
                paused = session.paused,
                elapsedMs = session.recordedMs(),
                twoSided = session.channels == 2,
                meLevel = session.meLevel,
                clientLevel = session.clientLevel,
                markers = session.notes.count(),
                lastMarker = session.notes.last(),
                farSideSilentSeconds = session.farSideSeconds,
                language = session.language,
                waitingForAnswer = session.gate?.waiting == true,
                bluetoothMic = session.bluetoothMic,
                who = session.who,
                source = session.sourceApp
            )
        }
    }

    /** Once a second while recording: the far-side silence check and the Record tab's timer and meters. */
    private val ticker = object : Runnable {
        override fun run() {
            val session = capture ?: return
            // At the start of the call (since 2.0.5): once the call has connected, never while it rings.
            if (com.echoledger.mobile.overlay.StartBanner.due(
                    settings,
                    session.fromCall,
                    session.gate?.answered == true,
                    session.bannerTried
                )
            ) {
                session.bannerTried = true
                session.bannerAtMs = android.os.SystemClock.elapsedRealtime()
                // Only a banner that was really shown counts as asked; otherwise the card asks after the call.
                // With the recording notice on, the banner also says "Tell them you're recording".
                session.reminded = true
                session.bannerShown = com.echoledger.mobile.overlay.StartBanner.show(
                    this@RecordingService,
                    settings.themeMode,
                    remind = com.echoledger.mobile.core.RecordingNotice.reminds(settings)
                ) {
                    CaptureLog.add(this@RecordingService, "call choice", "Don't record (the banner)")
                    onPillEvent(PillEvent.DiscardNow(System.currentTimeMillis()))
                }
            }
            // The recording notice (default on): "Tell them you're recording" once the call has connected, when no start
            // banner carries it.
            if (com.echoledger.mobile.core.RecordingNotice.due(
                    settings,
                    session.fromCall,
                    session.gate?.answered == true,
                    session.reminded,
                    startBannerDue = com.echoledger.mobile.calls.CallChoice.asksAtStart(settings)
                )
            ) {
                session.reminded = true
                com.echoledger.mobile.overlay.StartBanner.showReminder(this@RecordingService, settings.themeMode)
            }
            // Help on every call automatically: once the call has connected and the start banner's 5 s are over.
            if (!session.everyCallTried &&
                session.fromCall &&
                com.echoledger.mobile.assist.EveryCall.due(
                    answered = session.gate?.answered == true,
                    bannerAsks = com.echoledger.mobile.calls.CallChoice.asksAtStart(settings),
                    bannerAtMs = session.bannerAtMs,
                    nowMs = android.os.SystemClock.elapsedRealtime(),
                    bannerMs = com.echoledger.mobile.overlay.StartBanner.SHOW_MS
                )
            ) {
                session.everyCallTried = true
                helpOnEveryCall(session)
            }
            if (!session.soundLogged && !session.silenceLogged && session.ageMs() >= 5_000) {
                session.silenceLogged = true
                CaptureLog.add(
                    this@RecordingService,
                    "no sound yet",
                    "5 s after start nothing has arrived from ${if (session.channels == 2) "the helper" else "the microphone"}"
                )
            }
            val change = session.farSide.tick(session.silentMs(System.nanoTime()), settings.farSideWarning)
            if (change != null) {
                session.farSideSeconds = change.seconds.takeIf { change.silent }
                val warning = if (change.silent) "Not hearing the other side for ${change.seconds} s." else session.warning
                pillState.value = PillMachine.reduce(pillState.value, PillEvent.Warning(warning)).first
                refresh(session)
            } else {
                publish(session)
            }
            checks?.loudspeaker(session.id, headphones.loud)
            // Who the call is with, once its notification names them (or a new name, as the call app changes it).
            whoNow(session)?.takeIf { it != session.who }?.let { name ->
                session.who = name
                checks?.isWith(session.id, name)
                onPillEvent(PillEvent.Who(name))
            }
            // The pill's clock, and a discard whose undo time has run out.
            onPillEvent(PillEvent.Tick(session.recordedMs(), System.currentTimeMillis()))
            if (capture === session) main.postDelayed(this, TICK_MS)
        }
    }

    private fun onCaption(session: Capture, channel: Int, event: SttEvent, set: Int) {
        val speaker = Speakers.forChannel(channel, session.channels == 2)
        when (event) {
            // Every stream of the set started: its refusals and failures are over, and the bubble's line goes (CA-A9).
            SttEvent.Started -> {
                if (!session.capacity.started(set, channel)) return
                main.post {
                    if (capture === session &&
                        captionFeed.value.calm
                    ) {
                        captionFeed.value = captionFeed.value.noticed(null, calm = false)
                    }
                }
            }

            // Display only: Hindi letters from an engine that guessed Hindi are shown in Urdu script.
            is SttEvent.Partial -> {
                // Live Assist of this phone, when one runs: the other side (or one mixed channel) is what it answers.
                AssistHub.caption(speaker != Speakers.ME, event.text, final = false)
                main.post {
                    captionFeed.value = captionFeed.value.copy(partial = CaptionLine(speaker, Devanagari.toUrdu(event.text)))
                }
            }

            is SttEvent.Final -> {
                val offset = session.recordedMs()
                val startMs = event.startMs ?: (offset - 1500).coerceAtLeast(0)
                val endMs = event.endMs ?: offset
                synchronized(session.segments) {
                    session.segments += SegmentDto(channel, speaker, startMs, endMs, event.text)
                }
                AssistHub.caption(speaker != Speakers.ME, event.text, final = true, startMs = startMs, endMs = endMs)
                main.post {
                    val feed = captionFeed.value
                    captionFeed.value =
                        feed.copy(
                            lines = (feed.lines + CaptionLine(speaker, Devanagari.toUrdu(event.text))).takeLast(MAX_CAPTION_LINES),
                            partial = null
                        )
                }
            }

            else -> Unit
        }
    }

    /**
     * Who the recording was with (since v1.2): a phone call's number and contact from the call log (READ_CALL_LOG), a
     * WhatsApp call's name from its call notification. Runs on the finishing thread (the call log may lag a moment).
     */
    private fun callerFor(sourceApp: String, startMs: Long, endMs: Long): CallerDto? = if (sourceApp == SourceApp.PHONE_CALL.wire) {
        PhoneCallLog.find(this, startMs, endMs)
    } else {
        CallerNames.forCall(sourceApp, startMs, endMs)?.let { CallerDto(name = it, source = "whatsapp_notification") }
    }

    /** The person ends the recording; when its call goes on, that call is left alone ([leaveAlone]). */
    private fun stopByHand(reason: String) {
        val session = capture ?: return
        leaveAlone(session)
        stopCapture(fromCall = false, reason = reason)
    }

    /**
     * Stops capture, encrypts the file; calls wait for the user's Keep/Discard, manual recordings upload directly.
     * [reason] (what stopped it) goes to the capture log, so a recording that ends before its call says why.
     * [keepPill]: the pill window stays for the recording that starts next ([hideControls]).
     */
    private fun stopCapture(fromCall: Boolean, reason: String, keepPill: Boolean = false) {
        val session = capture ?: return
        // A Stop and delete (or the banner's Don't record) still counting down: the recording is stored only to be
        // deleted once that Undo time is over, never kept or sent.
        val deleteAtMs = pillState.value.discardAtMs
        // Stopped to be deleted: from here on nothing more of it leaves, whatever Undo brings back.
        if (deleteAtMs != null) checks?.forget(session.id)
        CaptureLog.add(this, "stopped", if (callState is CallState.InCall && !fromCall) "$reason, call still going on" else reason)
        capture = null
        isRecording = false
        com.echoledger.mobile.tile.RecordTileService.refresh(this)
        AssistHub.recordingSession(null)
        main.removeCallbacks(ticker)
        publish(null)
        // The pill and captions go at once; saving the file takes a moment more.
        hideControls(keepPill)
        finalizing++
        val endedMs = System.currentTimeMillis()
        // Now: the call is forgotten once the next one is over too.
        val pickedFile = session.pickedFile()
        CallNotices.onNotice = null
        val isCall = session.fromCall || fromCall
        // After each call (since 2.0.5): the pill's choice, the setting, or quiet hours decide what the call becomes.
        val outcome = com.echoledger.mobile.calls.PostCallPrompt.outcome(this, settings, session.pick, session.bannerShown)
        val (callState, callTranscribe) = com.echoledger.mobile.calls.CallChoice.stored(outcome)
        val shorterThanS = settings.skipCallsShorterThanS
        var skip: SkippedCalls.Reason? = null
        thread(name = "el-finish") {
            // As Stop stores it: known here too when the storing itself fails.
            var asStored: LocalRecording? = null
            val stored = runCatching {
                session.finish { simAnsweredAt(session, endedMs) }
                val (markers, pauses) = session.notes.finish()
                val caller = callerFor(session.sourceApp, session.startedAt.toEpochMilli(), endedMs)
                val durationMs = Pcm.durationMs(session.encoder.framesWritten)
                // Since v1.5 an automatic call recording starts at the answer: the time and length are the kept part's.
                val gate = session.gate
                skip = SkippedCalls.reason(
                    fromCall = gate != null,
                    answered = gate?.answered ?: true,
                    keptMs = durationMs,
                    shorterThanS = shorterThanS,
                    speechMs = session.speech.speechMs(),
                    brokeOff = session.endedEarly
                )
                val meta = LocalRecording(
                    id = session.id,
                    sourceApp = session.sourceApp,
                    clientId = session.clientId,
                    pickedFile = pickedFile,
                    startedAt = session.startedAt.plusMillis(gate?.keptFromMs ?: 0).toString(),
                    endedAt = Instant.now().toString(),
                    durationMs = durationMs,
                    mime = "audio/ogg",
                    codec = "opus",
                    channels = session.channels,
                    sampleRate = Pcm.CAPTURE_RATE,
                    plainSize = 0,
                    sha256 = "",
                    state = when {
                        deleteAtMs != null -> "pending_decision"
                        skip != null -> SkippedCalls.STATE
                        isCall -> callState
                        else -> "queued"
                    },
                    transcribe = when {
                        skip != null || deleteAtMs != null -> null

                        isCall -> callTranscribe

                        // A voice note's Transcribe / Save audio only on the pill (PILL-08).
                        else -> voiceNoteTranscribe(session.sourceApp, session.pick)
                    },
                    skippedReason = skip?.wire,
                    skippedAt = skip?.let { Instant.now().toString() },
                    liveSegments = synchronized(session.segments) { session.segments.sortedBy { it.startMs } },
                    liveProvider = session.provider,
                    serverSessionId = session.serverSessionId,
                    // What captions sent as the session's start (startCaptions' OpenSessionRequest), kept for its 4 hours.
                    serverStartedAt = session.serverSessionId?.let { session.startedAt.toString() },
                    markers = markers,
                    pauses = pauses,
                    language = session.language,
                    languageMarks = synchronized(session.languageMarks) { session.languageMarks.toList() },
                    // Caller names: the call log's number and contact for a phone call, else the name WhatsApp's call
                    // notification showed during this call, when allowed.
                    callerName = caller?.name,
                    callerSource = caller?.source,
                    callerNumber = caller?.number,
                    captureWarning = session.warning,
                    owner = session.owner.heldFor(settings),
                    // Stored only to be deleted: should the app close before that is written, it waits for the person.
                    restoredDelete = deleteAtMs != null
                )
                asStored = meta
                graph.recordings.importPlainFile(meta, session.file)
            }.onFailure { Log.e(TAG, "saving recording failed", it) }.getOrNull()?.let { owned(session, it) }
            // Not saved (a full phone): the sound stays and is tried again, unless the call was to be deleted or skipped.
            val later = stored == null && deleteAtMs == null && skip == null &&
                UnfinishedRecordings.saveLater(this, session.note(), asStored)
            if (stored == null && !later) UnfinishedRecordings.forget(this, session.id)
            // A recording that captured no sound (0 ms, or every side digital silence) has nothing to keep or transcribe:
            // say why instead of asking, and never upload it (a provider fails it with "no spoken audio"). A call that
            // was never answered is not a capture problem: it is skipped like the short ones.
            val unanswered = skip == SkippedCalls.Reason.NOT_ANSWERED
            val silent = stored != null && !unanswered && (stored.durationMs <= 0 || session.levels.silent())
            // The sound came, and not one piece of it could be written: that is this phone's fault, not a missing sound.
            val unwritten = silent && session.soundLogged && session.writeFailed && stored?.durationMs == 0L
            // A5: both sides of a kept call are checked; only your voice says why, in a notification and the Ready check.
            val oneSided = if (isCall && stored != null && !silent && skip == null && session.channels == 2) {
                com.echoledger.mobile.core.AfterCallCheck.oneSided(
                    session.channels,
                    session.levels.peakDb(0),
                    session.levels.peakDb(1),
                    session.warning
                )
            } else {
                null
            }
            // A SIM call whose Phone app recording is on its way (both sides, imported next) is no capture problem to fix:
            // no "Only your voice" and no helper advice for a line the phone keeps for its own Phone app (since v1.8 0.3).
            val phoneAppCovers = session.sourceApp == SourceApp.PHONE_CALL.wire &&
                com.echoledger.mobile.calls.PhoneAppRecordings.lineNotice(this, settings) == null
            if (isCall && stored != null && skip == null && !silent) {
                if (oneSided != null && !phoneAppCovers) OneSidedCalls.record(this, oneSided) else OneSidedCalls.clear(this)
            }
            // Your voice only, with the Phone app's two-sided copy on its way: this one waits for it, undecided and with no
            // card, and the copy takes its place, so one call is one card and is transcribed once (since v1.8 0.3).
            val held = deleteAtMs == null && stored != null && skip == null && !silent && oneSided != null && phoneAppCovers
            // A SIM call whose own recording was lost, silent or one-sided: the Phone app's copy is looked for. Its wait is
            // added here, before the recording is held, so no release in between can let a held recording go too early.
            if (session.sourceApp == SourceApp.PHONE_CALL.wire && ((stored == null && !later) || silent || oneSided != null)) {
                com.echoledger.mobile.calls.PhoneAppRecordings.schedule(this, session.startedAt.toEpochMilli(), endedMs)
            }
            if (held && stored != null) {
                graph.recordings.update(stored.id) { it.copy(state = "pending_decision") }
                // Released with its card (or "After a call") if the copy does not come after all.
                com.echoledger.mobile.calls.PhoneAppRecordings.hold(this, stored.id, session.startedAt.toEpochMilli(), endedMs)
                CaptureLog.add(this, "recording held", "your voice only: the Phone app's two-sided copy takes its place")
            }
            if (session.sourceApp == SourceApp.PHONE_CALL.wire) {
                val sides = if (session.channels == 2) {
                    "me ${heard(session.levels.peakDb(0))}, other ${heard(session.levels.peakDb(1))}"
                } else {
                    "both voices on one track ${heard(session.levels.peakDb(0))}"
                }
                simCallSummary(
                    "${session.line ?: "source not reported"}; $sides; ${if (stored == null) "saving failed" else "${stored.durationMs / 1000} s"}"
                )
            }
            CaptureLog.add(
                this,
                "recording saved",
                if (stored ==
                    null
                ) {
                    if (later) "saving failed: the sound is kept and tried again" else "saving failed"
                } else {
                    "${stored.durationMs / 1000} s, ${stored.plainSize} bytes${if (silent) ", no sound: dropped" else ""}" +
                        (skip?.let { ", skipped: ${it.label.lowercase()}" } ?: "")
                }
            )
            // Not kept, or not asked about: nothing more of it leaves. (A silent one is deleted below, and one that is
            // saved later is kept.)
            if ((stored == null && !later) || skip != null) checks?.forget(session.id)
            when {
                // Not over yet: the journal hears what became of it from the try that saves it.
                later -> Notifications.notSavedYet(this)

                stored == null || unwritten -> journalFailed(session.id, MissedReason.UNKNOWN, "Saving the recording failed.")

                deleteAtMs != null -> CallJournal.finish(this, session.id, CallJournal.Result.DISCARDED, "by you, as the call ended")

                // No sound on any side: a microphone Android gave to another app during this capture, or a cause not known.
                silent -> journalFailed(
                    session.id,
                    MissedReason.fromProblem(CaptureProblems.since(this, session.startedAt.toEpochMilli()))
                        .takeIf { it == MissedReason.MIC_BUSY } ?: MissedReason.UNKNOWN,
                    "No sound was captured, so the recording was not kept."
                )

                skip != null -> CallJournal.finish(
                    this,
                    session.id,
                    CallJournal.Result.SKIPPED,
                    skip?.label?.lowercase(),
                    stored.durationMs
                )

                else -> CallJournal.finish(this, session.id, CallJournal.Result.KEPT, keptMs = stored.durationMs)
            }
            if (silent && stored != null) {
                stored.serverSessionId?.let { DiscardWorker.enqueue(this, stored.id, it) }
                graph.recordings.delete(stored.id)
            } else if (deleteAtMs != null && stored != null) {
                // "Deleted · Undo" for the time that was left, on the card; when the card can't show it, in a
                // notification (DecisionPopup.deleted). Time already over: deleted now.
                val leftMs = (deleteAtMs - System.currentTimeMillis()).coerceAtLeast(0)
                val look = settings.themeMode
                if (leftMs > 0) {
                    main.post { com.echoledger.mobile.overlay.DecisionPopup.deleted(this, stored, look, leftMs) }
                } else {
                    kotlinx.coroutines.runBlocking {
                        com.echoledger.mobile.calls.Decisions.discardLater(this@RecordingService, stored.id, afterMs = 0)
                    }
                }
            } else if (skip != null && stored != null) {
                // Nothing asks and nothing uploads; a server session the captions opened goes now (Restore uploads anew).
                stored.serverSessionId?.let { sessionId ->
                    DiscardWorker.enqueue(this, stored.id, sessionId)
                    graph.recordings.update(stored.id) { it.copy(serverSessionId = null) }
                }
            }
            // Contract 2.0.0-z: the end of a call whose choice now waits (its card, or held for the Phone app's copy)
            // reaches the session the captions opened at once, before the card shows, so every device sees it waiting.
            // Not for one being deleted (no sound, skipped, Stop and delete), nor one kept at once or not a call: its
            // upload's finish carries the end. Best-effort: it never stops the card or the rest.
            if (stored != null && !silent && skip == null && deleteAtMs == null) {
                val waiting = graph.recordings.get(stored.id)?.state == "pending_decision"
                stored.serverSessionId?.takeIf { waiting }?.let { sessionId ->
                    runCatching { CallEndWorker.enqueue(this, stored.id, sessionId, endedMs, stored.durationMs) }
                }
            }
            // v2.1 UX-24: the first voice note finished on this phone; the app then offers the Record tile, once.
            if (!isCall && stored != null && !silent && skip == null && deleteAtMs == null && !settings.recordedOnce) {
                graph.scope.launch { runCatching { graph.settings.update { it.copy(recordedOnce = true) } } }
            }
            // Nothing asked for its end, or no sound of it could be written: said once, never left to be found out. Not for
            // one being deleted, nor for a call whose Phone app recording takes its place.
            if (deleteAtMs == null && (!silent || unwritten) && !held) {
                if ((unwritten || (stored == null && !later)) && skip == null && !phoneAppCovers) {
                    Notifications.nothingRecorded(this)
                } else if (session.endedEarly && skip == null && (stored != null || later)) {
                    Notifications.stoppedEarly(this)
                }
            }
            val themeMode = settings.themeMode
            main.post {
                val sim = session.sourceApp == SourceApp.PHONE_CALL.wire
                if (unwritten) {
                    // Said above, with what helps then: the phone line was heard too.
                } else if (silent && sim) {
                    // The phone line gave nothing: said quietly, or not at all when the Phone app's recording is coming.
                    com.echoledger.mobile.calls.PhoneAppRecordings.lineNotice(this, settings)?.let {
                        Notifications.phoneLineNotRecorded(this, it)
                    }
                } else if (silent) {
                    Notifications.noAudio(this, CaptureProblems.recent(this))
                } else if (deleteAtMs != null) {
                    // Deleted (above): nothing asks and nothing uploads.
                } else if (stored != null && skip == null) {
                    if (isCall && !held) {
                        // Quiet hours or Do Not Disturb: no card; the Library says why it is audio only.
                        if (outcome == com.echoledger.mobile.calls.CallChoice.Outcome.AUDIO_QUIET) {
                            com.echoledger.mobile.calls.QuietSaved.mark(this, stored.id)
                        }
                        PostCallPrompt.show(this, stored, themeMode)
                        oneSided?.takeUnless { phoneAppCovers }?.let { Notifications.onlyYourVoice(this, it) }
                    } else if (!isCall) {
                        UploadWorker.enqueue(this, stored.id)
                    }
                }
                // Saved: its note goes last, now that its upload is asked for too. An app that closes before this goes on
                // with it at its next start.
                if (stored != null) {
                    graph.scope.launch(kotlinx.coroutines.Dispatchers.IO) { UnfinishedRecordings.forget(applicationContext, session.id) }
                }
                finalizing--
                if (!destroyed) lifecycleScope.launch { WidgetStateStore.refresh(this@RecordingService) }
                settle()
            }
        }
    }

    /**
     * Where a SIM call still waiting in the gate was answered, from the call log's talk time (the row is written when
     * the call ends): its end minus the talk time, in ms of captured audio; 0 s of talk = never answered (null).
     */
    private fun simAnsweredAt(session: Capture, endedMs: Long): Long? {
        if (session.sourceApp != SourceApp.PHONE_CALL.wire) return null
        val talkMs = com.echoledger.mobile.calls.PhoneCallLog.talkTimeMs(this, session.startedAt.toEpochMilli(), endedMs) ?: return null
        if (talkMs <= 0) return null
        return (endedMs - talkMs - session.startedAt.toEpochMilli()).coerceAtLeast(0)
    }

    /** [stored] with the account it waits for, when someone else signed in while it was being saved. On the finishing thread. */
    private fun owned(session: Capture, stored: LocalRecording): LocalRecording = runCatching {
        kotlinx.coroutines.runBlocking { UnfinishedRecordings.lookAgain(graph, stored, session.owner::heldFor) }
    }.onFailure { Log.e(TAG, "whose recording it is could not be looked at again", it) }.getOrDefault(stored)

    /** Short (missed/rejected) calls are dropped without asking, and so is a recording the person discards. */
    private fun discardCapture(recordingId: String, why: String) {
        CallJournal.finish(this, recordingId, CallJournal.Result.DISCARDED, why)
        checks?.forget(recordingId)
        CallNotices.onNotice = null
        val session = capture
        if (session?.id == recordingId) {
            session.discarded = true
            // Marked before its files go: a process that ends in between never brings it back.
            UnfinishedRecordings.leave(this, recordingId)
            capture = null
            isRecording = false
            com.echoledger.mobile.tile.RecordTileService.refresh(this)
            AssistHub.recordingSession(null)
            main.removeCallbacks(ticker)
            publish(null)
            finalizing++
            hideControls()
            thread(name = "el-discard") {
                session.cancel()
                main.post {
                    finalizing--
                    if (!destroyed) lifecycleScope.launch { WidgetStateStore.refresh(this@RecordingService) }
                    settle()
                }
            }
        }
        graph.recordings.delete(recordingId)
    }

    override fun onDestroy() {
        running = false
        if (armed) CallJournal.mark(this, CallJournal.State.DISARMED, "service stopped")
        armed = false
        isArmed = false
        capture?.let { stopCapture(fromCall = false, reason = "the recording service was closed") }
        destroyed = true
        graph.helper.setCallListener(null)
        hideControls()
        // A screenshot still being answered: the Live Assist card it took away comes back.
        shot?.let { endShot(it) }
        headphones.stop()
        if (AssistHub.captions === captionsForStart) AssistHub.captions = null
        // Closed in the middle of a call: nobody would hear of a sign-out any more, so nothing more goes to the relay.
        checks?.letGoOfRelay()
        if (checks?.busy == false) forgetChecks = {}
        super.onDestroy()
    }

    /** One active capture: encoder + live caption streams. */
    private inner class Capture(val id: String, val sourceApp: String, channels: Int, val fromCall: Boolean, val clientId: String?) {
        val startedAt: Instant = Instant.now()
        private val startNanos = System.nanoTime()
        val owner = RecordingOwner(settings, clientId)
        val file = UnfinishedRecordings.begin(this@RecordingService, id)
        private var watch: UnfinishedRecordings.Watch? = null

        /** Stop and delete counts down to its delete; true to the end when the recording ends meanwhile. */
        @Volatile var deleting = false

        /** Whose file our user picked for the call; null: nobody's. */
        @Volatile var pickedFile: () -> String? = { null }

        /** A voice note, not a call. */
        val voiceNote: Boolean get() = sourceApp == SourceApp.VOICE_NOTE.wire && !fromCall

        /**
         * 2 = me and the other side apart, 1 = one track (the microphone, or a phone line that gives both voices
         * together). Settled before the first audio arrives; the encoder is made with it.
         */
        @Volatile var channels = channels
        private val encoderMade = lazy { OpusOggEncoder(file, Pcm.CAPTURE_RATE, this.channels, settings.opusBitsPerSide * this.channels) }

        /**
         * Made on the first audio, never earlier: a stereo encoder made before [channels] said "one track" turned a 25 s
         * call into 12 s.
         */
        val encoder by encoderMade

        /** Since v1.3: why this recording may be one-sided (the helper's own words), shown after the call. */
        @Volatile var warning: String? = null

        /** Since v1.3: a SIM call is holding this app call; nothing is written until it is back. */
        @Volatile var held = false

        /** Since v1.5: holds a ringing call's audio until it is answered; null when everything is kept (recorded by hand). */
        @Volatile var gate: ConnectGate? = null

        /** Chosen on the pill during the call (since 2.0.5) or the voice note (PILL-08): no question after it. */
        @Volatile var pick: com.echoledger.mobile.calls.CallChoice.Pick? = null

        /** Recorded through the capture helper ([startHelperCapture]), not this process's microphone. */
        var viaHelper = false

        /**
         * Both sides of a call are recorded (the capture helper's two channels, or a phone line's one track): the pill
         * offers Take a screenshot.
         */
        val inCall: Boolean get() = viaHelper && (channels == 2 || sourceApp == SourceApp.PHONE_CALL.wire)

        /** Who the pill says the recording is with (the last name it was told). */
        var who: String? = null

        /** "Recording this call" was tried once for this call, and was shown (At the start of the call); when it was tried. */
        var bannerTried = false
        var bannerShown = false
        var bannerAtMs: Long? = null

        /** "Help on every call automatically" was looked at for this call (once). */
        var everyCallTried = false

        /** "Tell them you're recording" was tried once for this call (the recording notice). */
        var reminded = false

        /** The call app's package (null for a SIM call or a recording by hand), to match its call notifications. */
        var callPackage: String? = null

        /** A SIM call: the phone-line sources the helper tried and which opened ("VOICE_CALL uplink+downlink 48000 Hz: opened"). */
        @Volatile var line: String? = null

        /** The notification's detail line once the call is answered (it says "Waiting for an answer" until then). */
        var detailAfterAnswer: String? = null

        /** Since v1.5: speech heard per side in what is kept, for "nobody spoke" calls. */
        val speech by lazy { com.echoledger.mobile.calls.SpeechMeter(this.channels) }

        @Volatile var bluetoothMic = false

        /** Since v1.3 the live caption streams start when captions are first shown (they cost money). */
        @Volatile var captionsStarted = false

        /** The captions were started for a session (Help on every call, a start after), and the person hasn't opened them since. */
        @Volatile var everyCallCaptions = false

        /** Counts the times the captions were stopped while running, so a start still waiting starts nothing. */
        @Volatile var captionsRun = 0

        /** Counts the asks for a captions token, so that of two starts that wait only the first asks. */
        @Volatile var captionsAsked = 0

        /** Captions a plan gives only during the person's Call Assistant session: asked for once more when it starts. */
        val assistCaptions = com.echoledger.mobile.assist.AssistCaptions()

        /** Why captions turned on for a Call Assistant start were refused, held back until its session asks again. */
        @Volatile var quietRefusal: CaptionTokens.Outcome.Refused? = null
        val streamers = ConcurrentHashMap<Int, SttStreamer>()

        /** No engine had room for streams of this recording, once at least. */
        @Volatile var noRoom = false

        /** Where the sound of each stream stands in the recording. */
        val places = ConcurrentHashMap<SttStreamer, SoundPlace>()

        /** No engine had room for the first streams: what each side says meanwhile, in memory only. */
        private val waiting = ConcurrentHashMap<Int, HeldSound>()

        /** From here on the sound of a side without a stream waits; true when it did not before. */
        fun soundWaits(): Boolean {
            val sides = if (channels == 2) listOf(1, 2) else listOf(1)
            var begins = false
            for (side in sides) if (streamers[side] == null) begins = (waiting.putIfAbsent(side, HeldSound()) == null) || begins
            return begins
        }

        fun waitedSound(channel: Int): ByteArray = waiting.remove(channel)?.take() ?: ByteArray(0)

        fun soundWaitsNoMore() = waiting.clear()

        /** [samples] of side [channel], just written to the recording, for its captions. */
        private fun hears(channel: Int, samples: ShortArray) {
            val held = waiting[channel]
            if (streamers[channel] == null && held == null) return
            val pcm = Pcm.toLittleEndianBytes(Pcm.downsample48To16(samples))
            // One that was taken meanwhile holds no more: its stream is there.
            if (streamers[channel] == null && held?.add(pcm) == true) return
            // Twice: a stream that hands over just now takes no more, and the next one is there already.
            repeat(2) {
                val streamer = streamers[channel] ?: return
                places[streamer]?.starts((pcm.size / HeldSound.BYTES_PER_MS).toLong())
                if (streamer.sendPcm(pcm)) return
            }
        }

        /** The captions' busy refusals (CA-A9); each token's set of streams by number, and the set starting again. */
        val capacity = capacityPlan()

        @Volatile var streamSet = 0
        private var restartingSet = -1
        private val restartLock = Any()

        /** The first busy end of streams set [set] starts it again; the other channel's, or an older set's, doesn't. */
        fun restarting(set: Int): Boolean = synchronized(restartLock) {
            if (set != streamSet || restartingSet == set) return false
            restartingSet = set
            true
        }
        val segments = mutableListOf<SegmentDto>()

        @Volatile var provider: String? = null

        /** The language chip: Settings' language at the start, changed on the bubble or the Record tab. */
        @Volatile var language: String? = settings.transcriptionLanguage

        /** The chip changes, sent with the upload (v1.2). */
        val languageMarks = mutableListOf<LanguageMarkDto>()

        /**
         * The open server session captions used on a v1.1 server (Keep finishes it, Discard deletes it). Once known it
         * stays: a slow request for captions given up meanwhile may still come back without one.
         */
        @Volatile var serverSessionId: String? = null
            set(value) {
                if (value != null) field = value
            }

        /** Discarded (by you, or a call shorter than 3 s): a caption session that opens after this is deleted. */
        @Volatile var discarded = false

        /** Its sound ended by itself, not at Stop nor at the call's end ([soundEnded]). */
        @Volatile var endedEarly = false

        /** The reader ended on a fault: after its first sound that is a piece the phone could not write. */
        @Volatile var writeFailed = false
        var readerThread: Thread? = null
        var helperStop: (() -> Unit)? = null

        @Volatile var active = true

        val notes = RecordingNotes()
        val farSide = FarSideMonitor()

        @Volatile var paused = false
        private var pausedSinceNanos = 0L

        @Volatile private var runningSinceNanos = startNanos

        @Volatile private var lastHeardNanos = 0L

        @Volatile var meLevel = 0f

        @Volatile var clientLevel = 0f

        @Volatile var farSideSeconds: Long? = null

        @Volatile var soundLogged = false
        var silenceLogged = false
        var micFgs = false
        var title = ""
        var detail = ""

        fun ageMs(): Long = (System.nanoTime() - startNanos) / 1_000_000

        /** Recorded time: what the file holds (paused stretches excluded). */
        fun recordedMs(): Long = if (encoderMade.isInitialized()) Pcm.durationMs(encoder.framesWritten) else 0L

        /** How long a running two-sided recording has not heard the other side; null when paused or one-sided. */
        fun silentMs(nowNanos: Long): Long? =
            if (channels != 2 || paused) null else (nowNanos - maxOf(lastHeardNanos, runningSinceNanos)) / 1_000_000

        fun pause() {
            if (paused) return
            notes.paused(recordedMs())
            pausedSinceNanos = System.nanoTime()
            paused = true
            meLevel = 0f
            clientLevel = 0f
        }

        fun resume() {
            if (!paused) return
            val now = System.nanoTime()
            notes.resumed((now - pausedSinceNanos) / 1_000_000)
            runningSinceNanos = now
            paused = false
        }

        /** From now on what is recorded, and what is known of it, survives this process ([UnfinishedRecordings]). */
        fun keepSafe() {
            watch = UnfinishedRecordings.watch(this@RecordingService, id, ::note)
        }

        /** The person decided something about it: kept at once, not with the next look. */
        fun noteNow() {
            watch?.now()
        }

        /**
         * What this recording's end needs to know, as it is now. The meters are asked only once sound is written: made
         * earlier, they would count the wrong number of tracks, as the encoder would ([channels]).
         */
        fun note(): RunningNote {
            val gate = gate
            val (markers, pauses) = notes.finish()
            val writing = encoderMade.isInitialized()
            return RunningNote(
                id = id,
                sourceApp = sourceApp,
                fromCall = fromCall,
                clientId = clientId,
                startedAtMs = startedAt.toEpochMilli(),
                keptFromMs = gate?.keptFromMs ?: 0,
                answered = gate?.answered ?: true,
                channels = channels,
                sound = !writing || !levels.silent(),
                spoke = !writing || speech.speechMs().any { it >= SkippedCalls.MIN_SPEECH_MS },
                language = language,
                languageMarks = synchronized(languageMarks) { languageMarks.toList() },
                markers = markers,
                pauses = pauses,
                provider = provider,
                serverSessionId = serverSessionId,
                pick = pick?.wire,
                bannerShown = bannerShown,
                warning = warning,
                who = who,
                owner = owner.account(settings),
                signIns = owner.signIns,
                deleting = deleting,
                pickedFile = pickedFile()
            )
        }

        /** Each side's level over the whole recording, for the capture log (never audio). */
        val levels by lazy { CaptureLevels(this.channels) }
        private val debugWav by lazy { DebugWav.open(this@RecordingService, id, this.channels, Pcm.CAPTURE_RATE) }

        /** What came until now, kept or not: the capture helper counts its frames in the same way. */
        private var frames = 0L
        private val ear = CaptureEar { callEar(id) }

        fun consume(bytes: ByteArray, length: Int) {
            frames += length / (2 * channels)
            if (paused) return // not captured, not streamed
            if (!soundLogged && length > 0) {
                soundLogged = true
                CaptureLog.add(this@RecordingService, "sound arriving", "${(System.nanoTime() - startNanos) / 1_000_000} ms after start")
            }
            val samples = Pcm.fromLittleEndianBytes(bytes, length)
            // The meters always move (the pill shows sound while the call rings); the file and captions start at the answer.
            if (channels == 2) {
                val (me, client) = Pcm.deinterleave(samples)
                meLevel = Levels.rms(me)
                clientLevel = Levels.rms(client)
                if (clientLevel >= Levels.HEARD) lastHeardNanos = System.nanoTime()
            } else {
                meLevel = Levels.rms(samples)
            }
            val gate = gate
            if (gate != null && gate.waiting) {
                // Still ringing: a ringback tone and your own voice are not the call's sound yet (since v1.8).
                val kept = gate.accept(bytes, length) ?: return
                answered(gate)
                heard()
                write(kept, kept.size, Pcm.fromLittleEndianBytes(kept, kept.size))
                return
            }
            heard()
            write(bytes, length, samples)
            // This phone's Live Assist, when one runs: the other side's real silence and whether the person speaks.
            AssistHub.active.value?.levels(meLevel, if (channels == 2) clientLevel else Float.NaN, headphones.inUse)
        }

        private var meHeard = false
        private var otherHeard = false
        private var bothHeard = false

        /**
         * The capture journal's "both channels have audio": each side heard once in what the recording keeps (the one
         * track, for a one-track call), never while the call still rings in the answer gate.
         */
        private fun heard(me: Float = meLevel, other: Float = clientLevel) {
            if (bothHeard) return
            if (me >= Levels.HEARD) meHeard = true
            if (other >= Levels.HEARD) otherHeard = true
            if (meHeard && (otherHeard || channels == 1)) {
                bothHeard = true
                CallJournal.stage(this@RecordingService, id, CallJournal.Stage.BOTH_AUDIO, if (channels == 1) "one track" else null)
            }
        }

        /** [heard] over audio let through at once at the end of the capture, 20 ms at a time as the reader gives it. */
        private fun heardIn(samples: ShortArray) {
            val frame = Pcm.CAPTURE_RATE / 50 * channels
            var i = 0
            while (i < samples.size && !bothHeard) {
                val block = samples.copyOfRange(i, minOf(samples.size, i + frame))
                if (channels == 2) {
                    val (me, other) = Pcm.deinterleave(block)
                    heard(Levels.rms(me), Levels.rms(other))
                } else {
                    heard(Levels.rms(block), 0f)
                }
                i += frame
            }
        }

        /** The gate saw the call answered: the capture journal keeps when (the proof the detector trusts), since v1.8. */
        private fun journalAnswer(gate: ConnectGate) {
            val at = gate.answeredAtMs ?: return
            CallJournal.answered(this@RecordingService, id, startedAt.toEpochMilli() + at, gate.openedBy)
        }

        /** Audio that goes into the recording: the file, the level and speech counts, and (with [stream]) live captions. */
        private fun write(bytes: ByteArray, length: Int, samples: ShortArray, stream: Boolean = true) {
            if (length <= 0) return
            // Heard before it is written: a sound this phone can't write is no silence.
            levels.add(samples)
            speech.add(samples)
            encoder.feed(bytes, length)
            debugWav?.write(bytes, length)
            if (stream && channels == 2) ear.put(samples, encoder.framesWritten, frames)
            if (!stream || (streamers.isEmpty() && waiting.isEmpty())) return
            if (channels == 2) {
                val (me, client) = Pcm.deinterleave(samples)
                hears(1, me)
                hears(2, client)
            } else {
                hears(1, samples)
            }
        }

        /** The gate opened: say so in the capture log and on the pill, notification and Record tab. */
        private fun answered(gate: ConnectGate) {
            CaptureLog.add(this@RecordingService, "answered", "${gate.openedBy}; kept from ${gate.keptFromMs} ms")
            journalAnswer(gate)
            main.post {
                CallNotices.onNotice = null
                detailAfterAnswer?.let { detail = it }
                if (capture === this) refresh(this)
            }
        }

        /**
         * The end of the capture. A call still ringing in the gate is let through from [answeredAtMs] when it is known
         * now (a SIM call's talk time), else whole (never answered: it is skipped, and can be restored for a day).
         */
        fun finish(answeredAtMs: () -> Long? = { null }) {
            active = false
            helperStop?.invoke()
            readerThread?.join(3_000)
            ear.over()
            streamers.values.forEach { it.stop() }
            if (streamers.isNotEmpty() || checks?.hears(id) == true) Thread.sleep(1_500) // last caption turns arrive
            reportUsage()
            watch?.close()
            gate?.takeIf { it.waiting }?.let { g ->
                val rest = g.finish(answeredAtMs())
                CaptureLog.add(this@RecordingService, "call ended unanswered or unseen", "${g.openedBy}; kept from ${g.keptFromMs} ms")
                val samples = Pcm.fromLittleEndianBytes(rest, rest.size)
                // Answered after all (a SIM call's talk time): its sound counts from the answer, like a gate that opened.
                if (g.answeredAtMs != null) {
                    journalAnswer(g)
                    heardIn(samples)
                }
                // Not to the captions: they have stopped, and a call that only rang has nothing to say.
                write(rest, rest.size, samples, stream = false)
            }
            encoder.finish()
            debugWav?.close()
            CaptureLog.add(this@RecordingService, "levels", levels.describe())
        }

        /**
         * Each caption token's streams' usage while they run (API 2.0.0-bx): one run a token, checkpointed until it is
         * reported. Two channels from one token are one grant; a new start's token is another.
         */
        private val usageRuns = java.util.Collections.synchronizedMap(java.util.IdentityHashMap<SttStreamer, LiveUsage.Run>())

        /**
         * [token]'s streams [made] start: their one report (as the token's engine's, under its grant) is checkpointed from
         * now on until [reportUsage]; a v1 server has no usage endpoint, so nothing is kept.
         */
        fun track(token: com.echoledger.mobile.data.SttTokenResponse, made: List<SttStreamer>) {
            if (!settings.serverIsV1_1 || made.isEmpty()) return
            val run = graph.liveUsage.start { id ->
                val opened = made.filter { it.opened() }
                usage(id, token, opened.maxOfOrNull { it.streamedMs() } ?: 0L, opened.ifEmpty { made }.size)
            }
            made.forEach { usageRuns[it] = run }
        }

        /**
         * One usage report per captions run (A5.4): each token's streams among [run] as their own token's engine's and
         * under its grant (API 2.0.0-bx; a run a busy provider ended is its own engine's). A run whose streams never
         * opened reports 0 ms on its channels, so the server closes its token's grant at nothing (API 2.0.0-bf); a v1
         * server has no usage endpoint, so nothing is queued.
         */
        fun reportUsage(run: Collection<SttStreamer> = streamers.values) {
            if (run.isEmpty()) return
            run.toList().mapNotNull { usageRuns.remove(it) }.distinct().forEach { it.end() }
        }

        /**
         * A captions token no stream was made for (its captions stopped meanwhile): 0 ms on its channels. One with no
         * stream this phone opens is reported too when it names a grant (API 2.0.0-bx), so the server settles it.
         */
        fun reportUnopened(token: com.echoledger.mobile.data.SttTokenResponse) {
            val usable = token.grants.count { it.protocol in com.echoledger.mobile.net.SttCapacity.STREAMS }
            val streams = if (token.mode == "cloud") usable else 0
            if (streams == 0 && token.grantId == null) return
            if (!settings.serverIsV1_1) return
            UsageWorker.report(
                this@RecordingService,
                usage(UUID.randomUUID().toString(), token, 0L, if (streams > 0) streams else token.grants.size)
            )
        }

        /** [token]'s report: its engine, its grant, and the pairing that got it. */
        private fun usage(reportId: String, token: com.echoledger.mobile.data.SttTokenResponse, streamedMs: Long, channels: Int) =
            UsageReport(
                reportId = reportId,
                useCase = "live_captions",
                provider = token.provider ?: "assemblyai",
                sessionId = serverSessionId,
                streamedMs = streamedMs.coerceIn(0, 86_400_000),
                channels = channels.coerceIn(1, 2),
                endedAt = Instant.now().toString(),
                grantId = token.grantId,
                account = token.account
            )

        fun cancel() {
            active = false
            helperStop?.invoke()
            readerThread?.join(3_000)
            ear.over()
            streamers.values.forEach { it.stop() }
            reportUsage()
            watch?.close()
            runCatching { encoder.finish() }
            debugWav?.close()
            UnfinishedRecordings.forget(this@RecordingService, id)
        }
    }
}
