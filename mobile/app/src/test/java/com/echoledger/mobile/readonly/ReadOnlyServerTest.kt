package com.echoledger.mobile.readonly

import androidx.work.ListenableWorker
import androidx.work.testing.TestListenableWorkerBuilder
import com.echoledger.mobile.data.UsageAccount
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.NotPairedException
import com.echoledger.mobile.readonly.ReadOnly.Why
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import java.io.IOException
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/** What "Read only" says to the server, and that no call of it stays open there. */
class ReadOnlyServerTest : AppTest() {
    private val server = FakeServer()
    private val note get() = ReadOnlyNote.of(app)

    @Before
    fun signedIn() = runBlocking { app.pairLocally(server) }

    @After
    fun close() {
        ReadOnlyNote.open = null
        server.close()
    }

    private fun answers(session: String) = server.on("POST", "/api/sessions", FakeServer.json(201, """{"session":$session,"uploads":[]}"""))

    private fun open() = runBlocking { app.graph.api()!!.openReadOnly("r1") }

    @Test
    fun `it asks for a call that keeps nothing and says nothing about it`() {
        answers("""{"id":"c1","status":"recording","keep":"nothing"}""")
        assertEquals("c1" to true, open().let { it.session.id to it.keepsNothing })
        assertEquals("""{"client_ref":"r1","keep":"nothing"}""", server.requestsTo("POST", "/api/sessions").single().bodyText())
        // An older server opens a normal recording.
        for (session in listOf("""{"id":"c2","status":"recording"}""", """{"id":"c2","keep":"sound"}""", """{"id":"c2","keep":null}""")) {
            answers(session)
            assertFalse(session, open().keepsNothing)
        }
    }

    @Test
    fun `each refusal says why`() {
        fun why(status: Int, code: String? = null) = ReadOnlyServer.why(ApiException(status, "no", code))
        assertEquals(Why.ASSISTANT_ON, why(409, "session_active"))
        for (code in listOf("turned_off", "feature_not_in_plan", "not_allowed")) assertEquals(code, Why.TURNED_OFF, why(403, code))
        assertEquals(Why.TURNED_OFF, why(403))
        assertEquals("it wants to hear what app the call is in", Why.SERVER_TOO_OLD, why(422, "validation_failed"))
        for (status in listOf(401, 429, 500)) assertEquals("$status", Why.REFUSED, why(status))
        assertEquals(Why.NO_CONNECTION, ReadOnlyServer.why(IOException("timeout")))
        assertEquals(Why.REFUSED, ReadOnlyServer.why(NotPairedException()))
    }

    private fun works() = runBlocking { TestListenableWorkerBuilder<ReadOnlyEndWorker>(app).build().doWork() }

    @Test
    fun `what is still written down is ended, and only what the server says is gone leaves the note`() {
        val here = runBlocking { app.graph.api()!!.account }
        for (call in listOf("gone", "ended", "refused", "later")) note.note(call, here)
        note.note("theirs", UsageAccount("https://other.example", "d9"))
        server.on("DELETE", "/api/sessions/gone", FakeServer.json(404, """{"message":"no"}"""))
        server.on("DELETE", "/api/sessions/ended", FakeServer.json(204, ""))
        server.on("DELETE", "/api/sessions/refused", FakeServer.json(403, """{"message":"no"}"""))
        server.on("DELETE", "/api/sessions/later", FakeServer.json(503, """{"message":"busy"}"""))
        assertEquals("the busy one is asked for again", ListenableWorker.Result.retry(), works())
        assertEquals(listOf("refused", "later"), note.mine(here))
        server.on("DELETE", "/api/sessions/later", FakeServer.json(204, ""))
        assertEquals(ListenableWorker.Result.success(), works())
        assertEquals(listOf("refused"), note.mine(here))
        assertEquals("nobody ends the call of another sign-in", 0, server.requestsTo("DELETE", "/api/sessions/theirs").size)
        assertFalse(note.isEmpty())
    }

    @Test
    fun `the call that is read right now is left alone`() {
        val here = runBlocking { app.graph.api()!!.account }
        note.note("c0", here)
        note.note("c1", here)
        ReadOnlyNote.open = "c1"
        for (call in listOf("c0", "c1")) server.on("DELETE", "/api/sessions/$call", FakeServer.json(204, ""))
        assertEquals(ListenableWorker.Result.success(), works())
        assertEquals(listOf("c1"), note.mine(here))
        ReadOnlyNote.open = null
        works()
        assertTrue(note.isEmpty())
    }
}
