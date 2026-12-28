package com.echoledger.mobile.madad.people

import androidx.annotation.StringRes
import com.echoledger.mobile.R
import com.echoledger.mobile.madad.CallCard
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.NotPairedException
import java.io.IOException
import java.util.Locale
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/*
 * What "Teach Madad" gets from the server (docs/MADAD_API.md, "MM-15", "MM-15b", "MM-15c"). As on a person's page, names,
 * lines and sums are private and stand on the open page only: no data classes, whose text would say everything.
 */

/** `GET /api/madad/projects/{project}/sources`: what the file was taught from, the newest first. */
@Serializable
class SourcesAnswer(val data: List<SourceRow> = emptyList(), val meta: Meta = Meta()) {
    /** How many there are in all; the answer has the newest of them. */
    @Serializable
    class Meta(val total: Int = 0)

    val reading: Boolean get() = data.any { it.state == SourceRow.READING }

    /** Everything is read or cannot be; nothing is said while that is not known of each one. */
    val allRead: Boolean
        get() = data.any { it.state == SourceRow.READ } && data.none { it.state == null || it.state == SourceRow.READING } &&
            meta.total <= data.size
}

/** One call, voice note, document or pasted text. */
@Serializable
class SourceRow(
    val id: String,
    val name: String? = null,
    /** call, voice_note, document or text. */
    val kind: String,
    val pages: Int? = null,
    val at: String? = null,
    val ms: Long? = null,
    /** read, reading or unread; null when nobody has begun to read it, and then no word stands there. */
    val state: String? = null
) {
    companion object {
        const val READ = "read"
        const val READING = "reading"
        const val UNREAD = "unread"
    }
}

/** How many calls, how long they are and what reading them costs. */
@Serializable
class OldPrice(val calls: Int = 0, val minutes: Int = 0, val usd: Double = 0.0)

/** `GET /api/madad/projects/{project}/old-calls`; every other answer about them is the whole state too. */
@Serializable
class OldCallsAnswer(val data: OldCalls)

@Serializable
class OldCalls(
    /** Every call that nobody read. */
    val price: OldPrice = OldPrice(),
    /** What one yes can be for now: the newest ones that the month's credits still pay. Only this stands on the button. */
    val offer: OldPrice? = null,
    @SerialName("credits_left_usd") val creditsLeft: Double = 0.0,
    /** Recordings that were uploaded: nobody knows their day, so they are not read. */
    @SerialName("left_out") val leftOut: Int = 0,
    val done: Int = 0,
    val waiting: Int = 0,
    /** Calls wait that our user said yes to. One that ended just now waits too, and nobody was asked about that one. */
    val asked: Boolean = false,
    val failed: List<Failed> = emptyList(),
    /** What those that wait are waiting for (credits or ai), when it is not simply their turn. */
    @SerialName("waits_for") val waitsFor: String? = null,
    val questions: List<WhichVoice> = emptyList(),
    val off: Off? = null
) {
    /** [why]: refused (the assistant did not take the words) or try_again. */
    @Serializable
    class Failed(val why: String, val calls: Int = 0)

    /** Why nothing can be read at all now. */
    @Serializable
    class Off(val code: String)

    /** The recording that is asked about now. A voice without a line has nothing to know it by, so it is not asked. */
    val asks: WhichVoice? get() = questions.firstOrNull { one -> one.voices.size > 1 && one.voices.all { it.lines.isNotEmpty() } }
}

/** One recording with both voices on one microphone, and a few short lines of each voice to know one's own by. */
@Serializable
class WhichVoice(
    @SerialName("recording_id") val recordingId: String,
    val name: String? = null,
    val at: String? = null,
    /** It was read already and is read once more with the answer, for this. 0: it still waits, so the answer costs nothing. */
    val usd: Double = 0.0,
    val voices: List<Voice> = emptyList()
) {
    @Serializable
    class Voice(val voice: String, val lines: List<Heard> = emptyList())

    @Serializable
    class Heard(val text: String, val language: String? = null)
}

/**
 * `POST /api/madad/projects/{project}/try`: a card, "quiet" (looked at, nothing to say), "not_checked" (nobody could look) or
 * "off" (only a kind of warning that is turned off had something to say).
 */
@Serializable
class Tried(val answer: String, val card: CallCard? = null)

/** "$2.54": the same in every language. */
internal fun usd(sum: Double): String = String.format(Locale.ROOT, "$%.2f", sum)

/** Why something on this page did not work, by the server's own [code]; each has its words, and none of our user's. */
internal enum class WhyNot(@StringRes val line: Int, val code: String? = null) {
    Offline(R.string.md_pe_why_offline),
    Failed(R.string.md_pe_not_saved),
    Gone(R.string.md_pe_gone),
    ReadOnly(R.string.md_pe_read_only, "not_allowed"),
    NotChecked(R.string.md_pe_why_not_checked, "relay_unavailable"),
    KindOff(R.string.md_pe_why_kind_off),
    TooOften(R.string.md_pe_why_often, "rate_limited"),
    TurnedOff(R.string.md_pe_why_off, "turned_off"),
    NotInPlan(R.string.md_pe_why_plan, "feature_not_in_plan"),
    Paused(R.string.md_pe_why_paused, "budget_exhausted"),
    PriceChanged(R.string.md_pe_why_price, "price_changed"),
    Busy(R.string.md_pe_why_busy, "busy"),
    BeingRead(R.string.md_pe_why_being_read, "being_read"),
    NoSuchVoice(R.string.md_pe_why_voice, "no_such_voice"),
    NotesOff(R.string.md_pe_why_notes_off, "ai_notes_off"),
    NoReader(R.string.md_pe_why_ai, "ai_unavailable"),
    NoCredits(R.string.md_pe_why_credits, "ai_budget_reached"),
    StorageFull(R.string.md_pe_why_storage, "storage_full"),
    WrongFile(R.string.md_pe_why_kind),
    LargeFile(R.string.md_pe_why_large),
    ShutFile(R.string.md_pe_why_file);

    /** It can be over the next time, so the page asks again by itself. */
    val passes: Boolean get() = this == Offline || this == Failed || this == TooOften

    companion object {
        /** What a code of the server says; one that this version does not know is null. */
        fun of(code: String?): WhyNot? = code?.let { said -> entries.firstOrNull { it.code == said } }

        fun of(e: IOException): WhyNot = when (e) {
            is FileRefused -> e.why

            is ApiException -> of(e.code) ?: when (e.status) {
                403 -> ReadOnly
                404 -> Gone
                429 -> TooOften
                else -> Failed
            }

            is NotPairedException -> Failed

            else -> Offline
        }
    }
}

/** One file that was not taken; the page names it, this text does not. */
internal class FileRefused(val name: String, val why: WhyNot) : IOException("a file was not taken: $why")
