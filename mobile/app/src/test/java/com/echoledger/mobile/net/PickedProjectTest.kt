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

    /** What the server was asked at [path], in order. */
    private fun sent(path: String): List<JsonObject> {
        val upload = TestListenableWorkerBuilder<UploadWorker>(app).setInputData(workDataOf("recording_id" to id)).build().startWork()
        pumpUntil("the upload to end") { upload.isDone }
        assertEquals(ListenableWorker.Result.success(), upload.get())
        return server.requestsTo("POST", path).map { ApiJson.parseToJsonElement(it.bodyText()).jsonObject }
    }

    private fun assertSays(project: String?, isPicked: Boolean, said: JsonObject) {
        assertEquals(project?.let(::JsonPrimitive), said["client_id"])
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
    fun `picking the same one it is in already counts as well, and no project is no pick`() {
        store()
        pickOnTheCard(USUAL)
        assertSays(USUAL, true, sent(create).single())
        store(open = session)
        pickOnTheCard(OTHER)
        pickOnTheCard(null)
        assertFalse(app.peekRecording(id)!!.isPicked)
        assertSays(null, false, sent(finish).single())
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
    fun `without its project nothing is said of a pick`() {
        store { it.copy(pickedClient = USUAL) }
        server.on("POST", create) { request ->
            if ("client_id" in ApiJson.parseToJsonElement(request.bodyText()).jsonObject) {
                FakeServer.json(404, """{"message":"Project not found.","code":"client_not_found"}""")
            } else {
                FakeServer.json(200, ServerFixtures.sessionCreated(uploadStatus = "ready"))
            }
        }
        assertSays(null, false, sent(create).last())
    }

    private companion object {
        /** The one under Custom words, where every new recording goes. */
        const val USUAL = "01JUSUAL000000000000000000"
        const val OTHER = "01JOTHER000000000000000000"
    }
}
