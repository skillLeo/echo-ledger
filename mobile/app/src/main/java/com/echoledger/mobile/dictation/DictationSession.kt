package com.echoledger.mobile.dictation

import android.Manifest
import android.annotation.SuppressLint
import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.content.pm.PackageManager
import android.media.AudioFormat
import android.media.AudioManager
import android.media.AudioRecord
import android.media.MediaRecorder
import android.media.ToneGenerator
import android.os.PersistableBundle
import android.os.SystemClock
import androidx.core.content.ContextCompat
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.data.UsageReport
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.HeldSound
import com.echoledger.mobile.net.LiveUsage
import com.echoledger.mobile.net.NotPairedException
import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.net.SttEvent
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
        data class Refused(val message: String, val unused: SttTokenResponse? = null, val forPlan: ForPlan? = null) : Outcome

        /** Refused for the plan (API 2.0.0-ch): [lowestPlan] is the key of the plan that has dictation, when named. */
        data class ForPlan(val lowestPlan: String?)

        /** Let go while the server's queue was waited out: it was busy. */
        object Abandoned : Outcome
    }

    /**
     * [refusedBy]: the engine that refused this dictation's last stream as full, named until the server has heard it;
     * [onFull] runs each time no engine has room, before the server's wait. While [waitsForRoom], a lost connection or a
     * server in trouble ends nothing: the words are kept, so it is asked again for as long as they are.
     */
    suspend fun fetch(
        clientId: String?,
        fallback: Boolean = false,
        stillWanted: () -> Boolean = { true },
        refusedBy: String? = null,
        onFull: suspend () -> Unit = {},
        waitsForRoom: () -> Boolean = { false },
        onClientGone: suspend () -> Unit
    ): Outcome {
        var client = clientId
        var full = refusedBy

        // [why] may pass: null once it was waited out and the server is asked again.
        suspend fun unlessItPasses(why: String, waitMs: Long = AGAIN_MS): Outcome? {
            if (!waitsForRoom()) return Outcome.Refused(why)
            if (stillWanted()) wait(waitMs)
            return if (stillWanted()) null else Outcome.Refused(why)
        }

        while (true) {
            try {
                val token = api.sttToken("dictation", listOf("me"), client, fallback = fallback, refused = full)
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

                    // Not in the person's plan (API 2.0.0-ch): said with the plan that has it, which then opens.
                    e.code == "feature_not_in_plan" -> {
                        val plan = com.echoledger.mobile.net.CaptionTokens.lowestPlanOf(e)
                        return Outcome.Refused(notInPlan(plan), forPlan = Outcome.ForPlan(plan))
                    }

                    // The server's queue (CA-A9): waited out as it says while the dictation is wanted, never refused.
                    e.code == "streaming_busy" || e.code == SttCapacity.ENGINES_FULL -> {
                        full = null
                        if (!stillWanted()) return Outcome.Abandoned
                        if (e.code == SttCapacity.ENGINES_FULL) onFull()
                        wait(SttCapacity.queueWaitMs(e) + spread())
                        if (!stillWanted()) return Outcome.Abandoned
                    }

                    e.code == "client_not_found" && client != null -> {
                        onClientGone()
                        client = null
                    }

                    e.status in PASSING || e.status >= 500 ->
                        unlessItPasses(UNAVAILABLE, SttCapacity.queueWaitMs(e).coerceAtMost(LONGEST_AGAIN_MS))?.let { return it }

                    else -> return Outcome.Refused(UNAVAILABLE)
                }
            } catch (e: NotPairedException) {
                return Outcome.Refused(NOT_PAIRED)
            } catch (e: IOException) {
                unlessItPasses(OFFLINE)?.let { return it }
            }
        }
    }

    companion object {
        val PROTOCOLS = SttCapacity.STREAMS

        /** So long until the server is asked again that did not answer, and at most when it says how long. */
        const val AGAIN_MS = 2_000L
        const val LONGEST_AGAIN_MS = 10_000L

        /** Answers that say "not now": a request that took too long, or too many of them. */
        private val PASSING = setOf(408, 429)
        const val BUDGET = "Monthly limit reached — raise it in Settings"
        const val UNAVAILABLE = "Dictation is unavailable right now"

        /** The engine or the server's queue is full (the desktop's sentence). */
        const val BUSY = "Dictation is busy right now. Try again in a minute."

        /** The desktop's words: no engine has room and what happens meanwhile, and words that came late. */
        const val WAITS = "Your words are kept and typed as soon as there is room."
        const val COPIED = "Your words are copied. Paste them where you want them."
        const val COPIED_IN_PART = "Your words are copied, but the last ones may be missing."
        const val TURNED_OFF = "Dictation is turned off for now. Try again later."
        const val OFFLINE = "No connection. Try again when you are online."
        const val NOT_PAIRED = "Sign in to EchoLedger first"

        /** Dictation refused for the plan: the plan that has it ([plan], a key such as `pro`), or that it has none. */
        fun notInPlan(plan: String?): String =
            plan?.let { "Dictation is in the ${com.echoledger.mobile.core.PlanState.planName(it)} plan." }
                ?: "Dictation isn't in your plan."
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
    val message: String? = null,
    /**
     * No stream hears the person now: the first has not started yet, or the last one ended and a new one is on its way.
     * With a [message] none follows, and it says why.
     */
    val unheard: Boolean = false,
    /** No engine has room, the server looks for one, and the words wait for it. */
    val waits: Boolean = false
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
 * It never ends without a word when what was said is lost: let go before any stream heard, the words wait up to
 * [LAST_TRY_MS] for the try on its way; if none hears them, or the stream was lost, the keyboard says why and it stays.
 *
 * Where the server finds an engine with room (API 2.0.0-da), the person speaks also while none has any: the words wait up
 * to a minute, go to the first engine that has, and are typed up to [lateMs] after letting go. Those that come more than
 * [typedWithinMs] after it are copied: another field may have the cursor by then.
 *
 * [scope] outlives the keyboard: Android may destroy it while the last words are on their way, and they still go into the
 * history, the stream is closed and its time reported.
 */
class DictationSession(
    private val context: Context,
    private val scope: CoroutineScope,
    private val onText: (String) -> Unit,
    private val plan: () -> SttCapacity.Plan = { SttCapacity.Plan() },
    private val lateMs: Long = LATE_MS,
    private val typedWithinMs: Long = TYPED_WITHIN_MS,
    /** Goes on while the phone sleeps: words that come after that are long after. */
    private val clock: () -> Long = SystemClock::elapsedRealtime
) {
    private val graph get() = (context.applicationContext as EchoLedgerApp).graph
    private val _ui = MutableStateFlow(DictationUi())
    val ui: StateFlow<DictationUi> = _ui.asStateFlow()

    @Volatile private var stopRequested = false

    /** The keyboard was closed: nothing is said or typed any more (another field may have the cursor). */
    @Volatile private var closed = false

    /** The keyboard is gone for good: no sound is played any more. */
    @Volatile private var released = false

    /** The engine refused this dictation as busy, and no stream has started since. */
    @Volatile private var busy = false

    /** The server counts its engines' streams for this dictation, and looks for one with room. */
    @Volatile private var counted = false

    /** Since when none has had room, where the server counts ([clock]); null while one hears. */
    @Volatile private var fullSinceMs: Long? = null

    /** When the try after the last busy refusal starts ([nowMs]). */
    @Volatile private var nextTryAt = 0L

    /** The number of the last stream whose provider said that all its words had come. */
    @Volatile private var finished = 0

    /** The engine of the stream in use says when all its words have come (ElevenLabs does not). */
    @Volatile private var tellsEnd = true

    /** The microphone is held again while the words before are still on their way. */
    @Volatile private var again = false

    @Volatile private var reading = false
    private var reader: Thread? = null

    @Volatile private var streamer: SttStreamer? = null

    /** The usage of the stream in use, checkpointed while it runs (API 2.0.0-bx); null on a v1 server. */
    @Volatile private var usage: LiveUsage.Run? = null
    private var turns = DictationTurns()

    /** The sign-in this dictation began in: its text is that person's, whoever is here at its end. */
    @Volatile private var began: AppSettings? = null

    /** This dictation's busy refusals (CA-A9). */
    @Volatile private var capacity = SttCapacity.Plan()

    /** The sound from before the first stream, when no engine had room for one (under [streams]). */
    private var held: HeldSound? = null

    /**
     * The number of the stream in use, under [streams]: a stream that ended busy opens again only while it is the one in
     * use, and a new dictation or its end makes every earlier one's new start void.
     */
    private val streams = Any()
    private var streamSet = 0
    private var tones: ToneGenerator? = null

    fun hasMicPermission(): Boolean =
        ContextCompat.checkSelfPermission(context, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED

    fun start() {
        if (_ui.value.active) {
            again = _ui.value.phase == DictationPhase.Finishing
            return
        }
        again = false
        stopRequested = false
        closed = false
        busy = false
        counted = false
        fullSinceMs = null
        nextTryAt = 0L
        turns = DictationTurns()
        capacity = plan()
        val set = synchronized(streams) {
            held = null
            ++streamSet
        }
        _ui.value = DictationUi(DictationPhase.Connecting, unheard = true)
        scope.launch {
            val settings = graph.settings.current()
            began = settings
            val api = graph.api()
            val message = when {
                api == null -> DictationTokens.NOT_PAIRED
                !hasMicPermission() -> MIC_PERMISSION
                else -> null
            }
            if (message != null || api == null) return@launch fail(message ?: DictationTokens.NOT_PAIRED)
            // Let go while the server's queue holds the start: its wait ends at once.
            var speaks = false
            val outcome = DictationTokens(api, wait = { waitWhile(it) { wanted(set) } }).fetch(
                settings.clientId,
                stillWanted = { wanted(set) && !waitedOut() },
                onFull = {
                    noRoom(set)
                    if (!speaks) speaks = speakMeanwhile(settings)
                },
                waitsForRoom = { fullSinceMs != null }
            ) { forgetClient() }
            if (speaks) return@launch goOn(outcome, set, settings)
            val token = when (outcome) {
                is DictationTokens.Outcome.Refused -> {
                    outcome.unused?.let { reportUnopened(it, settings) }
                    // Closed meanwhile: nothing is said, and Plan never opens over the app the person is in now.
                    if (closed) return@launch idle()
                    // Refused for the plan (API 2.0.0-ch): the person just asked to dictate, so Plan opens at once with the
                    // upgrade at the plan that has it, and the keyboard says why.
                    outcome.forPlan?.let { com.echoledger.mobile.ui.v2.assist.openUpgrade(context, it.lowestPlan) }
                    return@launch fail(outcome.message)
                }

                DictationTokens.Outcome.Abandoned -> return@launch if (closed) idle() else fail(DictationTokens.BUSY)

                is DictationTokens.Outcome.Token -> outcome.token
            }
            // Let go before the connection was ready: nothing to insert, and the token's grant closes at nothing.
            if (stopRequested || !open(token, set, settings)) {
                reportUnopened(token, settings)
                return@launch idle()
            }
            if (!openMic()) {
                val made = synchronized(streams) {
                    streamSet++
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

    /** No engine has room, and the server looks for one. The keyboard says so, unless the next try is made at once. */
    private fun noRoom(set: Int, waits: Boolean = true) {
        busy = true
        counted = true
        if (fullSinceMs == null) fullSinceMs = clock()
        show(set) { it.copy(unheard = true, waits = waits) }
    }

    /**
     * No engine has room for the first stream: the person speaks all the same, and the first one that has gets it all.
     * False without a microphone: the start goes on as before, and says so once a token has come.
     */
    private fun speakMeanwhile(settings: AppSettings): Boolean {
        if (stopRequested) return false
        val sound = HeldSound()
        synchronized(streams) { held = sound }
        if (!openMic()) {
            synchronized(streams) { held = null }
            return false
        }
        beep(settings, start = true)
        _ui.update { it.copy(phase = DictationPhase.Listening) }
        return true
    }

    /** More sound than is kept would have to wait: no engine is waited for any longer. */
    private fun waitedOut(): Boolean = fullSinceMs?.let { clock() - it >= SttStreamer.WAITING_MS } == true

    private suspend fun forgetClient() {
        graph.settings.update { it.copy(clientId = null) }
    }

    /**
     * Opens [token]'s stream in place of stream [set] (the one in use), the audio that one had not sent going first, and
     * reports the replaced one's time as its own engine's, under its own token's grant. False when [set] is no longer the
     * one in use.
     */
    private fun open(token: SttTokenResponse, set: Int, settings: AppSettings): Boolean {
        val grant = token.grants.first { it.protocol in DictationTokens.PROTOCOLS }
        val earlier: SttStreamer?
        val earlierUsage: LiveUsage.Run?
        synchronized(streams) {
            if (set != streamSet) return false
            capacity.granted(token.provider, token.otherEngine)
            if (token.otherEngine != null) counted = true
            val mine = ++streamSet
            capacity.opened(mine, 1)
            val heard = turns
            val next = SttStreamer(grant, { onEvent(it, mine, heard) }, onEnd = { ended(mine, it) }, longWait = counted)
            tellsEnd = grant.protocol != "elevenlabs_realtime"
            earlier = streamer
            earlierUsage = usage
            streamer = next
            usage = track(next, token, settings)
            earlier?.let {
                next.carry(it.handOver())
                it.stop()
            }
            held?.let { next.carry(it.take()) }
            held = null
            next.start()
        }
        earlierUsage?.end()
        return true
    }

    /** Stream [set] is still the one in use, and the dictation still wants it, also for words let go already. */
    private fun wanted(set: Int): Boolean = synchronized(streams) { set == streamSet } && !stopRequested && _ui.value.active

    /** Changes the screen's state for stream [set], unless another one or the dictation's end took its place. */
    private fun show(set: Int, change: (DictationUi) -> DictationUi) = synchronized(streams) {
        if (set == streamSet) _ui.update(change)
    }

    /** Nothing hears the person any more and no try follows stream [set]: the keyboard says [why] at once. */
    private fun lost(set: Int, why: String) = show(set) { it.copy(unheard = true, waits = false, message = why) }

    /**
     * Stream [set] ended without being stopped: refused as busy it opens again after the plan's wait, on a new token
     * (another engine's at once when the server has one, Soniox's once the plan says so), listening on meanwhile;
     * anything else is said and left to the person's finish.
     */
    private fun ended(set: Int, end: SttCapacity.End) {
        if (end != SttCapacity.End.Busy) return lost(set, DictationTokens.UNAVAILABLE)
        if (!wanted(set)) return lost(set, DictationTokens.BUSY)
        busy = true
        // Before a stream has started, busy is always tried again; after that only as often as a dropped one.
        val wait = capacity.ended(end).waitMs ?: return lost(set, DictationTokens.BUSY)
        nextTryAt = nowMs() + wait
        if (counted) noRoom(set, waits = wait > 0) else show(set) { it.copy(unheard = true) }
        if (waitedOut()) return lost(set, DictationTokens.BUSY)
        scope.launch {
            delay(wait)
            if (!wanted(set)) return@launch
            val api = graph.api() ?: return@launch lost(set, DictationTokens.NOT_PAIRED)
            val settings = graph.settings.current()
            val outcome = DictationTokens(api, wait = { waitWhile(it) { wanted(set) } }).fetch(
                settings.clientId,
                fallback = capacity.fallback(),
                stillWanted = { wanted(set) && !waitedOut() },
                refusedBy = capacity.refused(),
                onFull = { noRoom(set) },
                waitsForRoom = { fullSinceMs != null }
            ) { forgetClient() }
            goOn(outcome, set, settings)
        }
    }

    /** What came of asking for the stream after [set] while the person speaks, or has let go already. */
    private suspend fun goOn(outcome: DictationTokens.Outcome, set: Int, settings: AppSettings) {
        when (outcome) {
            is DictationTokens.Outcome.Token -> if (!open(outcome.token, set, settings)) reportUnopened(outcome.token, settings)

            // Refused for good now: what was heard is typed, and the keyboard says why it stopped.
            is DictationTokens.Outcome.Refused -> {
                outcome.unused?.let { reportUnopened(it, settings) }
                lost(set, outcome.message)
                if (wanted(set)) complete(insert = true)
            }

            DictationTokens.Outcome.Abandoned -> lost(set, DictationTokens.BUSY)
        }
    }

    /** [heard]: the words of the dictation stream [set] belongs to, so its last ones never get into the next dictation. */
    private fun onEvent(event: SttEvent, set: Int, heard: DictationTurns) {
        heard.on(event)
        when (event) {
            SttEvent.Started -> {
                capacity.started(set, 0)
                show(set) {
                    busy = false
                    fullSinceMs = null
                    it.copy(unheard = false, waits = false, message = null)
                }
            }

            is SttEvent.Error -> show(set) { it.copy(message = DictationTokens.UNAVAILABLE) }

            SttEvent.Terminated -> synchronized(streams) { finished = maxOf(finished, set) }

            else -> Unit
        }
        show(set) { it.copy(preview = heard.preview()) }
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
                    val pcm = Pcm.toLittleEndianBytes(chunk)
                    synchronized(streams) { if (held?.add(pcm) != true) streamer?.sendPcm(pcm) }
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
        again = false
        when (_ui.value.phase) {
            DictationPhase.Connecting -> stopRequested = true
            DictationPhase.Listening -> scope.launch { complete(insert = true) }
            else -> Unit
        }
    }

    /** Stops without inserting anything (the keyboard was closed). */
    fun cancel() {
        again = false
        closed = true
        stopRequested = true
        if (_ui.value.phase == DictationPhase.Listening) scope.launch { complete(insert = false) }
    }

    private suspend fun complete(insert: Boolean) {
        // Once: a finish and a refused new start may both come.
        while (true) {
            val now = _ui.value
            if (now.phase != DictationPhase.Listening) return
            if (_ui.compareAndSet(now, now.copy(phase = DictationPhase.Finishing, level = 0f))) break
        }
        val letGoAt = clock()
        reading = false
        withContext(Dispatchers.IO) { reader?.join(2_000) }
        reader = null
        // Let go before a stream heard it all: the words are still here, for the try on its way.
        val late = insert && !allHeard() && _ui.value.message == null
        if (late && heldAgain()) return
        val all = allHeard()
        val set: Int
        val last: DictationUi
        val stream: SttStreamer?
        val streamUsage: LiveUsage.Run?
        // A busy stream's new start, still waiting, is void now.
        synchronized(streams) {
            set = streamSet++
            last = _ui.value
            held = null
            stream = streamer
            streamUsage = usage
        }
        if (late && all) stream?.stopOnceSent() else stream?.stop()
        // The provider sends the last turn and says when all words have come; without a stream there is none to wait for.
        waitWhile(if (insert && (tellsEnd || late)) LAST_WORDS_MS else FLUSH_MS) { !last.unheard && finished != set }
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
        var copied = false
        if (insert && text.isNotBlank()) {
            DictationHistory.of(context).add(Instant.now().toString(), text, began)
            // Closed since the person let go: another app's field may have the cursor now, so the words stay in the
            // history only. Asked on the main thread, where the keyboard closes. After a long wait for an engine another
            // field may have it too: copied, never typed.
            withContext(Dispatchers.Main) {
                copied = !closed && counted && clock() - letGoAt > typedWithinMs
                when {
                    copied -> copy(text)
                    !closed -> onText(text)
                }
            }
        }
        // Not all of it was heard, or its engine never said that all words had come: the last ones may be missing.
        val missing = last.unheard || (late && !all) || (tellsEnd && finished != set)
        val why = when {
            closed -> null
            copied -> if (missing) DictationTokens.COPIED_IN_PART else DictationTokens.COPIED
            last.unheard -> last.message ?: if (busy) DictationTokens.BUSY else DictationTokens.UNAVAILABLE
            missing -> DictationTokens.UNAVAILABLE
            text.isNotBlank() -> null
            else -> last.message
        }
        if (why != null) return fail(why)
        idle()
        if (again) start()
    }

    /** Held again while the words still wait for a stream: it goes on as one dictation. False when it can't. */
    private suspend fun resume(): Boolean {
        if (_ui.value.message != null || !openMic()) return false
        _ui.update { it.copy(phase = DictationPhase.Listening) }
        beep(graph.settings.current(), start = true)
        // Let go again before it listened.
        if (!again) complete(insert = !closed)
        return true
    }

    /** A stream hears the person, and all that was said has gone to it. */
    private fun allHeard(): Boolean = !_ui.value.unheard && synchronized(streams) { held == null && streamer?.allSent() == true }

    /**
     * Waits until a stream has heard it all: up to [LAST_TRY_MS] for the try on its way, and one that starts later is not
     * waited for; up to [lateMs] where the server looks for an engine with room. True: the microphone was held again
     * meanwhile, and it goes on as one dictation.
     */
    private suspend fun heldAgain(): Boolean {
        val ms = if (counted) lateMs else LAST_TRY_MS
        val until = nowMs() + ms
        val asleep = clock() + ms
        while (true) {
            waitWhile(until - nowMs()) {
                val now = _ui.value
                // Closed, no new stream is waited for; one that hears still gets the rest, for the history.
                val comes = if (now.unheard) !closed && now.message == null && nextTryAt < until else !allHeard()
                comes && !(again && !closed) && clock() < asleep
            }
            if (!again || closed) return false
            if (resume()) return true
            again = false
        }
    }

    /** Waits as long as [goesOn], at most [ms]. */
    private suspend fun waitWhile(ms: Long, goesOn: () -> Boolean) {
        val until = nowMs() + ms
        while (goesOn() && nowMs() < until) delay(CHECK_MS)
    }

    private fun nowMs(): Long = System.nanoTime() / 1_000_000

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

    private fun copy(text: String) {
        val clip = ClipData.newPlainText("EchoLedger", text)
        clip.description.extras = PersistableBundle().apply { putBoolean("android.content.extra.IS_SENSITIVE", true) }
        context.getSystemService(ClipboardManager::class.java)?.setPrimaryClip(clip)
    }

    private fun beep(settings: AppSettings, start: Boolean) {
        if (released || !settings.dictationSounds) return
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

    /** The keyboard is destroyed: a dictation still open ends by itself, in [scope]. */
    fun release() {
        released = true
        cancel()
        tones?.release()
        tones = null
    }

    companion object {
        const val LEVEL_MS = 100L
        const val FLUSH_MS = 900L

        /** Let go before any stream heard: so long the words wait for the try on its way (the first comes after 2 s). */
        const val LAST_TRY_MS = 5_000L

        /** The longest where the server looks for an engine with room: all the sound that is kept, and hearing it. */
        const val LATE_MS = 110_000L

        /** Words that come later than this after letting go are copied (the desktop's TYPED_WITHIN). */
        const val TYPED_WITHIN_MS = 5_000L

        /** So long the last words may take to come after letting go: the stream's socket is open no longer. */
        const val LAST_WORDS_MS = 2_500L
        private const val CHECK_MS = 50L
        const val MIC_PERMISSION = "Allow the microphone in EchoLedger to dictate"
        const val MIC_UNAVAILABLE = "The microphone is busy or unavailable"
    }
}
