package com.echoledger.mobile.madad.ear

import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.net.ApiException
import java.io.IOException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.currentTime
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Who is asked for a call's streams, with what, and what happens after a no. */
@OptIn(ExperimentalCoroutinesApi::class)
class EarTicketsTest {
    private val asked = mutableListOf<JsonObject>()
    private var plain = 0
    private val unused = mutableListOf<String?>()
    private var answer: suspend () -> SttTokenResponse = { ticket("translated") }
    private var plainIs: suspend () -> SttTokenResponse? = { ticket("plain") }
    private val languages = EarLanguages(me = SideLanguages("ur", true, "ar"), them = SideLanguages(null, false, "ur"))

    private fun TestScope.tickets() = EarTickets(
        translated = {
            asked += it
            answer()
        },
        plain = {
            plain++
            plainIs()
        },
        unused = { unused += it.grantId },
        scope = this,
        steadyMs = { currentTime }
    ).also { it.languages = languages }

    @Test
    fun `a translated call asks for what each side speaks and reads`() = runTest {
        val tickets = tickets()
        tickets.project = "p_1"
        assertEquals("translated", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        assertEquals(0, plain)
        // The computer's body (`ear1` in docs/MADAD_API.md).
        val body =
            """{"sides":{"me":{"language":"ur","into":"ar","chosen":true,"speaks":"auto"},"client":{"language":null,"into":"ur"}},"sample_rate":16000,"reports_all":true,"file_id":"p_1"}"""
        assertEquals(Json.parseToJsonElement(body).jsonObject, asked.single())
        assertEquals("/api/madad/calls/s_1/ear1", EarTickets.path("s_1"))
    }

    @Test
    fun `one track is translated into what our user reads, and nobody says what is spoken`() = runTest {
        tickets().ask(everybody = true, secondEngine = false)
        assertEquals("""{"me":{"language":null,"into":"ur"}}""", asked.single()["sides"].toString())
        assertNull(asked.single()["file_id"])
    }

    @Test
    fun `a language that was only guessed is never one that was chosen`() {
        val guessed = EarTickets.body(
            EarLanguages(SideLanguages("ur", false, "ar"), SideLanguages(null, true, "ur")),
            everybody = false,
        )
        assertEquals("""{"me":{"language":"ur","into":"ar","speaks":"auto"},"client":{"language":null,"into":"ur"}}""", guessed["sides"].toString())
    }

    @Test
    fun `after a no the captions come at once, and the translated streams are asked for when the server said`() = runTest {
        val tickets = tickets()
        answer = { throw ApiException(503, "full", retryAfterSeconds = 40) }
        assertEquals("plain", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        assertEquals("no waiting", 0, currentTime)
        testScheduler.advanceTimeBy(39_000)
        tickets.ask(everybody = false, secondEngine = false)
        assertEquals("the place at the engine is not asked for before", 1, asked.size)
        testScheduler.advanceTimeBy(1_000)
        answer = { ticket("translated") }
        assertEquals("translated", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        assertEquals(2, plain)
    }

    @Test
    fun `a project the server does not have any more costs its names, never the translation`() = runTest {
        val tickets = tickets()
        tickets.project = "p_gone"
        answer = { if ("file_id" in asked.last()) throw ApiException(404, "gone", code = "client_not_found") else ticket("translated") }
        assertEquals("translated", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        assertEquals(listOf(true, false), asked.map { "file_id" in it })
        assertEquals(0, plain)

        // Without a project it is another no, and one question is enough.
        tickets.project = null
        answer = { throw ApiException(404, "gone", code = "client_not_found") }
        assertEquals("plain", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        assertEquals(3, asked.size)
    }

    @Test
    fun `turned off in the middle of a call ends what translates, and nobody asks for it again`() = runTest {
        val tickets = tickets()
        tickets.ask(everybody = false, secondEngine = false)
        assertFalse(tickets.turnedOff)
        answer = { throw ApiException(503, "full", retryAfterSeconds = 1) }
        plainIs = { throw EarTickets.NotNow(0) }
        assertTrue(runCatching { tickets.ask(everybody = false, secondEngine = false) }.isFailure)
        assertFalse("only full", tickets.turnedOff)
        testScheduler.advanceTimeBy(1_000)
        answer = { throw ApiException(403, "off", code = "turned_off") }
        plainIs = { ticket("plain") }
        assertEquals("plain", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        assertTrue(tickets.turnedOff)
        testScheduler.advanceTimeBy(2 * EarTickets.ASK_AGAIN_MS)
        answer = { ticket("translated") }
        tickets.languages = languages.copy(them = SideLanguages("en", true, "ur"))
        assertEquals("plain", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        assertEquals("not once more in this call", 3, asked.size)
        assertFalse("today's captions translate nothing", tickets.turnedOff)
    }

    @Test
    fun `a language that is not open ends the translated streams, and another one is asked for at once`() = runTest {
        val tickets = tickets()
        val no = Json.parseToJsonElement("""{"code":"turned_off","feature":"madad","reason":"language"}""").jsonObject
        assertEquals("translated", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        answer = { throw ApiException(403, "not yet", code = "turned_off", body = no) }
        assertEquals("plain", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        assertTrue("those that are open end now", tickets.turnedOff)
        assertEquals("plain", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        assertEquals("not once more for this language", 2, asked.size)
        assertFalse("today's captions translate nothing", tickets.turnedOff)

        answer = { ticket("translated") }
        tickets.languages = languages.copy(them = SideLanguages("en", true, "ur"))
        assertEquals("translated", tickets.ask(everybody = false, secondEngine = false)?.grantId)

        // It may be opened while the call runs.
        answer = { throw ApiException(403, "not yet", code = "turned_off", body = no) }
        tickets.ask(everybody = false, secondEngine = false)
        testScheduler.advanceTimeBy(EarTickets.ASK_AGAIN_MS)
        answer = { ticket("translated") }
        assertEquals("translated", tickets.ask(everybody = false, secondEngine = false)?.grantId)
    }

    @Test
    fun `a no for the language before says nothing about the one the call has now`() = runTest {
        val tickets = tickets()
        val no = Json.parseToJsonElement("""{"reason":"language"}""").jsonObject
        answer = {
            tickets.languages = languages.copy(them = SideLanguages("en", true, "ur"))
            throw ApiException(403, "not yet", code = "turned_off", body = no)
        }
        assertEquals("plain", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        answer = { ticket("translated") }
        assertEquals("translated", tickets.ask(everybody = false, secondEngine = false)?.grantId)
    }

    @Test
    fun `turned off before anything translated ends nothing`() = runTest {
        val tickets = tickets()
        answer = { throw ApiException(403, "off", code = "turned_off") }
        assertEquals("plain", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        assertFalse(tickets.turnedOff)
    }

    @Test
    fun `when to ask again`() {
        assertEquals(40_000, EarTickets.askAgainAfterMs(ApiException(503, "", retryAfterSeconds = 40)))
        val exact = Json.parseToJsonElement("""{"retry_after_ms": 1500}""").jsonObject
        assertEquals(1_500, EarTickets.askAgainAfterMs(ApiException(503, "", retryAfterSeconds = 2, body = exact)))
        assertEquals(600_000, EarTickets.askAgainAfterMs(ApiException(403, "")))
        assertEquals("nobody answered: the next time", 0, EarTickets.askAgainAfterMs(IOException()))
    }

    @Test
    fun `a call waits five seconds for its translation, and a ticket that comes later is given back`() = runTest {
        val tickets = tickets()
        val late = CompletableDeferred<SttTokenResponse>()
        answer = { late.await() }
        assertEquals("plain", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        assertEquals(5_000, currentTime)
        assertEquals(emptyList<String?>(), unused)
        late.complete(ticket("late"))
        testScheduler.advanceUntilIdle()
        assertEquals(listOf<String?>("late"), unused)
        answer = { ticket("translated") }
        assertEquals("and the next time it is asked for again", "translated", tickets.ask(everybody = false, secondEngine = false)?.grantId)
    }

    @Test
    fun `a ticket this phone can't use is given back, and a call without languages never asks for one`() = runTest {
        val tickets = tickets()
        answer = { ticket("off", mode = "off") }
        assertEquals("plain", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        answer = { ticket("new", protocol = "an_engine_of_tomorrow") }
        assertEquals("plain", tickets.ask(everybody = false, secondEngine = false)?.grantId)
        assertEquals(listOf<String?>("off", "new"), unused)
        tickets.languages = null
        tickets.ask(everybody = false, secondEngine = false)
        assertEquals(2, asked.size)
        // A new choice does not wait for the time of the old one.
        answer = { throw ApiException(503, "full", retryAfterSeconds = 3_600) }
        tickets.languages = languages
        tickets.ask(everybody = false, secondEngine = false)
        tickets.languages = languages.copy(them = SideLanguages("en", true, "ur"))
        tickets.ask(everybody = false, secondEngine = false)
        assertEquals(4, asked.size)
    }

    @Test
    fun `after a full engine the captions are asked for at once, with its name, and no translated streams`() = runTest {
        val told = mutableListOf<String>()
        val tickets = EarTickets(
            translated = {
                asked += it
                ticket("translated")
            },
            plain = { ticket("plain") },
            unused = { unused += it.grantId },
            scope = this,
            steadyMs = { currentTime },
            afterRefusal = {
                told += it
                ticket("other")
            }
        ).also { it.languages = languages }
        assertEquals("other", tickets.ask(everybody = false, secondEngine = false, refusedBy = "soniox")?.grantId)
        assertEquals(listOf("soniox"), told)
        assertEquals("a full engine has no room for translated streams either", 0, asked.size)
        assertEquals("the next ones are translated again", "translated", tickets.ask(everybody = false, secondEngine = false)?.grantId)
    }
}
