package com.echoledger.mobile.net

import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.doubleOrNull
import kotlinx.serialization.json.longOrNull

/**
 * A Call Assistant session's names on the recording's AssemblyAI captions (V23-32, docs/API_ASSIST.md 1.9.0-w
 * "Captions that hear the prep's names"), as the desktop's stt/terms.rs does them:
 *
 * - The session's start and each token refresh carry `captions.assemblyai`: its `update` goes on every open AssemblyAI
 *   captions stream (the session's key terms, a turn silence of at least [TURN_SILENCE_MS]); its end sends its
 *   `restore` once. A refresh and the end go under one lock, so the restore is always the last frame.
 * - A stream notes, before it asks for its token ([listen]), whether a running session's names may be in that token.
 *   At its Begin ([Listener.begin]) it says the running session's update, or the restore of a session whose names its
 *   token may carry but that ended since (also one that started and ended before the stream began).
 * - A session's frames are the recording's beside it: only that recording's streams hear them or owe them, so the next
 *   recording's captions never say the last session's restore. An end the server never answered is noted until its
 *   recording ends ([recordingEnded]).
 * - Only the recording's AssemblyAI captions streams listen: dictation, practice, Soniox and other engines never do.
 * - Each stream gets its own model's turn silence (1.10.8 `turn_silence`, keyed by the `speech_model` in its grant's
 *   address), so a Fast English stream and a Universal-3.6 Pro one each get back exactly what their grant had.
 */
class AssistTerms {
    /**
     * A text frame for the streams of [recording] (the server's session of the recording beside the Call Assistant
     * session); [onBegin]: a running session's update, which a stream says at its Begin too. [silences]: its
     * `min_turn_silence` for each streaming model the server listed (1.10.8 `turn_silence`).
     */
    data class Frame(val text: String, val onBegin: Boolean, val recording: String? = null, val silences: Map<String, Long> = emptyMap()) {
        /** The frame as a stream of [model] says it: that model's own turn silence when listed, else the message's own. */
        fun textFor(model: String?): String {
            val silence = model?.let(silences::get) ?: return text
            val message = runCatching { kotlinx.serialization.json.Json.parseToJsonElement(text) }.getOrNull() as? JsonObject
                ?: return text
            return JsonObject(message + ("min_turn_silence" to JsonPrimitive(silence))).toString()
        }
    }

    private val lock = Any()

    /** The session whose names the captions hear, the recording beside it, and its restore while they do. */
    private var session: String? = null
    private var sessionRecording: String? = null
    private var restore: Frame? = null

    /** The last frame sent (tests), each recording's last frame with its number, and a new number for each frame. */
    private var frame: Frame? = null
    private val lastOf = HashMap<String?, Pair<Frame, Long>>()
    private var version = 0L

    /** The streams that began, in the order they did. */
    private val begun = LinkedHashSet<Listener>()

    /**
     * Sessions ended here whose end the server hasn't answered yet, with their recordings: a token of that recording
     * asked meanwhile still has their names.
     */
    private val ending = HashMap<String, String?>()

    /**
     * A captions stream began while session (the argument) ran with no names here yet (it started with no recording
     * beside it): a token refresh of that session brings them, and so its restore for its end.
     */
    @Volatile var wantsNames: ((String) -> Unit)? = null

    /** Runs between a refresh's check of its session and its send (tests: an end landing there). */
    @androidx.annotation.VisibleForTesting
    @Volatile
    internal var gap: (() -> Unit)? = null

    /**
     * One captions stream's ear for the session's names, on [recording]'s captions. [named]: a session's names were on
     * when its token was asked for; [listenedAt]: the frame number then.
     */
    inner class Listener internal constructor(internal val recording: String?, private val named: Boolean, private val listenedAt: Long) {
        private var seen = listenedAt
        private var send: ((String) -> Unit)? = null

        /** Its stream's AssemblyAI model (the `speech_model` in its grant's address), told at its Begin. */
        private var model: String? = null

        /** Stopped or broken: it never begins after. */
        private var closed = false

        /** The same note for another stream of the same token request (each stream says its own frames). */
        fun forSocket(): Listener = Listener(recording, named, listenedAt)

        /** What this stream owes at its Begin (null: nothing). */
        fun atBegin(): Frame? = synchronized(lock) { owed() }

        /**
         * The stream of [model] began: it says what it owes at once ([send], before any audio), then each frame as it
         * goes, each with [model]'s own turn silence ([Frame.textFor]). A session running with no names here yet is asked
         * for them ([wantsNames]). Nothing once [close]d.
         */
        fun begin(model: String? = null, send: (String) -> Unit) {
            val unnamed = synchronized(lock) {
                if (closed) return
                this.model = model
                owed()?.let { send(it.textFor(model)) }
                this.send = send
                begun += this
                session.takeIf { restore == null && sessionRecording == recording }
            }
            unnamed?.let { id -> wantsNames?.invoke(id) }
        }

        /** The stream stopped or broke: it hears no more, and never begins after. */
        fun close() = synchronized(lock) {
            closed = true
            begun -= this
            send = null
        }

        /**
         * Its recording's running session's update, or a restore its token may need: a frame of its recording came since
         * the note, or names were on.
         */
        private fun owed(): Frame? {
            val last = lastOf[recording]
            val came = last != null && last.second > seen
            seen = version
            val now = last?.first ?: return null
            return now.takeIf { it.onBegin || named || came }
        }

        internal fun heard(frame: Frame) {
            send?.invoke(frame.textFor(model))
            seen = version
        }
    }

    /**
     * The note a stream of [recording] takes before it asks for its token: a session's names may be in it while one
     * runs beside that recording, and while one there ended here but the server hasn't answered its end yet.
     */
    fun listen(recording: String? = null): Listener = synchronized(lock) {
        val named = lastOf[recording]?.first?.onBegin == true || ending.containsValue(recording)
        Listener(recording, named, listenedAt = version)
    }

    /** The last frame sent (tests). */
    fun frame(): Frame? = synchronized(lock) { frame }

    /**
     * Session [id] started beside [recording] with [captions] (its start's `captions`, null without a recording beside
     * it): its update goes out on that recording's streams. The last session's restore goes if its end never came, unless
     * these names replace it on the same recording. True when a frame went.
     */
    fun sessionStarted(id: String, captions: JsonElement?, recording: String? = null): Boolean = synchronized(lock) {
        val frames = framesOf(captions)
        val earlier = restore
        val earlierRecording = sessionRecording
        session = id
        sessionRecording = recording
        restore = frames?.second
        val back = earlier != null && (frames == null || earlierRecording != recording) &&
            apply(earlier.copy(recording = earlierRecording), always = true)
        val named = frames != null && apply(frames.first.copy(recording = recording))
        back || named
    }

    /** Session [id]'s token was refreshed with [captions]: its new names go out while it still runs. True when a frame went. */
    fun sessionRefreshed(id: String, captions: JsonElement?): Boolean {
        val frames = framesOf(captions) ?: return false
        return synchronized(lock) {
            // Also a session that started with no names (none beside it then): its end puts these back.
            if (session != id) return@synchronized false
            gap?.invoke()
            restore = frames.second
            apply(frames.first.copy(recording = sessionRecording))
        }
    }

    /**
     * Session [id] ended: its restore goes, once, after everything it sent. Until the server has answered its end
     * ([sessionEndConfirmed]) a new token may still carry its names. True when the restore went.
     */
    fun sessionEnded(id: String): Boolean = synchronized(lock) {
        if (session != id) return@synchronized false
        val recording = sessionRecording
        session = null
        sessionRecording = null
        ending[id] = recording
        val back = restore ?: return@synchronized false
        restore = null
        apply(back.copy(recording = recording), always = true)
    }

    /** The server answered session [id]'s end: its recording's tokens have the plain terms now. */
    fun sessionEndConfirmed(id: String) {
        synchronized(lock) { ending -= id }
    }

    /**
     * [recording] ended: no token of it is asked again, so the ends noted on it are over (also one the server was never
     * asked for: a session that goes on elsewhere), and its frames go.
     */
    fun recordingEnded(recording: String) {
        synchronized(lock) {
            ending.values.removeAll { it == recording }
            lastOf -= recording
        }
    }

    /**
     * [next] to every stream of its recording that began, unless it is what they heard last ([always]: a restore goes
     * anyway).
     */
    private fun apply(next: Frame, always: Boolean = false): Boolean {
        if (!always && next == lastOf[next.recording]?.first) return false
        version++
        frame = next
        lastOf[next.recording] = next to version
        begun.filter { it.recording == next.recording }.forEach { it.heard(next) }
        return true
    }

    companion object {
        /** The update's turn silence at least (the contract's 128 ms; a longer one the server chose stays). */
        const val TURN_SILENCE_MS = 128L

        /** The process's: the Call Assistant's sessions say their names, the recording's captions streams hear them. */
        @Volatile var shared: AssistTerms = AssistTerms()
            internal set

        /**
         * A reply's `captions.assemblyai` as the two text frames, the update and the restore; null without the block,
         * for another engine, or when either is not an `UpdateConfiguration` (nothing else is ever sent).
         */
        fun assemblyAiFrames(captions: JsonElement?): Pair<String, String>? {
            val block = (captions as? JsonObject)?.get("assemblyai") as? JsonObject ?: return null
            val update = block["update"] as? JsonObject ?: return null
            val restore = block["restore"] as? JsonObject ?: return null
            if (!configures(update) || !configures(restore)) return null
            val asked = (update["min_turn_silence"] as? JsonPrimitive)?.let { it.longOrNull ?: it.doubleOrNull?.toLong() } ?: 0L
            val named = JsonObject(update + ("min_turn_silence" to JsonPrimitive(maxOf(asked, TURN_SILENCE_MS))))
            return named.toString() to restore.toString()
        }

        /**
         * A reply's `captions.assemblyai` as the update and the restore frames ([assemblyAiFrames]), each with its turn
         * silence for every streaming model in `turn_silence` (1.10.8; the update's at least [TURN_SILENCE_MS], as its
         * own). A model listed without a value keeps the messages' own.
         */
        internal fun framesOf(captions: JsonElement?): Pair<Frame, Frame>? {
            val (update, restore) = assemblyAiFrames(captions) ?: return null
            val listed = ((captions as JsonObject)["assemblyai"] as JsonObject)["turn_silence"] as? JsonObject
            fun silences(kind: String, floor: Long): Map<String, Long> = listed.orEmpty().mapNotNull { (model, pair) ->
                val ms = ((pair as? JsonObject)?.get(kind) as? JsonPrimitive)?.let { it.longOrNull ?: it.doubleOrNull?.toLong() }
                ms?.takeIf { it >= 0 }?.let { model to maxOf(it, floor) }
            }.toMap()
            return Frame(update, onBegin = true, silences = silences("update", TURN_SILENCE_MS)) to
                Frame(restore, onBegin = false, silences = silences("restore", 0L))
        }

        /** The AssemblyAI model a captions stream's address names (its `speech_model`), or null. */
        fun modelOf(wsUrl: String?): String? = wsUrl?.substringAfter('?', "")?.split('&')
            ?.firstOrNull { it.substringBefore('=') == "speech_model" }
            ?.substringAfter('=')?.let { java.net.URLDecoder.decode(it, "UTF-8") }?.takeIf { it.isNotBlank() }

        private fun configures(frame: JsonObject): Boolean = (frame["type"] as? JsonPrimitive)?.content == "UpdateConfiguration"
    }
}
