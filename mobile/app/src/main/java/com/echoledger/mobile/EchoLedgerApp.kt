package com.echoledger.mobile

import android.app.Application
import android.content.Context
import com.echoledger.mobile.data.LibraryRepository
import com.echoledger.mobile.data.RecordingCipher
import com.echoledger.mobile.data.RecordingStore
import com.echoledger.mobile.data.SecretCipher
import com.echoledger.mobile.data.SettingsStore
import com.echoledger.mobile.data.TinkRecordingCipher
import com.echoledger.mobile.data.TinkSecretCipher
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.privilege.HelperConnection
import com.echoledger.mobile.recording.AutoRecordKeeper
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch

class EchoLedgerApp : Application() {
    lateinit var graph: AppGraph
        private set

    override fun onCreate() {
        super.onCreate()
        // Error reports first, so a crash while the app starts is reported too (only with a DSN and the switch on).
        com.echoledger.mobile.reports.ErrorReports.load(this)
        com.echoledger.mobile.reports.ErrorReports.start(this)
        // Screen-share privacy: every live-words window starts Private in each process until the settings are read; then
        // the account's "During calls, keep EchoLedger windows private" decides how each new call's windows start
        // (core.ShareGuard, core.PrivateCalls). The person's Hide lasts the session only.
        // The person's design (classic or the new one), before any screen, overlay or notice asks the flags.
        com.echoledger.mobile.ui.v2.shell.DesignChoice.load(this)
        // The language of the last settings seen, for the first words before the settings store answers.
        com.echoledger.mobile.ui.v2.shell.AppLook.load(this)
        // The capture journal (since v1.8): a call the last process left open was lost with it.
        com.echoledger.mobile.recording.CallJournal.processStarted(this)
        // A call that the last process read only may still go on: nothing here writes down that it does.
        com.echoledger.mobile.readonly.ReadOnlyTraces.appStarts(this)
        graph = AppGraph(this)
        // Send error reports follows the settings as saved, newest last (liveSettings: the store publishes a save only if no
        // later one was), and the kept copy is corrected once the settings are first read; turned off, reports stop at once.
        // Not the store itself: reading liveSettings never makes it (nor opens the settings file).
        graph.scope.launch {
            graph.liveSettings.filterNotNull().map { it.errorReports }.distinctUntilChanged().collect { on ->
                com.echoledger.mobile.reports.ErrorReports.keep(this@EchoLedgerApp, on)
            }
        }
        // The screenshots taken on the pill during recordings are read without a context (MOM-03).
        com.echoledger.mobile.recording.RecordingShots.attach(this)
        // They are the call's own pictures on its recording page, by the phone's id or the reference a copy went with.
        com.echoledger.mobile.calls.CallPictures.ours = com.echoledger.mobile.calls.CallShots { ref ->
            com.echoledger.mobile.recording.RecordingShots.forReference(ref, ::recordingWithReference)
                .map { com.echoledger.mobile.calls.CallShot(it.uri, it.timeMs, it.offsetMs) }
        }
        keepUnfinished()
        // API 2.0.0-bx: a live stream the last process left running (a crash, a kill) is reported as it was last
        // checkpointed, and the usage worker sends it.
        graph.scope.launch(Dispatchers.IO) { runCatching { graph.liveUsage.recover() } }
        // ... and a read-only call it left open on the server is ended there.
        graph.scope.launch(Dispatchers.IO) { runCatching { com.echoledger.mobile.readonly.ReadOnlyEndWorker.ifNeeded(this@EchoLedgerApp) } }
        // ADM-01: a live session the provider refused is reported to the server; signed out, nothing is (and nothing waits).
        com.echoledger.mobile.net.SttRefusals.install(
            graph.scope,
            graph.accountEpoch::get,
            com.echoledger.mobile.net.SttRefusals.through(graph::api)
        )
        Notifications.createChannels(this)
        graph.helper.autoConnect()
        // What is drawn of a call under way names its caller only to the person it began under.
        com.echoledger.mobile.recording.RunningCall.follow(this)
        // This phone's Live Assist card comes and goes with its session.
        com.echoledger.mobile.overlay.AssistCardWindow.follow(this, graph.scope)
        // Auto-record comes back on by itself after an update or a restart, without the app being opened.
        val autoRecord = AutoRecordKeeper.onAppStart(this)
        // The settings read once as the app starts, off the main thread, so a window that opens next (the pill, the
        // after-call card) has them at its first frame (graph.liveSettings).
        val warm = Runnable {
            graph.scope.launch(Dispatchers.IO) {
                runCatching {
                    // The channels were named in the phone's language a moment ago: in the app's, when it has its own.
                    // A kind switched off in the app has no channel (P-133): they follow the switches as read.
                    val read = graph.settings.current()
                    if (com.echoledger.mobile.ui.v2.shell.AppLook.choice(read) != "system") {
                        Notifications.createChannels(this@EchoLedgerApp)
                    } else {
                        Notifications.followSwitches(this@EchoLedgerApp, read)
                    }
                }
                // A sign-out that was cut off when the app closed in the middle of it.
                runCatching { com.echoledger.mobile.account.LastPerson.finish(this@EchoLedgerApp) }
                // Pictures picked for a call that wait for whoever is here, and those that nobody came back for.
                runCatching { com.echoledger.mobile.calls.AddScreenshotsWorker.again(this@EchoLedgerApp, graph.settings.current().reader) }
                // A sign-in that is over here and that its server could not be told of yet.
                runCatching { com.echoledger.mobile.net.SignOutWorker.ifNeeded(this@EchoLedgerApp) }
            }
        }
        val main = android.os.Handler(android.os.Looper.getMainLooper())
        main.postDelayed(warm, SETTINGS_WARM_MS)
        cancelStartCheck = {
            autoRecord()
            main.removeCallbacks(warm)
        }
        graph.scope.launch { graph.liveSettings.collect(com.echoledger.mobile.core.PrivateCalls::follow) }
        // Send to WhatsApp's voice copies an hour old or more (WhatsApp has read them by then).
        graph.scope.launch(Dispatchers.IO) { com.echoledger.mobile.share.WhatsAppShare.clearOldCopies(this@EchoLedgerApp) }
    }

    /**
     * A recording the last process was closed in (a crash, a kill, an empty battery) is saved now, and one that could not
     * be saved when it was stopped is tried again, on and on until it is. The person is told once, not at every start.
     */
    internal fun keepUnfinished() {
        graph.scope.launch(Dispatchers.IO) {
            val saved = runCatching { com.echoledger.mobile.recording.UnfinishedRecordings.keepAll(this@EchoLedgerApp) }.getOrDefault(false)
            if (saved) return@launch
            val news = runCatching { com.echoledger.mobile.recording.SaveAgainWorker.scheduleIfNone(this@EchoLedgerApp) }.getOrDefault(true)
            if (news) runCatching { com.echoledger.mobile.notify.Notifications.notSavedYet(this@EchoLedgerApp) }
        }
    }

    /**
     * The phone's id for the recording whose copy sent again went with [ref] as its client reference; null when [ref] is
     * the phone's id itself or no recording here has it.
     */
    private fun recordingWithReference(ref: String): String? {
        val store = graph.recordings
        if (store.get(ref) != null) return null
        return runCatching { store.all().firstOrNull { it.clientRef == ref }?.id }.getOrNull()
    }

    /** Calls off the auto-record check and the settings read of this process start (tests set up their own state). */
    var cancelStartCheck: () -> Unit = {}
        private set
}

/** Minimal service locator (no DI framework: fewer dependencies, smaller APK). */
class AppGraph(val context: Context) {
    val scope = CoroutineScope(SupervisorJob() + Dispatchers.Default)
    val secretCipher: SecretCipher by lazy { TinkSecretCipher(context) }
    val recordingCipher: RecordingCipher by lazy { TinkRecordingCipher(context) }

    /** The app language and text size last saved in this process, so a change of either refreshes what Android draws. */
    @Volatile private var shownLook: Pair<String, String>? = null

    /** Whether the after-call channel was last made (true) or removed (false) in this process; null before the first save. */
    @Volatile private var shownNotify: Boolean? = null

    /** The kinds of notification switched off in the app as last saved in this process; null before the first save. */
    @Volatile private var shownOff: Set<String>? = null

    @OptIn(kotlinx.coroutines.ExperimentalCoroutinesApi::class)
    private val lookRefresh = Dispatchers.Default.limitedParallelism(1)

    val settings: SettingsStore by lazy {
        SettingsStore(context, secretCipher, latestSettings) { saved ->
            // The language spoken now, kept for the next cold start (AppLook.lastKnown).
            com.echoledger.mobile.ui.v2.shell.AppLook.keep(context, com.echoledger.mobile.ui.v2.shell.AppLook.choice(saved))
            // The capture journal keeps the choices that decide whether a call should be recorded, as they change.
            com.echoledger.mobile.recording.CallJournal.choices(context, com.echoledger.mobile.recording.CallJournal.choicesOf(saved))
            // The app language or text size changed (or this process saves for the first time): what Android draws for
            // the app (the widget, the notification channels' names) follows, as the v2 screens do.
            // The after-call flag came on or went off (v2.1): its channel follows, whatever page is open.
            val notify = com.echoledger.mobile.calls.CallChoice.notifies(saved)
            if (shownNotify != notify) {
                shownNotify = notify
                scope.launch(lookRefresh) { runCatching { com.echoledger.mobile.notify.AfterCallNotice.followFlag(context, notify) } }
            }
            // A kind of notification switched off or on (P-133): its channel goes or comes back, whatever page is open.
            val off = saved.notifyOff.toSet()
            val offChanged = shownOff != off
            shownOff = off
            val look = com.echoledger.mobile.ui.v2.shell.AppLook.choice(saved) to saved.textSize
            if (offChanged && shownLook == look) {
                scope.launch(lookRefresh) { runCatching { com.echoledger.mobile.notify.Notifications.followSwitches(context, saved) } }
            }
            if (shownLook != look) {
                // One after another, each with the latest language: a slow one never names them after an older choice.
                scope.launch(lookRefresh) {
                    runCatching { com.echoledger.mobile.notify.Notifications.createChannels(context) }
                    runCatching { com.echoledger.mobile.widget.WidgetStateStore.refresh(context) }
                }
            }
            shownLook = look
        }
    }

    /**
     * The stored settings, kept hot for the whole process: every read and save of the store updates it, and the app
     * reads them once as it starts ([EchoLedgerApp.onCreate]). What draws outside the activity starts from its value
     * at once, never waiting on the store; null only until the store has been read the first time.
     */
    val liveSettings: kotlinx.coroutines.flow.StateFlow<com.echoledger.mobile.data.AppSettings?> get() = latestSettings

    private val settingsAsked = java.util.concurrent.atomic.AtomicBoolean(false)

    /**
     * Before the settings have been read once, reads them now, off the main thread, once (a window drawing again and
     * again asks only one read; a read that fails can be asked again).
     */
    fun readSettingsOnce() {
        if (latestSettings.value != null || !settingsAsked.compareAndSet(false, true)) return
        scope.launch(Dispatchers.IO) { if (runCatching { settings.current() }.isFailure) settingsAsked.set(false) }
    }

    /** Kept here, not in the store: reading [liveSettings] never makes the store (it opens the settings file). */
    private val latestSettings = kotlinx.coroutines.flow.MutableStateFlow<com.echoledger.mobile.data.AppSettings?>(null)

    val recordings: RecordingStore by lazy { RecordingStore(context, recordingCipher) }

    /** The live streams' usage, checkpointed while they run (API 2.0.0-bx); its reports start the usage worker. */
    val liveUsage: com.echoledger.mobile.net.LiveUsage by lazy {
        com.echoledger.mobile.net.LiveUsage(com.echoledger.mobile.net.StreamingCheckpoints.of(context), queued = {
            com.echoledger.mobile.net.UsageWorker.schedule(context)
        })
    }
    val library: LibraryRepository by lazy { LibraryRepository(context, secretCipher) { api() } }

    /** The words typed in transcripts' lines that are not saved yet: kept while the app runs. */
    val unsavedLines = com.echoledger.mobile.core.UnsavedLines()

    /**
     * Moves on at each sign-out and each sign-in: what a network call brings back (projects, lists) is kept only when
     * the account is still the one it was asked for.
     */
    val accountEpoch = java.util.concurrent.atomic.AtomicInteger()

    /** My views (contract 2.0.0-p): a copy per account, kept in step with `/api/views`. */
    val views: com.echoledger.mobile.data.SavedViewsRepository by lazy {
        com.echoledger.mobile.data.SavedViewsRepository(context, secretCipher, scope) { api() }
    }
    val helper: HelperConnection by lazy { HelperConnection(context) }

    /** When this phone last sent its device report (Help v2's Contact support). */
    val deviceReports: com.echoledger.mobile.help.DeviceReports by lazy { com.echoledger.mobile.help.DeviceReports(context) }

    /** Help v2 on this phone's API client. */
    val help: com.echoledger.mobile.help.PhoneHelpSource by lazy {
        com.echoledger.mobile.help.PhoneHelpSource(
            { api() },
            deviceReports,
            support = { settings.latest.value?.support },
            appVersion = BuildConfig.VERSION_NAME
        )
    }

    @Volatile private var cached: Pair<String, ApiClient>? = null

    /** Pinned API client for the paired server, or null when not paired. Reused to keep one connection pool. */
    suspend fun api(): ApiClient? {
        // Noted before the key is read: who leaves between the two leaves with their key.
        val whose = com.echoledger.mobile.assist.AssistHub.whose
        val (s, token) = settings.withToken()
        val url = s.serverUrl ?: return null
        if (token == null) return null
        val key = "$url|${s.pins.joinToString()}|${token.hashCode()}|${s.deviceId}|$whose"
        cached?.let { (k, client) -> if (k == key) return client }
        val account = com.echoledger.mobile.data.UsageAccount.of(url, s.deviceId)
        return ApiClient(url, s.pins, token, account = account, whose = whose, deleted = { recordings.lines.forgetSessions(it) }).also {
            cached =
                key to it
        }
    }

    fun invalidateApi() {
        cached = null
    }
}

/** How soon after the process starts the settings are read for the windows outside the app. */
private const val SETTINGS_WARM_MS = 50L
