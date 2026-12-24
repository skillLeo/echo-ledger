package com.echoledger.mobile.reports

import android.content.Context
import com.echoledger.mobile.BuildConfig
import io.sentry.Sentry
import io.sentry.android.core.SentryAndroid
import io.sentry.android.core.SentryAndroidOptions
import java.io.File

/**
 * Error reports to Sentry (EU; docs/runbooks/MONITORING.md): crashes and errors only, from a build with a DSN
 * ([BuildConfig.SENTRY_DSN_PHONE], empty by default: nothing starts) and while Settings › Privacy & data's
 * Send error reports is on (on by default). Each report is scrubbed first ([ErrorScrub]); no sessions, performance,
 * breadcrumbs, screenshots or view hierarchy. The switch is kept in a small file of its own as well, so a crash before
 * the settings store answers is sent (or not) as the person chose.
 */
object ErrorReports {
    private const val PREFS = "error_reports"
    private const val ON = "on"

    /** Send error reports as last saved; read before anything else as the app starts ([load]). */
    @Volatile var on: Boolean = true
        private set

    @Volatile private var started = false

    /** Reads the kept switch (Application.onCreate, before [start]). */
    fun load(context: Context) {
        on = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getBoolean(ON, true)
    }

    /** Whether reports may start: a DSN in this build and the switch on. */
    fun allowed(dsn: String = BuildConfig.SENTRY_DSN_PHONE, switchOn: Boolean = on): Boolean = dsn.isNotBlank() && switchOn

    /** Starts reports when [allowed]; nothing at all otherwise. [also]: tests keep reports instead of sending them. */
    @Synchronized
    fun start(context: Context, dsn: String = BuildConfig.SENTRY_DSN_PHONE, also: (SentryAndroidOptions) -> Unit = {}) {
        if (started || !allowed(dsn)) return
        runCatching {
            SentryAndroid.init(context) { options ->
                configure(options, dsn)
                also(options)
            }
            started = true
        }
    }

    /**
     * The switch as the settings hold it now (the app follows SettingsStore.latest, never a save's own copy, which can
     * arrive after a newer one): turned off, reports stop and what waits to be sent is deleted.
     */
    @Synchronized
    fun keep(context: Context, value: Boolean) {
        if (on == value) return
        // Written at once, before the switch reads as changed (the app calls this off the main thread): a process that
        // ends next still starts as chosen.
        context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit().putBoolean(ON, value).commit()
        on = value
        if (value) start(context) else stop(context)
    }

    @Synchronized
    private fun stop(context: Context) {
        if (started) runCatching { Sentry.close() }
        started = false
        // Reports kept to send later (a crash is sent at the next start) go too.
        runCatching { File(context.cacheDir, "sentry").deleteRecursively() }
    }

    /** What reports may carry and do: errors and crashes, scrubbed; nothing else. */
    @Suppress("DEPRECATION") // isSendDefaultPii: still read by this version; DataCollection says the same, explicitly.
    fun configure(options: SentryAndroidOptions, dsn: String) {
        options.dsn = dsn
        options.environment = if (BuildConfig.DEBUG) "debug" else BuildConfig.FLAVOR
        options.isSendDefaultPii = false
        options.dataCollection.userInfo = false
        options.dataCollection.filePaths = false
        options.dataCollection.databaseQueryData = false
        options.isAttachServerName = false
        options.isSendClientReports = false
        options.isEnableExternalConfiguration = false
        options.isEnableSpotlight = false
        options.addInAppInclude("com.echoledger")
        // Errors only: no sessions, traces, profiles or logs.
        options.isEnableAutoSessionTracking = false
        options.tracesSampleRate = null
        options.profilesSampleRate = null
        options.profileSessionSampleRate = null
        options.isEnableAppStartProfiling = false
        options.isStartProfilerOnAppStart = false
        options.isEnableAutoActivityLifecycleTracing = false
        options.isEnableActivityLifecycleTracingAutoFinish = false
        options.isEnableUserInteractionTracing = false
        options.isEnableFramesTracking = false
        options.isEnableStandaloneAppStartTracing = false
        options.logs.isEnabled = false
        // No breadcrumbs (what the person did before), screenshots, view hierarchy or thread dumps.
        options.maxBreadcrumbs = 0
        options.isEnableActivityLifecycleBreadcrumbs = false
        options.isEnableAppLifecycleBreadcrumbs = false
        options.isEnableAppComponentBreadcrumbs = false
        options.isEnableSystemEventBreadcrumbs = false
        options.isEnableSystemEventBreadcrumbsExtras = false
        options.isEnableNetworkEventBreadcrumbs = false
        options.isEnableUserInteractionBreadcrumbs = false
        options.isEnableAnrWarningBreadcrumbs = false
        options.isAttachScreenshot = false
        options.isAttachViewHierarchy = false
        options.isAttachThreads = false
        options.isAttachAnrThreadDump = false
        // No native crash files (tombstones: registers and memory near them) and no NDK; Kotlin and Java crashes and
        // app hangs are reported.
        options.isEnableNdk = false
        options.isTombstoneEnabled = false
        options.isReportHistoricalTombstones = false
        options.isAttachRawTombstone = false
        options.isEnableScopeSync = false
        // Nothing extra read from the phone: no root check (it runs commands), no storage sizes.
        options.isEnableRootCheck = false
        options.isCollectAdditionalContext = false
        options.isCollectExternalStorageContext = false
        options.setBeforeBreadcrumb { _, _ -> null }
        // Turned off after the report was made but before it went: it doesn't go.
        options.setBeforeSend { event, hint -> if (on) ErrorScrub.event(event, hint) else null }
    }
}
