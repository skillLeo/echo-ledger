package com.echoledger.mobile.madad.relay

import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.bodyText
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertThrows
import org.junit.Test

/** `POST /api/madad/calls/{session}/ticket` as the server gives it (docs/MADAD_API.md), and what the call does with it. */
class CallTicketTest {
    private val server = FakeServer()
    private val path = "/api/madad/calls/01JCALL/ticket"
    private val api = ApiClient(server.baseUrl, pins = emptyList(), token = "7|eld_0123456789abcdef")
    private val tickets = ServerTickets({ true }, { "01JCALL" }, { listOf("sha256/pin") }) { api.callTicket(it, me = "ur", them = "ar-AE") }

    @After
    fun close() = server.close()

    private fun ask() = runBlocking { tickets.ask() }

    @Test
    fun `the ticket comes with the languages of the call, and lasts by the server's clock`() {
        val given = """{"url":"wss://relay.example.com/v1/call","token":"tick","expires_at":"2031-03-01T12:15:00+00:00","rights":[]}"""
        // A phone whose clock is years behind.
        val answer = FakeServer.json(200, given).newBuilder().setHeader("Date", "Sat, 01 Mar 2031 12:05:00 GMT").build()
        server.on("POST", path, answer)
        val ticket = (ask() as TicketAnswer.Here).ticket
        assertEquals("wss://relay.example.com/v1/call" to "tick", ticket.url to ticket.token)
        assertEquals(600_000L, ticket.lastsMs)
        assertEquals(listOf("sha256/pin"), ticket.pins)

        val asked = server.requestsTo("POST", path).single()
        assertEquals("""{"langs":{"me":"ur","them":"ar-AE"}}""", asked.bodyText())
        assertEquals("Bearer 7|eld_0123456789abcdef", asked.headers["Authorization"])
        runBlocking { api.callTicket("01JCALL") }
        assertEquals("nothing that is not known", "{}", server.requestsTo("POST", path).last().bodyText())
    }

    @Test
    fun `a no of the server ends the checks, money that is only held back does not`() {
        fun says(status: Int, body: String): TicketAnswer {
            server.on("POST", path, FakeServer.json(status, body))
            return ask()
        }
        assertEquals(TicketAnswer.Never, says(403, """{"code":"turned_off","message":"Off."}"""))
        assertEquals(TicketAnswer.Never, says(402, """{"code":"budget_exhausted","reason":"month","message":"Used up."}"""))
        assertEquals(TicketAnswer.Later, says(402, """{"code":"budget_exhausted","reason":"held","message":"Try again."}"""))
        assertEquals(TicketAnswer.Later, says(503, """{"code":"relay_unavailable","message":"Later."}"""))
        assertEquals("not a word of it can be read", TicketAnswer.Later, says(200, "<html>"))
    }

    @Test
    fun `the recording's id can reach no other address`() {
        assertThrows(IllegalArgumentException::class.java) { runBlocking { api.callTicket("../../account") } }
    }
}
