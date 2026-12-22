package com.echoledger.mobile.ui.v2.assistant

import android.content.Context
import android.speech.tts.TextToSpeech
import android.speech.tts.UtteranceProgressListener
import com.echoledger.mobile.assist.PhoneAssist
import com.echoledger.mobile.assist.PracticeEvent
import com.echoledger.mobile.assist.PracticeMic
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.SendKind
import java.util.Locale
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/**
 * One practice on the phone (V23-24): its session ([assist], started with `practice: true` and no recording), its
 * microphone ([PracticeMic]) and the phone's voice reading each question ([TextToSpeech], Normal or Slower 0.85x, the
 * microphone held meanwhile). The first question is asked as soon as the relay is ready; the person's answer is done on
 * "I'm done" or after 4 s of quiet once they spoke. A recording that starts ends it. [opening]: a client or boss
 * meeting rehearses its opening first. [preparedAnswers]: Get ready's answers by their question, for a prepared
 * question's hint.
 */
class PracticeController(
    private val context: Context,
    private val api: ApiClient,
    val assist: PhoneAssist,
    private val opening: String?,
    private val preparedAnswers: Map<String, String>,
    /** The practice's language help (`urdu`, `roman_urdu`, `arabic`): Explain in Urdu says it. */
    val languageHelp: String = "urdu",
    /** A practice of chosen questions (Practice these again): how many; it ends after them. */
    private val limit: Int? = null,
    private val clock: () -> Long = android.os.SystemClock::elapsedRealtime
) {
    /** The chosen questions asked so far (a follow-up or a Try again is not one). */
    private var chosen = 0

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    private val state = MutableStateFlow(PracticeUi(phase = if (opening.isNullOrBlank()) PracticePhase.Starting else PracticePhase.Opening))
    val ui: StateFlow<PracticeUi> = state.asStateFlow()

    private val levelFlow = MutableStateFlow(0f)
    val level: StateFlow<Float> = levelFlow.asStateFlow()

    /** Read the questions slower (0.85x). */
    val slower = MutableStateFlow(false)

    private var tts: TextToSpeech? = null

    /** The phone's voice: starting, ready, or not on this phone (the question is shown only then). */
    @Volatile private var voice = Voice.Starting
    private var pendingRead: String? = null

    private enum class Voice { Starting, Ready, Missing }

    /** A partial was under way (its turn began before the question came, so it isn't the answer). */
    @Volatile private var turnOpen = false

    @Volatile private var openAtQuestion = false
    private var busyRetries = 0
    private var stopped = false
    private var mic: PracticeMic? = null

    /** The language the microphone was last asked to listen in (null: the person's own). */
    private var wanted: String? = null
    private var switching = 0
    private val jobs = mutableListOf<Job>()

    /** The chosen questions to practise again, as the end lists them. */
    fun againQuestions(): List<com.echoledger.mobile.assist.PracticeQuestion> = againQuestions(state.value.again, preparedAnswers)

    /** The opening line to rehearse, shown on the opening step. */
    val openingText: String? get() = opening?.takeIf { it.isNotBlank() }

    fun start() {
        tts = runCatching {
            TextToSpeech(context.applicationContext) { status ->
                scope.launch {
                    if (status == TextToSpeech.SUCCESS) voice = Voice.Ready else noVoice()
                    tts?.takeIf { voice == Voice.Ready }?.let { engine ->
                        if (engine.setLanguage(Locale.US) < TextToSpeech.LANG_AVAILABLE) engine.setLanguage(Locale.ENGLISH)
                        engine.setOnUtteranceProgressListener(listener)
                    }
                    pendingRead?.let {
                        pendingRead = null
                        read(it)
                    }
                }
            }
        }.getOrNull()
        if (tts == null) noVoice()
        mic = PracticeMic(
            context,
            api,
            assist.sessionId,
            onWords = { words -> scope.launch { heard(words) } },
            onTrouble = { trouble ->
                scope.launch {
                    // The practice's session ended: it ends here too, quietly.
                    if (trouble == PracticeMic.Trouble.Ended) end(PracticeEnd.Person) else state.update { Practice.trouble(it, trouble) }
                }
            },
            onLevel = { levelFlow.value = it }
        ).also { m -> scope.launch(Dispatchers.IO) { m.start() } }
        jobs += scope.launch { assist.practiceEvents.collect(::onPractice) }
        jobs += scope.launch { assist.messages.collect(::onMessage) }
        // The first question as soon as the relay is ready (a prepared question needs no model): within about 2 s.
        jobs += scope.launch {
            assist.features.filterNotNull().first()
            if (opening.isNullOrBlank()) next()
        }
        // A recording that starts ends the practice (it hears the microphone alone).
        jobs += scope.launch { RecordingService.live.collect { if (it.active) end(PracticeEnd.Recording) } }
        jobs += scope.launch {
            while (isActive) {
                delay(TICK_MS)
                when (val t = Practice.tick(state.value, clock())) {
                    Practice.Tick.Answered -> done()
                    is Practice.Tick.Shown -> state.value = t.ui
                    Practice.Tick.Nothing -> Unit
                }
            }
        }
    }

    private val listener = object : UtteranceProgressListener() {
        override fun onStart(utteranceId: String?) {
            mic?.hold(true)
        }

        override fun onDone(utteranceId: String?) {
            scope.launch { readingDone() }
        }

        // Stopped (Next question, Repeat): the microphone listens again all the same.
        override fun onStop(utteranceId: String?, interrupted: Boolean) {
            scope.launch { readingDone() }
        }

        @Deprecated("Deprecated in Java")
        override fun onError(utteranceId: String?) {
            scope.launch { readingDone() }
        }
    }

    /** The question is read (or can't be): the microphone listens again a moment later (no echo of the phone's voice). */
    private suspend fun readingDone() {
        delay(ECHO_TAIL_MS)
        mic?.hold(false)
        state.update { Practice.reading(it, false, clock()) }
    }

    /** This phone has no voice: the questions are shown only (a screen reader says them). */
    private fun noVoice() {
        voice = Voice.Missing
        state.update { it.copy(readAloud = false) }
    }

    /** Reads [text] aloud with the microphone held; without a voice on this phone, it is shown only. */
    private fun read(text: String) {
        val engine = tts
        if (engine == null || voice == Voice.Missing) {
            scope.launch { readingDone() }
            return
        }
        mic?.hold(true)
        if (voice == Voice.Starting) {
            pendingRead = text
            return
        }
        state.update { Practice.reading(it, true, clock()) }
        engine.setSpeechRate(if (slower.value) SLOWER else 1f)
        if (engine.speak(text, TextToSpeech.QUEUE_FLUSH, null, "practice-${clock()}") !=
            TextToSpeech.SUCCESS
        ) {
            scope.launch { readingDone() }
        }
    }

    private fun heard(words: PracticeMic.Words) {
        when (words) {
            is PracticeMic.Words.Partial -> {
                if (!turnOpen) turnOpen = true
                state.update { Practice.partial(it, words.text, clock()) }
                assist.caption(false, words.text, final = false)
            }

            is PracticeMic.Words.Final -> {
                val before = openAtQuestion
                openAtQuestion = false
                turnOpen = false
                state.update { Practice.final(it, words.text, clock(), begunBeforeQuestion = before) }
                val at = assist.sinceStart()
                val length = (words.endMs ?: 0) - (words.startMs ?: 0)
                assist.caption(false, words.text, final = true, startMs = (at - length.coerceAtLeast(0)).coerceAtLeast(0), endMs = at)
            }
        }
    }

    private fun onPractice(event: PracticeEvent) {
        when (event) {
            is PracticeEvent.Question -> {
                busyRetries = 0
                openAtQuestion = turnOpen
                val prepared = preparedAnswers[key(event.text)]
                if (limit != null && Practice.countsAsChosen(event)) chosen++
                val numbered = Practice.numbers(limit, chosen, event)
                state.update { Practice.question(it, numbered, prepared) }
                // The next question is answered in the person's own language again.
                listenIn(null)
                read(event.text)
            }

            is PracticeEvent.Feedback -> state.update { Practice.feedback(it, event) }

            is PracticeEvent.English -> {
                state.update { Practice.english(it, event) }
                // The try in English is heard in the person's own language again.
                listenIn(null)
            }

            is PracticeEvent.Done -> {
                state.update { Practice.done(it, event.asked) }
                stopListening()
                assist.end()
            }
        }
    }

    private fun onMessage(m: AssistMessage) {
        when (m) {
            is AssistMessage.SuggestionStart -> state.update { Practice.suggestionStart(it, m.suggestionId, m.turnId) }

            is AssistMessage.Token -> state.update { Practice.token(it, m.suggestionId, m.text) }

            is AssistMessage.SuggestionEnd -> state.update { Practice.suggestionEnd(it, m.suggestionId) }

            is AssistMessage.Error -> if (m.suggestionId ==
                null
            ) {
                refused(m.code, m.retry)
            } else {
                state.update { Practice.suggestionEnd(it, m.suggestionId) }
            }

            // A recording that started ends the session too: that is said, not a lost connection.
            AssistMessage.Ended -> if (!stopped) end(if (RecordingService.isRecording) PracticeEnd.Recording else PracticeEnd.Lost)

            else -> Unit
        }
    }

    /** The relay refused a practice step: a question still being written is asked again once it can be. */
    private fun refused(code: String, retry: Boolean) {
        if (code == "practice_busy" && retry && busyRetries < BUSY_RETRIES) {
            busyRetries++
            scope.launch {
                delay(BUSY_WAIT_MS)
                if (state.value.nextAsked) assist.practiceNext()
            }
            return
        }
        state.update { Practice.refused(it, code) }
    }

    /** Next question (also the first after the opening): stays in its place, waits for its question. */
    fun next() {
        val now = state.value
        if (now.nextAsked || now.phase == PracticePhase.Done || stopped) return
        // A practice of chosen questions asked them all: it ends here (the relay would go on with its own).
        if (Practice.finishedHere(limit, chosen)) {
            state.update { Practice.done(it, chosen) }
            stopListening()
            assist.end()
            return
        }
        tts?.stop()
        state.update(Practice::asking)
        assist.practiceNext()
    }

    /** "I'm done": feedback from a relay that gives it; else straight on to the next question. */
    fun done() {
        val now = state.value
        if (now.phase != PracticePhase.Question || now.waitingFeedback) return
        val q = now.question ?: return
        if (assist.practiceAnswered(q.questionId)) state.update { Practice.answered(it, feedback = true) } else next()
    }

    /** Try again: the same question (no model call). */
    fun retry() {
        if (!assist.practiceRetry()) return
        state.update(Practice::asking)
    }

    /**
     * "Say it in Urdu first": the next answer is in Urdu or Roman Urdu, then comes back in English. The microphone
     * listens in Urdu (with English in it) meanwhile: "Starting…" while it opens again; when it can't, it stops.
     */
    fun urduFirst() {
        state.update(Practice::urduFirst)
        listenIn(PracticeMic.URDU)
    }

    /** The microphone listens in [language] (null: the person's own); "Starting…" while it opens again. */
    private fun listenIn(language: String?) {
        val m = mic ?: return
        if (wanted == language || stopped) return
        wanted = language
        switching++
        state.update { Practice.starting(it, true) }
        scope.launch {
            try {
                withContext(Dispatchers.IO) { m.listenIn(language) }
            } finally {
                switching--
                if (switching == 0) state.update { Practice.starting(it, false) }
            }
        }
    }

    /** After an answer in Urdu: its English. */
    fun inEnglish() {
        val q = state.value.question ?: return
        if (assist.practiceInEnglish(q.questionId)) state.update { Practice.answered(it, feedback = true) }
    }

    /** Show a hint, Show more: the next step; a question with no hint asks for one first. */
    fun hintMore() {
        if (state.value.hintSource.isBlank()) askHint()
        state.update(Practice::hintMore)
    }

    /** Explain in Urdu: the hint's line that explains the question (the hint is asked for when none came). */
    fun explain() {
        state.update(Practice::explain)
        askHint()
    }

    /** Asks the relay for the question's hint (`help_now`) once, when none came with it. */
    private fun askHint() {
        if (!Practice.needsHint(state.value) || stopped) return
        state.update(Practice::hintAsked)
        assist.send(SendKind.HelpNow)
    }

    fun repeat() {
        state.value.question?.text?.let(::read)
    }

    fun setSlower(on: Boolean) {
        slower.value = on
    }

    /** Ends the practice ([why]: the person, a recording, the connection). */
    fun end(why: PracticeEnd = PracticeEnd.Person) {
        if (stopped) return
        state.update { Practice.ended(it, why) }
        stopListening()
        assist.end()
    }

    private fun stopListening() {
        if (stopped) return
        stopped = true
        tts?.stop()
        mic?.stop()
        mic = null
    }

    /** Lets go of everything (the screen left). */
    fun release() {
        end(PracticeEnd.Person)
        jobs.forEach { it.cancel() }
        runCatching { tts?.shutdown() }
        tts = null
        scope.cancel()
    }

    companion object {
        const val TICK_MS = 250L
        const val ECHO_TAIL_MS = 300L
        const val SLOWER = 0.85f
        const val BUSY_RETRIES = 3
        const val BUSY_WAIT_MS = 1_000L

        /** A question's text as Get ready's answers are looked up by. */
        fun key(question: String): String = question.trim().lowercase(Locale.ROOT)

        /** Get ready's prepared answers by their question. */
        fun preparedAnswers(prep: Prep?): Map<String, String> = prep?.build?.result?.questions.orEmpty()
            .filter { it.answer.isNotBlank() }
            .associate { key(it.q) to it.answer }

        /** The chosen questions' answers by their question (Practice these again). */
        fun preparedAnswers(questions: List<com.echoledger.mobile.assist.PracticeQuestion>): Map<String, String> =
            questions.filter { it.answer.isNotBlank() }.associate { key(it.q) to it.answer }

        /** The end's questions to practise again, as a practice of chosen questions asks them (their answers kept). */
        fun againQuestions(
            records: List<PracticeRecord>,
            answers: Map<String, String>
        ): List<com.echoledger.mobile.assist.PracticeQuestion> = records.map { r ->
            com.echoledger.mobile.assist.PracticeQuestion(
                r.text,
                r.feedback?.preparedAnswer?.takeIf { it.isNotBlank() } ?: answers[key(r.text)].orEmpty(),
                if (r.prepared) "prepared" else "likely"
            )
        }
    }
}
