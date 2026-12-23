package com.echoledger.mobile.dictation

import android.Manifest
import android.annotation.SuppressLint
import android.content.Context
import android.content.pm.PackageManager
import android.media.AudioFormat
import android.media.AudioManager
import android.media.AudioRecord
import android.media.MediaRecorder
import android.media.ToneGenerator
import androidx.core.content.ContextCompat
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.data.UsageReport
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.LiveUsage
import com.echoledger.mobile.net.NotPairedException
import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.net.SttEvent
import com.echoledger.mobile.net.SttHandOver
import com.echoledger.mobile.net.SttStreamer
import com.echoledger.mobile.net.UsageWorker
import com.echoledger.mobile.recording.Pcm
import java.io.IOException
import java.time.Instant
import java.util.UUID
import kotlin.concurrent.thread
import kotlin.random.Random
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/**
 * A dictation token (B14): `use_case: dictation`, the microphone only and never a session, so dictating never makes a
 * recording or asks to keep one. Every refusal comes back as a short message for the keyboard.
 */
class DictationTokens(
    private val api: ApiClient,
    private val wait: suspend (Long) -> Unit = { delay(it) },
    private val spread: () -> Long = { Random.nextLong(0, SttCapacity.QUEUE_SPREAD_MS + 1) }
) {
    sealed interface Outcome {
        data class Token(val token: SttTokenResponse) : Outcome

        /**
         * [unused]: a token that came but no stream of the phone can use, which names a grant: reported at 0 ms, so the
         * server settles it (API 2.0.0-bx).
         */
        data class Refused(val message: String, val unused: SttTokenResponse? = null) : Outcome

        /** Let go while the server's queue was waited out: nothing to say. */
        object Abandoned : Outcome
    }

    suspend fun fetch(
        clientId: String?,
        fallback: Boolean = false,
        stillWanted: () -> Boolean = { true },
        onClientGone: suspend () -> Unit
    ): Outcome {
        var client = clientId
        while (true) {
            try {
                val token = api.sttToken("dictation", listOf("me"), client, fallback = fallback)
                return if (token.mode == "cloud" &&
                    token.grants.any { it.protocol in PROTOCOLS }
                ) {
                    Outcome.Token(token)
                } else {
                    Outcome.Refused(UNAVAILABLE, unused = token.takeIf { it.grantId != null })
                }
            } catch (e: ApiException) {
                when {
                    e.code == "budget_exceeded" -> return Outcome.Refused(BUDGET)

                    // The console's Turn off now (2.0.0-bv): off for a while, not broken.
                    e.code == "turned_off" -> return Outcome.Refused(TURNED_OFF)

                    // The server's queue (CA-A9): waited out as it says while the dictation is wanted, never refused.
                    e.code == "streaming_busy" -> {
                        if (!stillWanted()) return Outcome.Abandoned
                        wait(SttCapacity.queueWaitMs(e) + spread())
                        if (!stillWanted()) return Outcome.Abandoned
                    }

                    e.code == "client_not_found" && client != null -> {
                        onClientGone()
                        client = null
                    }

                    else -> return Outcome.Refused(UNAVAILABLE)
                }
            } catch (e: NotPairedException) {
                return Outcome.Refused(NOT_PAIRED)
            } catch (e: IOException) {
                return Outcome.Refused(OFFLINE)
            }
        }
    }

    companion object {
        val PROTOCOLS = SttCapacity.STREAMS
        const val BUDGET = "Monthly limit reached — raise it in Settings"
        const val UNAVAILABLE = "Dictation is unavailable right now"
        const val TURNED_OFF = "Dictation is turned off for now. Try again later."
        const val OFFLINE = "No connection. Try again when you are online."
        const val NOT_PAIRED = "Sign in to EchoLedger first"
    }
}

/** What the keyboard shows while dictating: the phrase so far (finished turns plus the one in progress). */
class DictationTurns {
    private val finals = mutableListOf<String>()
    private var partial = ""

    @Synchronized
    fun on(event: SttEvent) {
        when (event) {
            is SttEvent.Partial -> partial = event.text.trim()

            is SttEvent.Final -> {
                if (event.text.isNotBlank()) finals += event.text.trim()
                partial = ""
            }

            else -> Unit
        }
    }

    @Synchronized
    fun finished(): List<String> = finals.toList()

    @Synchronized
    fun preview(): String = (finals + partial).filter { it.isNotEmpty() }.joinToString(" ")
}

enum class DictationPhase { Idle, Connecting, Listening, Finishing }

data class DictationUi(
    val phase: DictationPhase = DictationPhase.Idle,
    val preview: String = "",
    val level: Float = 0f,
    val message: String? = null
) {
    val active: Boolean get() = phase != DictationPhase.Idle
}

/**
 * One dictation from the voice keyboard: microphone → provider stream → text. [finish] hands the composed text to
 * [onText] (the keyboard types it into the focused field), saves it in the history and reports the streamed time.
 * Nothing is recorded or uploaded, and no Keep / Discard prompt ever appears.
 *
 * A busy provider is never "unavailable" (CA-A9): the server's queue is waited out, and a stream refused as busy opens
 * again on a new token after [plan]'s wait, the words said meanwhile going first; after a refusal and its two retries
 * the token asks for Soniox.
 *
 * A long dictation moves to its next token before its grant ends (API 2.0.0-by, [SttHandOver]) without losing a word or
 * saying anything; a token that ran out before its stream opened is renewed at once, once.
 */
class DictationSession(
    private val context: Context,
    private val scope: CoroutineScope,
    private val onText: (String) -> Unit,
    private val plan: () -> SttCapacity.Plan = { SttCapacity.Plan() }
) {
    private val graph get() = (context.applicationContext as EchoLedgerApp).graph
    private val _ui = MutableStateFlow(DictationUi())
    val ui: StateFlow<DictationUi> = _ui.asStateFlow()

    @Volatile private var stopRequested = false

    @Volatile private var reading = false
    private var reader: Thread? = null

    @Volatile private var streamer: SttStreamer? = null

    /** The usage of the stream in use, checkpointed while it runs (API 2.0.0-bx); null on a v1 server. */
    @Volatile private var usage: LiveUsage.Run? = null
    private var turns = DictationTurns()

    /** This dictation's busy refusals (CA-A9). */
    @Volatile private var capacity = SttCapacity.Plan()

    /**
     * The number of the stream in use, under [streams]: a stream that ended busy opens again only while it is the one in
     * use, and a new dictation or its end makes every earlier one's new start void. [numbers] gives each stream its own.
     */
    private val streams = Any()
    private var streamSet = 0
    private var numbers = 0

    /** The audio goes to the stream under this lock, so a switch of streams falls between two chunks. */
    private val audio = Any()

    /** The hand-over under way (API 2.0.0-by), under [streams]; each stream's is tried once ([movesTried]). */
    private var move: Move? = null
    private var movesTried = -1

    /** The stream in use is Soniox's in a busy AssemblyAI's place (CA-A9): its hand-over asks for Soniox again. */
    @Volatile private var sonioxInUse = false

    /** A token that ran out before its stream opened was renewed; again only once a stream has started (API 2.0.0-by). */
    @Volatile private var renewed = false

    /** One hand-over from stream [from]: the next token's stream, its number, token and usage, while it opens. */
    private class Move(val from: Int) {
        val move = SttHandOver.Move<SttStreamer>()

        @Volatile var set = 0

        @Volatile var token: SttTokenResponse? = null

        @Volatile var usage: LiveUsage.Run? = null

        @Volatile var sonioxNext = false
    }
    private var tones: ToneGenerator? = null

    fun hasMicPermission(): Boolean =
        ContextCompat.checkSelfPermission(context, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED

    fun start() {
        if (_ui.value.active) return
        stopRequested = false
        turns = DictationTurns()
        capacity = plan()
        sonioxInUse = false
        renewed = false
        val set = synchronized(streams) {
            streamSet = ++numbers
            streamSet
        }
        _ui.value = DictationUi(DictationPhase.Connecting)
        scope.launch {
            val settings = graph.settings.current()
            val api = graph.api()
            val message = when {
                api == null -> DictationTokens.NOT_PAIRED
                !hasMicPermission() -> MIC_PERMISSION
                else -> null
            }
            if (message != null || api == null) return@launch fail(message ?: DictationTokens.NOT_PAIRED)
            val outcome = DictationTokens(api).fetch(settings.clientId, stillWanted = { !stopRequested }) { forgetClient() }
            val token = when (outcome) {
                is DictationTokens.Outcome.Refused -> {
                    outcome.unused?.let { reportUnopened(it, settings) }
                    return@launch fail(outcome.message)
                }

                DictationTokens.Outcome.Abandoned -> return@launch idle()

                is DictationTokens.Outcome.Token -> outcome.token
            }
            // Let go before the connection was ready: nothing to insert, and the token's grant closes at nothing.
            if (stopRequested || !open(token, set, settings)) {
                reportUnopened(token, settings)
                return@launch idle()
            }
            if (!openMic()) {
                val made = synchronized(streams) {
                    streamSet = ++numbers
                    move?.let { letGo(it) }
                    streamer?.stop()
                    streamer = null
                    usage.also { usage = null }
                }
                made?.end()
                return@launch fail(MIC_UNAVAILABLE)
            }
            beep(settings, start = true)
            _ui.update { it.copy(phase = DictationPhase.Listening) }
        }
    }

    private suspend fun forgetClient() {
        graph.settings.update { it.copy(clientId = null) }
    }

    /**
     * Opens [token]'s stream in place of stream [set] (the one in use), the audio that one had not sent going first, and
     * reports the replaced one's time as its own engine's, under its own token's grant (0 ms when its token [ranOut]
     * before it opened). [fallback]: the token asked for Soniox. False when [set] is no longer the one in use.
     */
    private fun open(
        token: SttTokenResponse,
        set: Int,
        settings: AppSettings,
        fallback: Boolean = false,
        ranOut: Boolean = false
    ): Boolean {
        val grant = token.grants.first { it.protocol in DictationTokens.PROTOCOLS }
        val earlier: SttStreamer?
        val earlierUsage: LiveUsage.Run?
        val moving: Move?
        synchronized(streams) {
            if (set != streamSet) return false
            capacity.granted(token.provider)
            val mine = ++numbers
            streamSet = mine
            capacity.opened(mine, 1)
            lateinit var next: SttStreamer
            next = SttStreamer(
                grant,
                { onEvent(it, mine, next, token) },
                onEnd = { ended(mine, it, next, token) },
                onNearEnd = { nearEnd(mine) }
            )
            // A new start takes the place of a hand-over still under way.
            moving = move
            move = null
            synchronized(audio) {
                earlier = streamer
                streamer = next
                earlier?.let { next.carry(it.handOver()) }
            }
            earlierUsage = usage
            usage = track(next, token, settings)
            sonioxInUse = fallback && grant.protocol == SttCapacity.SONIOX
            earlier?.stop()
            next.start()
        }
        moving?.let { letGo(it) }
        earlierUsage?.let { if (ranOut) it.end(it.now().copy(streamedMs = 0)) else it.end() }
        return true
    }

    /**
     * Stream [set]'s grant ends soon (API 2.0.0-by): its hand-over starts, once a stream and one at a time. Called on the
     * streams' timer thread: the work goes to the dictation's scope.
     */
    private fun nearEnd(set: Int) {
        val moving = synchronized(streams) {
            if (set != streamSet || move != null || movesTried == set) return
            movesTried = set
            Move(set).also { move = it }
        }
        scope.launch { handOver(moving) }
    }

    /**
     * Stream [Move.from]'s hand-over: the next token, asked for as a start asks for one (Soniox's only when the stream in
     * use is Soniox's in a busy AssemblyAI's place), and its stream opened while the audio still goes to the old one
     * ([switchTo] once it started). Nothing is said: a refused token or a stream that fails leaves the old stream's end
     * as it was.
     */
    private suspend fun handOver(moving: Move) {
        val from = moving.from
        val api = graph.api() ?: return letGo(moving, "not signed in")
        val settings = graph.settings.current()
        val fallback = sonioxInUse
        val outcome = DictationTokens(api).fetch(
            settings.clientId,
            fallback = fallback,
            stillWanted = { wanted(from) && moving.move.pending }
        ) { forgetClient() }
        val token = when (outcome) {
            is DictationTokens.Outcome.Token -> outcome.token

            is DictationTokens.Outcome.Refused -> {
                outcome.unused?.let { reportUnopened(it, settings) }
                return letGo(moving, "no next token")
            }

            DictationTokens.Outcome.Abandoned -> return letGo(moving, "let go while the token came")
        }
        val grant = token.grants.first { it.protocol in DictationTokens.PROTOCOLS }
        val set = synchronized(streams) { ++numbers }
        lateinit var next: SttStreamer
        next = SttStreamer(
            grant,
            { event -> moved(moving, next, event, set) },
            onEnd = { end -> if (moving.move.switched) ended(set, end) else letGo(moving, "the new stream ended before it started") },
            onNearEnd = { nearEnd(set) }
        )
        moving.set = set
        moving.token = token
        moving.sonioxNext = fallback && grant.protocol == SttCapacity.SONIOX
        moving.usage = track(next, token, settings)
        if (!moving.move.opening(listOf(next))) {
            // Let go while its token came: its stream never opens, and its grant closes at nothing.
            moving.usage?.end()
            return
        }
        if (!wanted(from)) return letGo(moving, "the dictation ended")
        next.start()
    }

    /** An event of a hand-over's new stream: its start makes the switch; its words wait for the old stream's last. */
    private fun moved(moving: Move, stream: SttStreamer, event: SttEvent, set: Int) {
        when {
            event == SttEvent.Started -> if (moving.move.started(stream)) switchTo(moving)

            // Nothing else comes before the switch (no audio went to it); a failure ends it.
            !moving.move.switched -> Unit

            else -> moving.move.words(stream) { onEvent(event, set) }
        }
    }

    /**
     * The new stream of [moving] started: between two chunks of audio it takes the microphone, the old stream's unsent
     * audio first. The old stream then finishes as a stop finishes it: its last words come (the new stream's wait for
     * them), and its report goes under its own token's grant once it closed.
     */
    private fun switchTo(moving: Move) {
        val next = moving.move.streams.singleOrNull() ?: return
        val token = moving.token ?: return
        var earlier: SttStreamer? = null
        var earlierUsage: LiveUsage.Run? = null
        var oldFrames = 0
        val switched = synchronized(streams) {
            if (move !== moving || streamSet != moving.from || !wanted(moving.from)) return@synchronized false
            synchronized(audio) {
                earlier = streamer
                oldFrames = earlier?.framesWithin(1_000) ?: 0
                earlier?.let { next.carry(it.handOver()) }
                streamer = next
            }
            earlierUsage = usage
            usage = moving.usage
            streamSet = moving.set
            move = null
            sonioxInUse = moving.sonioxNext
            renewed = false
            capacity.granted(token.provider)
            capacity.opened(moving.set, 1)
            capacity.started(moving.set, 0)
            true
        }
        if (!switched) {
            // The dictation ended or started again meanwhile: the new stream goes, under its own grant.
            next.stop()
            moving.usage?.end()
            return
        }
        val old = earlier ?: return moving.move.lastWords(next)
        old.stop {
            earlierUsage?.end()
            moving.move.lastWords(next)
            SttHandOver.log(
                SttHandOver.line(
                    moving.move.askToStartMs,
                    SttHandOver.overlapMs(listOf(old), listOf(next)),
                    oldFrames,
                    next.framesWithin(1_000)
                )
            )
        }
    }

    /** [moving] is let go before its switch ([why] for the debug log): its new stream closes, its report under its grant. */
    private fun letGo(moving: Move, why: String = "the dictation moved on") {
        SttHandOver.log("hand-over not made: $why")
        synchronized(streams) { if (move === moving) move = null }
        val made = moving.move.letGo()
        if (made.isEmpty()) return
        made.forEach { it.stop() }
        moving.usage?.end()
    }

    /** Stream [set] is still the one in use, and the dictation still wants it. */
    private fun wanted(set: Int): Boolean = synchronized(streams) { set == streamSet } && !stopRequested &&
        _ui.value.phase.let { it == DictationPhase.Connecting || it == DictationPhase.Listening }

    /**
     * Stream [set] ended without being stopped: refused as busy it opens again after the plan's wait, on a new token
     * (Soniox's once the plan says so), listening on meanwhile. One whose token ran out before it opened ([stream] of
     * [token], API 2.0.0-by) opens again at once on a new token, once until a stream starts. Anything else leaves it to
     * the person's finish.
     */
    private fun ended(set: Int, end: SttCapacity.End, stream: SttStreamer? = null, token: SttTokenResponse? = null) {
        // Its hand-over's new stream had not started: it goes, and this end is as before.
        synchronized(streams) { move?.takeIf { it.from == set } }?.let { letGo(it, "the old stream ended first") }
        if (end != SttCapacity.End.Busy) {
            if (stream != null && renewable(stream, token) && wanted(set)) {
                renewed = true
                again(set, waitMs = 0L, ranOut = true)
            }
            return
        }
        if (!wanted(set)) return
        // Busy is always tried again: its wait is never null.
        val wait = capacity.ended(end).waitMs ?: return
        again(set, wait)
    }

    /** A stream that failed before it started because its token ran out may open again at once (once until one starts). */
    private fun renewable(stream: SttStreamer, token: SttTokenResponse?): Boolean = !renewed && stream.ranOut(token?.expiresAt)

    /** Stream [set] opens again on a new token after [waitMs] (its replaced one's report 0 ms when its token [ranOut]). */
    private fun again(set: Int, waitMs: Long, ranOut: Boolean = false) {
        scope.launch {
            delay(waitMs)
            if (!wanted(set)) return@launch
            val api = graph.api() ?: return@launch
            val settings = graph.settings.current()
            val fallback = capacity.fallback()
            val outcome = DictationTokens(api).fetch(
                settings.clientId,
                fallback = fallback,
                stillWanted = { wanted(set) }
            ) { forgetClient() }
            when (outcome) {
                is DictationTokens.Outcome.Token -> if (!open(outcome.token, set, settings, fallback, ranOut)) {
                    reportUnopened(outcome.token, settings)
                }

                // Refused for good now: what was heard is typed, and the keyboard says why it stopped.
                is DictationTokens.Outcome.Refused -> {
                    outcome.unused?.let { reportUnopened(it, settings) }
                    if (wanted(set)) complete(insert = true, said = outcome.message)
                }

                DictationTokens.Outcome.Abandoned -> Unit
            }
        }
    }

    private fun onEvent(event: SttEvent, set: Int, stream: SttStreamer? = null, token: SttTokenResponse? = null) {
        if (event == SttEvent.Started && capacity.started(set, 0)) renewed = false
        // A stream whose token ran out before it opened says nothing: a new token comes at once ([ended]).
        if (event is SttEvent.Error && stream != null && renewable(stream, token)) return
        turns.on(event)
        if (event is SttEvent.Error &&
            _ui.value.phase == DictationPhase.Listening
        ) {
            _ui.update { it.copy(message = DictationTokens.UNAVAILABLE) }
        }
        _ui.update { it.copy(preview = turns.preview()) }
    }

    @SuppressLint("MissingPermission") // checked in start()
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
        reader = thread(name = "el-dictation-mic") {
            val shorts = ShortArray(rate / 10)
            var lastLevel = 0L
            try {
                record.startRecording()
                while (reading) {
                    val n = record.read(shorts, 0, shorts.size)
                    if (n <= 0) continue
                    val chunk = shorts.copyOf(n)
                    val bytes = Pcm.toLittleEndianBytes(chunk)
                    // Between two chunks only: a hand-over's switch never splits one.
                    synchronized(audio) { streamer?.sendPcm(bytes) }
                    val now = System.currentTimeMillis()
                    if (now - lastLevel >= LEVEL_MS) {
                        lastLevel = now
                        val level = Pcm.rms(chunk)
                        _ui.update { it.copy(level = level) }
                    }
                }
            } finally {
                runCatching { record.stop() }
                record.release()
            }
        }
        return true
    }

    /** Stops listening and inserts the text; called again while connecting, it cancels once the connection is ready. */
    fun finish() {
        when (_ui.value.phase) {
            DictationPhase.Connecting -> stopRequested = true
            DictationPhase.Listening -> scope.launch { complete(insert = true) }
            else -> Unit
        }
    }

    /** Stops without inserting anything (the keyboard was closed). */
    fun cancel() {
        stopRequested = true
        if (_ui.value.phase == DictationPhase.Listening) scope.launch { complete(insert = false) }
    }

    private suspend fun complete(insert: Boolean, said: String? = null) {
        // Once: a finish and a refused new start may both come.
        while (true) {
            val now = _ui.value
            if (now.phase != DictationPhase.Listening) return
            if (_ui.compareAndSet(now, now.copy(phase = DictationPhase.Finishing, level = 0f))) break
        }
        reading = false
        withContext(Dispatchers.IO) { reader?.join(2_000) }
        reader = null
        // A busy stream's new start, still waiting, is void now, and so is a hand-over under way.
        val (stream, streamUsage) = synchronized(streams) {
            streamSet = ++numbers
            streamer to usage
        }
        synchronized(streams) { move }?.let { letGo(it, "the dictation ended") }
        stream?.stop()
        delay(FLUSH_MS) // the provider sends the last turn
        synchronized(streams) {
            if (streamer === stream) {
                streamer = null
                usage = null
            }
        }
        val settings = graph.settings.current()
        beep(settings, start = false)
        streamUsage?.end()
        val text = DictationText.compose(
            turns.finished(),
            settings.dictationCleanup,
            settings.dictationReplacements,
            settings.dictationSnippets
        )
        if (insert && text.isNotBlank()) {
            DictationHistory.of(context).add(Instant.now().toString(), text)
            withContext(Dispatchers.Main) { onText(text) }
        }
        if (said != null) fail(said) else idle()
    }

    /**
     * [stream]'s usage, as [token]'s engine's and under its grant (API 2.0.0-bx): checkpointed while it runs, its time
     * reported at [LiveUsage.Run.end]. One whose socket never opened reports 0 ms, so the server closes its token's grant
     * at nothing (API 2.0.0-bf); a v1 server has no usage endpoint: null.
     */
    private fun track(stream: SttStreamer, token: SttTokenResponse, settings: AppSettings): LiveUsage.Run? {
        if (!settings.serverIsV1_1) return null
        return graph.liveUsage.start { id -> usage(id, token, stream.streamedMs()) }
    }

    /**
     * A token no stream was made for (the dictation was let go meanwhile, another start took its place, or none of its
     * streams can be used here): 0 ms under its grant.
     */
    private fun reportUnopened(token: SttTokenResponse, settings: AppSettings) {
        if (!settings.serverIsV1_1) return
        UsageWorker.report(context, usage(UUID.randomUUID().toString(), token, 0L))
    }

    /** [token]'s report: its engine, its grant, and the pairing that got it. */
    private fun usage(reportId: String, token: SttTokenResponse, streamedMs: Long) = UsageReport(
        reportId = reportId,
        useCase = "dictation",
        provider = token.provider ?: "assemblyai",
        streamedMs = streamedMs.coerceIn(0, 86_400_000),
        channels = 1,
        endedAt = Instant.now().toString(),
        grantId = token.grantId,
        account = token.account
    )

    private fun beep(settings: AppSettings, start: Boolean) {
        if (!settings.dictationSounds) return
        runCatching {
            val generator = tones ?: ToneGenerator(AudioManager.STREAM_NOTIFICATION, 60).also { tones = it }
            generator.startTone(if (start) ToneGenerator.TONE_PROP_BEEP else ToneGenerator.TONE_PROP_BEEP2, 120)
        }
    }

    private fun fail(message: String) {
        _ui.value = DictationUi(message = message)
    }

    private fun idle() {
        _ui.value = DictationUi()
    }

    fun release() {
        cancel()
        tones?.release()
        tones = null
    }

    companion object {
        const val LEVEL_MS = 100L
        const val FLUSH_MS = 900L
        const val MIC_PERMISSION = "Allow the microphone in EchoLedger to dictate"
        const val MIC_UNAVAILABLE = "The microphone is busy or unavailable"
    }
}
