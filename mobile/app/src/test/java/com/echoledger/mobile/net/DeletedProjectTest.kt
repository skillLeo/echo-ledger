package com.echoledger.mobile.net

import androidx.work.ListenableWorker
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.LanguageMarkDto
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.data.MarkerDto
import com.echoledger.mobile.data.PauseDto
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.DEFAULT_RECORDING_ID
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.peekRecording
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.settle
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.ui.MainViewModel
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.MockResponse
import mockwebserver3.RecordedRequest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * A recording whose project was deleted (`404 client_not_found`) goes into the account without it: the phone keeps it so
 * first, then asks the same once more, in the other project it has by then if there is one. New recordings don't carry
 * that project any longer. While nobody can say whose a recording is, it stays on the phone in its project.
 */
class DeletedProjectTest : AppTest() {
    private val id = DEFAULT_RECORDING_ID
    private val deleted = "01JDELETED0000000000000000"
    private val other = "01JOTHER000000000000000000"
    private val openSession = "01JOPENSESSION000000000000"
    private val create = "/api/sessions"
    private val finish = "/api/sessions/$openSession/finish"
    private val projectGone = FakeServer.json(404, """{"message":"Project not found.","code":"client_not_found"}""")
    private val sessionGone = FakeServer.json(404, """{"message":"Session not found.","code":"session_not_found"}""")
    private val serverError = FakeServer.json(500, """{"message":"Server error"}""")
    private val taken = FakeServer.json(200, ServerFixtures.sessionCreated(uploadStatus = "ready", sessionId = openSession))
    private lateinit var ana: Owner

    @Before
    fun setUp() {
        ana = runBlocking { app.signInLocally(server, "ana@example.com") }
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
    }

    /**
     * Ana's recording in the deleted project, with everything that goes along with one. [session]: open since its captions.
     * [owner]: whose the phone says it is (null: the account's that is signed in, which is hers).
     */
    private fun store(session: String? = null, state: String = "queued", owner: Owner? = ana): LocalRecording {
        app.storeRecording(state = state, clientId = deleted, callerName = "Sara", title = "Budget")
        return app.graph.recordings.update(id) {
            it.copy(
                owner = owner,
                serverSessionId = session,
                language = "ur",
                markers = listOf(MarkerDto(5_000, "Price")),
                pauses = listOf(PauseDto(7_000, 3_000)),
                languageMarks = listOf(LanguageMarkDto(8_000, "en")),
                skipDuplicate = true,
                transcribe = false
            )
        }!!
    }

    /** Hers in the project [other], with the deleted one picked for it during its call. */
    private fun storePicked() {
        store()
        app.graph.recordings.update(id) { it.copy(clientId = other, pickedFile = deleted) }
        server.on("GET", "/api/clients/$deleted/members", FakeServer.json(200, """{"people":[],"links":[]}"""))
    }

    private fun run(): ListenableWorker.Result {
        val upload = TestListenableWorkerBuilder<UploadWorker>(app).setInputData(workDataOf("recording_id" to id)).build().startWork()
        pumpUntil("the upload to end") { upload.isDone }
        return upload.get()
    }

    private fun body(request: RecordedRequest): JsonObject = ApiJson.parseToJsonElement(request.bodyText()).jsonObject

    /** What was asked at [path], in order. */
    private fun asked(path: String): List<JsonObject> = server.requestsTo("POST", path).map(::body)

    /** The project each of them named, in order; null: none. */
    private fun named(path: String): List<String?> = asked(path).map { it["client_id"]?.jsonPrimitive?.content }

    /** [path] refuses whatever names a project, for it is gone, and gives [answer] to what names none. */
    private fun refuseProject(path: String, answer: () -> MockResponse = { taken }) = server.on("POST", path) { request ->
        if ("client_id" in body(request)) projectGone else answer()
    }

    /** Only the deleted project is refused for a new session; [answer] is for every other and for none. */
    private fun refuseDeleted(answer: () -> MockResponse = { taken }) = server.on("POST", create) { request ->
        if (body(request)["client_id"] == JsonPrimitive(deleted)) projectGone else answer()
    }

    private fun assertAskedOnceMoreWithoutProject(path: String) {
        val asks = asked(path)
        assertEquals("once more, and no more often", 2, asks.size)
        assertEquals(JsonPrimitive(deleted), asks[0]["client_id"])
        assertEquals("the same, only without the project", asks[0] - "client_id", asks[1])
        val along = setOf("artifacts", "title", "caller", "language", "markers", "pauses", "language_marks", "transcribe")
        assertEquals("with everything that goes along", along, asks[1].keys.intersect(along))
    }

    private fun assertInTheAccount() = assertNull("sent, so no longer on the phone", app.graph.recordings.get(id))

    private fun assertStaysInItsProject() {
        assertEquals("asked for once, in its project", listOf(deleted), named(create))
        val kept = app.graph.recordings.get(id)!!
        assertEquals(deleted, kept.clientId)
        assertEquals("with Try again", "failed", kept.state)
        assertTrue("its sound is here", app.graph.recordings.encryptedFile(id).exists())
    }

    private fun choose(project: String) = runBlocking { app.graph.settings.update { it.copy(clientId = project) } }

    private fun chosen(): String? = runBlocking { app.graph.settings.current().clientId }

    @Test
    fun `its open session is finished once more without the project`() {
        store(session = openSession)
        refuseProject(finish)

        assertEquals(ListenableWorker.Result.success(), run())

        assertAskedOnceMoreWithoutProject(finish)
        assertTrue("no second session", asked(create).isEmpty())
        assertInTheAccount()
    }

    @Test
    fun `without an open session one is asked for once more without the project`() {
        store()
        refuseProject(create)

        assertEquals(ListenableWorker.Result.success(), run())

        assertAskedOnceMoreWithoutProject(create)
        assertEquals("under the same reference", JsonPrimitive(id), asked(create)[1]["client_ref"])
        assertEquals("the check for a copy too", JsonPrimitive(true), asked(create)[1]["skip_duplicate"])
        assertInTheAccount()
    }

    @Test
    fun `the phone keeps it without the project before it asks again, and the next try names none`() {
        val before = store(session = openSession)
        var kept: LocalRecording? = null
        refuseProject(finish) {
            kept = app.peekRecording(id)
            serverError
        }

        assertEquals(ListenableWorker.Result.retry(), run())

        assertEquals("nothing else of it changes", before.copy(clientId = null, state = "uploading"), kept)
        refuseProject(finish)
        assertEquals(ListenableWorker.Result.success(), run())
        assertEquals("the next try asks once", 3, asked(finish).size)
        assertFalse("client_id" in asked(finish)[2])
        assertInTheAccount()
    }

    @Test
    fun `one that failed for it goes through with Try again`() {
        store(state = "failed")
        refuseProject(create)
        MainViewModel(app).clearedAfterTest().retryUpload(id)
        pumpUntil("it to wait again") { app.peekRecording(id)?.state == "queued" }

        assertEquals(ListenableWorker.Result.success(), run())

        assertAskedOnceMoreWithoutProject(create)
        assertInTheAccount()
    }

    @Test
    fun `refused without a project too it fails as before and is not asked for again`() {
        store()
        server.on("POST", create, projectGone)

        assertEquals(ListenableWorker.Result.failure(), run())

        assertEquals(2, asked(create).size)
        assertEquals("failed", app.graph.recordings.get(id)!!.state)
        assertTrue("its sound is here", app.graph.recordings.encryptedFile(id).exists())
    }

    @Test
    fun `an open session refused without a project too doesn't go round in circles`() {
        store(session = openSession)
        server.on("POST", "$create|$finish", projectGone)

        assertEquals(ListenableWorker.Result.failure(), run())

        assertEquals("with the project, then without", 2, asked(finish).size)
        assertEquals("then a new one, as for any session that is not there", 1, asked(create).size)
        assertEquals("failed", app.graph.recordings.get(id)!!.state)
        assertTrue("its sound is here", app.graph.recordings.encryptedFile(id).exists())
    }

    @Test
    fun `a deleted session is still made anew in its project`() {
        choose(deleted)
        store(session = openSession)
        server.on("POST", finish, sessionGone)
        server.on("POST", create, taken)

        assertEquals(ListenableWorker.Result.success(), run())

        assertEquals(1, asked(finish).size)
        val anew = asked(create).single()
        assertEquals("the project is there", JsonPrimitive(deleted), anew["client_id"])
        assertNotEquals("a new reference", JsonPrimitive(id), anew["client_ref"])
        assertEquals("and stays chosen", deleted, chosen())
    }

    @Test
    fun `with its session deleted as well it is made anew without the project`() {
        store(session = openSession)
        server.on("POST", finish, sessionGone)
        refuseProject(create)

        assertEquals(ListenableWorker.Result.success(), run())

        assertEquals(listOf(true, false), asked(create).map { "client_id" in it })
        assertInTheAccount()
    }

    @Test
    fun `the refused project is no longer chosen for new recordings`() {
        choose(deleted)
        store()
        refuseProject(create)

        assertEquals(ListenableWorker.Result.success(), run())

        assertNull(chosen())
    }

    @Test
    fun `another project that is chosen by then stays chosen`() {
        choose(other)
        store()
        refuseProject(create)

        assertEquals(ListenableWorker.Result.success(), run())

        assertEquals(other, chosen())
    }

    @Test
    fun `its own project stays when the one picked for it during the call is the deleted one`() {
        storePicked()
        refuseDeleted { serverError }

        assertEquals(ListenableWorker.Result.retry(), run())

        assertEquals("then its own", listOf(deleted, other), named(create))
        assertEquals(other, app.graph.recordings.get(id)!!.clientId)
    }

    @Test
    fun `it goes into its own project when the one picked for it during the call is the deleted one`() {
        storePicked()
        refuseDeleted()

        assertEquals(ListenableWorker.Result.success(), run())

        assertEquals(listOf(deleted, other), named(create))
        assertInTheAccount()
    }

    @Test
    fun `with its own project gone as well it goes without any`() {
        storePicked()
        var kept: LocalRecording? = null
        refuseProject(create) {
            kept = app.peekRecording(id)
            taken
        }

        assertEquals(ListenableWorker.Result.success(), run())

        assertEquals("each once, then none", listOf(deleted, other, null), named(create))
        assertNull("the phone keeps it without them first", kept!!.clientId)
        assertInTheAccount()
    }

    @Test
    fun `a project chosen for it while it is asked for is the one it goes into`() {
        store()
        server.on("POST", create) { request ->
            if (body(request)["client_id"] == JsonPrimitive(deleted)) {
                app.graph.recordings.update(id) { it.copy(clientId = other) }
                projectGone
            } else {
                taken
            }
        }

        assertEquals(ListenableWorker.Result.success(), run())

        assertEquals(listOf(deleted, other), named(create))
        assertInTheAccount()
    }

    @Test
    fun `what the person signed in now has made goes without it too`() {
        store(owner = null)
        refuseProject(create)

        assertEquals(ListenableWorker.Result.success(), run())

        assertAskedOnceMoreWithoutProject(create)
        assertInTheAccount()
    }

    @Test
    fun `while nobody can say whose it is it stays on the phone in its project`() {
        choose(deleted)
        store(owner = Owner.of(server.baseUrl, null))
        refuseProject(create)

        assertEquals(ListenableWorker.Result.failure(), run())

        assertStaysInItsProject()
        assertEquals("the choice stays as well", deleted, chosen())
    }

    @Test
    fun `it stays in its project when a sign-in leaves that open while it is asked for`() {
        store(owner = null)
        server.on("POST", create) { request ->
            app.graph.recordings.update(id) { it.copy(owner = Owner.of(server.baseUrl, null)) }
            if ("client_id" in body(request)) projectGone else taken
        }

        assertEquals(ListenableWorker.Result.failure(), run())

        assertStaysInItsProject()
    }

    @Test
    fun `one that has left the phone by then is not asked for again`() {
        store()
        server.on("POST", create) {
            app.graph.recordings.delete(id)
            projectGone
        }

        assertEquals(ListenableWorker.Result.failure(), run())

        assertEquals(listOf(deleted), named(create))
    }

    @Test
    fun `a project deleted on this phone is no longer chosen for new recordings`() {
        choose(deleted)
        server.on("DELETE", "/api/clients/$deleted", FakeServer.json(200, """{"moved_sessions":1,"moved_projects":0}"""))
        val vm = MainViewModel(app).clearedAfterTest()

        assertTrue(settle { vm.deleteProject(deleted) })

        assertNull(chosen())
    }

    @Test
    fun `the choice stays when another project is deleted and when the server deletes nothing`() {
        choose(deleted)
        server.on("DELETE", "/api/clients/$other", FakeServer.json(200, """{"moved_sessions":0,"moved_projects":0}"""))
        server.on("DELETE", "/api/clients/$deleted", FakeServer.json(403, """{"message":"Not allowed.","code":"not_allowed"}"""))
        val vm = MainViewModel(app).clearedAfterTest()

        assertTrue(settle { vm.deleteProject(other) })
        assertFalse(settle { vm.deleteProject(deleted) })

        assertEquals(deleted, chosen())
    }
}
