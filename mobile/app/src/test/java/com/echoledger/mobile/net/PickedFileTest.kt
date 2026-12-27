package com.echoledger.mobile.net

import androidx.work.ListenableWorker
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.DEFAULT_RECORDING_ID
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import java.io.IOException
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.MockResponse
import mockwebserver3.SocketEffect
import org.junit.Assert.assertEquals
import org.junit.Assert.assertSame
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/** The call goes to the file our user picked for it, and only there when nobody else can see that file. */
class PickedFileTest : AppTest() {
    private val members = "/api/clients/$PICKED/members"
    private val session = "/api/sessions/${ServerFixtures.SESSION_ID}"

    @Before
    fun pairWithServer() {
        runBlocking { app.pairLocally(server) }
    }

    private fun recording(session: String? = null, picked: String? = PICKED) =
        app.storeRecording(clientId = BEFORE).copy(pickedFile = picked, serverSessionId = session)

    private fun placed(rec: LocalRecording) = runBlocking { PickedFile.placed(app.graph.api()!!, rec) }

    private fun seenBy(people: String = "", links: String = "") =
        server.on("GET", members, FakeServer.json(200, """{"people":[$people],"links":[$links]}"""))

    @Test
    fun `a file that nobody else can see gets the call, without a question`() {
        seenBy()
        val rec = recording()
        assertEquals(rec.copy(clientId = PICKED), placed(rec))
    }

    @Test
    fun `it stays where it was as soon as somebody else can see the file, and when nobody can say`() {
        val rec = recording()
        seenBy(people = """{"name":"Sara"}""")
        assertSame("a person", rec, placed(rec))
        seenBy(links = """{"id":"l_1","active":true}""")
        assertSame("an open link", rec, placed(rec))
        for (answer in listOf("{}", """{"people":[]}""", """{"people":null,"links":[]}""")) {
            server.on("GET", members, FakeServer.json(200, answer))
            assertSame(answer, rec, placed(rec))
        }
        for (status in listOf(403, 404, 500)) {
            server.on("GET", members, FakeServer.json(status, """{"message":"no"}"""))
            assertSame("$status", rec, placed(rec))
        }
    }

    @Test
    fun `each try looks again, for the file may be shared by then`() {
        val rec = recording()
        seenBy()
        assertEquals(PICKED, placed(rec).clientId)
        seenBy(people = """{"name":"Sara"}""")
        assertEquals(BEFORE, placed(rec).clientId)
    }

    @Test
    fun `without a network nothing is decided, and the upload waits as well`() {
        val rec = recording()
        server.on("GET", members, MockResponse.Builder().onResponseStart(SocketEffect.CloseSocket()).build())
        val e = assertThrows(IOException::class.java) { placed(rec) }
        assertTrue("$e", e !is ApiException)
    }

    @Test
    fun `nobody was picked, or the call is there already, and nobody is asked`() {
        for (rec in listOf(recording(picked = null), recording(picked = BEFORE))) assertSame(rec, placed(rec))
        assertTrue(server.requests.isEmpty())
    }

    @Test
    fun `what was filed by hand on another device stays there`() {
        seenBy()
        val rec = recording(ServerFixtures.SESSION_ID)
        fun isIn(file: String?) {
            val client = file?.let { """{"id":"$it","name":"A file"}""" }
            server.on("GET", session, FakeServer.json(200, sessionIn(client)))
        }
        isIn("p_by_hand")
        assertEquals("p_by_hand", placed(rec).clientId)
        isIn(null)
        assertEquals("taken out by hand", null, placed(rec).clientId)
        assertTrue("nobody asks who sees a file it does not go to", server.requestsTo("GET", members).isEmpty())
        isIn(BEFORE)
        assertEquals(PICKED, placed(rec).clientId)
        server.on("GET", session, FakeServer.json(404, """{"message":"gone"}"""))
        assertEquals("the session is gone, and the upload makes a new one", PICKED, placed(rec).clientId)
    }

    private fun sessionIn(client: String?): String {
        val all = Json.parseToJsonElement(ServerFixtures.sessionDetail()).jsonObject
        return (all + ("client" to Json.parseToJsonElement(client ?: "null"))).entries
            .joinToString(",", "{", "}") { (key, value) -> "\"$key\":$value" }
    }

    @Test
    fun `the upload sends the call there`() {
        app.storeRecording(clientId = BEFORE)
        app.graph.recordings.update(DEFAULT_RECORDING_ID) { it.copy(pickedFile = PICKED) }
        seenBy()
        server.on("POST", "/api/sessions", FakeServer.json(201, ServerFixtures.sessionCreated(uploadStatus = "ready")))
        val worker = TestListenableWorkerBuilder<UploadWorker>(app).setInputData(workDataOf("recording_id" to DEFAULT_RECORDING_ID)).build()
        val done = worker.startWork()
        pumpUntil("the upload") { done.isDone }
        assertEquals(ListenableWorker.Result.success(), done.get())
        val sent = Json.parseToJsonElement(server.requestsTo("POST", "/api/sessions").single().bodyText()).jsonObject
        assertEquals(PICKED, sent["client_id"]!!.jsonPrimitive.content)
    }

    private companion object {
        const val BEFORE = "p_before"
        const val PICKED = "p_picked"
    }
}
