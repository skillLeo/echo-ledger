package com.echoledger.mobile.share

import android.content.Intent
import android.os.Bundle
import android.provider.OpenableColumns
import android.widget.Toast
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.lifecycle.lifecycleScope
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.R
import com.echoledger.mobile.core.SharedNotes
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.net.UploadWorker
import com.echoledger.mobile.ui.applySecureScreen
import com.echoledger.mobile.ui.v2.shell.OverlayLook
import com.echoledger.mobile.ui.v2.shell.overlaySettings
import java.time.Instant
import java.util.UUID
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/**
 * Receives voice notes from the Android share sheet, encrypts them locally and queues them for transcription.
 * It never shows recording titles or transcripts (only a count), so it needs no unlock; while the app lock hides
 * content its window is still kept out of Recents and screenshots.
 *
 * Since v2.1 (UX-24) it first asks Transcribe / Audio only (a sheet over the app shared from, in the app's language);
 * Audio only keeps the audio with no transcript started, to transcribe later from the Library. Closing the sheet
 * saves nothing.
 *
 * Then (since v1.3, Settings → Voice notes & files): the app opens on the shared notes (their status, then the
 * transcript; the app lock asks first, Back returns here), or it stays in the app shared from and a quiet
 * notification says when each transcript is ready ([SharedNotesWorker]).
 */
class ShareImportActivity : ComponentActivity() {
    /** The shared audio that can be read, while the sheet asks what to do with it; null before and after. */
    internal var asking by mutableStateOf<List<ShareIntentParser.SharedAudio>?>(null)
        private set
    private var settings: AppSettings? = null

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        lifecycleScope.launch {
            (application as EchoLedgerApp).graph.settings.settings.collect { settings ->
                window.applySecureScreen(settings.blockScreens)
            }
        }
        val shared = ShareIntentParser.parse(intent)
        if (shared.isEmpty()) {
            Toast.makeText(this, "No audio found to transcribe", Toast.LENGTH_SHORT).show()
            finish()
            return
        }
        val graph = (application as EchoLedgerApp).graph
        setContent {
            val audio = asking ?: return@setContent
            val dark = when (settings?.themeMode) {
                "light" -> false
                "dark" -> true
                else -> isSystemInDarkTheme()
            }
            OverlayLook(overlaySettings(this), dark = dark) {
                ShareChoiceSheet(audio.size, onChoose = ::choose, onDismiss = ::finish)
            }
        }
        lifecycleScope.launch {
            val settings = graph.settings.current()
            if (!settings.paired) {
                Toast.makeText(this@ShareImportActivity, "Open EchoLedger and sign in on this phone first", Toast.LENGTH_LONG).show()
                finish()
                return@launch
            }
            // Only what can be read is asked about; nothing readable says so at once.
            val readable = withContext(Dispatchers.IO) { shared.filter { readable(it.uri) } }
            if (readable.isEmpty()) {
                Toast.makeText(this@ShareImportActivity, "Could not read the shared audio", Toast.LENGTH_SHORT).show()
                finish()
                return@launch
            }
            this@ShareImportActivity.settings = settings
            asking = readable
        }
    }

    /** Transcribe ([transcribe] true) or Audio only: imports what was shared, then goes on as the person chose after a share. */
    internal fun choose(transcribe: Boolean) {
        val shared = asking ?: return
        val settings = settings ?: return
        asking = null
        val graph = (application as EchoLedgerApp).graph
        lifecycleScope.launch {
            val ids = withContext(Dispatchers.IO) {
                shared.mapNotNull { audio ->
                    runCatching {
                        val id = UUID.randomUUID().toString()
                        val now = Instant.now().toString()
                        val input = contentResolver.openInputStream(audio.uri) ?: return@runCatching null
                        graph.recordings.importStream(
                            LocalRecording(
                                id = id,
                                sourceApp = SourceApp.VOICE_NOTE.wire,
                                clientId = settings.clientId,
                                startedAt = now,
                                endedAt = now,
                                durationMs = 0,
                                mime = normalizeMime(audio.mime, displayName(audio.uri)),
                                codec = "unknown",
                                channels = 1,
                                sampleRate = 0,
                                plainSize = 0,
                                sha256 = "",
                                state = "queued",
                                // 2.0.0-j: Transcribe, or Audio only (kept as audio, with no transcript started).
                                transcribe = transcribe
                            ),
                            input
                        )
                        // Remembered before the upload starts, so the upload can link it to its server recording.
                        SharedNotes.remember(this@ShareImportActivity, listOf(id))
                        UploadWorker.enqueue(this@ShareImportActivity, id)
                        id
                    }.getOrNull()
                }
            }
            when {
                ids.isEmpty() -> Toast.makeText(this@ShareImportActivity, "Could not read the shared audio", Toast.LENGTH_SHORT).show()

                settings.afterShare == SharedNotes.STAY && !transcribe -> Toast.makeText(
                    this@ShareImportActivity,
                    com.echoledger.mobile.notify.AppWords.resources(this@ShareImportActivity)
                        .getQuantityString(R.plurals.v2_share_in_saved_audio, ids.size, ids.size),
                    Toast.LENGTH_SHORT
                ).show()

                settings.afterShare == SharedNotes.STAY -> {
                    SharedNotesWorker.enqueue(this@ShareImportActivity, ids)
                    val notes = if (ids.size == 1) "voice note" else "${ids.size} voice notes"
                    Toast.makeText(
                        this@ShareImportActivity,
                        "Sent the $notes for transcription. You'll be told when it is ready.",
                        Toast.LENGTH_SHORT
                    ).show()
                }

                // The app opens on the shared notes (after the app lock, when it is on); Back comes back here.
                else -> startActivity(
                    Intent(this@ShareImportActivity, MainActivity::class.java)
                        .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_SHARED_PREFIX + ids.joinToString(","))
                        // Since v1.5: the app the note came from, for "Back to WhatsApp" on the note's page.
                        .putExtra(MainActivity.EXTRA_SOURCE_APP, referrer?.takeIf { it.scheme == "android-app" }?.host)
                )
            }
            finish()
        }
    }

    private fun readable(uri: android.net.Uri): Boolean =
        runCatching { contentResolver.openInputStream(uri)?.use { true } == true }.getOrDefault(false)

    private fun displayName(uri: android.net.Uri): String? = runCatching {
        contentResolver.query(uri, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)?.use { c ->
            if (c.moveToFirst()) c.getString(0) else null
        }
    }.getOrNull()

    /** WhatsApp voice notes are Opus-in-Ogg (.opus); the server accepts audio/ogg. */
    private fun normalizeMime(mime: String, name: String?): String = when {
        mime == "application/ogg" || mime == "audio/opus" || name?.endsWith(".opus", true) == true -> "audio/ogg"
        mime == "audio/x-m4a" || mime == "audio/m4a" -> "audio/mp4"
        mime == "audio/mp3" -> "audio/mpeg"
        else -> mime
    }
}
