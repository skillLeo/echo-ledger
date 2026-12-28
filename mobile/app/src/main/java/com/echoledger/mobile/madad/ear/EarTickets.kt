package com.echoledger.mobile.madad.ear

import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.madad.relay.isNotOpen
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.SttCapacity
import java.io.IOException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.async
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeoutOrNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonObjectBuilder
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import kotlinx.serialization.json.putJsonObject

/** One side's languages: what it speaks (null: nobody knows yet), whether the person chose that, and what it is translated into. */
internal data class SideLanguages(val speaks: String?, val chosen: Boolean, val into: String)

/** The other people's words go into the language our user reads, our user's into the one they read. */
internal data class EarLanguages(val me: SideLanguages, val them: SideLanguages)

/**
 * The one place that asks for a call's streams. A translated call asks for streams that translate (`ear1` in
 * docs/MADAD_API.md), and without them at once for today's captions: a call never waits for its translation. The server
 * says when to ask for the translated ones again; until then nobody does, because each start takes a place at the engine.
 */
internal class EarTickets(
    /** `POST` [path] with this body. Throws what the server said ([ApiException]) or that nobody answered. */
    private val translated: suspend (body: JsonObject) -> SttTokenResponse,
    /**
     * Today's captions (`POST /api/stt/token`), from the second engine when that is asked for. Null: there are none, and
     * whoever was asked has told the person why. Throws [NotNow] when nobody said no.
     */
    private val plain: suspend (secondEngine: Boolean) -> SttTokenResponse?,
    /** A ticket that came too late for anybody: it costs nothing once the server knows. */
    private val unused: (SttTokenResponse) -> Unit,
    /** Where an answer that comes late is still waited for. */
    private val scope: CoroutineScope,
    private val steadyMs: () -> Long,
    /** Today's captions after an engine refused a stream as full: the server is told which one. */
    private val afterRefusal: suspend (refusedBy: String) -> SttTokenResponse? = { plain(false) }
) {
    /** What the call is translated into; null: it is not. Streams that are open stay as they are, the next ones have it. */
    @Volatile
    var languages: EarLanguages? = null
        set(value) {
            field = value
            askAfterMs = null
        }

    /**
     * The project of the call (its `file_id`): its names are heard better and are never translated. Streams that are open
     * stay as they are, the next ones have it.
     */
    @Volatile
    var project: String? = null

    @Volatile
    private var askAfterMs: Long? = null

    /** The streams given last translate. */
    @Volatile
    private var translate = false

    /** The server said `turned_off` for everybody: nobody asks for a translation again in this call. */
    @Volatile
    private var off = false

    /**
     * The last answer took the translation from this person, whose open streams still have it: they end at once, not when
     * their ticket does.
     */
    @Volatile
    var turnedOff = false
        private set

    /** Nobody answered, or the server is in trouble: to be asked again, and not sooner than in [againMs]. */
    class NotNow(val againMs: Long) : IOException("no streams right now")

    /**
     * Streams for the whole call. [everybody]: it has one track. Null: there are none. Throws [NotNow]. [refusedBy]: the
     * engine that refused the last ones as full; it has no room for translated ones either, so nobody asks for them.
     */
    suspend fun ask(everybody: Boolean, secondEngine: Boolean, refusedBy: String? = null): SttTokenResponse? {
        turnedOff = false
        if (refusedBy != null) return afterRefusal(refusedBy)?.also { translate = false }
        translating(everybody)?.let {
            translate = true
            return it
        }
        return plain(secondEngine)?.also { translate = false }
    }

    private suspend fun translating(everybody: Boolean): SttTokenResponse? {
        val languages = languages?.takeIf { !off && askAfterMs.let { it == null || it <= steadyMs() } } ?: return null
        // A failure is an answer here: thrown inside `async` it would end the whole scope.
        val asked = scope.async { runCatching { streams(languages, everybody) } }
        val answer = withTimeoutOrNull(LONGEST_WAIT_MS) { asked.await() }
        if (answer == null) {
            // It may still come, and then the server counts it.
            scope.launch { asked.await().getOrNull()?.let(unused) }
            return null
        }
        answer.exceptionOrNull()?.let {
            val isTurnedOff = (it as? ApiException)?.code == TURNED_OFF
            // Only the language of the call is not open: another one is asked for at once, the same one now and then.
            val isNotOpen = (it as? ApiException)?.isNotOpen() == true
            // The call may have got other languages since, and this answer is not about those.
            if (this.languages === languages) askAfterMs = steadyMs() + askAgainAfterMs(it)
            off = isTurnedOff && !isNotOpen
            turnedOff = isTurnedOff && translate
            return null
        }
        val token = answer.getOrThrow()
        if (usable(token)) return token
        unused(token)
        return null
    }

    /** A project the server does not have any more costs the call its names, never its translation. */
    private suspend fun streams(languages: EarLanguages, everybody: Boolean): SttTokenResponse {
        val project = project
        return try {
            translated(body(languages, everybody, project))
        } catch (e: ApiException) {
            if (project == null || e.code != NO_PROJECT) throw e
            translated(body(languages, everybody))
        }
    }

    companion object {
        fun path(session: String): String = "/api/madad/calls/$session/ear1"

        /** The call's captions wait this long for a translation, then they start without one. */
        const val LONGEST_WAIT_MS = 5_000L

        private const val TURNED_OFF = "turned_off"
        private const val NO_PROJECT = "client_not_found"

        /** After a no that names no time. */
        const val ASK_AGAIN_MS = 600_000L

        /** Whether this phone can open a stream with it. */
        fun usable(token: SttTokenResponse): Boolean = token.mode == "cloud" && token.grants.any { it.protocol in SttCapacity.STREAMS }

        /** How long after [error] the translated streams are asked for again: when the server says so, at once after no answer. */
        fun askAgainAfterMs(error: Throwable): Long = when (error) {
            is ApiException ->
                (error.body?.get("retry_after_ms") as? JsonPrimitive)?.content?.toLongOrNull()
                    ?: error.retryAfterSeconds?.times(1_000)
                    ?: ASK_AGAIN_MS

            is IOException -> 0

            else -> ASK_AGAIN_MS
        }

        /** What is asked for. One track with everybody on it is translated into what our user reads. */
        fun body(languages: EarLanguages, everybody: Boolean, project: String? = null): JsonObject = buildJsonObject {
            putJsonObject("sides") {
                if (everybody) {
                    putJsonObject(EarSide.ME.grant) { side(SideLanguages(null, false, languages.them.into)) }
                } else {
                    putJsonObject(EarSide.ME.grant) {
                        side(languages.me)
                        // For the server's switch for one language alone, never for the engine: a call can go on in another
                        // language than the one it is set to, and nobody listens for that on the phone.
                        put("speaks", "auto")
                    }
                    putJsonObject(EarSide.THEM.grant) { side(languages.them) }
                }
            }
            put("sample_rate", 16_000)
            put("reports_all", true)
            project?.let { put("file_id", it) }
        }

        private fun JsonObjectBuilder.side(of: SideLanguages) {
            put("language", of.speaks)
            put("into", of.into)
            // Only for a language the person chose does the engine keep to it. A guess would lose the other languages' words.
            if (of.chosen && of.speaks != null) put("chosen", true)
        }
    }
}
