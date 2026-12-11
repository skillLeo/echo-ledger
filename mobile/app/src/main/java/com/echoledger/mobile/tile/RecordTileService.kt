package com.echoledger.mobile.tile

import android.app.Activity
import android.app.PendingIntent
import android.content.Intent
import android.os.Build
import android.os.Bundle
import android.service.quicksettings.Tile
import android.service.quicksettings.TileService
import com.echoledger.mobile.recording.RecordingService
import kotlinx.coroutines.launch

/**
 * Quick Settings tile. A tile click is not a documented mic-FGS exemption on every release, so the tile opens a
 * translucent trampoline activity (visible → allowed to start the service). VERIFY ON DEVICE.
 */
class RecordTileService : TileService() {
    /** Added to Quick Settings (from the app's offer or by hand): the app does not offer it again (v2.1 UX-24). */
    override fun onTileAdded() {
        super.onTileAdded()
        val graph = (application as? com.echoledger.mobile.EchoLedgerApp)?.graph ?: return
        graph.scope.launch { runCatching { graph.settings.update { it.copy(recordTileAnswered = true) } } }
    }

    override fun onStartListening() {
        qsTile?.apply {
            state = if (RecordingService.isRecording) Tile.STATE_ACTIVE else Tile.STATE_INACTIVE
            label = if (RecordingService.isRecording) "Stop recording" else "Record"
            updateTile()
        }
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
}

/**
 * Starts or stops Record now from the Quick Settings tile and the app shortcut (since v1.6, Phase 1C A4): a visible
 * activity may start the microphone service. The service decides: a call going on is recorded on both sides through
 * the helper, else a voice note.
 */
class TileTrampolineActivity : Activity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val from = intent?.getStringExtra(EXTRA_FROM)?.takeIf { it.isNotBlank() } ?: "Quick Settings tile"
        startForegroundService(RecordingService.intent(this, RecordingService.ACTION_TOGGLE, from = from))
        finish()
    }

    companion object {
        const val EXTRA_FROM = "from"
    }
}
