package com.echoledger.mobile.net

import androidx.work.ListenableWorker
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.data.isPicked
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.DEFAULT_RECORDING_ID
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.peekRecording
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.ui.MainViewModel
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * `client_picked` (2.0.0-dt): the server hears that a person picked the project for this recording, and nothing when it got
 * there by itself (Custom words, a file picked while the call ran). The project's share links show only the first kind without
 * a yes, so a wrong true would show a call to people nobody meant it for.
 */
class PickedProjectTest : AppTest() {
    private val id = DEFAULT_RECORDING_ID
    private val session = "01JOPENSESSION000000000000"
    private val create = "/api/sessions"
    private val finish = "/api/sessions/$session/finish"

    @Before
    fun setUp() {
        runBlocking { app.pairLocally(server) }
        val taken = FakeServer.json(200, ServerFixtures.sessionCreated(uploadStatus = "ready", sessionId = session))
        server.on("POST", create, taken)
        server.on("POST", finish, taken)
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
    }

    private fun store(open: String? = null, change: (LocalRecording) -> LocalRecording = { it }) {
        app.storeRecording(clientId = USUAL)
        app.graph.recordings.update(id) { change(it.copy(serverSessionId = open)) }
    }

    private fun upload(): ListenableWorker.Result {
        val upload = TestListenableWorkerBuilder<UploadWorker>(app).setInputData(workDataOf("recording_id" to id)).build().startWork()
        pumpUntil("the upload to end") { upload.isDone }
        return upload.get()
    }

    /** What the server was asked at [path], in order. */
    private fun sent(path: String): List<JsonObject> {
        assertEquals(ListenableWorker.Result.success(), upload())
        return server.requestsTo("POST", path).map { ApiJson.parseToJsonElement(it.bodyText()).jsonObject }
    }

    /**
     * A null that is there: the server takes the recording out of its project. Left out, it keeps the one it has. And a person
     * picked it, so no contact who called and no rule files it again (2.0.0-dv).
     */
    private fun assertTakenOut(said: JsonObject) {
        assertEquals(JsonNull, said["client_id"])
        assertEquals(JsonPrimitive(true), said["client_picked"])
    }

    private fun assertSays(project: String, isPicked: Boolean, said: JsonObject) {
        assertEquals(JsonPrimitive(project), said["client_id"])
        assertEquals("only ever true, or not there", if (isPicked) JsonPrimitive(true) else null, said["client_picked"])
    }

    /** As the card of a waiting call does. */
    private fun pickOnTheCard(project: String?) {
        val vm = MainViewModel(app).clearedAfterTest()
        val change = vm.setPendingClient(id, project)
        pumpUntil("the choice") { change.isCompleted }
    }

    @Test
    fun `a project chosen for its words is nobody's pick, in a new session and in the one its captions opened`() {
        store()
        assertSays(USUAL, false, sent(create).single())
        store(open = session)
        assertSays(USUAL, false, sent(finish).single())
    }

    @Test
    fun `a project picked on the card of the call is, in both, and it is kept with the waiting recording`() {
        store()
        pickOnTheCard(OTHER)
        assertTrue("on the phone's disk", app.peekRecording(id)!!.isPicked)
        assertSays(OTHER, true, sent(create).single())
        store(open = session)
        pickOnTheCard(OTHER)
        assertSays(OTHER, true, sent(finish).single())
    }

    @Test
    fun `picking the same one it is in already counts as well`() {
        store()
        pickOnTheCard(USUAL)
        assertSays(USUAL, true, sent(create).single())
    }

    /** Its captions put the call into the project of Custom words on the server: without a word it would stay there. */
    @Test
    fun `no project picked on the card takes it out of the one its captions put it in`() {
        store(open = session)
        pickOnTheCard(OTHER)
        pickOnTheCard(null)
        assertFalse(app.peekRecording(id)!!.isPicked)
        assertTakenOut(sent(finish).single())
        assertTrue("as it goes out", "\"client_id\":null" in server.requestsTo("POST", finish).single().bodyText())
    }

    @Test
    fun `it says so again on the next try, and where the session is gone`() {
        store(open = session)
        pickOnTheCard(null)
        server.on("POST", finish, FakeServer.json(500, """{"message":"Server error"}"""))
        assertEquals(ListenableWorker.Result.retry(), upload())
        server.on("POST", finish, FakeServer.json(404, """{"message":"Session not found.","code":"session_not_found"}"""))
        assertTakenOut(sent(create).single())
        val asks = server.requestsTo("POST", finish).map { ApiJson.parseToJsonElement(it.bodyText()).jsonObject }
        assertEquals(2, asks.size)
        asks.forEach(::assertTakenOut)
    }

    /** The server finishes the open session it finds under the recording's reference, so the create says it too. */
    @Test
    fun `it says so when the phone never got the session's id`() {
        store()
        pickOnTheCard(null)
        assertTakenOut(sent(create).single())
    }

    /** It may have been filed on another device meanwhile. */
    @Test
    fun `without a project that nobody picked nothing is said`() {
        for ((open, path) in listOf(null to create, session to finish)) {
            store(open) { it.copy(clientId = null) }
            val said = sent(path).single()
            assertFalse(path, "client_id" in said || "client_picked" in said)
        }
    }

    @Test
    fun `a project picked after no project goes there`() {
        store(open = session)
        pickOnTheCard(null)
        pickOnTheCard(OTHER)
        assertSays(OTHER, true, sent(finish).single())
    }

    /** Somebody put it there and not into the one of its captions, where it would be shown after that one's yes. */
    @Test
    fun `a picked project that is gone does not leave it in the one its captions put it in`() {
        store(open = session)
        pickOnTheCard(OTHER)
        server.on("POST", finish) { request ->
            if (ApiJson.parseToJsonElement(request.bodyText()).jsonObject["client_id"] == JsonPrimitive(OTHER)) {
                FakeServer.json(404, """{"message":"Project not found.","code":"client_not_found"}""")
            } else {
                FakeServer.json(200, ServerFixtures.sessionCreated(uploadStatus = "ready", sessionId = session))
            }
        }
        assertTakenOut(sent(finish).last())
    }

    @Test
    fun `a file picked while the call ran is filed by itself, also over a pick for another one`() {
        server.on("GET", "/api/clients/$OTHER/members", FakeServer.json(200, """{"people":[],"links":[]}"""))
        store { it.copy(pickedFile = OTHER, pickedClient = USUAL) }
        assertSays(OTHER, false, sent(create).single())
    }

    @Test
    fun `a pick goes with a project that is gone, and one made meanwhile counts`() {
        store { it.copy(pickedClient = USUAL) }
        server.on("POST", create) { request ->
            val asked = ApiJson.parseToJsonElement(request.bodyText()).jsonObject
            if (asked["client_id"] != JsonPrimitive(USUAL)) {
                return@on FakeServer.json(200, ServerFixtures.sessionCreated(uploadStatus = "ready"))
            }
            app.graph.recordings.update(id) { it.copy(clientId = OTHER, pickedClient = OTHER) }
            FakeServer.json(404, """{"message":"Project not found.","code":"client_not_found"}""")
        }
        val asks = sent(create)
        assertEquals(2, asks.size)
        assertSays(USUAL, true, asks[0])
        assertSays(OTHER, true, asks[1])
    }

    @Test
    fun `no project picked while a deleted one is refused goes along with the next ask`() {
        store()
        server.on("POST", create) { request ->
            if (ApiJson.parseToJsonElement(request.bodyText()).jsonObject["client_id"] == JsonPrimitive(USUAL)) {
                app.graph.recordings.update(id) { it.copy(clientId = null, pickedNoClient = true) }
                FakeServer.json(404, """{"message":"Project not found.","code":"client_not_found"}""")
            } else {
                FakeServer.json(200, ServerFixtures.sessionCreated(uploadStatus = "ready"))
            }
        }
        val asks = sent(create)
        assertEquals(2, asks.size)
        assertTakenOut(asks[1])
    }

    @Test
    fun `a picked project that is gone is said to be none, and picked`() {
        store { it.copy(pickedClient = USUAL) }
        server.on("POST", create) { request ->
            if (ApiJson.parseToJsonElement(request.bodyText()).jsonObject["client_id"] == JsonPrimitive(USUAL)) {
                FakeServer.json(404, """{"message":"Project not found.","code":"client_not_found"}""")
            } else {
                FakeServer.json(200, ServerFixtures.sessionCreated(uploadStatus = "ready"))
            }
        }
        assertTakenOut(sent(create).last())
    }

    private companion object {
        /** The one under Custom words, where every new recording goes. */
        const val USUAL = "01JUSUAL000000000000000000"
        const val OTHER = "01JOTHER000000000000000000"
    }
}
