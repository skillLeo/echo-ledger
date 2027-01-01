package com.echoledger.mobile.assist

import android.content.Context
import android.media.AudioDeviceCallback
import android.media.AudioDeviceInfo
import android.media.AudioManager
import android.os.Build
import android.os.Handler
import android.os.Looper
import androidx.annotation.RequiresApi
import com.echoledger.mobile.ui.v2.assist.AssistAdapter
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.ScreenAsk
import com.echoledger.mobile.ui.v2.assist.ScreenRequest
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.ThinkingLevel
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock

/** The server side of a Live Assist session (docs/API_ASSIST.md "Sessions"), as the phone needs it; tests give their own. */
interface AssistServer {
    /**
     * `POST /api/assist/sessions/{id}/token`: a new relay grant (with the relay's pins) or, in HTTP mode, a new `http`
     * block; null when it failed.
     */
    suspend fun token(sessionId: String): LiveGrant?

    /** HTTP mode: one message's POST to the session's live URL, not yet sent; null when that URL can't be trusted. */
    suspend fun liveCall(url: String, json: String): okhttp3.Call? = null

    /** `POST …/turns`: final turns in a batch; false when they did not arrive (they are sent again). */
    suspend fun turns(sessionId: String, rows: List<TurnRow>): Boolean

    /**
     * `POST …/suggestions/{id}/action`; a `shown` report has its render time and, when known, [e2eMs] (V23-26: from the
     * other side's last voiced moment to the first word painted).
     */
    suspend fun action(sessionId: String, suggestionId: String, action: String, renderMs: Long? = null, e2eMs: Long? = null)

    /** `POST …/end`. */
    suspend fun end(sessionId: String)

    /** `POST /api/v1/ai-feedback`: a thumb or a report on a suggestion, and how it went. */
    suspend fun aiFeedback(report: com.echoledger.mobile.core.AiFeedback.Report): com.echoledger.mobile.core.AiFeedback.Outcome =
        com.echoledger.mobile.core.AiFeedback.Outcome.Failed
}

/** One final turn for the server: `other` turns carry the relay's `turn_id` as [clientRef] (the report pairs them). */
data class TurnRow(
    val clientRef: String,
    val other: Boolean,
    val startMs: Long,
    val endMs: Long,
    val text: String,
    val language: String?,
    val isQuestion: Boolean
) {
    override fun toString(): String = "TurnRow($clientRef, other: $other, <${text.length} chars>)"
}

/**
 * The speed rules' numbers (V23-26, as the desktop's V23-25), each tunable. Levels are RMS (0-1) of the 20 ms blocks the
 * recording reads.
 */
data class SpeechConfig(
    /** A channel is speech at this level and above: about -36 dBFS (16-bit RMS 500), the desktop's voice level. */
    val voiceRms: Float = VOICE_RMS,
    /** The other side quiet this long after a question-like partial: it goes again, so the relay starts drafting. */
    val earlyStartMs: Long = 200,
    /**
     * The other side's channel at a quarter of [voiceRms] or more (about -48 dBFS) within this long means they still
     * speak, just quietly: their silence is then 0, so a quiet speaker is never taken for a pause. 0 turns it off.
     */
    val quietHoldMs: Long = 150,
    /** With speakers, the microphone counts as the person only this much louder than the other side's sound (dB). */
    val meLouderDb: Float = 6f,
    /** The person counts as speaking this long after their speech ends. */
    val meHoldMs: Long = 400,
    /** While the person speaks, `me_speaking {on}` is said again this often (the relay holds one about 4 s). */
    val meRefreshMs: Long = 2_000,
    /**
     * With speakers, the microphone is compared with the other side's loudest sound of this long: the room's echo of
     * their words trails them by a few hundred milliseconds.
     */
    val echoWindowMs: Long = 300
) {
    companion object {
        const val VOICE_RMS = 500f / 32_768f

        /** The longest silence a partial says (a minute). */
        const val MAX_SILENCE_MS = 60_000L
    }
}

/**
 * Who speaks, from both channels' levels (pure; one look about every 20 ms during a two-channel session): the other
 * side's last voiced moment (their real silence, and `e2e_ms`) and whether the person speaks (`me_speaking`). With
 * speakers the microphone hears the other side too, so the person counts only when the microphone is voiced and louder
 * than the other side's loudest sound of the last [SpeechConfig.echoWindowMs] by [SpeechConfig.meLouderDb] (an echo
 * tail after they stop is still theirs); with headphones a voiced microphone is enough. On for
 * [SpeechConfig.meHoldMs] after their speech ends.
 */
class Speech(val config: SpeechConfig = SpeechConfig()) {
    // Moments on the session's clock (ms), NEVER until they happen: plain numbers, so a look allocates nothing.
    private var otherVoicedMs = NEVER
    private var otherQuietMs = NEVER
    private var meLastMs = NEVER
    private var meSaidMs = NEVER

    /** The other side's last voiced moment; null until they were voiced once. */
    val otherVoicedAtMs: Long? get() = otherVoicedMs.takeIf { it != NEVER }

    /** The other side was voiced at least once (their real silence is known). */
    val otherVoiced: Boolean get() = otherVoicedMs != NEVER

    /** The person speaks, as last said. */
    var meOn = false
        private set

    // The other side's levels of the last echo window, oldest first (a ring).
    private val times = LongArray(RING)
    private val levels = FloatArray(RING)
    private var head = 0
    private var count = 0

    /** One look at [nowMs]: `me_speaking`'s value when it is due (a change, or the refresh while on), else null. */
    fun hear(nowMs: Long, me: Float, other: Float, headphones: Boolean): Boolean? {
        if (other >= config.voiceRms) otherVoicedMs = nowMs
        if (other >= config.voiceRms / 4) otherQuietMs = nowMs
        if (meSpeaks(me, loudestOther(nowMs, other), headphones)) meLastMs = nowMs
        val speaking = meLastMs != NEVER && nowMs - meLastMs <= config.meHoldMs
        if (speaking != meOn) {
            meOn = speaking
            meSaidMs = nowMs
            return speaking
        }
        if (speaking && nowMs - meSaidMs >= config.meRefreshMs) {
            meSaidMs = nowMs
            return true
        }
        return null
    }

    /**
     * Whether this look is the person (pure): the microphone voiced and, with speakers, louder than [other] (the other
     * side's loudest of the echo window) by [SpeechConfig.meLouderDb]. A near-silent other side can't explain it.
     */
    fun meSpeaks(me: Float, other: Float, headphones: Boolean): Boolean = when {
        me < config.voiceRms -> false
        headphones || other < config.voiceRms / 4 -> true
        else -> db(me) - db(other) >= config.meLouderDb
    }

    /** How long the other side has been quiet, at most a minute; null until they were voiced once. */
    fun otherSilenceMs(nowMs: Long): Long? = if (otherVoiced) silenceSince(nowMs) else null

    /** [otherSilenceMs] once [otherVoiced], as a plain number. */
    internal fun silenceSince(nowMs: Long): Long = (nowMs - otherVoicedMs).coerceIn(0, SpeechConfig.MAX_SILENCE_MS)

    /**
     * The other side still speaks quietly (pure): their channel was at a quarter of the voice level or more within
     * [SpeechConfig.quietHoldMs], below the voice level perhaps, but not a pause.
     */
    fun otherStillSpeaking(nowMs: Long): Boolean = otherQuietMs != NEVER && nowMs - otherQuietMs < config.quietHoldMs

    private fun loudestOther(nowMs: Long, level: Float): Float {
        if (count == RING) drop()
        val at = (head + count) % RING
        times[at] = nowMs
        levels[at] = level
        count++
        while (count > 0 && nowMs - times[head] > config.echoWindowMs) drop()
        var loudest = 0f
        for (i in 0 until count) loudest = maxOf(loudest, levels[(head + i) % RING])
        return loudest
    }

    private fun drop() {
        head = (head + 1) % RING
        count--
    }

    private companion object {
        /** Looks kept for the echo window: 300 ms of 20 ms blocks with room to spare. */
        const val RING = 64

        /** Not yet. The refresh reads meSaidMs only while on, and turning on sets it first. */
        const val NEVER = Long.MIN_VALUE

        fun db(rms: Float): Float = 20 * kotlin.math.log10(rms.coerceAtLeast(1e-6f))
    }
}

/**
 * Whether the call plays in the person's ears (V23-26), from the output device's type, never its name: then the
 * microphone hears only the person, so a voiced microphone is them even while the other side talks.
 */
object Headphones {
    /**
     * The call's route in the ears (Android 12 and later): wired and USB headsets and headphones, Bluetooth LE headsets,
     * hearing aids, and Bluetooth's hands-free route (SCO: where a call plays on Bluetooth earbuds). A Bluetooth LE
     * speaker has its own type and never counts; a call never plays over Bluetooth A2DP. Car kits on the hands-free route
     * are the known grey area: their sound reaches the microphone, so the other side's echo can count as the person there.
     */
    private val IN_EARS = setOf(
        AudioDeviceInfo.TYPE_WIRED_HEADSET,
        AudioDeviceInfo.TYPE_WIRED_HEADPHONES,
        AudioDeviceInfo.TYPE_USB_HEADSET,
        AudioDeviceInfo.TYPE_BLE_HEADSET,
        AudioDeviceInfo.TYPE_HEARING_AID,
        AudioDeviceInfo.TYPE_BLUETOOTH_SCO
    )

    /**
     * Connected outputs that put the sound in the ears when the call's route is unknown (Android 10 and 11): wired and
     * USB headsets and headphones, hearing aids, and Bluetooth with its headset profile (hands-free, SCO). Bluetooth
     * A2DP alone never counts: a Bluetooth speaker uses it too, and AudioDeviceInfo can't tell them apart (only the
     * Bluetooth device's class could, which needs a Bluetooth permission this app doesn't ask for); earbuds connect
     * their headset profile as well.
     */
    private val PLUGGED = setOf(
        AudioDeviceInfo.TYPE_WIRED_HEADSET,
        AudioDeviceInfo.TYPE_WIRED_HEADPHONES,
        AudioDeviceInfo.TYPE_USB_HEADSET,
        AudioDeviceInfo.TYPE_HEARING_AID,
        AudioDeviceInfo.TYPE_BLUETOOTH_SCO
    )

    /**
     * Whether headphones are in use (pure): [route] is the call's output (Android 12 and later: the communication
     * device), null when unknown; then the connected [outputs] tell ([PLUGGED]: a plugged headset takes the sound).
     */
    fun inUse(route: Int?, outputs: Collection<Int>): Boolean = if (route != null) route in IN_EARS else outputs.any { it in PLUGGED }

    /** Whether the call plays on the phone's own loudspeaker now: a system call too. */
    fun loudspeaker(context: Context): Boolean = runCatching {
        val audio = context.getSystemService(AudioManager::class.java) ?: return false
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            audio.communicationDevice?.type == AudioDeviceInfo.TYPE_BUILTIN_SPEAKER
        } else {
            @Suppress("DEPRECATION")
            audio.isSpeakerphoneOn
        }
    }.getOrDefault(false)

    /** [inUse] for the output now: a system call, so never on the recording's capture thread ([HeadphonesWatch] asks). */
    fun now(context: Context): Boolean = runCatching {
        val audio = context.getSystemService(AudioManager::class.java) ?: return false
        val route = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) audio.communicationDevice?.type else null
        inUse(route, if (route != null) emptyList() else audio.getDevices(AudioManager.GET_DEVICES_OUTPUTS).map { it.type })
    }.getOrDefault(false)
}

/**
 * [Headphones] kept up to date on the main thread, as the outputs, the call's route and the audio mode change (V23-26):
 * the recording's capture thread only reads [inUse], never asks the system itself. [look] is how each change is
 * answered (tests give their own).
 */
class HeadphonesWatch(private val context: Context, private val look: () -> Boolean = { Headphones.now(context) }) {
    /** Whether the call plays in headphones, as last looked up. */
    @Volatile var inUse = false
        private set

    /** Whether it plays on the phone's loudspeaker: then the microphone hears the other side too. */
    @Volatile var loud = false
        private set

    private val main = Handler(Looper.getMainLooper())
    private val audio: AudioManager? get() = context.getSystemService(AudioManager::class.java)

    // Each change of the outputs; registering also calls it at once with the outputs connected now.
    private val devices = object : AudioDeviceCallback() {
        override fun onAudioDevicesAdded(added: Array<out AudioDeviceInfo>?) = refresh()

        override fun onAudioDevicesRemoved(removed: Array<out AudioDeviceInfo>?) = refresh()
    }

    // Android 12 and later: the call's route and the audio mode (a call starting or ending moves the route). Kept as Any,
    // so older Android never loads the listeners' types.
    private var routes: Any? = null
    private var started = false

    /** Starts watching (the main thread); harmless twice. */
    fun start() {
        if (started) return
        started = true
        runCatching { audio?.registerAudioDeviceCallback(devices, main) }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) routes = runCatching { Routes(::refresh).also { it.add(context) } }.getOrNull()
        refresh()
    }

    /** Stops watching. */
    fun stop() {
        if (!started) return
        started = false
        runCatching { audio?.unregisterAudioDeviceCallback(devices) }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) (routes as? Routes)?.let { runCatching { it.remove(context) } }
        routes = null
    }

    /** Looks again now (the main thread). */
    fun refresh() {
        inUse = runCatching(look).getOrDefault(false)
        loud = !inUse && Headphones.loudspeaker(context)
    }

    @RequiresApi(Build.VERSION_CODES.S)
    private class Routes(val changed: () -> Unit) {
        private val route = AudioManager.OnCommunicationDeviceChangedListener { changed() }
        private val mode = AudioManager.OnModeChangedListener { changed() }

        fun add(context: Context) {
            val audio = context.getSystemService(AudioManager::class.java) ?: return
            audio.addOnCommunicationDeviceChangedListener(context.mainExecutor, route)
            audio.addOnModeChangedListener(context.mainExecutor, mode)
        }

        fun remove(context: Context) {
            val audio = context.getSystemService(AudioManager::class.java) ?: return
            audio.removeOnCommunicationDeviceChangedListener(route)
            audio.removeOnModeChangedListener(mode)
        }
    }
}

/**
 * End to end (V23-26): from the other side's last voiced moment to the first word painted, both on the session's
 * clock; null when they were never voiced, the paint came first, or it is over a minute (another question's).
 */
fun e2eMs(otherVoicedAtMs: Long?, paintedAtMs: Long): Long? {
    val voiced = otherVoicedAtMs ?: return null
    return (paintedAtMs - voiced).takeIf { it in 0..SpeechConfig.MAX_SILENCE_MS }
}

/** Words that start a question in English, after any lead-in word. */
private val QUESTION_STARTS = setOf(
    "what", "why", "how", "when", "where", "who", "which", "whose", "can", "could", "would", "will", "do", "does", "did", "are",
    "is", "have", "has", "should", "tell", "describe", "explain", "walk"
)

/** Words people put before a question ("so what is…", "and how…"). */
private val LEAD_INS = setOf("so", "and", "okay", "ok", "well", "now", "then", "but", "right", "alright")

/** Roman Urdu's and Urdu's question words, wherever they are in the sentence ("notice period kitna hai"). */
private val URDU_QUESTION_WORDS = setOf(
    "kya", "kaise", "kyun", "kyon", "kab", "kahan", "kaun", "kitna", "kitne", "kitni",
    "کیا", "کیسے", "کیوں", "کب", "کہاں", "کتنا"
)

private val SPACES = Regex("\\s+")

/**
 * Whether partial words look like a question (pure, as the desktop's): a question mark, an English question word first
 * (after a lead-in), or an Urdu or Roman Urdu question word anywhere. The relay decides; this only keeps the early start
 * from going for every pause.
 */
fun questionLike(text: String): Boolean {
    if ('?' in text || '؟' in text) return true
    val words = text.split(SPACES).map { w -> w.trim { !it.isLetterOrDigit() }.lowercase() }.filter { it.isNotEmpty() }
    val first = words.firstOrNull { it !in LEAD_INS }
    return first in QUESTION_STARTS || words.any { it in URDU_QUESTION_WORDS }
}

/**
 * The phone's captions as Live Assist turns (docs/API_ASSIST.md 1.9.0-e): the other side's partials and finals go to the
 * relay; the phone's own (`me`) only as finished turns, never partials (a suggestion is never triggered from `me`).
 * Partials and the final of one turn share `turn_id` (`o-1`, `o-2`… and `m-1`…).
 *
 * A partial's `silence_ms` (V23-26, as the desktop's V23-25): on a two-channel recording, once the other side's own
 * channel was voiced, it is real silence, how long that channel has been below the voice level ([Speech]), fresh words
 * or not; 0 while the channel still has a quiet speaker's level ([SpeechConfig.quietHoldMs]). Before then, and on a mono
 * recording, it is how long the words have not changed, as before. After a question-like partial, once the other side
 * has been quiet [SpeechConfig.earlyStartMs] by that measure, the partial goes again with that silence ([tick]), unless
 * it already went with that much: the relay starts drafting then, and cancels on its own if they go on within 700 ms.
 * [tick] also says when the person speaks (`me_speaking`, no words), only to a relay that takes it ([meSpeaking]) and
 * never on a mono recording. [look] sends a look's messages through [out] inside the feeder's lock, so an early start
 * never leaves after its turn's final.
 *
 * In HTTP mode ([http], contract 1.9.0-q) there are no speculative starts: the other side's partials are not sent, and
 * the phone's own turn sends one partial as soon as it begins (it tells a waiting question that the moment has passed).
 * HTTP mode takes no `me_speaking` either (it is not among its messages).
 */
class TurnFeeder(
    private val http: Boolean = false,
    /** Both sides recorded apart: the other side's own channel gives real silence and tells the person apart. */
    private val twoChannel: Boolean = false,
    private val config: SpeechConfig = SpeechConfig(),
    /** Where [look] sends its messages (the session's relay). */
    private val out: (ClientMessage) -> Unit = {},
    private val elapsed: () -> Long
) {
    private val numbers = mutableMapOf(true to 0, false to 0)
    private val open = mutableMapOf<Boolean, Pair<String, Long>>() // channel -> (last words, since)
    private val speech = Speech(config)

    /** The early start was settled for the other side's words: sent, or they are no question. New words reopen it. */
    private var earlyDone = false

    /** The relay takes `me_speaking` (its `ready.features` lists it): until then it is never sent. */
    @Volatile var meSpeaking = false

    /** The person speaks, as the levels last said (sent or not). */
    val meOn: Boolean @Synchronized get() = speech.meOn

    /** The other side was voiced at least once in this session (V23-27: the card stops saying it can't hear them). */
    val otherHeard: Boolean @Synchronized get() = speech.otherVoiced

    private fun id(other: Boolean) = (if (other) "o-" else "m-") + numbers.getValue(other)

    private fun openTurn(other: Boolean): String {
        if (other !in open) numbers[other] = numbers.getValue(other) + 1
        return id(other)
    }

    /** A partial: the relay's message (none for `me`) and the card's line. */
    @Synchronized
    fun partial(other: Boolean, text: String): Pair<ClientMessage?, AssistMessage.Turn> {
        val begins = other !in open
        val turnId = openTurn(other)
        val now = elapsed()
        val (words, since) = open[other] ?: ("" to now)
        val changed = words != text
        val changedAt = if (changed) now else since
        open[other] = text to changedAt
        if (other && changed) earlyDone = false
        val relay = when {
            http -> ClientMessage.TurnPartial(Turn(turnId, false, text)).takeIf { !other && begins }

            other -> {
                val silence = otherSilence(now, now - changedAt)
                // Already as quiet as the early start waits for: this partial is it, not sent twice.
                if (silence >= config.earlyStartMs && twoChannel && speech.otherVoiced) earlyDone = true
                ClientMessage.TurnPartial(Turn(turnId, true, text, silenceMs = silence))
            }

            else -> null
        }
        return relay to AssistMessage.Turn(turnId, other, text, final = false)
    }

    /** A final: the relay's message, the card's line and the server's row; the turn closes. */
    @Synchronized
    fun final(
        other: Boolean,
        text: String,
        startMs: Long,
        endMs: Long,
        language: String? = null
    ): Triple<ClientMessage, AssistMessage.Turn, TurnRow> {
        val turnId = openTurn(other)
        open.remove(other)
        if (other) earlyDone = false
        val turn = Turn(turnId, other, text, startMs, endMs, language = language)
        val row = TurnRow(turnId, other, startMs, endMs, text, language, isQuestion = other && text.trimEnd().endsWith("?"))
        return Triple(ClientMessage.TurnFinal(turn), AssistMessage.Turn(turnId, other, text, final = true), row)
    }

    /**
     * One look at the recording's levels (RMS 0-1: [me] the microphone, [other] the other side's own channel, NaN on one
     * mixed track): `me_speaking` when it is due, and the early start when the other side's question-like turn has
     * paused long enough. Nothing on a mono recording: one track can't tell the two people apart.
     */
    @Synchronized
    fun tick(me: Float, other: Float, headphones: Boolean): List<ClientMessage> {
        if (!twoChannel || other.isNaN()) return emptyList()
        val now = elapsed()
        val on = speech.hear(now, me, other, headphones)?.takeIf { meSpeaking && !http }
        val early = earlyStart(now)
        if (on == null && early == null) return emptyList()
        return listOfNotNull(on?.let(ClientMessage::MeSpeaking), early)
    }

    /**
     * [tick], its messages sent through [out] while the feeder's lock is held: a final takes that lock to close its turn,
     * so an early start built for the turn always leaves before the turn's final.
     */
    @Synchronized
    fun look(me: Float, other: Float, headphones: Boolean) {
        tick(me, other, headphones).forEach(out)
    }

    /** The time from the other side's last voiced moment to now (the first word painted), for `e2e_ms`. */
    @Synchronized
    fun e2eMs(): Long? = e2eMs(speech.otherVoicedAtMs, elapsed())

    /**
     * The other side's silence for words [wordsAge] old: the real silence once their channel was voiced (0 while it
     * still has a quiet speaker's level), else the words' age; at most a minute.
     */
    private fun otherSilence(now: Long, wordsAge: Long): Long {
        val silence = when {
            !twoChannel || !speech.otherVoiced -> wordsAge
            speech.otherStillSpeaking(now) -> 0
            else -> speech.silenceSince(now)
        }
        return silence.coerceIn(0, SpeechConfig.MAX_SILENCE_MS)
    }

    /** The other side's open turn, question-like and quiet [SpeechConfig.earlyStartMs] by the levels: its partial again. */
    private fun earlyStart(now: Long): ClientMessage? {
        if (http || earlyDone || !speech.otherVoiced) return null
        val (words, changedAt) = open[true] ?: return null
        val silence = otherSilence(now, now - changedAt)
        if (silence < config.earlyStartMs) return null
        earlyDone = true
        return if (questionLike(words)) ClientMessage.TurnPartial(Turn(id(true), true, words, silenceMs = silence)) else null
    }
}

/** Final turns batched for the server: every [EVERY_MS] or [AT_MOST] turns, whichever comes first. */
class TurnBatch {
    private val waiting = mutableListOf<TurnRow>()

    @Synchronized
    fun add(row: TurnRow): Boolean {
        waiting += row
        return waiting.size >= AT_MOST
    }

    /** The turns to send now (they stay out of the batch until [failed] gives them back). */
    @Synchronized
    fun take(): List<TurnRow> = waiting.toList().also { waiting.clear() }

    @Synchronized
    fun failed(rows: List<TurnRow>) {
        waiting.addAll(0, rows)
    }

    @Synchronized
    fun isEmpty(): Boolean = waiting.isEmpty()

    companion object {
        const val EVERY_MS = 5_000L
        const val AT_MOST = 10
    }
}

/**
 * A Live Assist session of this phone (one at a time; the phone never shows another device's session): the live
 * transport the server chose ([RelayGrant]: the relay's WebSocket; [HttpGrant]: HTTP mode, contract 1.9.0-q), the
 * captions as turns, the turns for the server, and what the card reads ([AssistAdapter]). Both transports carry the same
 * messages to the same card.
 *
 * The answer controls (1.9.0-s): the session's settings go first, as any relay takes them (`natural` as `full`, no
 * thinking level); once the relay's `ready` has `thinking` it takes them all, and the person's choice goes again whole.
 * Detailed and Humanize are never sent to a relay without them (it would refuse the frame).
 */
class PhoneAssist(
    val sessionId: String,
    grant: LiveGrant,
    override val meetingType: MeetingType?,
    private val server: AssistServer,
    private val scope: CoroutineScope,
    secondsLeft: Long? = null,
    private val elapsed: () -> Long = android.os.SystemClock::elapsedRealtime,
    relayPolicy: RelayPolicy = RelayPolicy(),
    httpPolicy: HttpPolicy = HttpPolicy(),
    private val clock: () -> Long = System::currentTimeMillis,
    /**
     * Both sides recorded apart. A mono recording has one mixed channel, so the person's own words would ask for
     * suggestions (the contract forbids that): the session starts with `settings.assist = paused`; Help me now works.
     * Its levels can't tell the two people apart either: no real silence and no `me_speaking` (V23-26).
     */
    private val autoSuggestions: Boolean = true,
    /** The prep's own answer style (`hint_level`); it wins over [remembered]. */
    prepHintLevel: String? = null,
    /** The style and thinking level last chosen on the card, for a session without a style of its own. */
    remembered: AssistChoice = AssistChoice(),
    /** The person picked another style or thinking level on the card: kept for the next call. */
    private val onChosen: (AssistChoice) -> Unit = {},
    /** Card v2 (`ca_card_v2`) tints key words: ask a relay that marks them for the marks. */
    private val markKeyWords: Boolean = false,
    /** The speed rules' numbers (V23-26): real silence, the early start, `me_speaking`. */
    private val speechConfig: SpeechConfig = SpeechConfig(),
    /** Started in one step without a prep (V23-10): the card asks what kind of call it is. */
    override val oneClick: Boolean = false,
    /** At a one-click start, the kind of call last picked on the card: sent at once, and changed from the card. */
    startType: MeetingType? = null,
    /** A screen help request with no answer (or no new words) by then is given up (V23-28). */
    private val screenWaitMs: Long = ScreenHelp.ANSWER_WAIT_MS,
    /**
     * The card shows the relay's `upgrade_hint` itself (card v2): the session says so in its settings (1.10.1). Go deeper
     * the plan has none of (Free) stays on the card only where the relay holds the plan's limits ([freeDeeper]): the
     * relay answers with the line and starts nothing.
     */
    private val showsUpgradeHint: Boolean = false,
    /** The prep this session reads (V23-24, F2): its brief, documents and memory first, its preparation after `ready`. */
    private val prep: PrepContext? = null,
    /** A practice session (V23-24): no recording; the person's microphone alone, its questions read aloud on the phone. */
    val practice: Boolean = false,
    /** The settings beyond the card's own (a prep's mode and language help, the answer language, practice's level). */
    extra: (AssistSettings) -> AssistSettings = { it }
) : AssistAdapter {
    private val lock = Any()

    /** The kind of call picked for a one-click start (sent as the brief's `meeting_type`). */
    private var chosenType: MeetingType? = startType.takeIf { oneClick && meetingType == null }

    /** The rewrites the relay takes (its `ready.rewrites`); null from a relay before 1.9.0-t. */
    private var rewrites: List<String>? = null

    /** The relay's `ready.features` lists `plan_limits` (never HTTP mode's). */
    private var planLimits = false

    /** The settings as the person chose them; the relay hears them as it takes them ([AssistSettings.forRelay]). */
    private var settings =
        extra(AssistSettings.first(prepHintLevel, remembered, paused = !autoSuggestions)).copy(upgradeHint = showsUpgradeHint)

    /** Get ready's preparation waits for a relay that lists `prep`; sent once. */
    private var prepared: kotlinx.serialization.json.JsonObject? = prep?.prepared

    /** The relay lists `prep` and `practice_feedback` (pack 2.1): it takes the practice's answers, retries and English. */
    @Volatile private var practiceFeedback = false

    private val practiceFlow = MutableSharedFlow<PracticeEvent>(extraBufferCapacity = 64)

    /** A practice's questions, feedback and end, for the practice screen (V23-24). */
    val practiceEvents: SharedFlow<PracticeEvent> = practiceFlow.asSharedFlow()

    private val readyFeatures = kotlinx.coroutines.flow.MutableStateFlow<List<String>?>(null)

    /** What the relay's `ready` listed (`prep`, `practice_feedback`…); null until it is ready. */
    val features: kotlinx.coroutines.flow.StateFlow<List<String>?> = readyFeatures

    /** When this session began on the phone's clock: a practice's questions and answers are timed from it. */
    private val startedAt = elapsed()

    /** The relay takes the answer controls: its `ready` had `thinking` (HTTP mode: the grant's `ready`). */
    private var controls = grant is HttpGrant && grant.ready.thinking != null

    private val history = ArrayDeque<AssistMessage>()
    private val flow = MutableSharedFlow<AssistMessage>(extraBufferCapacity = 512)
    override val messages: SharedFlow<AssistMessage> = flow.asSharedFlow()

    /** HTTP mode: the server keeps the turns itself, so none are batched for `…/turns`. */
    private val http = grant is HttpGrant
    private val turns = TurnFeeder(http, twoChannel = autoSuggestions, config = speechConfig, out = ::fromLevels, elapsed = elapsed)
    private val batch = TurnBatch()
    private val sending = Mutex()
    private val shown = mutableSetOf<String>()

    @Volatile var ended = false
        private set

    /** Screen help's request on its way (one at a time; a newer one takes its place), until its answer or error. */
    private class ScreenWait(val message: ClientMessage.ScreenHelp, val deeper: Boolean) {
        var suggestionId: String? = null
    }

    private var screenWait: ScreenWait? = null

    /** This session's screen suggestions (the latest [SCREEN_IDS]), to tell their ends and errors from the card's. */
    private val screenIds = ArrayDeque<String>()
    private var screenTimer: Job? = null

    /** Called once when the session ended (after [AssistMessage.Ended]); the hub forgets it then. */
    @Volatile var whenFinished: (() -> Unit)? = null

    /**
     * After [whenFinished], once the server has answered the session's end; never when the session goes on elsewhere
     * (replaced or someone else's): its recording's end stands for it then.
     */
    @Volatile var whenServerEnded: (() -> Unit)? = null

    /** Last of all: the server has answered the session's end or could not be reached, or the session goes on elsewhere. */
    @Volatile var whenClosed: (() -> Unit)? = null

    /** A token refresh asked for the captions' names ([askNames]) is on its way, and when the last one was asked. */
    private val askLock = Any()
    private var askingNames = false
    private var namesAskedAt: Long? = null

    /**
     * The recording's captions began while this session had no names for them (it started with none beside it): a
     * token refresh brings them, and their restore for the end (V23-32). One at a time, and at most once every
     * [ASK_AGAIN_AFTER_MS] (each ask is a whole new token), as the desktop asks.
     */
    fun askNames() {
        if (ended || practice) return
        synchronized(askLock) {
            val now = elapsed()
            if (askingNames || namesAskedAt?.let { now - it < ASK_AGAIN_AFTER_MS } == true) return
            askingNames = true
            namesAskedAt = now
        }
        scope.launch {
            try {
                fresh()
            } finally {
                synchronized(askLock) { askingNames = false }
            }
        }
    }

    private var batcher: Job? = null

    /** The card's lines for the other side unheard and the connection down (V23-27), looked at each second. */
    private val watch = CallWatch()
    private var watcher: Job? = null

    /** When the recording's levels last came (a two-sided call's capture, not paused): the call listens while they come. */
    @Volatile private var levelsAtMs: Long? = null

    private val relay: LiveTransport = when (grant) {
        is RelayGrant -> RelayClient(
            grant = grant,
            refresh = { fresh() as? RelayGrant },
            scope = scope,
            meetingType = meetingType,
            policy = relayPolicy,
            clock = clock,
            elapsed = elapsed,
            onEvent = ::onRelay,
            onEnded = ::finish,
            onConnection = { down -> synchronized(lock) { watch.connection(if (down) elapsed() else null) } }
        )

        is HttpGrant -> HttpLiveClient(
            grant = grant,
            refresh = { fresh() as? HttpGrant },
            call = server::liveCall,
            scope = scope,
            meetingType = meetingType,
            policy = httpPolicy,
            elapsed = elapsed,
            onEvent = ::onRelay,
            onEnded = ::finish
        )
    }

    /** A new grant from the server; each also brings this month's assist time for the card. */
    private suspend fun fresh(): LiveGrant? =
        server.token(sessionId)?.also { fresh -> fresh.secondsLeft?.let { emit(AssistMessage.Budget(it, null)) } }

    init {
        secondsLeft?.let { emit(AssistMessage.Budget(it, null)) }
    }

    /** Connects and, on the relay, starts sending the turns in batches. */
    fun start() {
        // The settings first (paused for a mono recording, so nothing is suggested from the mixed channel).
        relay.send(synchronized(lock) { settings.forRelay(controls) })
        // A prep's brief, documents and the project's memory (F2): the relay reads them from its first answer on.
        prep?.first?.takeIf { it.isNotEmpty() }?.let { relay.send(ClientMessage.ContextUpdate(it)) }
        synchronized(lock) { chosenType }?.let { type ->
            relay.send(ClientMessage.ContextUpdate(meetingTypeUpdate(type)))
            emit(AssistMessage.MeetingChosen(type))
        }
        if (!autoSuggestions) emit(AssistMessage.AutoPaused)
        // Your notes, held on the phone for the card while the connection is down (V23-27).
        if (!practice) prep?.notes?.let { emit(AssistMessage.Notes(it)) }
        relay.start()
        watcher = scope.launch {
            while (isActive) {
                delay(CallWatch.LOOK_MS)
                look()
            }
        }
        if (http) return
        batcher = scope.launch {
            while (isActive) {
                delay(TurnBatch.EVERY_MS)
                sendTurns()
            }
        }
    }

    /** The brief, documents, memory and settings for the relay (each field replaces; an empty value clears it). */
    fun context(update: kotlinx.serialization.json.JsonObject) = relay.send(ClientMessage.ContextUpdate(update))

    /** A caption line of this phone's recording: [other] is the person on the call. */
    fun caption(other: Boolean, text: String, final: Boolean, startMs: Long = 0, endMs: Long = 0) {
        if (ended || text.isBlank()) return
        if (final) {
            val (message, line, row) = turns.final(other, text, startMs, endMs)
            relay.send(message)
            emit(line)
            if (!http && batch.add(row)) scope.launch { sendTurns() }
        } else {
            val (message, line) = turns.partial(other, text)
            message?.let(relay::send)
            emit(line)
        }
    }

    /**
     * One look at the recording's levels (V23-26), from its capture about every 20 ms: [me] the microphone, [other] the
     * other side's own channel, NaN on one mixed track (then nothing is read); plain numbers, so a look allocates
     * nothing. The other side's real silence goes with their partials and starts the early start; `me_speaking` goes to
     * a relay that takes it. [headphones]: the call plays in the person's ears ([HeadphonesWatch], kept off this thread).
     */
    fun levels(me: Float, other: Float, headphones: Boolean) {
        if (ended || other.isNaN() || !autoSuggestions) return
        levelsAtMs = elapsed()
        turns.look(me, other, headphones)
    }

    /**
     * One second's look for the card (V23-27): the other side unheard while a two-sided call records (its levels keep
     * coming; a paused recording, a mono one and a practice send none), and the connection down a while.
     */
    @androidx.annotation.VisibleForTesting
    internal fun look() {
        if (ended) return
        val now = elapsed()
        val listening = !practice && levelsAtMs?.let { now - it <= LEVELS_FRESH_MS } == true
        val changed = synchronized(lock) { watch.look(now, listening, turns.otherHeard) }
        changed.forEach(::emit)
    }

    /** Practice: the next question. */
    fun practiceNext() = relay.send(ClientMessage.PracticeNext)

    /** The relay takes the practice's answers, retries and English (its `ready` listed `prep` and `practice_feedback`). */
    val takesPracticeFeedback: Boolean get() = practiceFeedback

    /** Practice: the person finished answering [questionId]; false when the relay doesn't take it (nothing is sent). */
    fun practiceAnswered(questionId: String?): Boolean =
        practiceFeedback.also { if (it) relay.send(ClientMessage.PracticeAnswered(questionId)) }

    /** Practice: the same question again; false when the relay doesn't take it. */
    fun practiceRetry(): Boolean = practiceFeedback.also { if (it) relay.send(ClientMessage.PracticeRetry) }

    /** Practice: the answer just given in Urdu or Roman Urdu, back in simple English; false when the relay doesn't take it. */
    fun practiceInEnglish(questionId: String): Boolean =
        practiceFeedback.also { if (it) relay.send(ClientMessage.PracticeInEnglish(questionId)) }

    /** The phone's clock since this session began, for a practice's answers. */
    fun sinceStart(): Long = (elapsed() - startedAt).coerceAtLeast(0)

    override suspend fun snapshot(): List<AssistMessage> = synchronized(history) { history.toList() }

    override fun recordLocal(message: AssistMessage) = keep(message)

    /**
     * A look's message for the relay ([TurnFeeder.look]). When `me_speaking` goes off the card hears it too: a new
     * question's answer waiting off the card takes it then (PROTOCOL.md `new_question`).
     */
    private fun fromLevels(message: ClientMessage) {
        relay.send(message)
        if (message is ClientMessage.MeSpeaking && !message.on) emit(AssistMessage.MeStopped)
    }

    /** Screen help goes on the relay only: HTTP mode carries no picture. */
    override val screenHelp: Boolean get() = !http

    /**
     * One screen help request (V23-28): the card hears it was asked at once, then its answer; an error about it
     * (its `in_reply_to`, or its suggestion) comes as [AssistMessage.ScreenFailed], never as the card's problem.
     */
    override fun screenHelp(request: ScreenRequest): Boolean {
        if (ended) return false
        val ask = ScreenAsk(
            looked = request.frame != null,
            atMs = clock(),
            rewriteOf = request.rewriteOf,
            rewrite = request.again?.takeIf { it != ScreenHelp.Again.Deeper },
            again = request.again != null
        )
        if (http) {
            emit(AssistMessage.ScreenAsked(ask))
            emit(AssistMessage.ScreenFailed(HTTP_UNAVAILABLE, ""))
            return false
        }
        val message = ClientMessage.ScreenHelp(request.question, request.frame, request.deeper)
        synchronized(lock) { screenWait = ScreenWait(message, request.deeper) }
        emit(AssistMessage.ScreenAsked(ask))
        relay.send(message)
        waitForScreen()
        return true
    }

    /** The screen answer's time starts again (a request, or its next words); none by then: the card is told. */
    private fun waitForScreen() {
        val timer = scope.launch {
            delay(screenWaitMs)
            val gaveUp = synchronized(lock) { (screenWait != null).also { screenWait = null } }
            if (gaveUp && !ended) emit(AssistMessage.ScreenGaveUp)
        }
        synchronized(lock) {
            screenTimer?.cancel()
            screenTimer = timer
        }
    }

    /** The request [suggestionId] answers (or the one with no start yet) is over: nothing waits for it. */
    private fun screenDone(suggestionId: String?) {
        synchronized(lock) {
            val wait = screenWait ?: return
            if (wait.suggestionId != null && wait.suggestionId != suggestionId) return
            screenWait = null
            screenTimer?.cancel()
            screenTimer = null
        }
    }

    /**
     * A relay message of the card, with screen help's own told apart (V23-28): a screen suggestion's start, words, answer
     * and end go to the screen part; a `skip` of one ends it there, never on the card.
     */
    private fun routed(message: AssistMessage): AssistMessage {
        when (message) {
            is AssistMessage.ScreenStart -> synchronized(lock) {
                screenIds.addLast(message.suggestionId)
                while (screenIds.size > SCREEN_IDS) screenIds.removeFirst()
                screenWait?.takeIf { it.suggestionId == null }?.suggestionId = message.suggestionId
            }

            is AssistMessage.SayDelta -> if (synchronized(lock) { screenWait?.suggestionId == message.suggestionId }) waitForScreen()

            is AssistMessage.ScreenAnswered -> {
                synchronized(lock) { if (message.answer.suggestionId !in screenIds) screenIds.addLast(message.answer.suggestionId) }
                screenDone(message.answer.suggestionId)
            }

            is AssistMessage.SuggestionEnd -> if (synchronized(lock) { message.suggestionId in screenIds }) screenDone(message.suggestionId)

            is AssistMessage.Skip -> {
                val id = message.suggestionId
                if (id != null && synchronized(lock) { id in screenIds }) {
                    screenDone(id)
                    return AssistMessage.SuggestionEnd(id, com.echoledger.mobile.ui.v2.assist.EndStatus.Cancelled)
                }
            }

            else -> Unit
        }
        return message
    }

    /**
     * An `error` about screen help: one naming a screen suggestion, or the request itself (its `in_reply_to` is the
     * request's `seq`; one with no `seq` known yet falls back to the codes only screen requests get). A refusal for the
     * plan says what it was about: Go deeper, or screen help itself. Null: the card's.
     */
    private fun screenError(e: RelayEvent.Error): AssistMessage.ScreenFailed? {
        val deeper = synchronized(lock) {
            val wait = screenWait
            val byId = e.suggestionId != null && e.suggestionId in screenIds
            val seq = wait?.message?.sentSeq
            val aboutRequest = e.suggestionId == null && wait != null && wait.suggestionId == null && when {
                seq != null && e.inReplyTo != null -> seq == e.inReplyTo
                seq != null -> false
                else -> e.code in REQUEST_ERRORS
            }
            if (!byId && !aboutRequest) return null
            val about = wait?.takeIf { aboutRequest || it.suggestionId == e.suggestionId }
            if (about != null) {
                screenWait = null
                screenTimer?.cancel()
                screenTimer = null
            }
            about?.deeper == true
        }
        val code = when {
            deeper && (e.code == "screen_help_unavailable" || e.code == "tier_locked") -> "deeper_locked"
            e.code == "tier_locked" -> "screen_help_not_in_plan"
            else -> e.code
        }
        return AssistMessage.ScreenFailed(code, e.message, e.suggestionId)
    }

    /** A card's request; Explain in Urdu is Urdu whatever the phone's language. */
    override fun send(kind: SendKind) {
        if (kind.needsControls && !synchronized(lock) { controls }) return
        // Go deeper only to a relay that lists it (1.9.0-t); an older one would refuse the frame. A card that shows the
        // upgrade line sends it to one that knows it even unlisted (1.10.1 lists none on Free): the line comes back.
        if (kind == SendKind.Deeper && !deeperTaken()) return
        relay.send(ClientMessage.Command(kind, language = kind.language))
    }

    /** The relay takes Go deeper: it lists it, or it answers an unlisted one with the plan's line ([freeDeeper]). */
    private fun deeperTaken(): Boolean = synchronized(lock) { rewrites }?.let { "deeper" in it || freeDeeper() } ?: false

    /**
     * Go deeper the plan has none of (Free) stays, its press bringing the upgrade line, as the desktop's card: only when
     * the card shows the line itself, the relay's ready lists `plan_limits` (so never in HTTP mode), and not in a practice.
     */
    private fun freeDeeper(): Boolean = showsUpgradeHint && !practice && synchronized(lock) { planLimits }

    override fun setHintLevel(level: HintLevel) = choose { it.copy(hintLevel = level) }

    /** The kind of call picked on the card: from the next answer on (a prep's own type is never replaced). */
    override fun setMeetingType(type: MeetingType) {
        if (ended || meetingType != null) return
        synchronized(lock) {
            if (chosenType == type) return
            chosenType = type
        }
        relay.send(ClientMessage.ContextUpdate(meetingTypeUpdate(type)))
        emit(AssistMessage.MeetingChosen(type))
    }

    override fun setThinking(level: ThinkingLevel) = choose { it.copy(thinking = level) }

    /** The style or thinking level picked on the card: from the next answer on, shown at once, kept for the next call. */
    private fun choose(change: (AssistSettings) -> AssistSettings) {
        if (ended) return
        val (chosen, message) = synchronized(lock) {
            val next = change(settings)
            // The one in use already: nothing to tell the relay, the card or the next call.
            if (next == settings) return
            settings = next
            settings to settings.forRelay(controls)
        }
        relay.send(message)
        emit(AssistMessage.Choice(chosen.hintLevel, chosen.thinking))
        onChosen(AssistChoice(chosen.hintLevel, chosen.thinking))
    }

    override fun feedback(suggestionId: String, used: Boolean) {
        scope.launch { runCatching { server.action(sessionId, suggestionId, if (used) "used" else "dismissed") } }
    }

    override suspend fun answerFeedback(report: com.echoledger.mobile.core.AiFeedback.Report) = server.aiFeedback(report)

    /** The first text of a suggestion was just painted: its render time and, when known, the time end to end (V23-26). */
    override fun reportShown(suggestionId: String, renderMs: Long) {
        if (!synchronized(shown) { shown.add(suggestionId) }) return
        val e2e = turns.e2eMs()
        scope.launch { runCatching { server.action(sessionId, suggestionId, "shown", renderMs.coerceAtLeast(0), e2e) } }
    }

    override fun end() {
        if (ended) return
        relay.stop()
    }

    private fun onRelay(event: RelayEvent) {
        when (event) {
            is RelayEvent.Ready -> {
                // A relay that takes the answer controls hears the person's whole choice now; one that stopped taking
                // them (an older relay after a restart) gets what it takes.
                val (now, resend) = synchronized(lock) {
                    val changed = controls != (event.thinking != null)
                    controls = event.thinking != null
                    rewrites = event.rewrites
                    planLimits = !http && "plan_limits" in event.features.orEmpty()
                    // V23-26: the person speaking goes only to a relay that lists it (never in HTTP mode).
                    turns.meSpeaking = !http && "me_speaking" in event.features.orEmpty()
                    // Card v2 asks for the key words' marks, only from a relay that says it marks them.
                    val marks = markKeyWords && event.keyWords
                    val marksChanged = settings.keyWords != marks
                    if (marksChanged) settings = settings.copy(keyWords = marks)
                    settings to settings.forRelay(controls).takeIf { changed || marksChanged }
                }
                resend?.let(relay::send)
                // Get ready's preparation, to a relay that takes it (in place of Your preparation as a document), once.
                val features = event.features.orEmpty()
                if ("prep" in
                    features
                ) {
                    synchronized(lock) { prepared.also { prepared = null } }?.let { relay.send(ClientMessage.ContextUpdate(it)) }
                }
                practiceFeedback = "prep" in features && "practice_feedback" in features
                readyFeatures.value = features
                emit(
                    AssistMessage.Ready(
                        event.sessionId.ifEmpty { sessionId },
                        event.mode,
                        event.allowedModes,
                        event.resumed,
                        meetingType,
                        // The level just sent is the one the next answer uses.
                        thinking = event.thinking?.let { if (resend != null) it.copy(level = now.thinking) else it },
                        hintLevel = now.hintLevel,
                        rewrites = event.rewrites,
                        keyWords = now.keyWords,
                        upgradeHint = freeDeeper()
                    )
                )
            }

            is RelayEvent.Card -> emit(routed(event.message))

            is RelayEvent.Practice -> {
                event.card?.let(::emit)
                val practiced = event.event
                // The app posts each question with its batched turns (the relay does not): the other side's question.
                if (practiced is PracticeEvent.Question && !http) {
                    val at = sinceStart()
                    val row = TurnRow(practiced.questionId, true, at, at, practiced.text, null, isQuestion = true)
                    if (batch.add(row)) scope.launch { sendTurns() }
                }
                practiceFlow.tryEmit(practiced)
            }

            is RelayEvent.Error ->
                emit(screenError(event) ?: AssistMessage.Error(event.code, event.message, event.retry, event.suggestionId, event.fatal))

            is RelayEvent.TokenRefreshed -> Unit
        }
    }

    /**
     * One send at a time: a session's end waits for the send on its way, so turns that send could not deliver go again
     * before the server's session ends (the server ignores a turn it already has).
     */
    private suspend fun sendTurns() = sending.withLock {
        val rows = batch.take()
        if (rows.isNotEmpty() && !runCatching { server.turns(sessionId, rows) }.getOrDefault(false)) batch.failed(rows)
    }

    /**
     * The relay connection ended: the phone ended it, it was lost, or it can't be trusted, and then the server's session
     * ends too; replaced by a newer connection (4409) or someone else's (4403), the session goes on elsewhere and only
     * this phone stops following it.
     */
    private fun finish(why: RelayEnd) {
        if (ended) return
        ended = true
        batcher?.cancel()
        watcher?.cancel()
        synchronized(lock) { screenTimer?.cancel() }
        emit(AssistMessage.Ended)
        whenFinished?.invoke()
        val elsewhere = why == RelayEnd.Replaced || why == RelayEnd.WrongSession
        scope.launch {
            try {
                sendTurns()
                if (!elsewhere) runCatching { server.end(sessionId) }
            } finally {
                if (!elsewhere) whenServerEnded?.invoke()
                whenClosed?.invoke()
            }
        }
    }

    private fun emit(message: AssistMessage) {
        keep(message)
        flow.tryEmit(message)
    }

    private fun keep(message: AssistMessage) {
        synchronized(history) {
            history.addLast(message)
            while (history.size > HISTORY) history.removeFirst()
        }
    }

    companion object {
        /** The messages a card opened late replays (a session's suggestions and lines, the oldest go first). */
        const val HISTORY = 2_000

        /** The least time between two asks of a session for its captions' names ([askNames]), the desktop's `ASK_AGAIN_AFTER`. */
        const val ASK_AGAIN_AFTER_MS = 30_000L

        /** Screen suggestions remembered to tell their ends and errors from the card's. */
        private const val SCREEN_IDS = 20

        /** The recording's levels came this recently: the call still listens (they come about every 20 ms). */
        const val LEVELS_FRESH_MS = 1_500L

        /** Screen help can't look on this connection (HTTP mode): the core's own code, as the desktop's. */
        const val HTTP_UNAVAILABLE = "screen_http_unavailable"

        /** The codes only a screen help request gets, for an error that names no `seq` (the desktop's list). */
        private val REQUEST_ERRORS = setOf(
            "deeper_used_up", "deeper_unavailable_in_grace", "tier_locked", "project_too_large", "frame_invalid", "frame_skipped",
            "screen_help_limit", "screen_help_unavailable", "nothing_to_answer", "rate_limited", "budget_exhausted", "bad_message"
        )
    }
}
