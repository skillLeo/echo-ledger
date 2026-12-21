package com.echoledger.mobile.ui.v2.assistant

import android.content.Context
import android.media.MediaRecorder
import android.os.Build
import java.io.File
import java.util.UUID

/**
 * A voice note for a Get ready box (V23-24): recorded to a temporary file in the app's cache, never kept. The file is
 * deleted after it is sent, when sending fails and on cancel ([send], [cancel]); one left by a crash goes the next time
 * ([sweep]). At the plan's longest (`voice_seconds`) it stops by itself and [start]'s `onFull` sends it.
 */
class VoiceNote(private val dir: File, private val recorder: Recorder) {
    /** The microphone's recorder (MediaRecorder on the phone; tests give their own). */
    interface Recorder {
        fun start(file: File, maxMs: Int?, onFull: () -> Unit)

        /** Stops; false when nothing usable was recorded. */
        fun stop(): Boolean

        fun release()

        /** The loudest level since the last call (0..32767). */
        fun amplitude(): Int
    }

    /** The note being recorded, until it is finished or cancelled. */
    var file: File? = null
        private set

    /** It reached the plan's longest: the recorder stopped by itself (its file is whole). */
    @Volatile private var full = false

    /** Starts recording; false when the microphone can't be opened (nothing is left behind). */
    fun start(maxSeconds: Long?, onFull: () -> Unit): Boolean {
        cancel()
        dir.mkdirs()
        val note = File(dir, "voice-note-${UUID.randomUUID()}.$EXTENSION")
        file = note
        full = false
        val longest = maxSeconds?.takeIf { it > 0 }?.let { (it * 1000).coerceAtMost(Int.MAX_VALUE.toLong()).toInt() }
        return runCatching {
            recorder.start(note, longest) {
                full = true
                onFull()
            }
        }.isSuccess.also { started ->
            if (!started) {
                recorder.release()
                note.delete()
                file = null
            }
        }
    }

    /** The level for the recording bar (0..1). */
    fun level(): Float = (recorder.amplitude().coerceIn(0, 32_767) / 32_767f)

    /** Stops and hands the file over for [send]; null (and deleted) when nothing was recorded. */
    fun finish(): File? {
        val note = file ?: return null
        file = null
        val ok = runCatching { recorder.stop() }.getOrDefault(false)
        recorder.release()
        if ((!ok && !full) || !note.exists() || note.length() == 0L) {
            note.delete()
            return null
        }
        return note
    }

    /** Stops and deletes the note being recorded. */
    fun cancel() {
        val note = file ?: return
        file = null
        runCatching { recorder.stop() }
        recorder.release()
        note.delete()
    }

    companion object {
        const val EXTENSION = "m4a"
        const val MIME = "audio/mp4"

        /** The voice notes' folder in the app's cache. */
        fun dir(context: Context) = File(context.cacheDir, "voice-notes")

        /** Sends [note] with [upload] and deletes it, whether it was sent or not. */
        suspend fun <T> send(note: File, upload: suspend (File) -> T): T = try {
            upload(note)
        } finally {
            note.delete()
        }

        /** Deletes notes a crash left behind. */
        fun sweep(dir: File) {
            dir.listFiles()?.forEach { it.delete() }
        }
    }
}

/** The phone's recorder: AAC in an MPEG-4 file (`.m4a`), mono, the microphone as the person speaks into it. */
class MediaRecorderRecorder(private val context: Context) : VoiceNote.Recorder {
    private var recorder: MediaRecorder? = null

    override fun start(file: File, maxMs: Int?, onFull: () -> Unit) {
        @Suppress("DEPRECATION")
        val r = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) MediaRecorder(context) else MediaRecorder()
        recorder = r
        r.setAudioSource(MediaRecorder.AudioSource.MIC)
        r.setOutputFormat(MediaRecorder.OutputFormat.MPEG_4)
        r.setAudioEncoder(MediaRecorder.AudioEncoder.AAC)
        r.setAudioChannels(1)
        r.setAudioSamplingRate(44_100)
        r.setAudioEncodingBitRate(64_000)
        r.setOutputFile(file.absolutePath)
        maxMs?.let(r::setMaxDuration)
        r.setOnInfoListener { _, what, _ -> if (what == MediaRecorder.MEDIA_RECORDER_INFO_MAX_DURATION_REACHED) onFull() }
        r.prepare()
        r.start()
    }

    override fun stop(): Boolean = recorder?.let { runCatching { it.stop() }.isSuccess } ?: false

    override fun release() {
        recorder?.let { runCatching { it.release() } }
        recorder = null
    }

    override fun amplitude(): Int = recorder?.let { runCatching { it.maxAmplitude }.getOrDefault(0) } ?: 0
}
