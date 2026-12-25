package com.echoledger.mobile.translate

import com.echoledger.mobile.data.LiveTranslateToken
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.buildJsonArray
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.longOrNull
import kotlinx.serialization.json.put
import okhttp3.Request

/** How fast Live Translate finishes a sentence (plan B1): a shorter wait after speech is faster but splits more. */
enum class SpeedPreset(val label: String, val endpointDelayMs: Int) {
    FASTEST("Fastest", 500),
    BALANCED("Balanced", 1_000),
    ACCURATE("Accurate", 1_500);

    companion object {
        fun of(name: String?): SpeedPreset = entries.firstOrNull { it.name.equals(name, ignoreCase = true) } ?: BALANCED
    }
}

/** One translated line: what was said (in its language) and its translation; [final] once Soniox has settled it. */
data class TranslatedLine(val original: String, val translation: String, val language: String?, val final: Boolean)

/** What Soniox sent back: settled tokens, the tokens still being heard, or an error / the end of the stream. */
data class SonioxReply(
    val finalOriginal: String = "",
    val finalTranslation: String = "",
    val partialOriginal: String = "",
    val partialTranslation: String = "",
    val language: String? = null,
    val endpoint: Boolean = false,
    val finished: Boolean = false,
    val errorCode: Int? = null,
    val errorMessage: String? = null
)

/**
 * Soniox's real-time protocol (soniox.com/docs, stt-rt v6): the first text frame is the configuration, then raw 16 kHz
 * mono PCM frames; each reply carries tokens, final or not, marked "original" or "translation"; `<end>` marks the end
 * of a sentence when endpoint detection is on. Pure, so it is tested without a network.
 */
object SonioxProtocol {
    const val SAMPLE_RATE = 16_000

    /** The token that closes a sentence (endpoint detection on). */
    const val END_TOKEN = "<end>"

    /**
     * The stream's opening request (MA-01): the key goes with the connection as `Authorization: Bearer`, never in a
     * message, as Soniox refuses a key sent only in the first message from 15 January 2027.
     */
    fun request(token: LiveTranslateToken): Request = Request.Builder()
        .url(token.websocketUrl)
        .header("Authorization", "Bearer ${token.apiKey}")
        .header("User-Agent", "EchoLedger-Android")
        .build()

    /** The first frame: the model, the audio format, the language hints and the translation; never the key ([request]). */
    fun config(token: LiveTranslateToken, speed: SpeedPreset): String = buildJsonObject {
        put("model", token.model)
        put("audio_format", "pcm_s16le")
        put("sample_rate", SAMPLE_RATE)
        put("num_channels", 1)
        if (token.languageHints.isNotEmpty()) {
            put(
                "language_hints",
                buildJsonArray {
                    token.languageHints.forEach { add(JsonPrimitive(it)) }
                }
            )
        }
        put("enable_endpoint_detection", true)
        put("max_endpoint_delay_ms", speed.endpointDelayMs)
        put(
            "translation",
            buildJsonObject {
                put("type", token.translation.type)
                put("target_language", token.translation.targetLanguage)
            }
        )
    }.toString()

    /** One reply frame; unknown fields are ignored, a broken frame is an error reply (never a crash). */
    fun parse(frame: String): SonioxReply {
        val json = runCatching { kotlinx.serialization.json.Json.parseToJsonElement(frame).jsonObject }.getOrNull()
            ?: return SonioxReply(errorCode = -1, errorMessage = "The translation service sent something that is not JSON.")
        val errorCode = (json["error_code"] as? JsonPrimitive)?.intOrNull
        if (errorCode != null) {
            return SonioxReply(errorCode = errorCode, errorMessage = (json["error_message"] as? JsonPrimitive)?.contentOrNull)
        }
        val tokens = (json["tokens"] as? JsonArray).orEmpty().mapNotNull { it as? JsonObject }
        val finalOriginal = StringBuilder()
        val finalTranslation = StringBuilder()
        val partialOriginal = StringBuilder()
        val partialTranslation = StringBuilder()
        var language: String? = null
        var endpoint = false
        for (t in tokens) {
            val text = t["text"]?.jsonPrimitive?.contentOrNull ?: continue
            if (text == END_TOKEN) {
                endpoint = true
                continue
            }
            val final = t["is_final"]?.jsonPrimitive?.booleanOrNull == true
            val translated = t["translation_status"]?.jsonPrimitive?.contentOrNull == "translation"
            if (!translated) t["language"]?.jsonPrimitive?.contentOrNull?.let { language = it }
            when {
                final && translated -> finalTranslation.append(text)
                final -> finalOriginal.append(text)
                translated -> partialTranslation.append(text)
                else -> partialOriginal.append(text)
            }
        }
        return SonioxReply(
            finalOriginal = finalOriginal.toString(),
            finalTranslation = finalTranslation.toString(),
            partialOriginal = partialOriginal.toString(),
            partialTranslation = partialTranslation.toString(),
            language = language,
            endpoint = endpoint,
            finished = (json["finished"] as? JsonPrimitive)?.booleanOrNull == true
        )
    }

    /** Holds an open stream while nobody speaks (Soniox ends one after 20 s without audio or this). */
    const val KEEPALIVE: String = """{"type":"keepalive"}"""

    /** The empty frame that tells Soniox the audio has ended (it then sends the last tokens and `finished`). */
    const val END_OF_AUDIO: String = ""
}

/**
 * One Soniox captions stream's lines (CA-A9: the fallback for a busy AssemblyAI), its replies read token by token in
 * order: settled words are kept until `<end>` closes the line exactly there, and the words after it start the next one.
 */
class SonioxLines {
    /** A line `<end>` (or the stream's end) closed, timed from the stream's start. */
    data class Line(val text: String, val startMs: Long?, val endMs: Long?)

    /**
     * One reply read: the lines it closed, the line now with its changing words when that changed (null: the same as
     * before), whether it was the stream's last, or its error.
     */
    data class Read(
        val finals: List<Line> = emptyList(),
        val partial: String? = null,
        val finished: Boolean = false,
        val errorCode: Int? = null,
        val errorMessage: String? = null
    )

    private val settled = StringBuilder()
    private var startMs: Long? = null
    private var endMs: Long? = null

    /** The line so far as last told, so the same one is never told twice. */
    private var shown = ""

    /** One reply's lines ([SonioxProtocol.parse] reads its error and its end; its tokens are read here in order). */
    fun take(frame: String): Read {
        val reply = SonioxProtocol.parse(frame)
        if (reply.errorCode != null) return Read(errorCode = reply.errorCode, errorMessage = reply.errorMessage)
        val tokens = runCatching {
            kotlinx.serialization.json.Json.parseToJsonElement(frame).jsonObject["tokens"] as? JsonArray
        }.getOrNull().orEmpty().mapNotNull { it as? JsonObject }
        val finals = mutableListOf<Line>()
        val changing = StringBuilder()
        for (token in tokens) {
            val text = (token["text"] as? JsonPrimitive)?.contentOrNull ?: continue
            if ((token["translation_status"] as? JsonPrimitive)?.contentOrNull == "translation") continue
            when {
                text == SonioxProtocol.END_TOKEN || text == FIN_TOKEN -> {
                    close(finals)
                    changing.clear()
                }

                (token["is_final"] as? JsonPrimitive)?.booleanOrNull == true -> {
                    settled.append(text)
                    startMs = startMs ?: (token["start_ms"] as? JsonPrimitive)?.longOrNull
                    endMs = (token["end_ms"] as? JsonPrimitive)?.longOrNull ?: endMs
                }

                else -> changing.append(text)
            }
        }
        if (reply.finished) {
            close(finals)
            changing.clear()
        }
        val now = (settled.toString() + changing).trim()
        val partial = now.takeIf { it.isNotEmpty() && it != shown }?.also { shown = it }
        return Read(finals, partial, reply.finished)
    }

    /** The line so far as a closed one (none without words); the next starts empty. */
    private fun close(into: MutableList<Line>) {
        val text = settled.toString().trim()
        val line = Line(text, startMs, endMs)
        settled.clear()
        startMs = null
        endMs = null
        shown = ""
        if (text.isNotEmpty()) into += line
    }

    private companion object {
        /** A finished manual finalization closes the line too. */
        const val FIN_TOKEN = "<fin>"
    }
}
