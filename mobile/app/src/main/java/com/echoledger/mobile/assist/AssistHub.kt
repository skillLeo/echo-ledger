package com.echoledger.mobile.assist

import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assistant.Prep
import com.echoledger.mobile.ui.v2.assistant.PrepRules
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeoutOrNull

/**
 * This phone's Live Assist session, one at a time (docs/API_ASSIST.md: one active session per person; the phone never
 * follows a session another device started). The recording's captions reach it through [caption]; the card and the
 * start screen read [active].
 */
object AssistHub {
    private val current = MutableStateFlow<PhoneAssist?>(null)
    val active: StateFlow<PhoneAssist?> = current.asStateFlow()

    /** A recording under way on this phone: its id here, and whether it is a call (a voice note is not). */
    data class Recording(val id: String, val call: Boolean)

    private val recorded = MutableStateFlow<Recording?>(null)

    /** The recording under way from its first moment (null when none runs): a start on it needs nothing else first. */
    val underWay: StateFlow<Recording?> = recorded.asStateFlow()

    /** The server's session of the recording under way: its captions open it, so it is null until they have. */
    private val recording = MutableStateFlow<String?>(null)
    val recordingSessionId: StateFlow<String?> = recording.asStateFlow()

    /** Why its captions could not open that session, in words ([recordingNotOpened]); null while nothing went wrong. */
    private val unopened = MutableStateFlow<String?>(null)

    private val onCallNow = MutableStateFlow(false)

    /**
     * "Get help on this call", and Start on a prep, are for the recording under way: a call from its first moment, a
     * voice note only once its captions have run (on the start screen any recording will do).
     */
    val onCall: StateFlow<Boolean> = onCallNow.asStateFlow()

    /** Why a start did not happen, or the session that started. */
    sealed interface Start {
        data class Started(val assist: PhoneAssist) : Start

        /** Live Assist follows a recording's captions: nothing is being recorded with this server. */
        data object NoRecording : Start

        /** The server has no Live Assist, or it uses the relay and there are no relay pins yet (`relay_pins`). */
        data object NotSetUp : Start

        /** A session runs already (`409 session_active`), here or on another device. */
        data object Busy : Start

        /** Refused for this person (plan, budget, consent): the server's words, and its code (`budget_exhausted`…). */
        data class Refused(val words: String, val code: String? = null) : Start

        /** Offline, the server, the certificate: words for people. */
        data class Failed(val words: String) : Start

        /** `426 app_update_required` (contract 1.9.0-q): this phone's app is too old for the server's transport. */
        data object UpdateApp : Start

        /** `503 relay_unavailable` (contract 1.9.0-q): the relay is down right now. */
        data object CantConnect : Start

        /** Live captions are off in Settings: a session would hear nothing of the call, so none starts. */
        data object CaptionsOff : Start
    }

    /**
     * The call's live captions, as the recording keeps them: a session hears the call through them. Set by the recording
     * service while it runs; null otherwise.
     */
    fun interface Captions {
        /**
         * Turns them on for a start when they are off while the call still records (a session that started them by
         * itself ended), as On every call does; it finishes even when the start that asked is cancelled.
         */
        suspend fun forStart(): ForStart
    }

    /** What [Captions.forStart] did. */
    sealed interface ForStart {
        /** They run already (or nothing records here): nothing to do. */
        data object Running : ForStart

        /**
         * Turned on now, for this start alone: [stop] stops them with it when nothing starts, else when its session
         * ends (unless the person opened them meanwhile).
         */
        class Started(val stop: () -> Unit) : ForStart

        /** Captions are off in Settings: the session would hear nothing, so nothing starts ([Start.CaptionsOff]). */
        data object Off : ForStart
    }

    /** The recording's captions while it runs ([Captions]). */
    @Volatile var captions: Captions? = null

    /** Both sides of the recording under way are recorded apart (a mono recording pauses automatic suggestions). */
    @Volatile private var stereo = true

    /** The recording whose captions may still hear a session's names: until it ends, also while its captions pause. */
    @Volatile private var captionsOf: String? = null

    /**
     * A prep armed for a call on this phone (V23-24, as the desktop's arming): Start on a prep with nothing recording
     * keeps it here, from 2 minutes before its time ([Armed.fromMs]) until 10 minutes after it ([Armed.untilMs]); a start
     * without a prep of its own uses the one whose window is now. It never starts by itself. The hub rebuilds them from the
     * server's times each time it loads, so a restart of the app loses none.
     */
    data class Armed(val prepId: String, val fromMs: Long, val untilMs: Long) {
        fun covers(nowMs: Long): Boolean = nowMs in fromMs until untilMs
    }

    private val arms = MutableStateFlow<List<Armed>>(emptyList())

    /** The preps waiting for a call on this phone. */
    val armed: StateFlow<List<Armed>> = arms.asStateFlow()

    /** The phone's clock (tests set it). */
    internal var now: () -> Long = System::currentTimeMillis

    /**
     * [prepId] waits for a call from [fromMs] until [untilMs] (its earlier window goes). [whose]: the person whose prep it is,
     * noted ([AssistHub.whose]) before it was read or armed on the server. Nothing waits for whoever came after them.
     */
    fun arm(prepId: String, fromMs: Long, untilMs: Long, whose: Int?) = whileHere(whose) {
        arms.value = arms.value.filter { it.prepId != prepId } + Armed(prepId, fromMs, untilMs)
    }

    /** The windows the server's preps say ([rearm] on the hub's load): the ones not over yet, in place of the old. [whose] as in [arm]. */
    fun rearm(windows: List<Armed>, whose: Int?) = whileHere(whose) {
        val at = now()
        arms.value = windows.filter { it.untilMs > at }
    }

    private inline fun whileHere(whose: Int?, change: () -> Unit) = synchronized(arms) { if (person.get() == whose) change() }

    /** Lets go of an armed prep ([prepId]: only that one; null: all). */
    fun disarm(prepId: String? = null) {
        arms.value = if (prepId == null) emptyList() else arms.value.filter { it.prepId != prepId }
    }

    /** [prepId] waits for a call (now or later). */
    fun isArmed(prepId: String): Boolean = arms.value.any { it.prepId == prepId && it.untilMs > now() }

    /** The prep whose window is now (the one armed last, when several are); null when none is. */
    fun armedNow(): String? {
        val at = now()
        return arms.value.lastOrNull { it.covers(at) }?.prepId
    }

    /**
     * The arms read again from the server's preps when none covers now. They live only while the app runs, so a start
     * with no prep of its own (Help on every call, Live › Call Assistant, Get help on this call, the hub's) reads them
     * first after a restart: at most [ARMS_READ_WAIT_MS], and a list that can't be read changes nothing. Nothing is read
     * while a session runs or nothing records (that start asks the server for nothing either).
     */
    suspend fun rearmFromServer(api: ApiClient) {
        if (current.value != null || recorded.value == null || armedNow() != null) return
        val preps = withTimeoutOrNull(ARMS_READ_WAIT_MS) {
            runCatching { Prep.listFrom(ask { api.assistPreps(null) }) }.getOrNull()
        } ?: return
        rearm(preps.mapNotNull(PrepRules::armWindow), api.whose)
    }

    /** What this phone records now, from its first moment until it ends (null). */
    fun recordingUnderWay(what: Recording?) {
        recorded.value = what
        unopened.value = null
        followCall()
    }

    /** The recording's captions could not open its session on the server: a start that waits for it says [words]. */
    fun recordingNotOpened(words: String) {
        unopened.value = words
    }

    /** A start needs the recording's session: true when its captions could not open it before, so they try once more. */
    fun openAgain(): Boolean {
        val again = unopened.value != null && recording.value == null
        unopened.value = null
        return again
    }

    private fun followCall() {
        onCallNow.value = recorded.value?.call == true || recording.value != null
    }

    /**
     * The recording's server session is known (captions started), or none is (null; the session ends too): the recording
     * ended ([recordingOver]), or only its captions stopped. A practice ends when a recording starts: it hears the
     * microphone alone, never the call's two-sided stream.
     */
    fun recordingSession(id: String?, bothSides: Boolean = true, recordingOver: Boolean = id == null) {
        stereo = bothSides
        recording.value = id
        when {
            recordingOver -> recordingUnderWay(null)

            // A session of a recording nobody announced: a call's.
            id != null && recorded.value == null -> recordingUnderWay(Recording(id, call = true))

            else -> followCall()
        }
        if (id == null) current.value?.takeIf { !it.practice }?.end()
        if (id != null) current.value?.takeIf { it.practice }?.end()
        // A recording that ended takes its sessions' names with it: the next one's captions owe it nothing.
        val last = captionsOf
        if (id != null) {
            captionsOf = id
        } else if (recordingOver) {
            captionsOf = null
        }
        if (last != null && last != captionsOf) com.echoledger.mobile.net.AssistTerms.shared.recordingEnded(last)
    }

    /** A recording is starting on this phone: a practice running ends first, before the recording's microphone opens. */
    fun recordingStarting() {
        current.value?.takeIf { it.practice }?.end()
    }

    /** A caption line of the recording under way; nothing happens without a session (nor in a practice). */
    fun caption(other: Boolean, text: String, final: Boolean, startMs: Long = 0, endMs: Long = 0) {
        current.value?.takeIf { !it.practice }?.caption(other, text, final, startMs, endMs)
    }

    /**
     * Starts a session on the recording under way, on the transport the server picks (contract 1.9.0-q). The phone
     * always offers both, relay first: the relay is the normal path, and HTTP mode is only the server's emergency
     * fallback, never the phone's own choice. [relayPins]: the last config's `relay_pins`; a session the server puts on
     * the relay while there are none can't be trusted, so it is ended and [Start.NotSetUp]. [endOther]: a `409` first
     * ends the running session (the person said so), then starts again.
     *
     * A prep ([prepId], else the one [armed] for this call) is read first (V23-24, F2): its brief, documents, project
     * memory and preparation go to the relay, and its own style and mode are the session's.
     *
     * Any recording under way will do, from its first moment ([underWay]). The session hears it through its captions,
     * and they open its session on the server: captions that are off ([captions]: nobody opened them, or they stopped
     * with an earlier session) start first, for this session alone, and the start waits for the recording's session. In
     * all it waits at most [START_WITHIN_MS]: past that it says why nothing started, and its captions stop again.
     */
    suspend fun start(
        api: ApiClient,
        relayPins: List<String>,
        scope: CoroutineScope,
        prepId: String? = null,
        mode: String? = null,
        meetingType: MeetingType? = null,
        endOther: Boolean = false,
        /** The prep's own answer style; it wins over [remembered]. */
        prepHintLevel: String? = null,
        /** The style and thinking level last chosen on the card. */
        remembered: AssistChoice = AssistChoice(),
        /** Keeps a style or thinking level picked on the card for the next call. */
        onChosen: (AssistChoice) -> Unit = {},
        /**
         * The session is for card v2 (`ca_card_v2`), whichever start made it (the person's, Live Assist's, or On every
         * call): it asks a relay that marks key words for the marks, and says the card shows the relay's `upgrade_hint`
         * itself (1.10.1), so on Free its Go deeper stays and brings the plan's line.
         */
        cardV2: Boolean = false,
        /**
         * Card v2 (V23-10): a start without a prep asks on the card what kind of call it is, beginning with the one last
         * picked there ([startType], sent at once).
         */
        askType: Boolean = false,
        startType: MeetingType? = null,
        /** The answer language chosen under Get ready's boxes (`answer_language`); null: the relay's English. */
        answerLanguage: String? = null
    ): Start {
        // Whose key it is, not who is here by now: they may have left since it was read.
        val whose = api.whose
        if (person.get() != whose) return Start.NoRecording
        current.value?.let { return Start.Started(it) }
        val mine = recorded.value ?: return Start.NoRecording
        return inTime {
            var stopCaptions: (() -> Unit)? = null
            var started = false
            try {
                // Off: on first. Never lost halfway (a start that gives up at this very moment stops them again below).
                when (val ready = withContext(NonCancellable) { captions?.forStart() }) {
                    ForStart.Off -> return@inTime Start.CaptionsOff
                    is ForStart.Started -> stopCaptions = ready.stop
                    ForStart.Running, null -> Unit
                }
                val (running, opened, why) = combine(recorded, recording, unopened) { now, id, words -> Triple(now, id, words) }
                    .first { (now, id, words) -> now != mine || id != null || words != null }
                if (running != mine) return@inTime Start.NoRecording
                val recordingId = opened ?: return@inTime Start.Failed(why ?: NOT_STARTED)
                val usePrep = prepId ?: armedNow()
                val context = usePrep?.let { readPrep(api, it) }
                open(
                    whose,
                    api,
                    relayPins,
                    scope,
                    usePrep,
                    mode ?: context?.mode,
                    recordingId,
                    practice = false,
                    endOther = endOther,
                    finished = { stopCaptions?.invoke() }
                ) { server, grant, id, seconds ->
                    PhoneAssist(
                        id,
                        grant,
                        meetingType ?: context?.meetingType,
                        server,
                        scope,
                        seconds,
                        autoSuggestions = stereo,
                        prepHintLevel = prepHintLevel ?: context?.hintLevel,
                        remembered = remembered,
                        onChosen = onChosen,
                        markKeyWords = cardV2,
                        showsUpgradeHint = cardV2,
                        prep = context,
                        // Card v2: a start with no prep and no kind asks on the card what kind of call it is.
                        oneClick = askType && usePrep == null && meetingType == null,
                        startType = startType,
                        extra = {
                            it.copy(mode = mode ?: context?.mode, languageHelp = context?.languageHelp, answerLanguage = answerLanguage)
                        }
                    )
                }.also {
                    started = it is Start.Started
                    if (started && usePrep != null) disarm(usePrep)
                }
            } finally {
                if (!started) stopCaptions?.invoke()
            }
        }
    }

    /** Starts one after another: two ways in pressed at once end in one session. */
    private var oneStart = Mutex()

    /**
     * [begin] as the one start under way, for at most [startWithinMs] in all: what the server has not answered by then
     * counts as not reached, so no button spins on a slow network and the person can try again. A start that waited
     * behind another takes the session that one made.
     */
    private suspend fun inTime(begin: suspend () -> Start): Start = withTimeoutOrNull(startWithinMs) {
        oneStart.withLock { current.value?.let { Start.Started(it) } ?: begin() }
    } ?: current.value?.let { Start.Started(it) } ?: Start.Failed(Problems.OFFLINE)

    /** A start's requests: beside it, never in it, for a request on the wire can't be taken back (up to a minute). */
    private val requests = CoroutineScope(SupervisorJob() + Dispatchers.IO)

    /**
     * [request]'s answer, waited for only while its start still waits. An answer that comes after that goes to [late].
     */
    private suspend fun <T> ask(late: suspend (T) -> Unit = {}, request: suspend () -> T): T {
        currentCoroutineContext().ensureActive()
        val answer = CompletableDeferred<T>()
        requests.launch {
            onItsWay {
                val result = runCatching { request() }
                val awaited = result.fold({ answer.complete(it) }, { answer.completeExceptionally(it) })
                if (!awaited) result.onSuccess { late(it) }
            }
        }
        try {
            return answer.await()
        } catch (e: CancellationException) {
            // The start gave up: an answer already here is as late as one still to come.
            if (!answer.completeExceptionally(e)) requests.launch { onItsWay { runCatching { late(answer.await()) } } }
            throw e
        }
    }

    /**
     * Starts a practice (V23-24): no recording and no call's stream; the person's microphone alone. Refused while a
     * recording runs ([PRACTICE_DURING_RECORDING]). [prepId]: the prep whose questions are practised (none: general questions);
     * [level] `gentle` | `real` | `tough`; [uiLanguage] the feedback's own words (`en` | `ur`); [from]: where it starts
     * (Practice this's question, or Practice these again's chosen questions).
     */
    suspend fun startPractice(
        api: ApiClient,
        relayPins: List<String>,
        scope: CoroutineScope,
        prepId: String?,
        level: String,
        uiLanguage: String,
        recordingNow: Boolean,
        endOther: Boolean = false,
        from: PracticeFrom? = null
    ): Start {
        val whose = api.whose
        if (person.get() != whose) return Start.NoRecording
        current.value?.let { return if (it.practice) Start.Started(it) else Start.Busy }
        if (recordingNow || recording.value != null) return Start.Refused(PRACTICE_DURING_RECORDING)
        val chosen = from?.questions?.takeIf { it.isNotEmpty() }
        val context = prepId?.let { readPrep(api, it, from) } ?: chosen?.let { PrepContext.chosen(it) }
        return open(whose, api, relayPins, scope, prepId, null, null, practice = true, endOther = endOther) { server, grant, id, seconds ->
            PhoneAssist(
                id,
                grant,
                context?.meetingType ?: MeetingType.Interview,
                server,
                scope,
                seconds,
                prepHintLevel = context?.hintLevel,
                prep = context,
                practice = true,
                // Key words marked, for the hint's first step.
                markKeyWords = true,
                extra = {
                    it.copy(practiceLevel = level, uiLanguage = uiLanguage, languageHelp = practiceLanguageHelp(context?.languageHelp))
                }
            )
        }
    }

    /**
     * A practice's language help (as the desktop's): on, so a hint carries the line that explains the question (Explain
     * in Urdu, never the answer): the prep's Roman Urdu or Arabic, else Urdu.
     */
    fun practiceLanguageHelp(prepHelp: String?): String = prepHelp?.takeIf { it.isNotBlank() && it != "off" } ?: "urdu"

    /** A prep as the relay reads it, with its project's memory (waited for at most 3 s); null when it can't be read. */
    private suspend fun readPrep(api: ApiClient, id: String, from: PracticeFrom? = null): PrepContext? {
        val prep = runCatching { Prep.of(ask { api.assistPrep(id) }) }.getOrNull() ?: return null
        val memory = PrepContext.readsProject(prep)?.let { project ->
            withTimeoutOrNull(PrepContext.PROJECT_READ_WAIT_MS) {
                runCatching { PrepContext.memory(ask { api.workspaceJson(project) }) }.getOrNull()
            }
        }
        return PrepContext.of(prep, memory, from)
    }

    /** The server's session and the transport it chose; [build] makes the phone's side of it. [whose]: who asked ([person]). */
    private suspend fun open(
        whose: Int?,
        api: ApiClient,
        relayPins: List<String>,
        scope: CoroutineScope,
        prepId: String?,
        mode: String?,
        recordingId: String?,
        practice: Boolean,
        endOther: Boolean,
        finished: () -> Unit = {},
        build: (AssistServer, LiveGrant, String, Long?) -> PhoneAssist
    ): Start = onItsWay {
        begin(whose, api, relayPins, scope, prepId, mode, recordingId, practice, endOther, finished, build)
    }

    private suspend fun begin(
        whose: Int?,
        api: ApiClient,
        relayPins: List<String>,
        scope: CoroutineScope,
        prepId: String?,
        mode: String?,
        recordingId: String?,
        practice: Boolean,
        endOther: Boolean,
        finished: () -> Unit,
        build: (AssistServer, LiveGrant, String, Long?) -> PhoneAssist
    ): Start {
        // Whoever asked has signed out: nothing starts for the next one.
        if (person.get() != whose) return Start.NoRecording
        val transports = listOf("relay", "http")
        val started = try {
            // A session the server makes after the start gave up is ended at once: nobody would see it, or could end it.
            ask(late = { runCatching { api.endAssist(it.session.id) } }) {
                api.startAssist(prepId, mode, recordingId, practice = practice, transports = transports)
            }
        } catch (e: ApiException) {
            when {
                e.status == 409 && endOther && e.sessionId != null -> {
                    // The person chose to end the running session (its id comes with the 409), then start again.
                    runCatching { ask { api.endAssist(e.sessionId) } }
                    return begin(whose, api, relayPins, scope, prepId, mode, recordingId, practice, endOther = false, finished, build)
                }

                e.status == 409 -> return Start.Busy

                e.status == 426 || e.code == "app_update_required" -> return Start.UpdateApp

                e.status == 503 && e.code == "relay_unavailable" -> return Start.CantConnect

                // An older server without the route, or Live Assist not configured there.
                e.status == 404 || e.code == "provider_not_configured" -> return Start.NotSetUp

                e.status in 400..499 -> return Start.Refused(Problems.text(e, NOT_STARTED), e.code)

                else -> return Start.Failed(Problems.text(e, NOT_STARTED))
            }
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            return Start.Failed(Problems.text(e, NOT_STARTED))
        }
        // The recording ended, or whoever asked has signed out, while the server answered: its session never runs on by itself,
        // with nothing to hear or for somebody else.
        if (person.get() != whose || (recordingId != null && recording.value != recordingId)) {
            requests.launch { onItsWay { runCatching { api.endAssist(started.session.id) } } }
            return Start.NoRecording
        }
        val server = ApiAssistServer({ api }, { relayPins })
        val relay = started.relay
        val http = started.http
        val grant: LiveGrant = when {
            started.transport == "http" && http != null -> HttpGrant.of(http, started.session.id, started.plan?.secondsLeft)

            started.transport != "http" && relay != null && relayPins.isNotEmpty() ->
                RelayGrant(relay.url, relay.token, relay.expiresAt, relayPins)

            else -> {
                // Nothing this phone can connect to: the session it started is ended at once.
                runCatching { ask { api.endAssist(started.session.id) } }
                return Start.NotSetUp
            }
        }
        // The session's names on the recording's AssemblyAI captions (V23-32): at its start, and the terms back at its end.
        val terms = com.echoledger.mobile.net.AssistTerms.shared.takeIf { !practice }
        terms?.sessionStarted(started.session.id, started.captions, recordingId)
        val assist = build(server, grant, started.session.id, started.plan?.secondsLeft)
        // A captions stream of its recording that begins while this session has no names here yet asks its token for
        // them: only a session that can bring names, on the relay ([asksForNames]); none other is ever asked.
        val wantsNames: ((String) -> Unit)? = { id: String -> if (id == started.session.id) assist.askNames() }
            .takeIf { asksForNames(started.captions, http = grant is HttpGrant, practice = practice) }
        terms?.wantsNames = wantsNames
        assist.whenFinished = {
            current.compareAndSet(assist, null)
            terms?.sessionEnded(started.session.id)
            // Its recording ended first: no token of it is asked again.
            if (recordingId != null && captionsOf != recordingId) terms?.recordingEnded(recordingId)
            if (terms != null && wantsNames != null && terms.wantsNames === wantsNames) terms.wantsNames = null
            // Captions turned on again for this session alone stop with it.
            finished()
        }
        // Until the server has answered the end, a captions token may still carry the names: Begin puts them back. A
        // session that goes on elsewhere is never answered: its recording's end confirms it.
        assist.whenServerEnded = { terms?.sessionEndConfirmed(started.session.id) }
        assist.whenClosed = { open -= assist }
        open += assist
        current.value = assist
        // Signed out at this very moment.
        if (person.get() != whose) {
            assist.end()
            return Start.NoRecording
        }
        assist.start()
        return Start.Started(assist)
    }

    /**
     * Whether a captions stream may ask a session for its names (pure, as the desktop's `asks_for_names`): only one beside
     * a recording (its start's [captions] an object; one that can never bring names never asks, each ask being a whole
     * new token with a new speech key), on the relay (in HTTP mode a token's `http` block is its connection's own, which
     * only its own refresh takes), and never a practice.
     */
    fun asksForNames(captions: kotlinx.serialization.json.JsonElement?, http: Boolean, practice: Boolean): Boolean =
        captions is kotlinx.serialization.json.JsonObject && !http && !practice

    /** Ends this phone's session, if one runs (the recording goes on). */
    fun end() {
        current.value?.end()
    }

    /** Counts who was here ([personLeft]): what somebody asked for is not for whoever comes after them. */
    private val person = java.util.concurrent.atomic.AtomicInteger()
    val whose: Int get() = person.get()

    /**
     * The person signs out, or somebody else signs in over them, perhaps in the middle of a call. In this order: a start that
     * is on its way finds them gone and ends itself, the preps that waited for a call let go, and their session ends at once.
     * What their server still has to hear of it goes with the key it began with ([needsItsKey]). The recording goes on, whoever
     * started it.
     */
    fun personLeft() {
        synchronized(arms) {
            person.incrementAndGet()
            disarm()
        }
        end()
    }

    /** The sessions whose end their server has not answered yet, and the requests to it that have no answer yet. */
    private val open: MutableSet<PhoneAssist> = java.util.concurrent.ConcurrentHashMap.newKeySet()
    private val unanswered = java.util.concurrent.atomic.AtomicInteger()

    private suspend fun <T> onItsWay(request: suspend () -> T): T {
        unanswered.incrementAndGet()
        try {
            return request()
        } finally {
            unanswered.decrementAndGet()
        }
    }

    /** Whether a session of this phone may still be open on its server: only the key it began with can end it there. */
    val needsItsKey: Boolean get() = open.isNotEmpty() || unanswered.get() > 0

    /** How long a start waits for the server's preps when it reads the arms again ([rearmFromServer]). */
    const val ARMS_READ_WAIT_MS = 3_000L

    /** How long a start waits in all, for the recording's session, the prep and the server's answer ([inTime]). */
    const val START_WITHIN_MS = 20_000L

    /** [START_WITHIN_MS] (tests shorten it). */
    internal var startWithinMs = START_WITHIN_MS

    /** Tests: forgets the session, the recording, its captions and the armed prep. */
    internal fun reset() {
        current.value = null
        open.clear()
        recording.value = null
        recordingUnderWay(null)
        captions = null
        captionsOf = null
        arms.value = emptyList()
        now = System::currentTimeMillis
        oneStart = Mutex()
        startWithinMs = START_WITHIN_MS
    }

    const val NOT_STARTED = "Call Assistant could not start. The recording goes on."

    /** `426 app_update_required` (contract 1.9.0-q). */
    const val UPDATE_APP = "Call Assistant needs the latest version of the app."

    /** A practice hears the microphone alone, so it never starts during a recording. */
    const val PRACTICE_DURING_RECORDING = "Practice starts when nothing is recording. Stop the recording first."

    /** `503 relay_unavailable` (contract 1.9.0-q). */
    const val RELAY_DOWN = "Call Assistant can't connect right now. Try again in a few minutes."
}
