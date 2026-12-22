package com.echoledger.mobile.assist

import android.content.Context
import android.graphics.Bitmap
import com.echoledger.mobile.ui.v2.assist.AssistAdapter
import com.echoledger.mobile.ui.v2.assist.ScreenRequest
import kotlinx.coroutines.CoroutineDispatcher
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.MainScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/**
 * Screen help's looks on the phone (V23-28, as the desktop's screen_help.rs does them), for this phone's session:
 *
 * - On only when the person turns it on, for this call ([setOn]); a new session starts with it off and nothing of the last.
 * - A picture only on a press of Look at screen or Look closer ([look]): Android's own screen-capture dialog asks every
 *   time ([capture]), EchoLedger's floating windows are off the screen for it, and nothing is taken in the background.
 * - Before it goes: a question naming a test or exam page is refused ([ScreenHelp.atTest]); a private app's black
 *   picture is refused ([ScreenHelp.looksPrivate]); the typed question is checked for a secret ([ScreenSecrets]), and
 *   the card asks "Send it anyway?" first. The phone can't read the picture's own words, so the first picture of each
 *   call asks whether to send a picture it couldn't check, and so does the first after that OK is [UNREAD_OK_MS] old
 *   (no "always").
 * - The call's end turns it off ([active] moving away from the session followed), a picture still on its way too.
 * - The last request (its question and picture) is kept in memory for [ScreenHelp.KEEP_LAST_FOR_MS], so the chips and
 *   Go deeper ask again about exactly it ([again]), a question alone too; then it is gone.
 * - Keep ([keep]) stores the last look's picture with the recording it was taken in, only while that recording runs.
 *
 * Its state is the card's ([state]); the answers themselves come through the session's messages.
 */
class ScreenLooks(
    /** Starts Android's dialog for one picture ([closer]: Look closer) for press number [press]; false when it couldn't be asked. */
    private val capture: (closer: Boolean, press: Int) -> Boolean,
    /** Stores a kept picture with its recording; false when it couldn't. */
    private val keeper: Keeper = Keeper { _, _ -> false },
    /** The recording running now (Keep goes only into it). */
    private val liveRecording: () -> String? = { null },
    private val clock: () -> Long = System::currentTimeMillis,
    private val scope: CoroutineScope = MainScope(),
    private val io: CoroutineDispatcher = Dispatchers.IO,
    /** The session running now (AssistHub.active): screen help goes off when it is no longer the one followed. */
    private val active: StateFlow<AssistAdapter?>? = null
) {

    /** Stores a kept look's picture with its recording. */
    fun interface Keeper {
        fun keep(look: Kept, recordingId: String): Boolean
    }

    /** A look to keep: its JPEG, when it was taken and where in its recording. */
    class Kept(val jpeg: ByteArray, val takenAtMs: Long, val offsetMs: Long) {
        override fun toString(): String = "Kept(<${jpeg.size} bytes>, $takenAtMs, $offsetMs)"
    }

    /** What the card asks before a request goes. */
    enum class Ask {
        /** The typed question seems to have a password or key in it. */
        Secret,

        /** The picture couldn't be checked for passwords or keys (the first look of each call, and once its OK is old). */
        Unread
    }

    /** One line about a look the phone itself refused or couldn't take. */
    enum class Line {
        /** The question names a test or exam page. */
        TestPage,

        /** The picture came out black: the app on screen keeps its screen private. */
        PrivateApp,

        /** No picture could be taken (or made small enough). */
        CaptureFailed,

        /** A look is already being taken or asked about. */
        Busy,

        /** Keep couldn't store the picture. */
        KeepFailed
    }

    /** The last look as its line says it: when, kept or not, and whether Keep can store it now. */
    data class Looked(val atMs: Long, val kept: Boolean, val keeping: Boolean, val canKeep: Boolean)

    data class State(
        /** Screen help is on for this call. */
        val on: Boolean = false,
        /** Android's dialog is up, or the picture is being made ready. */
        val capturing: Boolean = false,
        /** A request waits for the person's Send anyway or Don't send. */
        val ask: Ask? = null,
        /** The last request with a picture, while it is kept. */
        val looked: Looked? = null,
        /** The last request is kept: the chips and Go deeper can ask again about it. */
        val canAgain: Boolean = false,
        /** When the last request went (its answer's chips ask about it), while it is kept. */
        val lastAtMs: Long? = null,
        val line: Line? = null,
        /** A new number for each [line], so the same line said again is said again. */
        val lineSerial: Int = 0
    )

    private val _state = MutableStateFlow(State())
    val state: StateFlow<State> = _state.asStateFlow()

    /** A request ready to go: the question and the picture (none: a question alone), where it was taken, and how. */
    private class Request(
        val question: String,
        val frame: ScreenHelp.Encoded?,
        val recordingId: String?,
        val takenAtMs: Long,
        val offsetMs: Long
    )

    private val lock = Any()
    private var adapter: AssistAdapter? = null

    /** A press of Look at screen or Look closer ([closer]), numbered: its picture is used for it alone. */
    private class Press(val question: String, val closer: Boolean, val number: Int)

    /** The press waiting for its picture. */
    private var pressed: Press? = null
    private var presses = 0
    private var held: Request? = null
    private var last: Request? = null
    private var kept = false
    private var expiry: Job? = null

    /** When this call's OK to send a picture the phone couldn't check was given (null: none yet). */
    private var unreadOkAtMs: Long? = null

    /** A picture made ready, just before it is used (tests: what happens meanwhile). */
    @androidx.annotation.VisibleForTesting
    @Volatile
    internal var beforeUse: (() -> Unit)? = null

    init {
        // The call ended, or another took its place: screen help goes off, and a picture still coming finds no press.
        active?.let { sessions ->
            scope.launch {
                sessions.collect { now -> synchronized(lock) { if (adapter != null && now !== adapter) setOn(false) } }
            }
        }
    }

    /**
     * The card shows [session]'s screen help: a session other than the one followed starts with screen help off and
     * nothing of the last call (no picture, no question, no OK).
     */
    fun follow(session: AssistAdapter?) = synchronized(lock) {
        if (session === adapter) return@synchronized
        adapter = session
        reset()
    }

    /** Screen help on or off for this call (never on for a call that ended). Off forgets the last look and any question waiting. */
    fun setOn(on: Boolean) = synchronized(lock) {
        if (on && active != null && active.value !== adapter) return@synchronized
        if (!on) {
            pressed = null
            held = null
            forgetLast()
        }
        _state.update { it.copy(on = on, capturing = if (on) it.capturing else false, ask = if (on) it.ask else null) }
    }

    /**
     * Look at screen (or Look closer, [closer]): Android's dialog for one picture, with the typed [question]. Refused at
     * once for a test or exam page named in it.
     */
    fun look(question: String, closer: Boolean = false) {
        val number = synchronized(lock) {
            if (!_state.value.on || adapter == null) return
            if (pressed != null || held != null) return say(Line.Busy)
            if (ScreenHelp.atTest(question)) return say(Line.TestPage)
            val press = Press(question, closer, ++presses)
            pressed = press
            _state.update { it.copy(capturing = true, line = null) }
            press.number
        }
        if (!capture(closer, number)) {
            synchronized(lock) {
                if (pressed?.number != number) return
                pressed = null
                _state.update { it.copy(capturing = false) }
                say(Line.CaptureFailed)
            }
        }
    }

    /** A question without a picture: checked for a test page and a secret as a look is. */
    fun ask(question: String) = synchronized(lock) {
        if (!_state.value.on || adapter == null || question.isBlank()) return@synchronized
        if (pressed != null || held != null) return@synchronized say(Line.Busy)
        if (ScreenHelp.atTest(question)) return@synchronized say(Line.TestPage)
        decide(Request(question.trim().take(ScreenHelp.MAX_QUESTION), null, null, clock(), 0))
    }

    /**
     * The picture Android allowed (on the screenshot service's thread; [bitmap] is the caller's) for press number [press]
     * (null: the press waiting now): refused when it came out black, else made ready and sent, or asked about first.
     * False when that press no longer waits for it (a dialog accepted after its timeout and a new press) or it couldn't
     * be used.
     */
    fun captured(bitmap: Bitmap, recordingId: String?, offsetMs: Long, press: Int? = null): Boolean {
        val asked = synchronized(lock) { pressed }?.takeIf { press == null || it.number == press } ?: return false
        beforeUse?.invoke()
        val private = runCatching { privateApp(bitmap) }.getOrDefault(false)
        val frame = if (private) null else runCatching { ScreenHelp.encode(bitmap, asked.closer) }.getOrNull()
        synchronized(lock) {
            // Only for the press it was taken for: one cancelled meanwhile (or ended with its call) has no picture.
            if (pressed?.number != asked.number) return false
            pressed = null
            _state.update { it.copy(capturing = false) }
            when {
                private -> say(Line.PrivateApp)
                frame == null -> say(Line.CaptureFailed)
                else -> decide(Request(asked.question.trim().take(ScreenHelp.MAX_QUESTION), frame, recordingId, clock(), offsetMs))
            }
        }
        return frame != null
    }

    /**
     * What came of Android's dialog for press number [press] (null: the press waiting now) without a picture used:
     * cancelled says nothing, a failure says so. An earlier press's late answer changes nothing.
     */
    fun shotEnded(taken: Boolean, cancelled: Boolean, press: Int? = null) = synchronized(lock) {
        val waiting = pressed ?: return@synchronized
        if (press != null && waiting.number != press) return@synchronized
        pressed = null
        _state.update { it.copy(capturing = false) }
        if (!taken && !cancelled) say(Line.CaptureFailed)
    }

    /** Send anyway: the request asked about goes as it is (a picture the phone couldn't check: OK for [UNREAD_OK_MS]). */
    fun sendAnyway() = synchronized(lock) {
        val request = held ?: return@synchronized
        val asked = _state.value.ask
        held = null
        _state.update { it.copy(ask = null) }
        if (asked == Ask.Unread) unreadOkAtMs = clock()
        // After the question's check, a picture still unchecked is asked about too.
        if (asked == Ask.Secret && request.frame != null && !unreadOk()) {
            held = request
            _state.update { it.copy(ask = Ask.Unread) }
            return@synchronized
        }
        send(request)
    }

    /** Don't send: the request asked about is forgotten (its picture too). */
    fun dropLook() = synchronized(lock) {
        held = null
        _state.update { it.copy(ask = null) }
    }

    /** A chip or Go deeper on answer [of]: the last request asked again, with its own picture, never a new one. */
    fun again(kind: ScreenHelp.Again, of: String) = synchronized(lock) {
        val request = last ?: return@synchronized
        val session = adapter ?: return@synchronized
        if (!_state.value.on || pressed != null || held != null) return@synchronized
        session.screenHelp(
            ScreenRequest(
                ScreenHelp.againQuestion(request.question, kind),
                request.frame,
                deeper = kind == ScreenHelp.Again.Deeper,
                rewriteOf = of.takeIf { kind != ScreenHelp.Again.Deeper },
                again = kind
            )
        )
    }

    /** Look closer: the screen again in a larger picture (one more look), with the last look's question. */
    fun lookCloser() = look(synchronized(lock) { last?.question }.orEmpty(), closer = true)

    /** Keep: the last look's picture with the recording it was taken in, while that recording still runs. */
    fun keep() {
        val (request, recordingId) = synchronized(lock) {
            val request = last ?: return
            val id = request.recordingId ?: return
            if (request.frame == null || kept || _state.value.looked?.keeping == true) return
            // The recording stopped since the look: there is nothing to keep it with any more.
            if (liveRecording() != id) return _state.update { it.copy(looked = it.looked?.copy(canKeep = false)) }
            _state.update { it.copy(looked = it.looked?.copy(keeping = true)) }
            request to id
        }
        scope.launch {
            val frame = request.frame ?: return@launch
            val stored = withContext(io) {
                runCatching { keeper.keep(Kept(frame.jpeg, request.takenAtMs, request.offsetMs), recordingId) }.getOrDefault(false)
            }
            synchronized(lock) {
                if (last !== request) return@launch
                kept = stored
                _state.update { it.copy(looked = it.looked?.copy(kept = stored, keeping = false, canKeep = !stored)) }
                if (!stored) say(Line.KeepFailed)
            }
        }
    }

    /** The card closed after the call: everything of it goes. */
    fun forget() = synchronized(lock) {
        adapter = null
        reset()
    }

    /** The line the card shows for a look, a new one each time. */
    private fun say(line: Line) = _state.update { it.copy(line = line, lineSerial = it.lineSerial + 1) }

    /** Asks first for a secret in the question, then for a picture not checked this call; else it goes. */
    private fun decide(request: Request) {
        val ask = when {
            ScreenSecrets.looksSecret(request.question) -> Ask.Secret
            request.frame != null && !unreadOk() -> Ask.Unread
            else -> null
        }
        if (ask != null) {
            held = request
            _state.update { it.copy(ask = ask, line = null) }
        } else {
            send(request)
        }
    }

    /** This call's OK for a picture the phone couldn't check holds: given, and at most [UNREAD_OK_MS] ago. */
    private fun unreadOk(): Boolean = unreadOkAtMs?.let { clock() - it <= UNREAD_OK_MS } == true

    private fun send(request: Request) {
        val session = adapter ?: return
        if (!session.screenHelp(ScreenRequest(request.question, request.frame))) return
        forgetLast()
        last = request
        kept = false
        val looked = request.frame?.let {
            Looked(
                request.takenAtMs,
                kept = false,
                keeping = false,
                canKeep =
                    request.recordingId != null && liveRecording() == request.recordingId
            )
        }
        _state.update { it.copy(looked = looked, canAgain = true, lastAtMs = request.takenAtMs, line = null) }
        expiry = scope.launch {
            delay(ScreenHelp.KEEP_LAST_FOR_MS)
            synchronized(lock) { if (last === request) forgetLast() }
        }
    }

    /** The last request and its picture go from memory. */
    private fun forgetLast() {
        expiry?.cancel()
        expiry = null
        last = null
        kept = false
        _state.update { it.copy(looked = null, canAgain = false, lastAtMs = null) }
    }

    private fun reset() {
        pressed = null
        held = null
        forgetLast()
        unreadOkAtMs = null
        _state.value = State()
    }

    /** Whether the picture came out black as a private app's does (looked at small: it is the same black). */
    private fun privateApp(bitmap: Bitmap): Boolean {
        val scale = minOf(1.0, CHECK_WIDTH.toDouble() / bitmap.width.coerceAtLeast(1))
        val w = (bitmap.width * scale).toInt().coerceAtLeast(1)
        val h = (bitmap.height * scale).toInt().coerceAtLeast(1)
        val small = if (w == bitmap.width && h == bitmap.height) bitmap else Bitmap.createScaledBitmap(bitmap, w, h, false)
        try {
            val pixels = IntArray(w * h)
            small.getPixels(pixels, 0, w, 0, 0, w, h)
            return ScreenHelp.looksPrivate(pixels, w, h)
        } finally {
            if (small !== bitmap) small.recycle()
        }
    }

    companion object {
        /** The black check looks at the picture this wide. */
        private const val CHECK_WIDTH = 270

        /** An OK to send a picture the phone couldn't check holds this long; the first picture after asks again. */
        const val UNREAD_OK_MS = 10 * 60_000L

        @Volatile private var instance: ScreenLooks? = null

        /**
         * The process's screen help: pictures through the recording service ([com.echoledger.mobile.recording
         * .RecordingService.ACTION_SCREEN_LOOK]), kept looks with the running recording's screenshots, and off when
         * this phone's session ends ([AssistHub.active]).
         */
        fun shared(context: Context): ScreenLooks = instance ?: synchronized(this) {
            instance ?: create(context.applicationContext).also { instance = it }
        }

        /** The one made already, if any (the screenshot service hands it the picture). */
        fun current(): ScreenLooks? = instance

        @androidx.annotation.VisibleForTesting
        fun replace(looks: ScreenLooks?) {
            instance = looks
        }

        private fun create(app: Context): ScreenLooks {
            val looks = ScreenLooks(
                capture = { _, press ->
                    runCatching {
                        app.startService(
                            com.echoledger.mobile.recording.RecordingService.intent(
                                app,
                                com.echoledger.mobile.recording.RecordingService.ACTION_SCREEN_LOOK
                            ).putExtra(com.echoledger.mobile.recording.RecordingService.EXTRA_LOOK_PRESS, press)
                        )
                    }.isSuccess
                },
                keeper = { look, recordingId -> com.echoledger.mobile.screenshot.Screenshots.keepLook(app, look, recordingId) },
                liveRecording = { com.echoledger.mobile.recording.RecordingService.liveId },
                active = AssistHub.active
            )
            return looks
        }
    }
}
