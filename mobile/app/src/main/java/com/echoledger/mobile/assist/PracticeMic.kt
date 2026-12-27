package com.echoledger.mobile.assist

import android.annotation.SuppressLint
import android.content.Context
import android.media.AudioFormat
import android.media.AudioRecord
import android.media.MediaRecorder
import com.echoledger.mobile.data.Grant
import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.data.UsageReport
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.LiveUsage
import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.net.SttEvent
import com.echoledger.mobile.net.SttStreamer
import com.echoledger.mobile.recording.Pcm
import java.time.Instant
import java.util.UUID
import java.util.concurrent.atomic.AtomicInteger
import java.util.concurrent.atomic.AtomicReference
import kotlin.concurrent.thread
import kotlin.random.Random
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.delay
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withTimeoutOrNull

/**
 * A practice's microphone (V23-24, as the desktop's V23-08): dictation's token (the microphone alone, no recording, no
 * file) and one speech stream. Its words go to the practice's session as the person's turns. While the phone reads a
 * question aloud the microphone is held ([hold]): silence goes in its place, so the phone's own voice is never
 * transcribed and the stream stays open for the answer. "Say it in Urdu first" listens in Urdu ([listenIn]): the stream
 * opens again in that language, nothing is sent while it does, and when it can't (within 10 s) the microphone stops.
 * Each stream's time is reported as `practice` with the session.
 *
 * A busy provider is never a trouble (CA-A9): the server's queue is waited out, and a stream refused as busy opens again
 * on a new token after the plan's wait, the audio it held going first; after a refusal and its two retries the token
 * asks for Soniox.
 *
 * [stop] may come at any moment, also while [start] or [listenIn] is still opening: whatever opened after it is closed
 * at once, so nothing keeps streaming.
 */
class PracticeMic(
    private val sessionId: String,
    private val onWords: (Words) -> Unit,
    private val onTrouble: (Trouble) -> Unit,
    private val onLevel: (Float) -> Unit = {},
    private val parts: Parts
) {
    constructor(
        context: Context,
        api: ApiClient,
        sessionId: String,
        onWords: (Words) -> Unit,
        onTrouble: (Trouble) -> Unit,
        onLevel: (Float) -> Unit = {}
    ) : this(sessionId, onWords, onTrouble, onLevel, AndroidParts(context.applicationContext, api, sessionId))

    /** What the speech engine heard: a partial or a final, timed from the stream's start. */
    sealed interface Words {
        data class Partial(val text: String) : Words {
            override fun toString(): String = "Partial(<${text.length} chars>)"
        }

        data class Final(val text: String, val startMs: Long?, val endMs: Long?) : Words {
            override fun toString(): String = "Final(<${text.length} chars>)"
        }
    }

    /**
     * Why practice can't hear the person (said in words that never mention a call or a recording): [PracticeBudget] the
     * month's Practice time is used; [Ended] the practice's session ended (said by nothing: the practice ends).
     */
    enum class Trouble { Budget, PracticeBudget, NotSetUp, Unavailable, NoMicrophone, Ended }

    /** A speech stream (the provider's socket). */
    interface Stream {
        fun start()
        fun send(pcm: ByteArray)
        fun stop()
        fun opened(): Boolean
        fun streamedMs(): Long

        /** Ended busy (CA-A9): the audio it holds, for the next stream; it takes no more. */
        fun handOver(): ByteArray = ByteArray(0)

        /** The audio an earlier stream held, sent before this one's own. */
        fun carry(audio: ByteArray) = Unit
    }

    /** The microphone itself: 16 kHz mono 16-bit. */
    interface Microphone {
        fun start()

        /** Samples read into [into]; below 0 the microphone failed. */
        fun read(into: ShortArray): Int
        fun stop()
        fun release()
    }

    /** What a practice's microphone is made of (the phone's own, or a test's). */
    interface Parts {
        /** A speech token for the microphone alone, in [language] (null: the person's own); [fallback] asks for Soniox (CA-A9). */
        suspend fun token(language: String?, fallback: Boolean): SttTokenResponse

        /** The same; [refusedBy]: the engine that refused the last stream as full. */
        suspend fun token(language: String?, fallback: Boolean, refusedBy: String?): SttTokenResponse = token(language, fallback)

        /** A stream of [grant]: its events, and how it ended when it wasn't stopped ([onEnd]). */
        fun stream(grant: Grant, onEvent: (SttEvent) -> Unit, onEnd: (SttCapacity.End) -> Unit): Stream

        /** The microphone opened, or null when it can't be. */
        fun microphone(): Microphone?

        /**
         * Where its usage goes (API 2.0.0-bx): each stream's report is checkpointed while it runs and queued at its end
         * ([LiveUsage.start]); a token no stream opened is reported at 0 ms ([LiveUsage.report]).
         */
        val usage: LiveUsage

        /** Runs [work] away from the caller's thread (stopping waits for the reader). */
        fun background(work: () -> Unit) {
            thread(name = "el-practice-mic-stop") { work() }
        }

        /** The busy refusals' plan (CA-A9). */
        fun plan(): SttCapacity.Plan = SttCapacity.Plan()

        /** Runs [work] [ms] from now, away from the caller (a busy stream's new start). */
        fun later(ms: Long, work: () -> Unit) {
            thread(name = "el-practice-mic-busy") {
                Thread.sleep(ms)
                work()
            }
        }
    }

    @Volatile private var held = false

    @Volatile private var reading = false

    @Volatile private var stopped = false

    /** The stream's generation: a stream closed for a new one (or at the end) is no longer heard. */
    private val generation = AtomicInteger(0)

    @Volatile private var reader: Thread? = null

    /** This microphone's busy refusals (CA-A9). */
    private val capacity = parts.plan()

    /** The language listened in now (null: the person's own). */
    @Volatile var language: String? = null
        private set

    /** A stream in use, its engine (its time is reported as that engine's) and its usage under its token's grant. */
    private class Open(val stream: Stream, val provider: String?, val usage: LiveUsage.Run)

    private val streamer = AtomicReference<Open?>(null)
    private val order = Mutex()

    /** How many troubles were said (a failed switch says one only when nothing else did). */
    private val troubles = AtomicInteger(0)

    private fun trouble(t: Trouble) {
        troubles.incrementAndGet()
        onTrouble(t)
    }

    /** Opens the stream and the microphone; a refusal comes back through [onTrouble]. False when it didn't open. */
    suspend fun start(): Boolean = order.withLock {
        if (stopped) return false
        open(language) ?: return false
        if (!openMic()) {
            closeCurrent()
            if (!stopped) trouble(Trouble.NoMicrophone)
            return false
        }
        // Stopped while the microphone opened: its reader ends by itself; the stream closes here.
        if (stopped) {
            closeCurrent()
            return false
        }
        true
    }

    /**
     * Listens in [language] (null: the person's own) from now: the stream closes (its time reported) and opens again in
     * that language. Nothing is sent meanwhile; one that can't open within [SWITCH_MS] stops the microphone (fails
     * closed), with its trouble said. False then.
     */
    suspend fun listenIn(language: String?): Boolean = order.withLock {
        if (stopped || !reading) return false
        if (language == this.language) return true
        this.language = language
        closeCurrent()
        val said = troubles.get()
        val opened = withTimeoutOrNull(SWITCH_MS) { open(language) }
        if (opened == null) {
            if (!stopped) {
                // Out of time: said as unavailable (a refusal said its own).
                if (troubles.get() == said) trouble(Trouble.Unavailable)
                stop()
            }
            return false
        }
        true
    }

    /** While the phone speaks, the microphone sends silence in its place (never the phone's own voice). */
    fun hold(on: Boolean) {
        held = on
    }

    /**
     * A token, then the stream in [language] in place of the one in use (a busy one: the audio it held goes first); null
     * (with its trouble said, unless stopped) when it can't open.
     */
    private suspend fun open(language: String?): Stream? {
        val token = token(language) ?: return null
        if (stopped) {
            // Stopped while the token came: no stream is made for it, and its grant closes at nothing.
            reportUnopened(token)
            return null
        }
        val grant = token.grants.firstOrNull { it.protocol in SttCapacity.STREAMS }
        if (token.mode != "cloud" || grant == null) {
            // None of its streams can be used here: one that names a grant is settled at 0 ms (API 2.0.0-bx).
            if (token.grantId != null) reportUnopened(token)
            trouble(Trouble.NotSetUp)
            return null
        }
        capacity.granted(token.provider, token.otherEngine)
        val mine = generation.incrementAndGet()
        capacity.opened(mine, 1)
        val stream = parts.stream(grant, { event -> if (generation.get() == mine) heard(event, mine) }, { end -> ended(end, mine) })
        // Its report, under its token's grant, is checkpointed from before its socket opens (API 2.0.0-bx).
        val usage = parts.usage.start { id ->
            usage(id, token.provider, sessionId, stream.streamedMs(), Instant.now().toString(), token.grantId, token.account)
        }
        streamer.getAndSet(Open(stream, token.provider, usage))?.let { earlier ->
            stream.carry(earlier.stream.handOver())
            close(earlier)
        }
        stream.start()
        // Stopped while it opened: it closes at once.
        if (stopped) {
            closeCurrent()
            return null
        }
        return stream
    }

    /** A token in [language]; the server's queue is waited out as it says while not stopped. Null when refused. */
    private suspend fun token(language: String?): SttTokenResponse? {
        // Named once: the server that queues the start has heard it.
        var full = capacity.refused()
        while (true) {
            try {
                val secondEngine = capacity.fallback()
                return parts.token(language, secondEngine, full)
            } catch (e: CancellationException) {
                throw e
            } catch (e: ApiException) {
                if ((e.code == "streaming_busy" || e.code == SttCapacity.ENGINES_FULL) && !stopped) {
                    full = null
                    delay(SttCapacity.queueWaitMs(e) + Random.nextLong(0, SttCapacity.QUEUE_SPREAD_MS + 1))
                    if (stopped) return null
                    continue
                }
                if (!stopped) trouble(troubleOf(e.code))
                return null
            } catch (e: Exception) {
                if (!stopped) trouble(Trouble.Unavailable)
                return null
            }
        }
    }

    /**
     * Stream [mine] ended without being stopped: refused as busy, it opens again after the plan's wait while it is still
     * the one in use; one that can't stops the microphone (its trouble said). Anything else is said by its events.
     */
    private fun ended(end: SttCapacity.End, mine: Int) {
        if (end != SttCapacity.End.Busy || stopped || generation.get() != mine) return
        // Busy is always tried again: its wait is never null.
        parts.later(capacity.ended(end).waitMs ?: return) {
            runBlocking {
                order.withLock {
                    if (!stopped && generation.get() == mine && open(language) == null && !stopped) stop()
                }
            }
        }
    }

    private fun heard(event: SttEvent, mine: Int) {
        if (event == SttEvent.Started) capacity.started(mine, 0)
        when (event) {
            is SttEvent.Partial -> if (!held) onWords(Words.Partial(event.text))
            is SttEvent.Final -> if (event.text.isNotBlank()) onWords(Words.Final(event.text.trim(), event.startMs, event.endMs))
            is SttEvent.Error -> if (!stopped) trouble(Trouble.Unavailable)
            else -> Unit
        }
    }

    /** The microphone and its reader; false when it can't open. */
    private fun openMic(): Boolean {
        if (stopped) return false
        val mic = parts.microphone() ?: return false
        reading = true
        reader = thread(name = "el-practice-mic") {
            val shorts = ShortArray(Pcm.STT_RATE / 10)
            var lastLevel = 0L
            try {
                if (!stopped) mic.start()
                while (reading && !stopped) {
                    val n = mic.read(shorts)
                    if (n < 0) {
                        // The microphone failed (taken away, or its device gone): nothing more can be heard.
                        reading = false
                        if (!stopped) {
                            closeCurrent()
                            trouble(Trouble.NoMicrophone)
                        }
                        break
                    }
                    if (n == 0) continue
                    val chunk = if (held) ShortArray(n) else shorts.copyOf(n)
                    streamer.get()?.stream?.send(Pcm.toLittleEndianBytes(chunk))
                    val now = System.currentTimeMillis()
                    if (now - lastLevel >= LEVEL_MS) {
                        lastLevel = now
                        onLevel(if (held) 0f else Pcm.rms(chunk))
                    }
                }
            } finally {
                runCatching { mic.stop() }
                runCatching { mic.release() }
            }
        }
        return true
    }

    /** Closes the stream under way (its words no longer heard) and reports its time. */
    private fun closeCurrent() {
        generation.incrementAndGet()
        streamer.getAndSet(null)?.let(::close)
    }

    private fun close(open: Open) {
        open.stream.stop()
        // One whose socket never opened reports 0 ms, so the server closes its token's grant at nothing (API 2.0.0-bf). A
        // server without practice usage yet answers 422: the report is dropped then, never retried in a loop.
        open.usage.end()
    }

    /** A token no stream was made for: 0 ms under its grant. */
    private fun reportUnopened(token: SttTokenResponse) = parts.usage.report(
        usage(UUID.randomUUID().toString(), token.provider, sessionId, 0L, Instant.now().toString(), token.grantId, token.account)
    )

    /** Closes the microphone and the stream (waiting for the reader away from the caller), and reports its time. */
    fun stop() {
        if (stopped) return
        stopped = true
        reading = false
        generation.incrementAndGet()
        val stream = streamer.getAndSet(null)
        val running = reader
        reader = null
        parts.background {
            running?.join(STOP_WAIT_MS)
            stream?.let(::close)
        }
    }

    /**
     * The phone's own parts: its speech token (`practice` with the session since API 2.0.0-ax: the Practice budget's,
     * never the transcription minutes), [SttStreamer], [AudioRecord] and the app's live usage (its usage worker).
     */
    private class AndroidParts(private val context: Context, private val api: ApiClient, private val sessionId: String) : Parts {
        override suspend fun token(language: String?, fallback: Boolean): SttTokenResponse = token(language, fallback, null)

        override suspend fun token(language: String?, fallback: Boolean, refusedBy: String?): SttTokenResponse =
            api.sttToken(USE_CASE, listOf("me"), null, sessionId = sessionId, language = language, fallback = fallback, refused = refusedBy)

        override fun stream(grant: Grant, onEvent: (SttEvent) -> Unit, onEnd: (SttCapacity.End) -> Unit): Stream {
            val stream = SttStreamer(grant, onEvent, onEnd = onEnd)
            return object : Stream {
                override fun start() = stream.start()
                override fun send(pcm: ByteArray) {
                    stream.sendPcm(pcm)
                }

                override fun stop() = stream.stop()
                override fun opened(): Boolean = stream.opened()
                override fun streamedMs(): Long = stream.streamedMs()
                override fun handOver(): ByteArray = stream.handOver()
                override fun carry(audio: ByteArray) = stream.carry(audio)
            }
        }

        @SuppressLint("MissingPermission") // asked before practice starts
        override fun microphone(): Microphone? {
            val rate = Pcm.STT_RATE
            val record = runCatching {
                AudioRecord.Builder()
                    .setAudioSource(MediaRecorder.AudioSource.VOICE_RECOGNITION)
                    .setAudioFormat(
                        AudioFormat.Builder().setSampleRate(rate).setChannelMask(AudioFormat.CHANNEL_IN_MONO)
                            .setEncoding(AudioFormat.ENCODING_PCM_16BIT).build()
                    )
                    .setBufferSizeInBytes(
                        AudioRecord.getMinBufferSize(rate, AudioFormat.CHANNEL_IN_MONO, AudioFormat.ENCODING_PCM_16BIT) * 4
                    )
                    .build()
            }.getOrNull() ?: return null
            if (record.state != AudioRecord.STATE_INITIALIZED) {
                record.release()
                return null
            }
            return object : Microphone {
                override fun start() = record.startRecording()
                override fun read(into: ShortArray): Int = record.read(into, 0, into.size)
                override fun stop() = record.stop()
                override fun release() = record.release()
            }
        }

        override val usage: LiveUsage = LiveUsage.of(context)
    }

    companion object {
        const val LEVEL_MS = 100L

        /** "Say it in Urdu first" listens in this language (Urdu, with English words in it). */
        const val URDU = "ur"

        /** A stream opening again in another language gets this long; the microphone stops after it. */
        const val SWITCH_MS = 10_000L

        /** Stopping waits this long for the reader to end. */
        const val STOP_WAIT_MS = 1_000L

        /** A practice's speech token: the Practice budget's (API 2.0.0-ax). */
        const val USE_CASE = "practice"

        /** A token refusal's code as what practice says. */
        fun troubleOf(code: String?): Trouble = when (code) {
            "budget_exhausted" -> Trouble.PracticeBudget
            "session_ended" -> Trouble.Ended
            "budget_exceeded" -> Trouble.Budget
            "provider_not_configured", "stt_not_configured" -> Trouble.NotSetUp
            else -> Trouble.Unavailable
        }

        /**
         * The usage of a practice's speech: `practice`, with its session, never dictation's; under [grantId] (API 2.0.0-bx),
         * kept for the pairing [account] that got its token.
         */
        fun usage(
            reportId: String,
            provider: String?,
            sessionId: String,
            streamedMs: Long,
            endedAt: String,
            grantId: String? = null,
            account: com.echoledger.mobile.data.UsageAccount? = null
        ) = UsageReport(
            reportId = reportId,
            useCase = "practice",
            provider = provider ?: "assemblyai",
            sessionId = sessionId,
            streamedMs = streamedMs.coerceIn(0, 86_400_000),
            channels = 1,
            endedAt = endedAt,
            grantId = grantId,
            account = account
        )
    }
}
