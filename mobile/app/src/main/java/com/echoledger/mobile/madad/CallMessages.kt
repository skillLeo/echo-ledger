package com.echoledger.mobile.madad

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive

/*
 * What comes to the call screens while a call runs, with the names and shapes of docs/MADAD_CONTRACT.md 1.2.0; the
 * samples in docs/madad-samples are read by this file's tests. A field the phone does not use is left out here: a reader
 * ignores what it does not know. Texts, names and values are private and never go into a log or an error.
 *
 * Times are milliseconds on the recording's own clock. A place in a text is [from, to) in UTF-16 units, as Kotlin counts.
 */

/** Unknown fields are ignored. Unknown values stay as they came: [FactState.of] and [CallCard.known] say what they mean. */
internal val CallJson = Json { ignoreUnknownKeys = true }

/** "value" was not there at all: it was heard, but no engine could read it. Compared as an object, never by its text. */
internal val UNREADABLE: JsonElement = JsonPrimitive("unreadable")

@Serializable
data class CallMessage(
    val v: Int,
    val seq: Int,
    val type: String,
    val call: String,
    @SerialName("at_ms") val atMs: Long,
    val data: JsonElement = JsonNull
)

/** One sentence or turn of one side. Every message about a line carries the whole line; the one with the higher [rev] stays. */
@Serializable
data class CallLine(
    val id: String,
    /** "me", "them", or "both" when one microphone hears everybody. */
    val side: String,
    val n: Int = 0,
    val rev: Int,
    val state: String,
    @SerialName("start_ms") val startMs: Long,
    @SerialName("end_ms") val endMs: Long? = null,
    val lang: String? = null,
    /** Only without [lang]: what its side spoke when the line began. */
    @SerialName("side_lang") val sideLang: String? = null,
    val speaker: String? = null,
    /** Only a part of what was said: nothing in it is sure without a tap. */
    val cut: Boolean = false,
    val shown: Shown,
    val translation: Translation? = null,
    val facts: List<Fact>
) {
    val moving: Boolean get() = state == "moving"

    /** What is painted. While the line moves, the words after [stable] may still change. */
    @Serializable
    data class Shown(val text: String, val corrected: Boolean = false, val stable: Int? = null)

    /** Its place is there from the first message on, with an empty text until the first words come. */
    @Serializable
    data class Translation(
        val lang: String,
        val text: String,
        val state: String,
        val stable: Int? = null,
        val doubt: List<Doubt> = emptyList()
    )

    /** The translation says something else here than what was said. Without [factId] nobody said it at all. */
    @Serializable
    data class Doubt(val at: List<Int>, @SerialName("fact_id") val factId: String? = null)
}

/** A piece of a line that can hurt when it is wrong. In a moving line only [id], [kind], [state] and its places are there. */
@Serializable
data class Fact(
    val id: String,
    val kind: String,
    /** Null: listening again found that it was never said, so nothing is painted for it. */
    val value: JsonElement = UNREADABLE,
    val unit: String? = null,
    val per: String? = null,
    val state: String,
    @SerialName("in_shown") val inShown: List<Int>? = null,
    @SerialName("in_translation") val inTranslation: List<Int>? = null,
    /** The texts ("shown", "translation") in which the value itself does not stand; the place there covers what it changes. */
    val missing: List<String> = emptyList(),
    val sound: List<Long>? = null,
    val readings: List<Reading> = emptyList(),
    val question: Question? = null,
    val range: Range? = null,
    /** Only a name of the list of the person or project has one. */
    val ref: String? = null
) {
    val look: FactState get() = FactState.of(state)
    val neverSaid: Boolean get() = value === JsonNull

    /** Every value that was heard, in the order it came. A tap on one sends its place in the list. */
    @Serializable
    data class Reading(
        val value: JsonElement = UNREADABLE,
        val unit: String? = null,
        val kind: String? = null,
        val text: String,
        /** How many different engines heard it. */
        val ears: Int = 0
    )

    /** "4 to 5 thousand" is one range, not two prices: the fact [with] is its other end, and this one is its [end], "low" or "high". */
    @Serializable
    data class Range(val with: String, val end: String)

    /** The short question our user can ask, and what it means in their own language. */
    @Serializable
    data class Question(val lang: String, val text: String, val meaning: Words? = null)
}

/** How a fact is painted (section 5). A state this version does not know is painted like [HELD] and never used. */
enum class FactState(val wire: String) {
    HELD("held"),
    CLEAR("clear"),
    CHECKING("checking"),
    ASK("ask"),
    UNSURE("unsure"),
    NOT_CHECKED("not_checked");

    /** A red word with a red wavy line. */
    val red: Boolean get() = this == CHECKING || this == ASK || this == UNSURE

    companion object {
        fun of(wire: String): FactState = entries.firstOrNull { it.wire == wire } ?: HELD
    }
}

@Serializable
data class Words(val lang: String, val text: String)

/** A name in the three languages of the call screens. */
@Serializable
data class Names(val en: String, val ar: String, val ur: String) {
    fun of(language: String): String = when (language) {
        "ar" -> ar
        "ur" -> ur
        else -> en
    }
}

@Serializable
data class Topic(val id: String, val names: Names)

/** A value of a card or of the deal: a number with its unit as in a fact, or words ("Separate price") in [names]. */
@Serializable
data class CallValue(
    val kind: String,
    val value: JsonElement = UNREADABLE,
    val unit: String? = null,
    val per: String? = null,
    val names: Names? = null
)

/** What a card, a sentence or a point of the deal stands on: a line of this call, and the fact in it. */
@Serializable
data class Why(@SerialName("line_id") val lineId: String, @SerialName("fact_id") val factId: String? = null)

/** Where it was said or written. Which fields are there depends on [kind]; one of an unknown kind is not shown. */
@Serializable
data class Proof(
    val kind: String,
    @SerialName("line_id") val lineId: String? = null,
    @SerialName("fact_id") val factId: String? = null,
    @SerialName("recording_id") val recordingId: String? = null,
    @SerialName("start_ms") val startMs: Long? = null,
    @SerialName("end_ms") val endMs: Long? = null,
    @SerialName("said_by") val saidBy: String? = null,
    val quote: String? = null,
    @SerialName("quote_lang") val quoteLang: String? = null,
    /** Date and time with its offset. */
    val at: String? = null,
    val playable: Boolean = false,
    @SerialName("file_id") val fileId: String? = null,
    val name: String? = null,
    val page: Int? = null,
    val text: String? = null,
    val country: String? = null,
    val date: String? = null,
    val names: Names? = null,
    val source: String? = null,
    val url: String? = null,
    val title: String? = null,
    val place: String? = null,
    @SerialName("checked_at") val checkedAt: String? = null
)

/** One card at a time. The screen writes the words from [titleKey] and [vars]; no ready sentence comes with it. */
@Serializable
data class CallCard(
    val id: String,
    val check: Int,
    val level: String,
    @SerialName("title_key") val titleKey: String,
    val topic: Topic? = null,
    val vars: JsonObject = JsonObject(emptyMap()),
    val proof: List<Proof> = emptyList(),
    val why: Why? = null,
    /** It holds a private rule: never in a window that is being shared. */
    @SerialName("private") val isPrivate: Boolean = false
) {
    /** A card of an unknown check, or under a title that is not its own, is not shown. */
    val known: Boolean get() = titleKey in TITLES[check].orEmpty()

    /** It tells of a private rule. Asked here and not only of [isPrivate]: one that forgot the mark is no less private. */
    val ofRule: Boolean get() = isPrivate || check == CHECK_RULE || proof.any { it.kind == "rule" }

    companion object {
        private val TITLES = mapOf(
            1 to setOf("check.price_changed", "check.deal_changed"),
            2 to setOf("check.changed_in_call"),
            3 to setOf("check.extra_work"),
            4 to setOf("check.day_off"),
            5 to setOf("check.promise"),
            6 to setOf("check.your_rule"),
            7 to setOf("check.not_sure"),
            8 to setOf("check.other_words"),
            9 to setOf("check.both_yes")
        )
    }
}

/** One sentence to say, whole and already checked; it never changes on the screen. [note] is a hint for our user only. */
@Serializable
data class Say(
    val id: String,
    val purpose: String? = null,
    val lang: String? = null,
    val text: String? = null,
    val meaning: Words? = null,
    val note: Words? = null,
    val sources: List<Proof> = emptyList(),
    @SerialName("card_id") val cardId: String? = null,
    /** What was missed: at most three, each with the line it stands on. */
    val points: List<Point> = emptyList()
) {
    @Serializable
    data class Point(@SerialName("line_id") val lineId: String, val text: String)
}

/** The deal of this call. Each message carries all its points. */
@Serializable
data class Agreed(val state: String = "none", @SerialName("agreed_at") val agreedAt: String? = null, val items: List<Item> = emptyList()) {
    /** [deal] is what both said yes to, [offer] what one side says now; neither: not said yet. */
    @Serializable
    data class Item(val id: String, val version: Int = 1, val topic: Topic, val deal: Deal? = null, val offer: Offer? = null)

    @Serializable
    data class Deal(val value: CallValue, val proof: List<Proof> = emptyList())

    @Serializable
    data class Offer(val value: CallValue, val by: String, val state: String, val proof: List<Proof> = emptyList())
}

/** The state of the call. Each one carries everything that is known and replaces the one before. */
@Serializable
data class CallState(
    /** before, live, paused, after or ended. */
    val state: String,
    /** on, reconnecting or off. */
    val captions: String = "on",
    /** on, paused or off. */
    val checks: String = "on",
    /** Beside paused. used_up: this call has had as many checks as it may. language: its language is not open yet. */
    @SerialName("checks_why") val checksWhy: String? = null,
    /** Whether anybody can write a sentence to say: on or off. */
    val sentences: String = "on",
    /** used_up beside off: this call has had as many suggested answers as it may. */
    @SerialName("sentences_why") val sentencesWhy: String? = null,
    /** Off while not every problem would be found: no model looks at the lines, or a check is off for this person. */
    val looks: String = "on",
    /** The time of day at this message. */
    val wall: String? = null,
    /** captions, needed or every_line. */
    val level: String = "needed",
    val sides: Sides,
    /** Whose file the call is about, once our user has picked one. */
    @SerialName("file_id") val fileId: String? = null,
    val pack: Pack? = null,
    val app: String? = null,
    @SerialName("message_key") val messageKey: String? = null
) {
    /** The checks of this call are used up, and it still runs. */
    val checksUsedUp get() = checks == "paused" && checksWhy == "used_up" && (state == "live" || state == "paused")

    /** The language of this call is not open yet, and it still runs: no checks and no translation of its captions. */
    val notReady get() = checks == "paused" && checksWhy == "language" && (state == "live" || state == "paused")

    /** The suggested answers of this call are used up, and it still runs. */
    val usedUp get() = sentences == "off" && sentencesWhy == "used_up" && (state == "live" || state == "paused")

    @Serializable
    data class Sides(val me: Side, val them: Side)

    @Serializable
    data class Side(val lang: String, val name: String? = null, val tz: String? = null, val country: String? = null)

    /** How much of the person's file the checks have: only with a ready one a screen may say that there is nothing to fix. */
    @Serializable
    data class Pack(val state: String, val read: Int = 0, val of: Int = 0)
}
