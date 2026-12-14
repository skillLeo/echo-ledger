package com.echoledger.mobile.tile

import android.Manifest
import android.app.PendingIntent
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.os.Bundle
import android.service.quicksettings.Tile
import android.service.quicksettings.TileService
import androidx.activity.ComponentActivity
import androidx.lifecycle.lifecycleScope
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.R
import com.echoledger.mobile.core.ReadyFix
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.shortcuts.AppShortcuts
import com.echoledger.mobile.ui.v2.components.formatClock
import kotlinx.coroutines.Job
import kotlinx.coroutines.MainScope
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch

/**
 * Quick Settings tile. A tile click is not a documented mic-FGS exemption on every release, so the tile opens a
 * translucent trampoline activity (visible → allowed to start the service). VERIFY ON DEVICE.
 *
 * Since v2.1 (UX-24) its words are the app's language, and while a recording runs it reads "Recording 12:04". It is
 * drawn as Quick Settings opens, and while open it follows the recording ([RecordingService.live]: its start, stop and
 * time). [refresh] asks Android for a new look when a recording starts or stops; Android may wait for the next opening.
 */
class RecordTileService : TileService() {
    private var scope = MainScope()
    private var following: Job? = null

    /** Added to Quick Settings (from the app's offer or by hand): the app does not offer it again (v2.1 UX-24). */
    override fun onTileAdded() {
        super.onTileAdded()
        answerTheOffer()
    }

    override fun onStartListening() {
        super.onStartListening()
        // Someone who added the tile before the offer existed has answered it too.
        answerTheOffer()
        following?.cancel()
        // Drawn now, then again each time the recording changes (it starts, stops, or its time moves on).
        following = scope.launch { RecordingService.live.collect { show() } }
    }

    override fun onStopListening() {
        following?.cancel()
        following = null
        super.onStopListening()
    }

    override fun onDestroy() {
        scope.cancel()
        scope = MainScope()
        super.onDestroy()
    }

    private fun answerTheOffer() {
        val graph = (application as? EchoLedgerApp)?.graph ?: return
        if (graph.liveSettings.value?.recordTileAnswered == true) return
        graph.scope.launch { runCatching { graph.settings.update { it.copy(recordTileAnswered = true) } } }
    }

    /** Record, or "Recording 12:04" while one runs, in the app's language. */
    private fun show() {
        val tile = qsTile ?: return
        val words = TileWords.of(AppWords.resources(this), RecordingService.isRecording, RecordingService.live.value.elapsedMs)
        tile.state = if (words.active) Tile.STATE_ACTIVE else Tile.STATE_INACTIVE
        tile.label = words.label
        if (Build.VERSION.SDK_INT >= 29) tile.subtitle = words.subtitle
        if (Build.VERSION.SDK_INT >= 30) tile.stateDescription = words.subtitle
        tile.contentDescription = listOfNotNull(words.label, words.subtitle).joinToString(", ")
        tile.updateTile()
    }

    @Suppress("DEPRECATION")
    override fun onClick() {
        val intent = Intent(this, TileTrampolineActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        if (Build.VERSION.SDK_INT >= 34) {
            startActivityAndCollapse(
                PendingIntent.getActivity(
                    this,
                    0,
                    intent,
                    PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
                )
            )
        } else {
            // Below API 34 only the Intent overload exists (the PendingIntent one was added in 34).
            @Suppress("DEPRECATION", "StartActivityAndCollapseDeprecated")
            startActivityAndCollapse(intent)
        }
    }

    companion object {
        /** Asks Android to show the tile again (a recording started or stopped). Best effort. */
        fun refresh(context: Context) {
            runCatching { requestListeningState(context, ComponentName(context, RecordTileService::class.java)) }
        }
    }
}

/** The tile's words (pure, so tested): its label, the line under it and whether it is on. */
internal data class TileWords(val label: String, val subtitle: String?, val active: Boolean) {
    companion object {
        fun of(res: android.content.res.Resources, recording: Boolean, elapsedMs: Long): TileWords = if (recording) {
            TileWords(res.getString(R.string.v2_tile_recording, formatClock(elapsedMs)), res.getString(R.string.v2_tile_tap_to_stop), true)
        } else {
            TileWords(res.getString(R.string.v2_tile_name), null, false)
        }
    }
}

/**
 * Starts or stops Record now from the Quick Settings tile, and starts it from the app shortcut (since v1.6, Phase 1C
 * A4): a visible activity may start the microphone service. The service decides: a call going on is recorded on both
 * sides through the helper, else a voice note.
 *
 * Since v2.1 (UX-24) it takes the app's own way in when it cannot record from here: not signed in, the first steps not
 * done, or Android refusing the start (Android 14+) open the app on the voice note page, which says why; no microphone
 * permission opens the Ready check, which asks for it. The widget comes this way too. The shortcut ([EXTRA_START_ONLY])
 * never stops a recording: with one running it opens it.
 */
class TileTrampolineActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val from = intent?.getStringExtra(EXTRA_FROM)?.takeIf { it.isNotBlank() } ?: "Quick Settings tile"
        val startOnly = intent?.getBooleanExtra(EXTRA_START_ONLY, false) == true
        lifecycleScope.launch {
            val settings = (application as EchoLedgerApp).graph.settings.current()
            val micAllowed = checkSelfPermission(Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED
            when (TrampolineStep.of(micAllowed, settings.paired, settings.onboardingDone, RecordingService.isRecording, startOnly)) {
                // The voice note page: it asks for what is missing, or shows the recording under way.
                TrampolineStep.OPEN_APP, TrampolineStep.OPEN_RECORDING -> openApp(this@TileTrampolineActivity, AppShortcuts.OPEN_VOICE_NOTE)

                // No microphone permission: the Ready check, which asks for it.
                TrampolineStep.ASK_MIC -> openApp(this@TileTrampolineActivity, MainActivity.OPEN_READY, fix = ReadyFix.MICROPHONE)

                TrampolineStep.START -> {
                    val action = if (startOnly) RecordingService.ACTION_START else RecordingService.ACTION_TOGGLE
                    // Android 12+ may refuse a foreground start (ForegroundServiceStartNotAllowedException): the app then.
                    val start = RecordingService.intent(this@TileTrampolineActivity, action, from = from)
                    runCatching { startService(this@TileTrampolineActivity, start) }
                        .onFailure { openApp(this@TileTrampolineActivity, AppShortcuts.OPEN_VOICE_NOTE) }
                }
            }
            finish()
        }
    }

    companion object {
        const val EXTRA_FROM = "from"

        /** Start a recording, never stop one (the app shortcut's Record). */
        const val EXTRA_START_ONLY = "start_only"

        /** Starts the recording service; a test makes Android refuse it. */
        @androidx.annotation.VisibleForTesting
        internal var startService: (Context, Intent) -> Unit = { context, intent -> context.startForegroundService(intent) }

        /** The app on [open] (a MainActivity page), with the Ready check's [fix] to run at once. Best effort. */
        fun openApp(context: Context, open: String, fix: ReadyFix? = null) {
            runCatching {
                context.startActivity(
                    Intent(context, MainActivity::class.java)
                        .putExtra(MainActivity.EXTRA_OPEN, open)
                        .apply { if (fix != null) putExtra(MainActivity.EXTRA_FIX, fix.name) }
                        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP)
                )
            }
        }
    }
}

/** What the trampoline does (pure, so tested). */
internal enum class TrampolineStep {
    START,
    OPEN_APP,
    ASK_MIC,
    OPEN_RECORDING;

    companion object {
        fun of(micAllowed: Boolean, signedIn: Boolean, setUp: Boolean, recording: Boolean, startOnly: Boolean): TrampolineStep = when {
            recording && startOnly -> OPEN_RECORDING
            recording -> START
            !signedIn || !setUp -> OPEN_APP
            !micAllowed -> ASK_MIC
            else -> START
        }
    }
}
