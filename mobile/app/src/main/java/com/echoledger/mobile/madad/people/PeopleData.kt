package com.echoledger.mobile.madad.people

import com.echoledger.mobile.madad.CallValue
import com.echoledger.mobile.madad.Proof
import com.echoledger.mobile.madad.Topic
import java.text.Normalizer
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/*
 * What the server knows about everybody our user talks with (docs/MADAD_API.md, "MM-04b"). Names, quotes and values are
 * private: they stand on an open page and nowhere else, not in a log, an error or on the phone's disk. So these are no
 * data classes, whose text would say everything.
 */

/** `GET /api/madad/projects`: everybody, in the server's order. */
@Serializable
class PeopleAnswer(val projects: List<PersonRow> = emptyList(), val loose: Loose = Loose()) {
    /** Calls that are over and in no file. */
    @Serializable
    class Loose(val count: Int = 0)
}

/** Calls, notes and documents that were read, of all: fewer means that something is still read, or could not be. */
@Serializable
class ReadSoFar(val done: Int = 0, val of: Int = 0)

@Serializable
class PersonRow(
    val id: String,
    @SerialName("parent_id") val parentId: String? = null,
    val name: String,
    /** The label: client, supplier, developer, team, project, interview, or none. */
    val kind: String? = null,
    val calls: Int = 0,
    @SerialName("voice_notes") val voiceNotes: Int = 0,
    val documents: Int = 0,
    val agreed: Int = 0,
    val open: Int = 0,
    @SerialName("last_call_at") val lastCallAt: String? = null,
    @SerialName("next_call_at") val nextCallAt: String? = null,
    @SerialName("last_agreed") val lastAgreed: List<Fact> = emptyList(),
    @SerialName("to_settle") val toSettle: List<Fact> = emptyList()
) {
    /** What the other side or our user said yes to, and nobody said yet that it was heard right. */
    val waits: List<Fact> get() = toSettle.filter { it.what == Fact.YES_WAITS }
}

/** `GET /api/madad/projects/{project}`: one of them. */
@Serializable
class PersonAnswer(
    val project: Label,
    @SerialName("next_call_at") val nextCallAt: String? = null,
    @SerialName("last_call_at") val lastCallAt: String? = null,
    val read: ReadSoFar = ReadSoFar(),
    val counts: Counts = Counts(),
    val topics: List<Fact> = emptyList(),
    @SerialName("two_ways") val twoWays: List<TwoWays> = emptyList()
) {
    @Serializable
    class Label(val id: String, val name: String, val kind: String? = null)

    @Serializable
    class Counts(val calls: Int = 0, @SerialName("voice_notes") val voiceNotes: Int = 0, val documents: Int = 0)
}

/**
 * One fact: what stands on a topic ([state]), or what is still open about it ([what]). Which fields are there depends on
 * that; nothing that is missing is guessed.
 */
@Serializable
class Fact(
    val id: String,
    /** agreed, changed, unsure, cancelled, document, open, said or noted. */
    val state: String? = null,
    /** promise, yes_waits or offer; agreed in a list. */
    val what: String? = null,
    val topic: Topic? = null,
    /** Who named the value: me or them. */
    val by: String? = null,
    /** Who said yes to it, while the yes waits for our user. */
    @SerialName("yes_by") val yesBy: String? = null,
    val value: CallValue? = null,
    /** plus or included, only when it was said. */
    val tax: String? = null,
    val at: String? = null,
    /** The last day a promise fits. */
    val due: String? = null,
    val late: Boolean = false,
    val times: Int = 0,
    /** kept or broken: a promise that is over. */
    val outcome: String? = null,
    val proof: List<Proof> = emptyList(),
    /** The deal before this one, with its day. */
    val before: Before? = null,
    val open: List<Fact> = emptyList()
) {
    @Serializable
    class Before(val value: CallValue? = null, val tax: String? = null, val at: String? = null)

    /** Only what has a proof that this version can show is shown. */
    val proved: Boolean get() = proof.any { it.kind in PROOFS }

    /** "Right" is a question only while it can be heard wrong: not on a sure deal, nor on what our user wrote. */
    val asksRight: Boolean get() = (what ?: state) !in SURE

    val shownProofs: List<Proof> get() = proof.filter { it.kind in PROOFS }

    companion object {
        const val YES_WAITS = "yes_waits"
        const val PROMISE = "promise"
        const val OPEN = "open"

        /** The states of a deal; anything else is only known. */
        val DEALS = setOf("agreed", "changed", "unsure")

        private val SURE = setOf("agreed", "changed", "noted", "cancelled")

        private val PROOFS = setOf("call", "voice_note", "document", "user")
    }
}

/**
 * What two engines heard differently: "by 21 August", "by 25 August". It is no fact, and stands apart from all that is known
 * until our user says which of the [readings] is right.
 */
@Serializable
class TwoWays(
    val id: String,
    val topic: Topic? = null,
    /** Which question it is: prices, dates or answers. */
    val asks: String? = null,
    val readings: List<Reading> = emptyList(),
    /** Where it was said, and then the yes to it, when there was one. */
    val proof: List<Proof> = emptyList()
) {
    @Serializable
    class Reading(val quote: String, val value: CallValue? = null, val tax: String? = null, val due: String? = null)

    /** Two readings to choose from, and the place where they were said. */
    val whole: Boolean get() = readings.size == 2 && readings.all { it.quote.isNotBlank() } && proof.isNotEmpty()
}

/** `/speak` of a file: how Arabic and Urdu speak of our user ([me]) and of each of its people. Null: not said. */
@Serializable
class SpeakAnswer(val me: String? = null, val people: List<Person> = emptyList()) {
    @Serializable
    class Person(val name: String, @SerialName("spoken_to_as") val form: String? = null)

    companion object {
        const val HER = "her"
        const val HIM = "him"
    }
}

/** What our user says about a fact; the last three about what two engines heard differently. */
enum class Verdict(val wire: String) {
    Right("right"),
    Fix("fix"),
    NotImportant("not_important"),
    First("first"),
    Second("second"),
    Neither("neither")
}

/** One person's page in the order it is read: first what waits for a tap, then what counts, then what is still to come. */
class PersonPage(answer: PersonAnswer) {
    private val points = answer.topics.flatMap { it.open }.filter { it.proved }

    val waits: List<Fact> = points.filter { it.what == Fact.YES_WAITS }

    /** Heard in two ways: no fact, so in no other part. */
    val twoWays: List<TwoWays> = answer.twoWays.filter { it.whole }

    val counts: List<Fact> = answer.topics.filter { it.state in Fact.DEALS && it.proved }

    /** Over their day first, then by their day; those without one last. */
    val promises: List<Fact> =
        points.filter { it.what == Fact.PROMISE }.sortedWith(compareByDescending<Fact> { it.late }.thenBy { it.due ?: LAST })

    /** What was offered or asked, and nobody answered. */
    val asked: List<Fact> = points.filter { it.what != Fact.YES_WAITS && it.what != Fact.PROMISE }

    /** What a paper says, one side said or our user wrote. A row that is open stands above already, with what is open. */
    val also: List<Fact> = answer.topics.filter { row ->
        row.state !in Fact.DEALS && row.proved && !(row.state == Fact.OPEN && row.open.any { it.proved })
    }

    val isEmpty: Boolean
        get() = twoWays.isEmpty() && waits.isEmpty() && counts.isEmpty() && promises.isEmpty() && asked.isEmpty() && also.isEmpty()

    private companion object {
        const val LAST = "9999"
    }
}

/** The list's own rules: its filters and its search. */
object PeopleRules {
    val KINDS = listOf("client", "supplier", "developer", "team", "project", "interview")

    /** The labels somebody has, with how many; a label nobody has is no filter. */
    fun kinds(rows: List<PersonRow>): List<Pair<String, Int>> =
        KINDS.map { kind -> kind to rows.count { it.kind == kind } }.filter { it.second > 0 }

    /** Every typed word stands somewhere in [text]: a name, a price or a word. */
    fun matches(text: String, query: String): Boolean {
        val inside = fold(text)
        return fold(query).split(SPACES).all { it in inside }
    }

    /** Two names that a person would read as one. */
    fun same(one: String, other: String): Boolean = fold(one) == fold(other)

    /**
     * As a search compares it: without capitals, accents, Arabic's marks and the commas inside numbers, and with one form
     * for the letters that Arabic and Urdu keyboards write differently (as the computer's list, FilePicker.tsx).
     */
    private fun fold(text: String): String = Normalizer.normalize(text, Normalizer.Form.NFKD)
        .replace(MARKS, "")
        .replace(THOUSANDS, "")
        .map { FORMS[it] ?: it }
        .joinToString("")
        .lowercase()
        .replace(SPACES, " ")
        .trim()

    private val FORMS = mapOf('ٱ' to 'ا', 'ى' to 'ي', 'ی' to 'ي', 'ک' to 'ك', 'ة' to 'ه', 'ہ' to 'ه', 'ھ' to 'ه')

    private val SPACES = Regex("""\s+""")
    private val MARKS = Regex("""[\p{M}\u0640]""")
    private val THOUSANDS = Regex("""(?<=\d),(?=\d{3})""")
}
