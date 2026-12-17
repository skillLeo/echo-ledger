package com.echoledger.mobile.core

import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.put

/**
 * A thumbs up or down, or a report, on an AI answer (`POST /api/v1/ai-feedback`): Ask's answers, the Live Assist card's
 * suggestions and its practice. Google Play asks apps that make content with AI to let people report it without
 * leaving the app. A rating sends no text; a report sends the answer's text (kept by the server for 90 days) and the
 * person's own note, never the transcript.
 */
object AiFeedback {
    /** Where the answer was shown. */
    enum class Surface(val wire: String) {
        Ask("ask"),
        LiveAssist("live_assist"),
        Practice("practice")
    }

    enum class Rating(val wire: String) {
        Up("up"),
        Down("down")
    }

    /** Why an answer is reported, in the order the sheet lists them. */
    enum class Reason(val wire: String) {
        Wrong("wrong"),
        Harmful("harmful"),
        Offensive("offensive"),
        Other("other")
    }

    /** The server's limits, in characters (code points: an emoji is one): longer text is cut here, never refused there. */
    const val NOTE_MAX = 500
    const val EXCERPT_MAX = 2000

    /** [text]'s first [max] characters, counted and cut by code points, so an emoji or other pair is never split. */
    fun cut(text: String, max: Int): String =
        if (text.codePointCount(0, text.length) <= max) text else text.substring(0, text.offsetByCodePoints(0, max))

    /** How sending feedback went: [Offline] when the phone couldn't reach the server, [Failed] when it said no. */
    enum class Outcome { Sent, Offline, Failed }

    /** One rating or one report: at least one of [rating] and [reason]. */
    data class Report(
        val surface: Surface,
        val rating: Rating? = null,
        val reason: Reason? = null,
        val note: String? = null,
        val excerpt: String? = null
    ) {
        init {
            require(rating != null || reason != null) { "A rating or a reason" }
        }

        /** Never the text itself: a log line says only what kind of feedback it was. */
        override fun toString(): String = "AiFeedback(${surface.wire}, rating: ${rating?.wire}, reason: ${reason?.wire}, note: ${note?.let {
            it.codePointCount(0, it.length)
        } ?: 0} chars, " +
            "excerpt: ${excerpt?.let { it.codePointCount(0, it.length) } ?: 0} chars)"
    }

    /** The request's JSON: empty text is left out, long text is cut to the server's limits. */
    fun body(report: Report): JsonObject = buildJsonObject {
        put("surface", report.surface.wire)
        report.rating?.let { put("rating", it.wire) }
        report.reason?.let { put("reason", it.wire) }
        report.note?.trim()?.takeIf { it.isNotEmpty() }?.let { put("note", cut(it, NOTE_MAX)) }
        report.excerpt?.trim()?.takeIf { it.isNotEmpty() }?.let { put("answer_excerpt", cut(it, EXCERPT_MAX)) }
        put("client", "android")
    }

    /**
     * Runs [send] and says how it went: an answer from the server that refused it (404 from an older server, 422) is
     * [Outcome.Failed]; no answer at all (no connection, a timeout) is [Outcome.Offline].
     */
    suspend fun attempt(send: suspend () -> Unit): Outcome = try {
        send()
        Outcome.Sent
    } catch (e: kotlinx.coroutines.CancellationException) {
        throw e
    } catch (e: com.echoledger.mobile.net.ApiException) {
        Outcome.Failed
    } catch (e: com.echoledger.mobile.net.NotPairedException) {
        Outcome.Failed
    } catch (e: java.io.IOException) {
        if (e.message == com.echoledger.mobile.net.EMPTY_ANSWER || e.message == com.echoledger.mobile.net.UNREADABLE_ANSWER) {
            Outcome.Failed
        } else {
            Outcome.Offline
        }
    } catch (e: Exception) {
        Outcome.Failed
    }

    /** The saved feedback's id from `201 {id}` (or `{"data": {"id"}}`), as text; null when the answer has none. */
    fun idOf(answer: JsonObject?): String? {
        val direct = answer?.get("id") as? JsonPrimitive
        val nested = (answer?.get("data") as? JsonObject)?.get("id") as? JsonPrimitive
        return (direct ?: nested)?.contentOrNull?.takeIf { it.isNotBlank() }
    }

    /** [idOf] for an answer's text. */
    fun idOf(text: String): String? = runCatching { com.echoledger.mobile.data.ApiJson.parseToJsonElement(text).jsonObject }
        .getOrNull()
        .let(::idOf)
}
