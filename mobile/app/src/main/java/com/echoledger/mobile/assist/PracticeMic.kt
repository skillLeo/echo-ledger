package com.echoledger.mobile.assist

import android.annotation.SuppressLint
import android.content.Context
import android.media.AudioFormat
import android.media.AudioRecord
import android.media.MediaRecorder
import com.echoledger.mobile.data.UsageReport
import com.echoledger.mobile.dictation.DictationTokens
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.SttEvent
import com.echoledger.mobile.net.SttStreamer
import com.echoledger.mobile.net.UsageWorker
import com.echoledger.mobile.recording.Pcm
import java.time.Instant
import java.util.UUID
import kotlin.concurrent.thread

/**
 * A practice's microphone (V23-24, as the desktop's V23-08): dictation's token (the microphone alone, no recording, no
 * file) and one speech stream. Its words go to the practice's session as the person's turns. While the phone reads a
 * question aloud the microphone is held ([hold]): silence goes in its place, so the phone's own voice is never
 * transcribed and the stream stays open for the answer. Its streamed time is reported as `practice` with the session.
 */
class PracticeMic(
    private val context: Context,
    private val sessionId: String,
    private val onWords: (Words) -> Unit,
    private val onTrouble: (Trouble) -> Unit,
    private val onLevel: (Float) -> Unit = {}
) {
    /** What the speech engine heard: a partial or a final, timed from the stream's start. */
    sealed interface Words {
        data class Partial(val text: String) : Words {
            override fun toString(): String = "Partial(<${text.length} chars>)"
        }

        data class Final(val text: String, val startMs: Long?, val endMs: Long?) : Words {
            override fun toString(): String = "Final(<${text.length} chars>)"
        }
    }

    /** Why practice can't hear the person (said in words that never mention a call or a recording). */
    enum class Trouble { Budget, NotSetUp, Unavailable, NoMicrophone }

    @Volatile private var held = false

    @Volatile private var reading = false

    @Volatile private var stopped = false
    private var reader: Thread? = null
    private var streamer: SttStreamer? = null
    private var provider: String? = null

    /** Opens the stream and the microphone; a refusal comes back through [onTrouble]. */
    suspend fun start(api: ApiClient) {
        val token = try {
            api.sttToken("dictation", listOf("me"), clientId = null)
        } catch (e: ApiException) {
            onTrouble(troubleOf(e.code))
            return
        } catch (e: Exception) {
            onTrouble(Trouble.Unavailable)
            return
        }
        val grant = token.grants.firstOrNull { it.protocol in DictationTokens.PROTOCOLS }
        if (token.mode != "cloud" || grant == null) return onTrouble(Trouble.NotSetUp)
        if (stopped) return
        provider = token.provider
        val stream = SttStreamer(grant, ::heard)
        streamer = stream
        stream.start()
        if (!openMic()) {
            stream.stop()
            streamer = null
            onTrouble(Trouble.NoMicrophone)
        }
    }

    /** While the phone speaks, the microphone sends silence in its place (never the phone's own voice). */
    fun hold(on: Boolean) {
        held = on
    }

    private fun heard(event: SttEvent) {
        when (event) {
            is SttEvent.Partial -> if (!held) onWords(Words.Partial(event.text))
            is SttEvent.Final -> if (event.text.isNotBlank()) onWords(Words.Final(event.text.trim(), event.startMs, event.endMs))
            is SttEvent.Error -> if (!stopped) onTrouble(Trouble.Unavailable)
            else -> Unit
        }
    }

    @SuppressLint("MissingPermission") // asked before practice starts
    private fun openMic(): Boolean {
        val rate = Pcm.STT_RATE
        val record = runCatching {
            AudioRecord.Builder()
                .setAudioSource(MediaRecorder.AudioSource.VOICE_RECOGNITION)
                .setAudioFormat(
                    AudioFormat.Builder().setSampleRate(rate).setChannelMask(AudioFormat.CHANNEL_IN_MONO)
                        .setEncoding(AudioFormat.ENCODING_PCM_16BIT).build()
                )
                .setBufferSizeInBytes(AudioRecord.getMinBufferSize(rate, AudioFormat.CHANNEL_IN_MONO, AudioFormat.ENCODING_PCM_16BIT) * 4)
                .build()
        }.getOrNull() ?: return false
        if (record.state != AudioRecord.STATE_INITIALIZED) {
            record.release()
            return false
        }
        reading = true
        reader = thread(name = "el-practice-mic") {
            val shorts = ShortArray(rate / 10)
            var lastLevel = 0L
            try {
                record.startRecording()
                while (reading) {
                    val n = record.read(shorts, 0, shorts.size)
                    if (n <= 0) continue
                    val chunk = if (held) ShortArray(n) else shorts.copyOf(n)
                    streamer?.sendPcm(Pcm.toLittleEndianBytes(chunk))
                    val now = System.currentTimeMillis()
                    if (now - lastLevel >= LEVEL_MS) {
                        lastLevel = now
                        onLevel(if (held) 0f else Pcm.rms(chunk))
                    }
                }
            } finally {
                runCatching { record.stop() }
                record.release()
            }
        }
        return true
    }

    /** Closes the microphone and the stream, and reports the time it streamed as the practice's. */
    fun stop() {
        if (stopped) return
        stopped = true
        reading = false
        reader?.join(1_000)
        reader = null
        val stream = streamer ?: return
        streamer = null
        stream.stop()
        if (!stream.opened()) return
        // A server without practice usage yet answers 422: the report is dropped then, never retried in a loop.
        UsageWorker.report(context, usage(UUID.randomUUID().toString(), provider, sessionId, stream.streamedMs(), Instant.now().toString()))
    }

    companion object {
        const val LEVEL_MS = 100L

        /** A token refusal's code as what practice says. */
        fun troubleOf(code: String?): Trouble = when (code) {
            "budget_exceeded" -> Trouble.Budget
            "provider_not_configured", "stt_not_configured" -> Trouble.NotSetUp
            else -> Trouble.Unavailable
        }

        /** The usage of a practice's speech: `practice`, with its session, never dictation's. */
        fun usage(reportId: String, provider: String?, sessionId: String, streamedMs: Long, endedAt: String) = UsageReport(
            reportId = reportId,
            useCase = "practice",
            provider = provider ?: "assemblyai",
            sessionId = sessionId,
            streamedMs = streamedMs.coerceIn(0, 86_400_000),
            channels = 1,
            endedAt = endedAt
        )
    }
}
