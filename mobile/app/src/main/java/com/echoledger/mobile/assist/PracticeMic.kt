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
import com.echoledger.mobile.net.SttHandOver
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
 *
 * A long practice moves to its next token before its grant ends (API 2.0.0-by, [SttHandOver]) without losing a word or
 * saying anything; a token that ran out before its stream opened is renewed at once, once.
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

        /** Finishes as [stop] does; [then] once its socket closed (its last words came). */
        fun stop(then: () -> Unit) {
            stop()
            then()
        }

        /** It failed to open after its grant's time to open ran out (API 2.0.0-by): a new token may come at once. */
        fun ranOut(): Boolean = false

        /** What a hand-over's debug line reads of it; null for none. */
        fun measured(): SttHandOver.Measured? = null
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

        /**
         * A stream of [grant]: its events, how it ended when it wasn't stopped ([onEnd]), and when its grant ends soon
         * ([onNearEnd], API 2.0.0-by).
         */
        fun stream(grant: Grant, onEvent: (SttEvent) -> Unit, onEnd: (SttCapacity.End) -> Unit, onNearEnd: () -> Unit): Stream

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

    /** The stream's generation: a stream closed for a new one (or at the end) is no longer heard. [numbers] gives each its own. */
    private val generation = AtomicInteger(0)
    private val numbers = AtomicInteger(0)

    /** The stream that handed its audio to the next one (API 2.0.0-by): still heard until it said its last words. */
    @Volatile private var finishing = -1

    /** The audio goes to the stream under this lock, so a switch of streams falls between two chunks. */
    private val audio = Any()

    /** The hand-over under way, under [audio]; each stream's is tried once ([movesTried]). */
    private var move: Move? = null
    private var movesTried = -1

    /** The stream in use is Soniox's in a busy AssemblyAI's place (CA-A9): its hand-over asks for Soniox again. */
    @Volatile private var sonioxInUse = false

    /** The last token asked for Soniox. */
    @Volatile private var askedSoniox = false

    /** A token that ran out before its stream opened was renewed; again only once a stream has started (API 2.0.0-by). */
    @Volatile private var renewed = false

    @Volatile private var reader: Thread? = null

    /** This microphone's busy refusals (CA-A9). */
    private val capacity = parts.plan()

    /** The language listened in now (null: the person's own). */
    @Volatile var language: String? = null
        private set

    /** A stream in use, its engine (its time is reported as that engine's) and its usage under its token's grant. */
    private class Open(val stream: Stream, val provider: String?, val usage: LiveUsage.Run)

    /** One hand-over from stream [from]: the next token's stream and its number while it opens. */
    private class Move(val from: Int) {
        val move = SttHandOver.Move<Stream>()

        @Volatile var next: Open? = null

        @Volatile var set = 0

        @Volatile var sonioxNext = false
    }

    private val streamer = AtomicReference<Open?>(null)
    private val order = Mutex()

    /**
     * The turn a hand-over cut (API 2.0.0-by): heard as one turn with the new stream's next, or alone once the new stream
     * stays quiet, or at the stop. A joined turn's times give its length only (each stream's times start at 0).
     */
    private val cuts = SttHandOver.CutTurns(
        finished = { _, turn -> onWords(Words.Final(turn.text, turn.startMs, turn.endMs)) },
        join = { first, second ->
            SttHandOver.CutTurns.onOneTimeline(first, second).copy(startMs = 0, endMs = lengthOf(first) + lengthOf(second))
        }
    )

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
     * A token, then the stream in [language] in place of the one in use (a busy one: the audio it held goes first, its
     * report 0 ms when its token [ranOut] before it opened); null (with its trouble said, unless stopped) when it can't
     * open.
     */
    private suspend fun open(language: String?, ranOut: Boolean = false): Stream? {
        val token = token(language) ?: return null
        val fallback = askedSoniox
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
        capacity.granted(token.provider)
        val mine = numbers.incrementAndGet()
        generation.set(mine)
        capacity.opened(mine, 1)
        lateinit var stream: Stream
        stream = parts.stream(
            grant,
            { event -> if (generation.get() == mine || finishing == mine) heard(event, mine, stream) },
            { end -> ended(end, mine, stream) },
            { nearEnd(mine) }
        )
        // Its report, under its token's grant, is checkpointed from before its socket opens (API 2.0.0-bx).
        val usage = parts.usage.start { id ->
            usage(id, token.provider, sessionId, stream.streamedMs(), Instant.now().toString(), token.grantId, token.account)
        }
        sonioxInUse = fallback && grant.protocol == SttCapacity.SONIOX
        // Between two chunks of audio; a hand-over under way gives way to this stream.
        val (earlier, moving) = synchronized(audio) {
            val replaced = streamer.getAndSet(Open(stream, token.provider, usage))
            replaced?.let { stream.carry(it.stream.handOver()) }
            (replaced to move).also { move = null }
        }
        moving?.let { letGo(it, "a new stream") }
        earlier?.let { close(it, unused = ranOut) }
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
        while (true) {
            try {
                val fallback = capacity.fallback()
                askedSoniox = fallback
                return parts.token(language, fallback)
            } catch (e: CancellationException) {
                throw e
            } catch (e: ApiException) {
                if (e.code == "streaming_busy" && !stopped) {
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
     * the one in use; one that can't stops the microphone (its trouble said). One whose token ran out before it opened
     * ([stream], API 2.0.0-by) opens again at once on a new token, once until a stream starts. Anything else is said by
     * its events.
     */
    private fun ended(end: SttCapacity.End, mine: Int, stream: Stream? = null) {
        // Its hand-over's new stream had not started: it goes, and this end is as before.
        synchronized(audio) { move?.takeIf { it.from == mine } }?.let { letGo(it, "the old stream ended first") }
        if (end != SttCapacity.End.Busy && stream != null && !stopped && generation.get() == mine && renewable(stream)) {
            renewed = true
            parts.background {
                runBlocking {
                    order.withLock {
                        if (!stopped && generation.get() == mine && open(language, ranOut = true) == null && !stopped) stop()
                    }
                }
            }
            return
        }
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

    /** A stream that failed before it started because its token ran out may open again at once (once until one starts). */
    private fun renewable(stream: Stream): Boolean = !renewed && stream.ranOut()

    /**
     * Stream [mine]'s grant ends soon (API 2.0.0-by): its hand-over starts, once a stream and one at a time, away from the
     * streams' timer thread.
     */
    private fun nearEnd(mine: Int) {
        val moving = synchronized(audio) {
            if (stopped || generation.get() != mine || move != null || movesTried == mine) return
            movesTried = mine
            Move(mine).also { move = it }
        }
        parts.background { runBlocking { handOver(moving) } }
    }

    /**
     * Stream [Move.from]'s hand-over: the next token in the language listened in now (Soniox's only when the stream in use
     * is Soniox's in a busy AssemblyAI's place), its stream opened while the audio still goes to the old one ([switchTo]
     * once it started). Nothing is said: a refused token or a stream that fails leaves the old stream's end as it was.
     */
    private suspend fun handOver(moving: Move) {
        val fallback = sonioxInUse
        val token = quietToken(moving, fallback)
        if (token == null || stopped || !moving.move.pending) {
            token?.let(::reportUnopened)
            return letGo(moving, "no next token")
        }
        val grant = token.grants.firstOrNull { it.protocol in SttCapacity.STREAMS }
        if (token.mode != "cloud" || grant == null) {
            if (token.grantId != null) reportUnopened(token)
            return letGo(moving, "the next token opens nothing here")
        }
        val set = numbers.incrementAndGet()
        lateinit var stream: Stream
        stream = parts.stream(
            grant,
            { event -> moved(moving, stream, event, set) },
            { end -> if (moving.move.switched) ended(end, set) else letGo(moving, "the new stream ended before it started") },
            { nearEnd(set) }
        )
        val usage = parts.usage.start { id ->
            usage(id, token.provider, sessionId, stream.streamedMs(), Instant.now().toString(), token.grantId, token.account)
        }
        moving.next = Open(stream, token.provider, usage)
        moving.set = set
        moving.sonioxNext = fallback && grant.protocol == SttCapacity.SONIOX
        if (!moving.move.opening(listOf(stream))) {
            // Let go while its token came: its stream never opens, and its grant closes at nothing.
            usage.end()
            return
        }
        if (stopped || generation.get() != moving.from) return letGo(moving, "the stream in use changed")
        stream.start()
    }

    /** A token for a hand-over: the server's queue waited out while it is wanted; null when refused (nothing said). */
    private suspend fun quietToken(moving: Move, fallback: Boolean): SttTokenResponse? {
        while (true) {
            try {
                return parts.token(language, fallback)
            } catch (e: CancellationException) {
                throw e
            } catch (e: ApiException) {
                if (e.code != "streaming_busy" || stopped || !moving.move.pending) return null
                delay(SttCapacity.queueWaitMs(e) + Random.nextLong(0, SttCapacity.QUEUE_SPREAD_MS + 1))
            } catch (e: Exception) {
                return null
            }
        }
    }

    /** An event of a hand-over's new stream: its start makes the switch; its words wait for the old stream's last. */
    private fun moved(moving: Move, stream: Stream, event: SttEvent, set: Int) {
        when {
            event == SttEvent.Started -> if (moving.move.started(stream)) switchTo(moving)

            // Nothing else comes before the switch (no audio went to it); a failure ends it.
            !moving.move.switched -> Unit

            else -> moving.move.words(stream) { if (generation.get() == set || finishing == set) heard(event, set, stream) }
        }
    }

    /**
     * The new stream of [moving] started: between two chunks of audio it takes the microphone, the old stream's unsent
     * audio first. The old stream then finishes as a stop finishes it: its last words are still heard (the new stream's
     * wait for them), and its report goes under its own token's grant once it closed.
     */
    private fun switchTo(moving: Move) {
        val next = moving.next ?: return
        var oldFrames = 0
        val earlier: Open? = synchronized(audio) {
            if (stopped || move !== moving || generation.get() != moving.from) return@synchronized null
            val current = streamer.get() ?: return@synchronized null
            oldFrames = current.stream.measured()?.framesWithin(1_000) ?: 0
            next.stream.carry(current.stream.handOver())
            streamer.set(next)
            finishing = moving.from
            generation.set(moving.set)
            move = null
            current
        }
        if (earlier == null) {
            // Practice stopped or moved on meanwhile: the new stream goes, under its own grant.
            close(next)
            return
        }
        sonioxInUse = moving.sonioxNext
        renewed = false
        capacity.granted(next.provider)
        capacity.opened(moving.set, 1)
        capacity.started(moving.set, 0)
        earlier.stream.stop {
            earlier.usage.end()
            if (finishing == moving.from) finishing = -1
            moving.move.lastWords(next.stream)
            cuts.closed(0)
            val measured = listOfNotNull(earlier.stream.measured()) to listOfNotNull(next.stream.measured())
            SttHandOver.log(
                SttHandOver.line(
                    moving.move.askToStartMs,
                    SttHandOver.overlapMs(measured.first, measured.second),
                    oldFrames,
                    measured.second.sumOf { it.framesWithin(1_000) }
                )
            )
        }
    }

    /** [moving] is let go before its switch ([why] for the debug log): its new stream closes, its report under its grant. */
    private fun letGo(moving: Move, why: String) {
        SttHandOver.log("hand-over not made: $why")
        synchronized(audio) { if (move === moving) move = null }
        if (moving.move.letGo().isEmpty()) return
        moving.next?.let { close(it) }
    }

    private fun heard(event: SttEvent, mine: Int, stream: Stream? = null) {
        if (event == SttEvent.Started && capacity.started(mine, 0)) renewed = false
        // A stream whose token ran out before it opened says nothing: a new token comes at once ([ended]).
        if (event is SttEvent.Error && stream != null && renewable(stream)) return
        when (event) {
            // After a turn a hand-over cut, the new stream's words read on from it.
            is SttEvent.Partial -> if (!held) onWords(Words.Partial(cuts.partial(0, event.text)))

            is SttEvent.Final -> if (event.text.isNotBlank()) {
                val turn = SttHandOver.CutTurns.Turn(event.text.trim(), event.startMs, event.endMs)
                if (event.cut) {
                    cuts.cut(0, turn)
                } else {
                    cuts.final(0, turn).let { onWords(Words.Final(it.text, it.startMs, it.endMs)) }
                }
            }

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
                    val bytes = Pcm.toLittleEndianBytes(chunk)
                    // Between two chunks only: a hand-over's switch never splits one.
                    synchronized(audio) { streamer.get()?.stream?.send(bytes) }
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

    /** Closes the stream under way (its words no longer heard) and reports its time; a hand-over under way goes too. */
    private fun closeCurrent() {
        generation.set(numbers.incrementAndGet())
        finishing = -1
        val (current, moving) = synchronized(audio) { streamer.getAndSet(null) to move }
        moving?.let { letGo(it, "the stream closed") }
        current?.let { close(it) }
        cuts.flush() // nothing goes on from a turn a hand-over cut: it is heard as it is
    }

    /** [open] closes; its report goes (0 ms when its token ran out before it opened: [unused], API 2.0.0-by). */
    private fun close(open: Open, unused: Boolean = false) {
        open.stream.stop()
        // One whose socket never opened reports 0 ms, so the server closes its token's grant at nothing (API 2.0.0-bf). A
        // server without practice usage yet answers 422: the report is dropped then, never retried in a loop.
        if (unused) open.usage.end(open.usage.now().copy(streamedMs = 0)) else open.usage.end()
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
        generation.set(numbers.incrementAndGet())
        finishing = -1
        val (stream, moving) = synchronized(audio) { streamer.getAndSet(null) to move }
        val running = reader
        reader = null
        cuts.flush() // a turn a hand-over cut with nothing after it is heard as it is
        parts.background {
            moving?.let { letGo(it, "practice stopped") }
            running?.join(STOP_WAIT_MS)
            stream?.let { close(it) }
        }
    }

    /**
     * The phone's own parts: its speech token (`practice` with the session since API 2.0.0-ax: the Practice budget's,
     * never the transcription minutes), [SttStreamer], [AudioRecord] and the app's live usage (its usage worker).
     */
    private class AndroidParts(private val context: Context, private val api: ApiClient, private val sessionId: String) : Parts {
        override suspend fun token(language: String?, fallback: Boolean): SttTokenResponse =
            api.sttToken(USE_CASE, listOf("me"), clientId = null, sessionId = sessionId, language = language, fallback = fallback)

        override fun stream(grant: Grant, onEvent: (SttEvent) -> Unit, onEnd: (SttCapacity.End) -> Unit, onNearEnd: () -> Unit): Stream {
            val stream = SttStreamer(grant, onEvent, onEnd = onEnd, onNearEnd = onNearEnd)
            return object : Stream {
                override fun start() = stream.start()
                override fun send(pcm: ByteArray) = stream.sendPcm(pcm)
                override fun stop() = stream.stop()
                override fun stop(then: () -> Unit) = stream.stop(then)
                override fun opened(): Boolean = stream.opened()
                override fun streamedMs(): Long = stream.streamedMs()
                override fun handOver(): ByteArray = stream.handOver()
                override fun carry(audio: ByteArray) = stream.carry(audio)
                override fun ranOut(): Boolean = stream.ranOut()
                override fun measured(): SttHandOver.Measured = stream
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

        /** A turn's length from its times (0 without them). */
        private fun lengthOf(turn: SttHandOver.CutTurns.Turn): Long = ((turn.endMs ?: 0) - (turn.startMs ?: 0)).coerceAtLeast(0)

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
