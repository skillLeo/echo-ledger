package com.echoledger.mobile.assist

import com.echoledger.mobile.ui.v2.assist.AssistAdapter
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.MeetingType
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

    /** `POST …/suggestions/{id}/action`. */
    suspend fun action(sessionId: String, suggestionId: String, action: String, renderMs: Long? = null)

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
 * The phone's captions as Live Assist turns (docs/API_ASSIST.md 1.9.0-e): the other side's partials and finals go to the
 * relay; the phone's own (`me`) only as finished turns, never partials (a suggestion is never triggered from `me`).
 * Partials and the final of one turn share `turn_id` (`o-1`, `o-2`… and `m-1`…). The engines say nothing of silence, so a
 * partial's `silence_ms` is how long its words have not changed.
 *
 * In HTTP mode ([http], contract 1.9.0-q) there are no speculative starts: the other side's partials are not sent, and
 * the phone's own turn sends one partial as soon as it begins (it tells a waiting question that the moment has passed).
 */
class TurnFeeder(private val http: Boolean = false, private val elapsed: () -> Long) {
    private val numbers = mutableMapOf(true to 0, false to 0)
    private val open = mutableMapOf<Boolean, Pair<String, Long>>() // channel -> (last words, since)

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
        val unchanged = words == text
        open[other] = text to (if (unchanged) since else now)
        val silence = if (unchanged) now - since else 0
        val relay = when {
            http -> ClientMessage.TurnPartial(Turn(turnId, false, text)).takeIf { !other && begins }
            other -> ClientMessage.TurnPartial(Turn(turnId, true, text, silenceMs = silence))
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
        val turn = Turn(turnId, other, text, startMs, endMs, language = language)
        val row = TurnRow(turnId, other, startMs, endMs, text, language, isQuestion = other && text.trimEnd().endsWith("?"))
        return Triple(ClientMessage.TurnFinal(turn), AssistMessage.Turn(turnId, other, text, final = true), row)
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
    clock: () -> Long = System::currentTimeMillis,
    /**
     * Both sides recorded apart. A mono recording has one mixed channel, so the person's own words would ask for
     * suggestions (the contract forbids that): the session starts with `settings.assist = paused`; Help me now works.
     */
    private val autoSuggestions: Boolean = true,
    /** The prep's own answer style (`hint_level`); it wins over [remembered]. */
    prepHintLevel: String? = null,
    /** The style and thinking level last chosen on the card, for a session without a style of its own. */
    remembered: AssistChoice = AssistChoice(),
    /** The person picked another style or thinking level on the card: kept for the next call. */
    private val onChosen: (AssistChoice) -> Unit = {},
    /** Card v2 (`ca_card_v2`) tints key words: ask a relay that marks them for the marks. */
    private val markKeyWords: Boolean = false
) : AssistAdapter {
    private val lock = Any()

    /** The rewrites the relay takes (its `ready.rewrites`); null from a relay before 1.9.0-t. */
    private var rewrites: List<String>? = null

    /** The settings as the person chose them; the relay hears them as it takes them ([AssistSettings.forRelay]). */
    private var settings = AssistSettings.first(prepHintLevel, remembered, paused = !autoSuggestions)

    /** The relay takes the answer controls: its `ready` had `thinking` (HTTP mode: the grant's `ready`). */
    private var controls = grant is HttpGrant && grant.ready.thinking != null

    private val history = ArrayDeque<AssistMessage>()
    private val flow = MutableSharedFlow<AssistMessage>(extraBufferCapacity = 512)
    override val messages: SharedFlow<AssistMessage> = flow.asSharedFlow()

    /** HTTP mode: the server keeps the turns itself, so none are batched for `…/turns`. */
    private val http = grant is HttpGrant
    private val turns = TurnFeeder(http, elapsed)
    private val batch = TurnBatch()
    private val shown = mutableSetOf<String>()

    @Volatile var ended = false
        private set

    /** Called once when the session ended (after [AssistMessage.Ended]); the hub forgets it then. */
    @Volatile var whenFinished: (() -> Unit)? = null
    private var batcher: Job? = null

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
            onEnded = ::finish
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
        if (!autoSuggestions) emit(AssistMessage.AutoPaused)
        relay.start()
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

    /** Practice: the next question. */
    fun practiceNext() = relay.send(ClientMessage.PracticeNext)

    override suspend fun snapshot(): List<AssistMessage> = synchronized(history) { history.toList() }

    /** A card's request; Explain in Urdu is Urdu whatever the phone's language. */
    override fun send(kind: SendKind) {
        if (kind.needsControls && !synchronized(lock) { controls }) return
        // Go deeper only to a relay that lists it (1.9.0-t); an older one would refuse the frame.
        if (kind == SendKind.Deeper && synchronized(lock) { rewrites }?.contains("deeper") != true) return
        relay.send(ClientMessage.Command(kind, language = kind.language))
    }

    override fun setHintLevel(level: HintLevel) = choose { it.copy(hintLevel = level) }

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

    override fun reportShown(suggestionId: String, renderMs: Long) {
        if (!synchronized(shown) { shown.add(suggestionId) }) return
        scope.launch { runCatching { server.action(sessionId, suggestionId, "shown", renderMs.coerceAtLeast(0)) } }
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
                    // Card v2 asks for the key words' marks, only from a relay that says it marks them.
                    val marks = markKeyWords && event.keyWords
                    val marksChanged = settings.keyWords != marks
                    if (marksChanged) settings = settings.copy(keyWords = marks)
                    settings to settings.forRelay(controls).takeIf { changed || marksChanged }
                }
                resend?.let(relay::send)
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
                        keyWords = now.keyWords
                    )
                )
            }

            is RelayEvent.Card -> emit(event.message)

            is RelayEvent.Error -> emit(AssistMessage.Error(event.code, event.message, event.retry, event.suggestionId, event.fatal))

            is RelayEvent.TokenRefreshed -> Unit
        }
    }

    private suspend fun sendTurns() {
        val rows = batch.take()
        if (rows.isEmpty()) return
        if (!runCatching { server.turns(sessionId, rows) }.getOrDefault(false)) batch.failed(rows)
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
        emit(AssistMessage.Ended)
        whenFinished?.invoke()
        scope.launch {
            sendTurns()
            if (why != RelayEnd.Replaced && why != RelayEnd.WrongSession) runCatching { server.end(sessionId) }
        }
    }

    private fun emit(message: AssistMessage) {
        synchronized(history) {
            history.addLast(message)
            while (history.size > HISTORY) history.removeFirst()
        }
        flow.tryEmit(message)
    }

    companion object {
        /** The messages a card opened late replays (a session's suggestions and lines, the oldest go first). */
        const val HISTORY = 2_000
    }
}
