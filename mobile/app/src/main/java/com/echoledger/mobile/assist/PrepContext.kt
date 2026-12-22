package com.echoledger.mobile.assist

import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assistant.Prep
import com.echoledger.mobile.ui.v2.assistant.PrepDocument
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.addJsonObject
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.put
import kotlinx.serialization.json.putJsonArray
import kotlinx.serialization.json.putJsonObject

/**
 * What a prep tells the relay (F2, as the desktop's `first_context` and `prepared_context`): the brief, Your preparation,
 * the documents and the project's memory, each within the relay's limits. Get ready (V23-22) fills the brief's empty
 * fields from what it understood, names Me, and says what the client asked for. A relay whose `ready.features` lists
 * `prep` reads Your preparation as `context_update.prep`; an older one reads it as the first document.
 */
class PrepContext(
    /** The first `context_update` (without settings): the brief, the documents and the project's memory. */
    val first: JsonObject,
    /** `context_update.prep` and the documents again without Your preparation, for a relay that lists `prep`; null before Get ready. */
    val prepared: JsonObject?,
    val meetingType: MeetingType?,
    /** The prep's own answer style, mode and language help, for the session's settings. */
    val hintLevel: String?,
    val mode: String?,
    val languageHelp: String?
) {
    override fun toString(): String = "PrepContext(prepared: ${prepared != null})"

    companion object {
        const val MAX_PACK_CHARS = 20_000
        const val MAX_PREPARED = 20
        const val MAX_PREPARED_Q_CHARS = 300
        const val MAX_PREPARED_ANSWER_CHARS = 1_500
        const val PACK_DOCUMENT_ID = "prep"
        const val PACK_DOCUMENT_TITLE = "Your preparation"
        const val MAX_DOCUMENTS = 20
        const val MAX_DOCUMENT_CHARS = 400_000
        const val MAX_DOCUMENT_TOKENS = 60_000L

        /** How long a start waits for its project's memory before it goes without. */
        const val PROJECT_READ_WAIT_MS = 3_000L

        private val HINT_LEVELS = setOf("keywords", "outline", "full", "natural")

        /** The prep as the relay reads it; [memory]: the project's brief and memory ([memory] of its workspace). */
        fun of(prep: Prep, memory: String? = null): PrepContext {
            val understood = prep.build?.takeIf { it.status == "ready" || it.status == "stale" }?.result?.raw
            fun orUnderstood(own: String, key: String) = if (own.isBlank()) understood?.let { lines(it, key) }.orEmpty() else own
            val first = buildJsonObject {
                putJsonObject("brief") {
                    put("meeting_type", prep.meetingType)
                    put("title", prep.title)
                    put("counterpart", prep.counterpart)
                    put("company", prep.company)
                    put("goals", orUnderstood(prep.goals, "asked"))
                    put("done", orUnderstood(prep.done, "done"))
                    put("not_done", orUnderstood(prep.notDone, "not_done"))
                    put("to_discuss", prep.toDiscuss)
                    put("instructions", prep.instructions)
                    put("me_name", prep.myName.trim())
                    put("client_expects", understood?.let { lines(it, "asked") }.orEmpty())
                }
                val documents = (listOfNotNull(packDocument(prep)) + documents(prep.documents)).take(MAX_DOCUMENTS)
                if (documents.isNotEmpty()) put("documents", JsonArray(documents))
                memory?.takeIf { it.isNotBlank() }?.let { put("memory", it) }
            }
            return PrepContext(
                first = first,
                prepared = prepared(prep),
                meetingType = meetingType(prep.meetingType),
                hintLevel = prep.hintLevel.takeIf { it in HINT_LEVELS },
                mode = prep.mode.ifBlank { null },
                languageHelp = prep.languageHelp.ifBlank { null }
            )
        }

        /** The prep's meeting type for the card. */
        fun meetingType(wire: String): MeetingType? = when (wire) {
            "interview" -> MeetingType.Interview
            "boss" -> MeetingType.Boss
            "existing_client" -> MeetingType.ExistingClient
            "new_client" -> MeetingType.NewClient
            "general" -> MeetingType.General
            else -> null
        }

        /** The project a start reads (F4): the prep's project, unless the person left it out. */
        fun readsProject(prep: Prep): String? =
            prep.projectId?.takeIf { it.matches(Regex("[A-Za-z0-9_-]{1,64}")) && prep.useProject != false }

        /** Your preparation as the first document, for a relay without `prep`: none before Get ready. */
        private fun packDocument(prep: Prep): JsonObject? {
            val build = prep.build?.takeIf { it.status == "ready" || it.status == "stale" } ?: return null
            val pack = build.pack?.trim()?.takeIf { it.isNotEmpty() } ?: return null
            return buildJsonObject {
                put("id", PACK_DOCUMENT_ID)
                put("title", PACK_DOCUMENT_TITLE)
                put("text", cut(pack, MAX_DOCUMENT_CHARS))
            }
        }

        /** `context_update.prep` and the documents without Your preparation; null before Get ready. */
        private fun prepared(prep: Prep): JsonObject? {
            val build = prep.build?.takeIf { it.status == "ready" || it.status == "stale" } ?: return null
            val pack = build.pack?.trim()?.takeIf { it.isNotEmpty() } ?: return null
            val result = build.result
            return buildJsonObject {
                putJsonObject("prep") {
                    put("pack", cut(pack, MAX_PACK_CHARS))
                    putJsonArray("questions") {
                        result?.questions.orEmpty()
                            .filter { it.q.isNotBlank() && it.answer.isNotBlank() }
                            .take(MAX_PREPARED)
                            .forEach { q ->
                                addJsonObject {
                                    put("q", cut(q.q, MAX_PREPARED_Q_CHARS))
                                    put("answer", cut(q.answer, MAX_PREPARED_ANSWER_CHARS))
                                    put("type", q.type)
                                }
                            }
                    }
                    put("opening", result?.opening.orEmpty())
                    put("intro", result?.intro.orEmpty())
                }
                put("documents", JsonArray(documents(prep.documents)))
            }
        }

        /**
         * The prep's documents that have text, within the relay's limits: at most [MAX_DOCUMENTS], each cut to
         * [MAX_DOCUMENT_CHARS], and only while all together stay within about [MAX_DOCUMENT_TOKENS] (the server's count,
         * else 4 characters a token), so `documents_too_large` is not met in the ordinary case.
         */
        fun documents(documents: List<PrepDocument>): List<JsonObject> {
            var tokens = 0L
            val kept = mutableListOf<JsonObject>()
            for (document in documents) {
                val text = document.text?.takeIf { it.isNotBlank() } ?: continue
                if (kept.size == MAX_DOCUMENTS) break
                val cut = cut(text, MAX_DOCUMENT_CHARS)
                val cost = when {
                    document.tokens != null && cut.length < text.length -> document.tokens * cut.length / text.length.coerceAtLeast(1)
                    document.tokens != null -> document.tokens
                    else -> (cut.length + 3L) / 4
                }
                if (tokens + cost > MAX_DOCUMENT_TOKENS) continue
                tokens += cost
                kept += buildJsonObject {
                    put("id", document.fileId)
                    put("title", document.name)
                    put("text", cut)
                }
            }
            return kept
        }

        /**
         * A client meeting's project as the relay's `memory` (F4): its brief's sections and its memory lines (pinned first,
         * as the server lists them), within 20,000 characters; null when the project has neither.
         */
        fun memory(workspace: JsonElement?): String? {
            val top = workspace as? JsonObject ?: return null
            val data = (top["data"] as? JsonObject) ?: top
            val lines = mutableListOf<String>()
            ((data["brief"] as? JsonObject)?.get("sections") as? JsonObject)?.forEach { (key, value) ->
                val label = key.replace('_', ' ')
                when (value) {
                    is JsonPrimitive -> value.takeIf { it.isString }?.content?.trim()?.takeIf { it.isNotEmpty() }?.let {
                        lines +=
                            "$label: $it"
                    }

                    is JsonArray -> value.mapNotNull {
                        (it as? JsonPrimitive)?.takeIf { p -> p.isString }?.content?.trim()?.ifEmpty { null }
                    }
                        .takeIf { it.isNotEmpty() }?.let { lines += "$label: ${it.joinToString("; ")}" }

                    else -> Unit
                }
            }
            (data["memory"] as? JsonArray)?.forEach { line ->
                val o = line as? JsonObject ?: return@forEach
                val text = (o["text"] as? JsonPrimitive)?.contentOrNull?.trim()?.takeIf { it.isNotEmpty() } ?: return@forEach
                val kind = (o["kind"] as? JsonPrimitive)?.contentOrNull ?: "note"
                val day = (o["happened_on"] as? JsonPrimitive)?.contentOrNull?.takeIf { it.isNotEmpty() }
                lines += if (day != null) "$kind ($day): $text" else "$kind: $text"
            }
            return cut(lines.joinToString("\n"), MAX_PACK_CHARS).takeIf { it.isNotEmpty() }
        }

        /** One list of Get ready's result as plain lines: its strings, and a `not_done` item with its state, reason and date. */
        private fun lines(result: JsonObject, key: String): String {
            val all = result[key] as? JsonArray ?: return ""
            val lines = all.mapNotNull { value ->
                when (value) {
                    is JsonPrimitive -> value.contentOrNull?.trim()

                    is JsonObject -> {
                        fun part(k: String) = (value[k] as? JsonPrimitive)?.contentOrNull?.trim()?.takeIf { it.isNotEmpty() }
                        val details = listOf("status", "reason", "date").mapNotNull(::part)
                        part("item")?.let { if (details.isEmpty()) it else "$it (${details.joinToString(", ")})" }
                    }

                    else -> null
                }
            }.filter { it.isNotEmpty() }
            return cut(lines.joinToString("\n"), MAX_PACK_CHARS)
        }

        /** At most [most] characters (code points), never a half character. */
        fun cut(text: String, most: Int): String {
            if (text.codePointCount(0, text.length) <= most) return text
            return text.substring(0, text.offsetByCodePoints(0, most))
        }
    }
}
