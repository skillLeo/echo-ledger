package com.echoledger.mobile.ui.v2.assistant

import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.doubleOrNull
import kotlinx.serialization.json.longOrNull

/**
 * A prep as the Get ready routes answer it (docs/API_ASSIST.md "Preps" and "Get ready", 1.9.0-t), read leniently: the
 * object itself or under `data`, a field the server left out at its default, `null` text as empty. What people wrote
 * and said never reaches a log ([toString] leaves the words out).
 */
data class Prep(
    val id: String,
    /** `interview` | `boss` | `existing_client` | `new_client` | `general`. */
    val meetingType: String = "general",
    val title: String = "",
    val counterpart: String = "",
    val company: String = "",
    val projectId: String? = null,
    val goals: String = "",
    val done: String = "",
    val notDone: String = "",
    val toDiscuss: String = "",
    val instructions: String = "",
    val hintLevel: String = "outline",
    val mode: String = "balanced",
    val languageHelp: String = "off",
    val scheduledAt: String? = null,
    /** Until when an armed prep waits for its call (the server's time). */
    val armedUntil: String? = null,
    /** `draft` | `scheduled` | `armed` | `done` | `cancelled`. */
    val status: String = "draft",
    val myName: String = "",
    val useProject: Boolean? = null,
    val items: List<PrepItem> = emptyList(),
    val build: PrepBuild? = null,
    val limits: PrepLimits? = null,
    val documents: List<PrepDocument> = emptyList(),
    /** When the prep or one of its bubbles last changed (1.10.2): an untitled draft's row says when it was saved. */
    val updatedAt: String? = null
) {
    override fun toString(): String = "Prep($id, $meetingType, $status, ${items.size} items, build ${build?.status})"

    companion object {
        /** One prep from an answer (the object itself or under `data`); null when it has no id. */
        fun of(answer: JsonElement?): Prep? {
            val o = answer.unwrapped() ?: return null
            val id = o.text("id") ?: return null
            if (id.isBlank()) return null
            return Prep(
                id = id,
                meetingType = o.text("meeting_type")?.ifBlank { null } ?: "general",
                title = o.text("title").orEmpty(),
                counterpart = o.text("counterpart").orEmpty(),
                company = o.text("company").orEmpty(),
                projectId = o.text("project_id")?.ifBlank { null },
                goals = o.text("goals").orEmpty(),
                done = o.text("done").orEmpty(),
                notDone = o.text("not_done").orEmpty(),
                toDiscuss = o.text("to_discuss").orEmpty(),
                instructions = o.text("instructions").orEmpty(),
                hintLevel = o.text("hint_level")?.ifBlank { null } ?: "outline",
                mode = o.text("mode")?.ifBlank { null } ?: "balanced",
                languageHelp = o.text("language_help")?.ifBlank { null } ?: "off",
                scheduledAt = o.text("scheduled_at")?.ifBlank { null },
                armedUntil = o.text("armed_until")?.ifBlank { null },
                status = o.text("status")?.ifBlank { null } ?: "draft",
                myName = o.text("my_name").orEmpty(),
                useProject = o.flag("use_project"),
                items = o.array("items").mapNotNull { PrepItem.of(it) },
                build = (o["prep"] as? JsonObject)?.let(PrepBuild::of),
                limits = (o["limits"] as? JsonObject)?.let(PrepLimits::of),
                documents = o.array("documents").mapNotNull { PrepDocument.of(it) },
                updatedAt = o.text("updated_at")?.ifBlank { null }
            )
        }

        /** A list of preps: a bare array or under `data`; entries that can't be read are left out. */
        fun listFrom(answer: JsonElement?): List<Prep> = answer.listed().mapNotNull(::of)
    }
}

/** One bubble of a box (`items[]`): typed text, a file or photo, a voice note, the saved CV or the project. */
data class PrepItem(
    val id: String,
    val section: String,
    /** `text` | `file` | `voice` | `saved_cv` | `project`. */
    val kind: String,
    val name: String? = null,
    val mime: String? = null,
    val pages: Long? = null,
    val durationMs: Long? = null,
    /** `ready` | `reading` | `failed`. */
    val status: String = "ready",
    val error: String? = null,
    val edited: Boolean = false,
    val position: Long = 0,
    val text: String? = null
) {
    override fun toString(): String = "PrepItem($id, $section, $kind, $status)"

    companion object {
        fun of(answer: JsonElement?): PrepItem? {
            val o = answer.unwrapped() ?: return null
            val id = o.text("id")?.takeIf { it.isNotBlank() } ?: return null
            return PrepItem(
                id = id,
                section = o.text("section").orEmpty(),
                kind = o.text("kind").orEmpty(),
                name = o.text("name"),
                mime = o.text("mime"),
                pages = o.count("pages"),
                durationMs = o.count("duration_ms"),
                status = o.text("status")?.ifBlank { null } ?: "ready",
                error = o.text("error"),
                edited = o.flag("edited") == true,
                position = o.count("position") ?: 0,
                text = o.text("text")
            )
        }
    }
}

/** What Get ready made of the bubbles (`prep` of a prep): its state and, on the single read, its result and pack. */
data class PrepBuild(
    /** `none` | `building` | `ready` | `stale` | `failed`. */
    val status: String = "none",
    val tier: String? = null,
    val error: String? = null,
    val notice: String? = null,
    val correctionsLeft: Long? = null,
    val result: PrepResult? = null,
    /** What the live assistant reads: it goes to the relay, never to a screen. */
    val pack: String? = null
) {
    override fun toString(): String = "PrepBuild($status, $tier)"

    companion object {
        fun of(o: JsonObject) = PrepBuild(
            status = o.text("status")?.ifBlank { null } ?: "none",
            tier = o.text("tier")?.ifBlank { null },
            error = o.text("error"),
            notice = o.text("notice"),
            correctionsLeft = o.count("corrections_left"),
            result = (o["result"] as? JsonObject)?.let(PrepResult::of),
            pack = o.text("pack")
        )
    }
}

/** Get ready's result (every part optional: a part the server left out is not shown). */
data class PrepResult(
    val summary: String = "",
    val summaryEn: String = "",
    val gaps: List<String> = emptyList(),
    val questions: List<PreparedQuestion> = emptyList(),
    val stories: List<Story> = emptyList(),
    val intro: String = "",
    val opening: String = "",
    val asked: List<String> = emptyList(),
    val done: List<String> = emptyList(),
    val notDone: List<NotDone> = emptyList(),
    val askThem: List<String> = emptyList(),
    val missingInfo: List<MissingInfo> = emptyList(),
    /** The object as sent, for the relay's brief (its lists as lines). */
    val raw: JsonObject = JsonObject(emptyMap())
) {
    override fun toString(): String = "PrepResult(${questions.size} questions)"

    data class PreparedQuestion(val q: String, val answer: String, val type: String, val own: Boolean)

    data class Story(val title: String, val body: String)

    data class NotDone(val item: String, val details: List<String>)

    data class MissingInfo(val key: String, val question: String)

    companion object {
        fun of(o: JsonObject) = PrepResult(
            summary = o.text("summary").orEmpty().trim(),
            summaryEn = o.text("summary_en").orEmpty().trim(),
            gaps = o.lines("gaps"),
            questions = o.array("questions").mapNotNull { q ->
                val x = q as? JsonObject ?: return@mapNotNull null
                val asked = x.text("q")?.trim().orEmpty()
                if (asked.isEmpty()) {
                    null
                } else {
                    PreparedQuestion(asked, x.text("answer")?.trim().orEmpty(), x.text("type").orEmpty(), x.flag("own") == true)
                }
            },
            stories = o.array("stories").mapNotNull { s ->
                val x = s as? JsonObject ?: return@mapNotNull null
                val title = x.text("title")?.trim().orEmpty()
                if (title.isEmpty()) {
                    null
                } else {
                    Story(
                        title,
                        listOf("situation", "action", "result").mapNotNull {
                            x.text(it)?.trim()?.ifEmpty { null }
                        }.joinToString(" ")
                    )
                }
            },
            intro = o.text("intro").orEmpty().trim(),
            opening = o.text("opening").orEmpty().trim(),
            asked = o.lines("asked"),
            done = o.lines("done"),
            notDone = o.array("not_done").mapNotNull { n ->
                val x = n as? JsonObject ?: return@mapNotNull null
                val item = x.text("item")?.trim().orEmpty()
                if (item.isEmpty()) {
                    null
                } else {
                    NotDone(
                        item,
                        listOf("status", "reason", "date").mapNotNull {
                            x.text(it)?.trim()?.ifEmpty { null }
                        }
                    )
                }
            },
            askThem = o.lines("ask_them"),
            missingInfo = o.array("missing_info").mapNotNull { m ->
                val x = m as? JsonObject ?: return@mapNotNull null
                val question = x.text("question")?.trim().orEmpty()
                if (question.isEmpty()) null else MissingInfo(x.text("key").orEmpty().ifEmpty { question }, question)
            },
            raw = o
        )
    }
}

/** A project file attached to a prep; its `text` comes on the single read and goes to the relay, never to a screen. */
data class PrepDocument(val fileId: String, val name: String, val tokens: Long?, val text: String?) {
    override fun toString(): String = "PrepDocument($fileId, $tokens)"

    companion object {
        fun of(e: JsonElement): PrepDocument? {
            val o = e as? JsonObject ?: return null
            val id = (o.text("file_id") ?: o.text("id"))?.takeIf { it.isNotBlank() } ?: return null
            return PrepDocument(id, o.text("name").orEmpty(), o.count("tokens"), o.text("text"))
        }
    }
}

/**
 * The plan's limits for preps (a prep's `limits`, the entitlements' `limits.prep`): each only when the server sent it, so
 * a line it would fill is left out rather than guessed.
 */
data class PrepLimits(
    val files: Long? = null,
    val filesPerBox: Long? = null,
    val pages: Long? = null,
    val voiceNotes: Long? = null,
    val savedCvs: Long? = null,
    val voiceNotesMonth: Long? = null,
    val corrections: Long? = null,
    val fileMb: Long? = null,
    val photoMb: Long? = null,
    val voiceSeconds: Long? = null,
    val itemChars: Long? = null,
    val tiers: List<String>? = null,
    val defaultTier: String? = null,
    /**
     * The server puts spoken words into a field now, keeping nothing (`voice_words`, 1.10.2): the quick questions'
     * microphone shows only then. Absent (an older server): no.
     */
    val voiceWords: Boolean? = null
) {
    companion object {
        fun of(o: JsonObject) = PrepLimits(
            files = o.count("files"),
            filesPerBox = o.count("files_per_box"),
            pages = o.count("pages"),
            voiceNotes = o.count("voice_notes"),
            savedCvs = o.count("saved_cvs"),
            voiceNotesMonth = o.count("voice_notes_month"),
            corrections = o.count("corrections"),
            fileMb = o.count("file_mb"),
            photoMb = o.count("photo_mb"),
            voiceSeconds = o.count("voice_seconds"),
            itemChars = o.count("item_chars"),
            tiers = (o["tiers"] as? JsonArray)?.mapNotNull { (it as? JsonPrimitive)?.takeIf { p -> p.isString }?.content },
            defaultTier = o.text("default_tier"),
            voiceWords = o.flag("voice_words")
        )
    }
}

/** A saved CV ("My documents", `GET /api/assist/library`). */
data class LibraryFile(val id: String, val name: String, val status: String) {
    companion object {
        fun of(answer: JsonElement?): LibraryFile? {
            val o = answer.unwrapped() ?: return null
            val id = o.text("id")?.takeIf { it.isNotBlank() } ?: return null
            return LibraryFile(id, o.text("name").orEmpty(), o.text("status").orEmpty())
        }

        fun listFrom(answer: JsonElement?): List<LibraryFile> = answer.listed().mapNotNull { e ->
            val o = e as? JsonObject ?: return@mapNotNull null
            val id = o.text("id")?.takeIf { it.isNotBlank() } ?: return@mapNotNull null
            LibraryFile(id, o.text("name").orEmpty(), o.text("status").orEmpty())
        }
    }
}

/**
 * What the entitlements say of Call Assistant (V23-15: `limits.prep`, `limits.get_ready`, `limits.go_deeper` and
 * `call_assistant`); a part the server left out is null.
 */
data class AssistantPlan(
    val planKey: String? = null,
    val prepLimits: PrepLimits? = null,
    val tiers: List<String>? = null,
    val features: List<String>? = null,
    /** Call Assistant on calls is in the plan (`limits.assist_seconds.limit` above 0, or no limit); null: not said. */
    val liveInPlan: Boolean? = null,
    /** The month's Call Assistant seconds left on calls; null with no limit, or when not said. */
    val liveSecondsLeft: Long? = null
) {
    /** The plan says minutes are left this month (no limit, or some left). */
    val liveLeft: Boolean get() = liveInPlan == true && (liveSecondsLeft == null || liveSecondsLeft > 0)

    companion object {
        fun of(answer: JsonElement?): AssistantPlan {
            val o = answer as? JsonObject ?: return AssistantPlan()
            val limits = o["limits"] as? JsonObject
            val ca = o["call_assistant"] as? JsonObject
            // `{"limit": 900, "used": 180}` in seconds; `limit: 0` none in the plan, `limit: null` no limit.
            val live = limits?.get("assist_seconds") as? JsonObject
            val liveLimit = live?.count("limit")
            val unlimited = live != null && (live["limit"] == null || live["limit"] is JsonNull)
            return AssistantPlan(
                planKey = (o["plan"] as? JsonObject)?.text("key"),
                prepLimits = (limits?.get("prep") as? JsonObject)?.let(PrepLimits::of),
                tiers = (ca?.get("tiers") as? JsonArray)?.mapNotNull { (it as? JsonPrimitive)?.contentOrNull },
                features = (ca?.get("features") as? JsonArray)?.mapNotNull { (it as? JsonPrimitive)?.contentOrNull },
                liveInPlan = when {
                    unlimited -> true
                    liveLimit != null -> liveLimit > 0
                    else -> null
                },
                liveSecondsLeft = liveLimit?.takeIf { !unlimited }?.let { (it - (live?.count("used") ?: 0)).coerceAtLeast(0) }
            )
        }
    }
}

/** The object itself, or the object under `data`. */
internal fun JsonElement?.unwrapped(): JsonObject? {
    val o = this as? JsonObject ?: return null
    return (o["data"] as? JsonObject) ?: o
}

/** A bare array, or the array under `data`. */
internal fun JsonElement?.listed(): List<JsonElement> = when (this) {
    is JsonArray -> this
    is JsonObject -> (this["data"] as? JsonArray).orEmpty()
    else -> emptyList()
}

internal fun JsonObject.text(key: String): String? = (this[key] as? JsonPrimitive)?.takeUnless { it is JsonNull }?.contentOrNull

internal fun JsonObject.flag(key: String): Boolean? = (this[key] as? JsonPrimitive)?.takeUnless { it is JsonNull }?.booleanOrNull

/** A whole, non-negative count; a fraction is cut to its whole part, a negative or a word is none. */
internal fun JsonObject.count(key: String): Long? {
    val p = (this[key] as? JsonPrimitive)?.takeUnless { it is JsonNull || it.isString } ?: return null
    val n = p.longOrNull ?: p.doubleOrNull?.takeIf { it.isFinite() }?.toLong() ?: return null
    return n.takeIf { it >= 0 }
}

internal fun JsonObject.array(key: String): List<JsonElement> = (this[key] as? JsonArray).orEmpty()

/** A list of strings as trimmed, non-empty lines. */
internal fun JsonObject.lines(key: String): List<String> =
    array(key).mapNotNull { (it as? JsonPrimitive)?.takeIf { p -> p.isString }?.content?.trim()?.ifEmpty { null } }
