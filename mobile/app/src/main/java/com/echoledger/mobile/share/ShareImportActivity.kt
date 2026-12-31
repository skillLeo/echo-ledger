package com.echoledger.mobile.share

import android.content.Context
import android.content.Intent
import android.os.Bundle
import android.provider.OpenableColumns
import android.view.MotionEvent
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
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.recording.RecordingOwner
import com.echoledger.mobile.recording.UnfinishedRecordings
import com.echoledger.mobile.ui.DroppedTapNotice
import com.echoledger.mobile.ui.applySecureScreen
import com.echoledger.mobile.ui.refuseObscuredTouches
import com.echoledger.mobile.ui.v2.shell.OverlayLook
import com.echoledger.mobile.ui.v2.shell.overlaySettings
import java.time.Instant
import java.util.UUID
import kotlinx.coroutines.Deferred
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.async
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withContext

/**
 * Receives voice notes from the Android share sheet, encrypts them locally and queues them for transcription.
 * It never shows recording titles or transcripts (only a count), so it needs no unlock; while the app lock hides
 * content its window is still kept out of Recents and screenshots.
 *
 * Since v2.1 (UX-24) it first asks Transcribe / Audio only (a sheet over the app shared from, in the app's language);
 * Audio only keeps the audio with no transcript started, to transcribe later from the Library, which opens on it (or
 * a word says it was saved, with Stay in the app). Closing the sheet saves nothing. The import runs on the app's own
 * scope, so turning the phone while it runs neither stops it half way nor imports twice; its words are the app's.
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

    /** The import this screen started (it outlives a turn of the phone); null before the person chose. */
    private var started: Import? = null

    /** An import under way: the local ids it makes, Transcribe or Audio only, and what to do after a share. */
    internal class Import(val ids: Deferred<List<String>>, val transcribe: Boolean, val afterShare: String)

    override fun dispatchTouchEvent(ev: MotionEvent): Boolean {
        DroppedTapNotice.onTouch(this, ev)
        return super.dispatchTouchEvent(ev)
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        window.refuseObscuredTouches()
        lifecycleScope.launch {
            (application as EchoLedgerApp).graph.settings.settings.collect { settings ->
                window.applySecureScreen(settings.blockScreens)
            }
        }
        // The phone turned after the person chose: the import goes on; this screen only waits for it.
        val running = importing
        if (savedInstanceState?.getBoolean(KEY_CHOSE) == true && running != null) {
            followUp(running)
            return
        }
        val words = AppWords.resources(this)
        val shared = ShareIntentParser.parse(intent)
        if (shared.isEmpty()) {
            Toast.makeText(this, words.getString(R.string.v2_share_in_none), Toast.LENGTH_SHORT).show()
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
                Toast.makeText(this@ShareImportActivity, words.getString(R.string.v2_share_in_sign_in), Toast.LENGTH_LONG).show()
                finish()
                return@launch
            }
            // Only what can be read is asked about; nothing readable says so at once.
            val readable = withContext(Dispatchers.IO) { shared.filter { readable(it.uri) } }
            if (readable.isEmpty()) {
                Toast.makeText(this@ShareImportActivity, words.getString(R.string.v2_share_in_unreadable), Toast.LENGTH_SHORT).show()
                finish()
                return@launch
            }
            this@ShareImportActivity.settings = settings
            asking = readable
        }
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        if (started != null) outState.putBoolean(KEY_CHOSE, true)
    }

    /** Transcribe ([transcribe] true) or Audio only: imports what was shared, then goes on as the person chose after a share. */
    internal fun choose(transcribe: Boolean) {
        val shared = asking ?: return
        val settings = settings ?: return
        asking = null
        val graph = (application as EchoLedgerApp).graph
        val app = applicationContext
        val import = Import(
            graph.scope.async(Dispatchers.IO) {
                val ids = shared.mapNotNull { audio -> importOne(app, audio, settings, transcribe) }
                // Staying in the app shared from: the quiet watch says when each transcript is ready, whatever this
                // screen does meanwhile.
                if (transcribe && settings.afterShare == SharedNotes.STAY && ids.isNotEmpty()) SharedNotesWorker.enqueue(app, ids)
                ids
            },
            transcribe,
            settings.afterShare
        )
        started = import
        importing = import
        followUp(import)
    }

    /** Once [import] is done: opens the app or says what happened, and closes. */
    private fun followUp(import: Import) {
        started = import
        lifecycleScope.launch {
            val ids = import.ids.await()
            if (importing === import) importing = null
            val words = AppWords.resources(this@ShareImportActivity)
            when {
                ids.isEmpty() -> Toast.makeText(
                    this@ShareImportActivity,
                    words.getString(R.string.v2_share_in_unreadable),
                    Toast.LENGTH_SHORT
                ).show()

                // Audio only: no transcript to follow; the Library shows it (as Audio only), or a word says it was saved.
                !import.transcribe -> {
                    Toast.makeText(
                        this@ShareImportActivity,
                        words.getQuantityString(R.plurals.v2_share_in_saved_audio, ids.size, ids.size),
                        Toast.LENGTH_SHORT
                    ).show()
                    if (import.afterShare != SharedNotes.STAY) {
                        startActivity(
                            Intent(
                                this@ShareImportActivity,
                                MainActivity::class.java
                            ).putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_LIBRARY)
                        )
                    }
                }

                import.afterShare == SharedNotes.STAY -> {
                    Toast.makeText(
                        this@ShareImportActivity,
                        words.getQuantityString(R.plurals.v2_share_in_sent, ids.size, ids.size),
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

    companion object {
        private const val KEY_CHOSE = "chose"

        /** The import under way, for the screen made again after a turn of the phone. */
        @Volatile internal var importing: Import? = null

        /** One shared file into the app's encrypted store, queued for upload; its local id, or null when it can't be read. */
        private fun importOne(app: Context, audio: ShareIntentParser.SharedAudio, settings: AppSettings, transcribe: Boolean): String? =
            runCatching {
                val graph = (app as EchoLedgerApp).graph
                val id = UUID.randomUUID().toString()
                val now = Instant.now().toString()
                val input = app.contentResolver.openInputStream(audio.uri) ?: return@runCatching null
                val stored = graph.recordings.importStream(
                    LocalRecording(
                        id = id,
                        sourceApp = SourceApp.VOICE_NOTE.wire,
                        clientId = settings.clientId,
                        startedAt = now,
                        endedAt = now,
                        durationMs = 0,
                        mime = normalizeMime(audio.mime, displayName(app, audio.uri)),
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
                // Whose it is: the account its project comes from. Someone else may have signed in since the sheet opened, and
                // that sign-in could not stamp it, so it is looked at again before anything is asked for it.
                val owner = RecordingOwner(settings, settings.clientId)
                runCatching { runBlocking { UnfinishedRecordings.lookAgain(graph, stored, owner::heldFor) } }
                // Remembered before the upload starts, so the upload can link it to its server recording (its transcript
                // is followed); Audio only has none to follow.
                if (transcribe) SharedNotes.remember(app, listOf(id))
                UploadWorker.enqueue(app, id)
                id
            }.getOrNull()

        private fun displayName(context: Context, uri: android.net.Uri): String? = runCatching {
            context.contentResolver.query(uri, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)?.use { c ->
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
}
