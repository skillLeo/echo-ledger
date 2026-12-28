package com.echoledger.mobile.madad.relay

import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.bodyText
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.long
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

/** `POST /api/madad/calls/{session}/ticket` as the server gives it (docs/MADAD_API.md), and what the call does with it. */
class CallTicketTest {
    private val server = FakeServer()
    private val path = "/api/madad/calls/01JCALL/ticket"
    private val api = ApiClient(server.baseUrl, pins = emptyList(), token = "7|eld_0123456789abcdef")
    private val picked = Picked()
    private var nowMs = 50_000L
    private val choice = Choice { nowMs }
    private val tickets = ServerTickets({ true }, { "01JCALL" }, { listOf("sha256/pin") }, picked, choice) { session, person, again ->
        api.callTicket(session, me = "ur", them = "ar-AE", person, again)
    }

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
    fun `a no for the language of the call alone is not the end of its checks`() {
        fun says(body: String): TicketAnswer {
            server.on("POST", path, FakeServer.json(403, body))
            return ask()
        }
        val no = """"code":"turned_off","feature":"madad","message":"Not yet.""""
        assertEquals(TicketAnswer.NotOpen, says("""{$no,"reason":"language"}"""))
        assertEquals("nobody knows it", TicketAnswer.NotOpen, says("""{$no,"reason":"language_unknown"}"""))
        assertEquals("another reason is one for everybody", TicketAnswer.Never, says("""{$no,"reason":"other"}"""))
        assertEquals(TicketAnswer.Never, says("""{"code":"not_allowed","reason":"language","message":"No."}"""))
    }

    private val given = """{"url":"wss://relay.example.com/v1/call","token":"tick","expires_at":"2031-03-01T12:15:00+00:00","rights":[]}"""
    private val langs = """"langs":{"me":"ur","them":"ar-AE"}"""

    private fun bodies() = server.requestsTo("POST", path).map { it.bodyText() }

    @Test
    fun `the server hears of a pick once, and of nobody only when nobody was picked`() {
        server.on("POST", path, FakeServer.json(200, given))
        assertFalse("a call begins with nobody", picked.pick(null))
        ask()
        assertTrue(picked.pick("p_1"))
        assertFalse("the same one again is no news", picked.pick("p_1"))
        repeat(2) { ask() }
        assertTrue(picked.pick(null))
        repeat(2) { ask() }
        val none = "{$langs}"
        assertEquals(listOf(none, """{"file_id":"p_1",$langs}""", none, """{"file_id":null,$langs}""", none), bodies())
    }

    @Test
    fun `a pick that did not arrive is told again, and one that came meanwhile is not lost`() {
        picked.pick("p_1")
        server.on("POST", path, FakeServer.json(503, """{"code":"relay_unavailable","message":"Later."}"""))
        assertEquals(TicketAnswer.Later, ask())
        val asked = picked.ask()
        picked.pick("p_2")
        picked.told(asked)
        assertEquals(Person.Is("p_2"), picked.ask())
        // Back to the one the server was told of last: it may have been told of the other in between.
        picked.pick("p_1")
        picked.told(Person.Is("p_2"))
        assertEquals(Person.Is("p_1"), picked.ask())
        picked.told(Person.Is("p_1"))
        assertEquals(Person.AsBefore, picked.ask())
    }

    @Test
    fun `a person the server does not have costs the file and not the checks`() {
        for (no in listOf(404 to "file_not_found", 422 to "validation_failed")) {
            val refused = FakeServer.json(no.first, """{"code":"${no.second}","message":"No."}""")
            server.on("POST", path) { if ("p_gone" in it.bodyText()) refused else FakeServer.json(200, given) }
            picked.pick("p_gone")
            assertTrue("$no", ask() is TicketAnswer.Here)
            assertEquals("""{"file_id":null,$langs}""", bodies().last())
            assertEquals("not asked for again", Person.AsBefore, picked.ask())
            picked.pick(null)
            picked.told(Person.Nobody)
        }
        // Every other no means the call itself.
        server.on("POST", path, FakeServer.json(404, """{"code":"session_not_found","message":"No."}"""))
        picked.pick("p_1")
        val before = bodies().size
        assertEquals(TicketAnswer.Never, ask())
        assertEquals(before + 1, bodies().size)
    }

    // The server with one call: a pick counts when it names no number, or when it was made after the choice that counts. When
    // nobody knows that, it counts with the number of that choice (CallTicket.php).
    private var file: String? = null
    private var number = 0L
    private var chosenMs = 0L
    private var arrives = true
    private var answers = true
    private var isOld = false
    private var knowsTime = true
    private val gone = mutableSetOf<String>()

    private fun moves(to: String?) {
        nowMs += 1_000
        chooses(to)
    }

    private fun chooses(to: String?) {
        file = to
        number++
        chosenMs = nowMs
    }

    private fun hasTheCall() = server.on("POST", path) { request ->
        val asked = Json.parseToJsonElement(request.bodyText()).jsonObject
        val id = asked["file_id"]?.jsonPrimitive?.contentOrNull
        val pickedMs = asked["file_ms"]?.let { nowMs - it.jsonPrimitive.long }?.takeIf { knowsTime && number > 0 }
        val fileV = asked["file_v"]?.jsonPrimitive?.long
        val isOnTop = fileV == number
        val isNewest = fileV == null || (if (pickedMs == null) isOnTop else pickedMs > chosenMs || (isOnTop && pickedMs == chosenMs))
        if (arrives && id in gone) return@on FakeServer.json(404, """{"code":"file_not_found","message":"No."}""")
        if (arrives && "file_id" in asked && id != file && isNewest) chooses(id)
        val chosen = if (isOld) "" else ""","file_id":${file?.let { "\"$it\"" }},"file_v":$number"""
        if (arrives && answers) {
            FakeServer.json(200, given.dropLast(1) + chosen + "}")
        } else {
            FakeServer.json(503, """{"code":"relay_unavailable","message":"Later."}""")
        }
    }

    private fun picks(id: String?, arrives: Boolean = true, answers: Boolean = true) {
        nowMs += 1_000
        this.arrives = arrives
        this.answers = answers
        picked.pick(id)
        ask()
        this.arrives = true
        this.answers = true
    }

    /** The next question after a while, and how often the server was asked for it. */
    private fun asksAgain(): Int {
        val before = bodies().size
        nowMs += 1_000
        ask()
        return bodies().size - before
    }

    @Test
    fun `a pick told again never undoes a move on the website`() {
        hasTheCall()
        for (moved in listOf("p_2", null)) {
            ask()
            val knew = number
            picks("p_1", answers = false)
            assertEquals("the server has it, and the phone does not know", "p_1", file)
            moves(moved)
            asksAgain()
            assertEquals("""{"file_id":"p_1","file_v":$knew,"file_ms":2000,$langs}""" to moved, bodies().last() to file)
            ask()
            assertEquals("and it is told no more", "{$langs}" to moved, bodies().last() to file)
            picks("p_3")
            assertEquals("a newer pick counts", """{"file_id":"p_3",$langs}""" to "p_3", bodies().last() to file)
        }
    }

    @Test
    fun `the newest choice counts, also when the pick never came the first time`() {
        hasTheCall()
        for (moved in listOf("p_2", null)) {
            picks("p_1")
            moves(moved)
            picks("p_3", arrives = false)
            assertEquals("moved, then picked: the pick", 1 to "p_3", asksAgain() to file)

            picks("p_1")
            picks("p_3", arrives = false)
            moves(moved)
            assertEquals("picked, then moved: the move", 1 to moved, asksAgain() to file)
        }
        picks("p_1")
        moves("p_2")
        picks(null, arrives = false)
        assertEquals("nobody is a choice too", 1 to null, asksAgain() to file)
    }

    @Test
    fun `a call that was moved stays there when the person who was picked is deleted`() {
        hasTheCall()
        ask()
        picks("p_1", answers = false)
        moves("p_2")
        gone += "p_1"
        assertEquals(2 to "p_2", asksAgain() to file)
        assertEquals("""{"file_id":null,"file_v":0,"file_ms":2000,$langs}""", bodies().last())
        assertEquals("told", 1 to "p_2", asksAgain() to file)

        // Nobody in their place never came the first time, and then the call was moved.
        picks("p_3")
        gone += "p_4"
        picks("p_4", answers = false)
        assertEquals("nobody", null, file)
        moves("p_2")
        assertEquals(2 to "p_2", asksAgain() to file)
        // Not moved: the call of a person who is gone has no file, also when they counted before.
        picks("p_5", answers = false)
        gone += "p_5"
        asksAgain()
        assertEquals(null, file)
    }

    @Test
    fun `a pick counts when it is told again, also after an older one whose answer was lost`() {
        hasTheCall()
        picks("p_1", arrives = false)
        asksAgain()
        assertEquals("p_1", file)

        // A server that does not compare the time leaves it alone for our own older pick: asked once more.
        for ((time, questions) in listOf(false to 2, true to 1)) {
            knowsTime = time
            picks("p_2", answers = false)
            val knew = number
            picks(null, arrives = false)
            assertEquals("$time", questions to null, asksAgain() to file)
            // With the number the server has just named: a move between the two questions is not undone either.
            if (!time) assertEquals("""{"file_id":null,"file_v":$knew,"file_ms":1000,$langs}""", bodies().last())
        }
    }

    @Test
    fun `a move to the person of an older lost pick stays`() {
        hasTheCall()
        for (older in listOf("p_1", null)) {
            picks("p_2")
            picks(older, arrives = false)
            picks("p_3", arrives = false)
            moves(older)
            asksAgain()
            assertEquals("no pick of ours came after all", older, file)
            ask()
            assertEquals("and it is told no more", "{$langs}" to older, bodies().last() to file)
        }
    }

    @Test
    fun `an older server that names no number gets none`() {
        isOld = true
        hasTheCall()
        ask()
        picks("p_1", arrives = false)
        asksAgain()
        assertEquals("""{"file_id":"p_1",$langs}""" to "p_1", bodies().last() to file)
    }

    @Test
    fun `the picked person stands in no text of these objects`() {
        assertFalse("p_1" in "${Person.Is("p_1")}")
    }

    @Test
    fun `who it may be is asked with what is known, in the body`() {
        val who = "/api/madad/calls/who"
        server.on("POST", who, FakeServer.json(200, """{"files":[{"id":"p_1","name":"James","kind":"team","why":"number","more":1}]}"""))
        val file = runBlocking { api.callWho("James", "whatsapp") }.files.single()
        assertEquals(listOf("p_1", "James", "team", "number"), listOf(file.id, file.name, file.kind, file.why))
        runBlocking { api.callWho(null, null) }
        assertEquals(listOf("""{"name":"James","app":"whatsapp"}""", "{}"), server.requestsTo("POST", who).map { it.bodyText() })
    }

    @Test
    fun `the recording's id can reach no other address`() {
        assertThrows(IllegalArgumentException::class.java) { runBlocking { api.callTicket("../../account") } }
    }
}
