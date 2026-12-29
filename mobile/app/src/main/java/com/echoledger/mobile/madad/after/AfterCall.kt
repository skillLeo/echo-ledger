package com.echoledger.mobile.madad.after

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

/**
 * What the owner of a call can do with it now: "What now?" and "Check" (docs/MADAD_API.md, AG-13). Every sentence comes from
 * the server in the app's language, [words] too, and every button is the [Press] it sends back: the phone has no rule of its own.
 */
@Serializable
data class CallPage(
    val call: Talk,
    /** none, who, waiting, ready, failed or sent. */
    val state: String = "none",
    /** Whether the app may ask "What now?" by itself. */
    val asks: Boolean = false,
    /** There is a price or a day in it. */
    @SerialName("has_price") val hasPrice: Boolean = false,
    /** The button that is best for this call: confirm, keep, or none of them. */
    val marked: String? = null,
    val because: String = "",
    val note: String = "",
    @SerialName("confirm_text") val confirmText: String = "",
    @SerialName("can_want") val canWant: Boolean = false,
    /** Its words, or their reading, are still to come: it is worth looking again. */
    val later: Boolean = false,
    /** While the page is made: 1, 2 or 3. */
    val step: Int? = null,
    val heard: List<Told> = emptyList(),
    /** Above [heard], while nobody has looked at all of it yet. */
    @SerialName("heard_note") val heardNote: String = "",
    val voices: List<Voice> = emptyList(),
    val page: String? = null,
    val check: Sheet? = null,
    val words: Map<String, String> = emptyMap()
) {
    @Serializable
    data class Talk(
        val id: String,
        val person: String = "",
        val project: String = "",
        @SerialName("project_id") val projectId: String = "",
        @SerialName("started_at") val startedAt: String? = null,
        @SerialName("duration_ms") val durationMs: Long? = null,
        /** A call that was recorded, not a file or a voice note that was brought in. */
        @SerialName("is_call") val isCall: Boolean = true
    )

    /** One voice of a recording that holds both on one track, with what it said first. */
    @Serializable
    data class Voice(val voice: String, val lines: List<Spoken> = emptyList())

    @Serializable
    data class Spoken(val words: String, val at: String = "")

    /** The page as it stands, with the question that is open. */
    @Serializable
    data class Sheet(
        /** The language the other person reads it in. */
        val language: String = "en",
        val title: String = "",
        val call: String = "",
        /** Only one side was recorded: every line needs its own tick. */
        val each: Boolean = false,
        val groups: List<Group> = emptyList(),
        val question: Question? = null,
        val out: List<LeftOut> = emptyList(),
        /** Lines that do not stand on the page yet. */
        val open: Int = 0,
        /** The page our user looks at; null while none can be made of what is ready. */
        val seen: String? = null,
        val send: Letter? = null,
        val units: Map<String, String> = emptyMap()
    )

    @Serializable
    data class Group(val title: String = "", val rows: List<Row> = emptyList())

    @Serializable
    data class Row(
        val id: String,
        val who: String = "",
        val about: String = "",
        val says: String = "",
        val small: List<String> = emptyList(),
        val means: String = "",
        val minute: String? = null,
        @SerialName("start_ms") val startMs: Long? = null,
        val ready: Boolean = true,
        /** Why it does not stand on the page yet. */
        val held: String = "",
        /** Its tick, where one is missing. */
        val tick: Press? = null,
        /** What else was said about it, for our user alone: it is on no page and in no message. */
        @SerialName("only_you") val onlyYou: List<String> = emptyList(),
        /** Something free stands there as it was said: the press that says it is in the price, or the one that brings the words back. */
        val gift: Press? = null,
        val edit: Edit? = null
    )

    /** What can be typed for a line. */
    @Serializable
    data class Edit(
        val label: Map<String, String> = emptyMap(),
        val text: Map<String, String> = emptyMap(),
        val money: String = "",
        val unit: String = "",
        val percent: String = "",
        val date: String = "",
        val time: String = "",
        val has: List<String> = emptyList(),
        /** me or them, for a task alone. */
        val who: String? = null,
        val quote: String = "",
        /** Our user wrote it, so nobody asks why it changes. */
        val mine: Boolean = false
    )

    @Serializable
    data class Question(
        val count: String = "",
        val id: String = "",
        val title: String = "",
        val quote: String = "",
        val parts: List<Part> = emptyList(),
        val presses: List<Press> = emptyList(),
        /** Another day is typed for it. */
        val day: Press? = null,
        val edit: Boolean = false,
        /** Who they talked to is asked: a name is typed. */
        val person: Boolean = false
    )

    @Serializable
    data class Part(val asks: String = "", val says: String = "")

    @Serializable
    data class LeftOut(val id: String, val name: String = "")

    /** The message beside the link, before the page is made. */
    @Serializable
    data class Letter(val message: String = "", val means: String = "", @SerialName("lock_text") val lockText: String = "")
}

/** A name and its value. The value is empty while two ears do not agree. */
@Serializable
data class Told(val name: String = "", val value: String = "")

/** A button as the server gives it: its words, and what is sent back. */
@Serializable
data class Press(val text: String = "", val `do`: String = "", val id: String = "", val with: JsonObject = JsonObject(emptyMap()))

/** "Send": the page is made, and everybody who answers it. */
@Serializable
data class SendPage(
    val page: String,
    /** send, waiting, late, over or ended. */
    val state: String = "send",
    val title: String = "",
    val text: String = "",
    val seen: String = "",
    val language: String = "en",
    val message: String = "",
    val means: String = "",
    val people: List<Person> = emptyList(),
    val words: Map<String, String> = emptyMap()
) {
    @Serializable
    data class Person(
        val id: String,
        val name: String = "",
        val first: String = "",
        @SerialName("lock_text") val lockText: String = "",
        val happened: List<String> = emptyList(),
        val answer: String? = null,
        /** press: did you press Send there? reminder: a friendly word. */
        val asks: String? = null,
        val reminder: String = "",
        @SerialName("reminder_means") val reminderMeans: String = "",
        val later: String = "",
        /** Their link went out by WhatsApp, not by a mail or another app. */
        @SerialName("by_whatsapp") val byWhatsapp: Boolean = true
    )
}

/** What the phone opens after a press: [open] is a chat in WhatsApp, [text] the message with its link. */
@Serializable
data class Sent(val open: String? = null, val text: String = "", val to: String = "")

/** The answer of the other person. */
@Serializable
data class AnswerPage(
    val page: String,
    /** changes, no, waiting, agreed, ended or draft. */
    val screen: String,
    val version: Int = 1,
    val seen: String = "",
    val project: String = "",
    @SerialName("project_id") val projectId: String = "",
    val recording: String? = null,
    val person: String = "",
    val at: String = "",
    val title: String = "",
    val text: String = "",
    /** Everything accepted as it was asked is agreed at once. */
    @SerialName("at_once") val atOnce: Boolean = false,
    /** The server writes a fair text to what was chosen. */
    val fair: Boolean = false,
    val changes: List<Change> = emptyList(),
    val lines: List<Told> = emptyList(),
    val late: Boolean = false,
    val words: Map<String, String> = emptyMap()
) {
    @Serializable
    data class Change(
        val id: String,
        val about: String = "",
        val why: String = "",
        val voice: String = "",
        val old: String = "",
        val new: String = "",
        val goes: Boolean = false,
        val also: List<String> = emptyList(),
        val does: List<String> = emptyList(),
        val call: List<Place> = emptyList(),
        val rules: List<Rule> = emptyList(),
        val ways: List<Way> = emptyList(),
        val fields: List<Field> = emptyList()
    )

    /** What was said in the call, for our user alone. */
    @Serializable
    data class Place(val text: String = "", val quote: String = "", @SerialName("start_ms") val startMs: Long? = null)

    /** One of our user's own rules. The other side never sees it. */
    @Serializable
    data class Rule(val text: String = "", val breaks: Boolean = false)

    @Serializable
    data class Way(val `do`: String, val text: String = "")

    @Serializable
    data class Field(val part: String, val name: String = "", val now: String = "")
}

/** A fair text to what was chosen, and what it says in the app's language. */
@Serializable
data class Fair(val note: String = "", val language: String = "en", val means: String = "")

/** A sentence of the server by its name; an older server without it leaves the place empty. */
internal fun Map<String, String>.say(key: String): String = this[key].orEmpty()
