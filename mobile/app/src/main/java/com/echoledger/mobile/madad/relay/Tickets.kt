package com.echoledger.mobile.madad.relay

import android.os.SystemClock
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.NotPairedException
import java.time.Instant
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonPrimitive

/** What opens the relay for one call, for [lastsMs] from the moment it came. It never shows itself in a log. */
class CallTicket(val url: String, val token: String, val lastsMs: Long, val pins: List<String>) {
    override fun toString(): String = "CallTicket"
}

sealed interface TicketAnswer {
    class Here(val ticket: CallTicket) : TicketAnswer

    /** The server doesn't know the call yet, or nobody wants the checks: it was not asked. */
    data object NotYet : TicketAnswer

    /** Not now: asked for again after a pause, for as long as the call runs. */
    data object Later : TicketAnswer

    /** The server says no: this call has no checks. */
    data object Never : TicketAnswer

    /**
     * The language of the call is not open. Asked for again as soon as something else has to stand in the ticket
     * ([CallRelay.wantsAnother]), and now and then, because it may be opened meanwhile.
     */
    data object NotOpen : TicketAnswer

    companion object {
        /**
         * What a failed question means. A no of the server is one for this call: the person, the plan, the money, or a
         * recording that is over. Everything else can be better in a moment.
         */
        fun of(failure: Throwable): TicketAnswer = when {
            // Signed out in the middle of the call.
            failure is NotPairedException -> Never

            // What is left of the month is held back for the person's other calls: free again when they are over.
            failure is ApiException && failure.body?.get("reason") == HELD -> Later

            failure is ApiException && failure.isNotOpen() -> NotOpen

            failure is ApiException && failure.status in NO -> Never

            else -> Later
        }

        private val NO = setOf(402, 403, 404, 409, 422)
        private val HELD = JsonPrimitive("held")
    }
}

/**
 * The no for the language of a call alone: it is not open, or nobody knows it. `turned_off` without one of these reasons is
 * one for everybody, and for the whole call.
 */
internal fun ApiException.isNotOpen(): Boolean = code == "turned_off" && body?.get("reason") in LANGUAGE

private val LANGUAGE = setOf(JsonPrimitive("language"), JsonPrimitive("language_unknown"))

/** Fetches a ticket for this call. */
fun interface Tickets {
    suspend fun ask(): TicketAnswer
}

/** Whose file the server is asked to open with a ticket. */
sealed interface Person {
    /**
     * Nobody was picked since the last ticket. The server keeps the one it has: the call may have been moved to another
     * person on the website since, and that stays.
     */
    data object AsBefore : Person

    /** Our user picked "No file". */
    data object Nobody : Person

    /** This person, by the id of the file. It never shows itself in a log. */
    class Is(val id: String) : Person {
        override fun equals(other: Any?): Boolean = other is Is && other.id == id

        override fun hashCode(): Int = id.hashCode()

        override fun toString(): String = "Person"
    }
}

/** The person our user picked in the record of a call, until the server has heard of it. From any thread. */
class Picked {
    private var id: String? = null
    private var isNew = false

    /** The record says who the call is with now. True: it is another one than before. */
    @Synchronized
    fun pick(id: String?): Boolean {
        val another = this.id != id
        isNew = isNew || another
        this.id = id
        return another
    }

    @Synchronized
    fun ask(): Person = if (!isNew) Person.AsBefore else id?.let(Person::Is) ?: Person.Nobody

    /** The server gave a ticket for [asked]. Another one may have been picked meanwhile. */
    @Synchronized
    fun told(asked: Person) {
        if (ask() == asked) isNew = false
    }
}

/** Goes along with a pick that is told again: the choice of a file that this phone knew, and how long ago the pick was made. */
class Again(val fileV: Long, val agoMs: Long)

/**
 * What the phone knows of the choices of a file in one call. Our user may move the call on the website too, so a pick that
 * is told a second time, because its answer was lost, says on top of which choice it was made, and how long ago
 * (docs/MADAD_API.md, `file_v` and `file_ms`): of the pick and a move the server then keeps the newer one. The first time a
 * pick counts in any case: it is the newest. The computer's app has the same (desktop/src-tauri/src/hearing/app.rs,
 * `Choice`). From any thread. [steadyMs] goes on while the phone sleeps.
 */
class Choice(private val steadyMs: () -> Long = SystemClock::elapsedRealtime) {
    private var session = ""

    /** The number of the choice in the server's last answer. Null: this server names none. */
    private var number: Long? = null

    /** The files that were told since then, in this order, without an answer. Any of them may count at the server. */
    private val lost = mutableListOf<String?>()

    /** The pick that the server has to hear of. */
    private var pick: Pick? = null

    /** [again]: it was told before, and no answer came. */
    private class Pick(val file: String?, val sinceMs: Long, var again: Boolean = false)

    /** What goes along with [person] in the next question; null: nothing. */
    @Synchronized
    fun asks(session: String, person: Person): Again? {
        if (this.session != session) {
            this.session = session
            number = 0
            lost.clear()
            pick = null
        }
        if (person == Person.AsBefore) return null
        val file = fileOf(person)
        val known = pick
        if (known != null && known.file == file) known.again = true else pick = Pick(file, steadyMs())
        return tells(file)
    }

    /**
     * The server does not have the person of this pick: nobody is told in their place. It is the same pick, so a move that
     * came after it stays. Gives what goes along with that question.
     */
    @Synchronized
    fun nobody(): Again? {
        // Told for the first time it can't count there. Before, that person was perhaps still there.
        if (pick?.again != true) lost.removeLastOrNull()
        return tells(null)
    }

    /**
     * The server gave a ticket for [person]. True: it left the pick alone for an older one of ours whose answer was lost,
     * or for a move on the website to that same file. Then it has to be asked [once more][onceMore].
     */
    @Synchronized
    fun heard(person: Person, now: CallTicketAnswer): Boolean {
        val most = number?.plus(lost.size)
        val isOther = person != Person.AsBefore && fileOf(person) != now.fileId
        val isOurs = isOther && now.fileId in lost && now.fileV != null && most != null && now.fileV <= most
        number = now.fileV
        lost.clear()
        if (!isOurs) pick = null
        return isOurs
    }

    /**
     * What goes along with [person] then: the choice that counts now. So a server that knows when that one was made says
     * which of the two is newer, and any other lets the pick count.
     */
    @Synchronized
    fun onceMore(person: Person): Again? = tells(fileOf(person))

    private fun tells(file: String?): Again? {
        val told = pick?.takeIf { it.again }
        val isLastOne = lost.isNotEmpty() && lost.last() == file
        if (!isLastOne && (told == null || file !in lost)) lost += file
        if (told == null) return null
        return number?.let { Again(it, steadyMs() - told.sinceMs) }
    }

    private fun fileOf(person: Person) = (person as? Person.Is)?.id
}

/**
 * The server's answer to `POST /api/madad/calls/{session}/ticket` (docs/MADAD_API.md). [fileId] and [fileV]: whose file the
 * call has, and which choice that is; an older server names none.
 */
@Serializable
class CallTicketAnswer(
    val url: String,
    val token: String,
    @SerialName("expires_at") val expiresAt: String,
    @SerialName("file_id") val fileId: String? = null,
    @SerialName("file_v") val fileV: Long? = null
) {
    override fun toString(): String = "CallTicketAnswer"

    /**
     * How long the ticket lasts from now on. [serverNow] is the server's own time in the same answer: a phone's clock can
     * be wrong by hours. Without it the phone's is taken, and never more than a ticket's 15 minutes. Null when the end
     * can't be read.
     */
    fun lastsMs(serverNow: Long?): Long? {
        val end = runCatching { java.time.OffsetDateTime.parse(expiresAt).toInstant() }.getOrNull() ?: return null
        val now = serverNow?.let(Instant::ofEpochMilli) ?: Instant.now()
        return java.time.Duration.between(now, end).toMillis().coerceIn(0, LONGEST_MS)
    }

    // Not private as a whole: what reads the answer (serializer()) stands in it too.
    companion object {
        private const val LONGEST_MS = 15 * 60_000L
    }
}

/**
 * The tickets of the call that is being recorded. Nothing is asked for while nobody turned the checks on for this call
 * ([wanted]), nor before the server knows its recording ([session], empty until then).
 */
class ServerTickets(
    private val wanted: () -> Boolean,
    private val session: () -> String?,
    private val pins: () -> List<String>,
    private val picked: Picked = Picked(),
    private val choice: Choice = Choice(),
    /** The server's answer for a recording with the file of a person, and the server's own time in it. */
    private val fetch: suspend (session: String, person: Person, again: Again?) -> Pair<CallTicketAnswer, Long?>
) : Tickets {
    override suspend fun ask(): TicketAnswer {
        if (!wanted()) return TicketAnswer.NotYet
        val id = session()?.takeIf { it.isNotBlank() } ?: return TicketAnswer.NotYet
        val person = picked.ask()
        return try {
            given(id, person, choice.asks(id, person))?.also { picked.told(person) } ?: TicketAnswer.Later
        } catch (e: Exception) {
            TicketAnswer.of(e)
        }
    }

    /**
     * The ticket with the file of [person]; null: its end can't be read. When the server does not have that person (deleted
     * a moment ago, or shared with our user no more), the call goes on without a file: it never loses its checks for that.
     */
    private suspend fun given(id: String, person: Person, again: Again?): TicketAnswer? {
        val (answer, serverNow) = try {
            fetch(id, person, again)
        } catch (e: ApiException) {
            if (person !is Person.Is || (e.status != 422 && e.code != "file_not_found")) throw e
            return given(id, Person.Nobody, choice.nobody())
        }
        val lasts = answer.lastsMs(serverNow) ?: return null
        // After that nothing is lost any more, so it is asked at most once again.
        if (choice.heard(person, answer)) return given(id, person, choice.onceMore(person))
        return TicketAnswer.Here(CallTicket(answer.url, answer.token, lasts, pins()))
    }
}
