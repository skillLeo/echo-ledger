package com.echoledger.mobile.madad.relay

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

            failure is ApiException && failure.status in NO -> Never

            else -> Later
        }

        private val NO = setOf(402, 403, 404, 409, 422)
        private val HELD = JsonPrimitive("held")
    }
}

/** Fetches a ticket for this call. */
fun interface Tickets {
    suspend fun ask(): TicketAnswer
}

/** The server's answer to `POST /api/madad/calls/{session}/ticket` (docs/MADAD_API.md). */
@Serializable
class CallTicketAnswer(val url: String, val token: String, @SerialName("expires_at") val expiresAt: String) {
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
    /** The server's answer for a recording, and the server's own time in it. */
    private val fetch: suspend (session: String) -> Pair<CallTicketAnswer, Long?>
) : Tickets {
    override suspend fun ask(): TicketAnswer {
        if (!wanted()) return TicketAnswer.NotYet
        val id = session()?.takeIf { it.isNotBlank() } ?: return TicketAnswer.NotYet
        return try {
            val (answer, serverNow) = fetch(id)
            val lasts = answer.lastsMs(serverNow) ?: return TicketAnswer.Later
            TicketAnswer.Here(CallTicket(answer.url, answer.token, lasts, pins()))
        } catch (e: Exception) {
            TicketAnswer.of(e)
        }
    }
}
