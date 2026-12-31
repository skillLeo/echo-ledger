package com.echoledger.mobile.ui

import androidx.lifecycle.viewModelScope
import androidx.work.WorkManager
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.core.PairingPayload
import com.echoledger.mobile.net.UploadWorker
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.awaitAppIdle
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.peekRecording
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.testsupport.signInUntilRead
import com.echoledger.mobile.testsupport.signOutLocally
import com.echoledger.mobile.testsupport.storeRecording
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * Whose the waiting recordings are while somebody signs in: the new key is in use before the server has said whose account
 * it is, and for longer when that read fails. Ana has signed out, and one of her recordings still waits on the phone. The
 * project she had chosen for new ones is hers as well. When the phone never learned whose account hers was, it can't tell
 * that Ben is someone else: what she made in a project then stays in it.
 */
class SignInOwnerTest : AppTest() {
    private val anas = "anas"
    private val bens = "bens"
    private val inProject = "anas-in-a-project"
    private val project = "01JANASPROJECT000000000000"
    private val openSession = "01JOPENSESSION000000000000"
    private val create = "/api/sessions"
    private val finish = "/api/sessions/$openSession/finish"
    private val projectGone = FakeServer.json(404, """{"message":"Project not found.","code":"client_not_found"}""")
    private val sessionGone = FakeServer.json(404, """{"message":"Session not found.","code":"session_not_found"}""")
    private val taken = FakeServer.json(200, ServerFixtures.sessionCreated(uploadStatus = "ready", sessionId = openSession))
    private val nothing = emptyList<String?>()
    private lateinit var ana: Owner
    private lateinit var vm: MainViewModel

    /** The server says whose account it is once this opens. */
    private lateinit var answer: FakeServer.Hold

    /** An account the phone knows by its server alone. */
    private val unread: Owner get() = Owner.of(server.baseUrl, null)

    @Before
    fun setUp() {
        ana = runBlocking { app.signInLocally(server, "ana@example.com", "1|ana") }
        app.storeRecording(id = anas)
        runBlocking { app.signOutLocally() }
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        answer = server.hold()
        vm = MainViewModel(app).clearedAfterTest()
    }

    private fun settings() = runBlocking { app.graph.settings.current() }

    /** [project] was chosen for new recordings under the account before: Ana's, or [under]. */
    private fun chosenBefore(under: Owner = ana) = runBlocking {
        app.graph.settings.update { it.copy(account = under, clientId = project) }
    }

    private fun untilSignedIn() {
        answer.open()
        pumpUntil("the sign-in to be over") { !vm.busy.value }
    }

    /** Ben signs in with his email, or ([typed] false) without typing one, and the server has said that it is him. */
    private fun benSignsIn(typed: Boolean = true) {
        vm.signInUntilRead(server, answer, "ben@example.com", "2|ben", typed)
        untilSignedIn()
    }

    /**
     * Ben signs in while one more recording in Ana's project is being saved: it comes into the library as the first one that the
     * sign-in found there is being marked, too late for that look.
     */
    private fun benSignsInAsOneIsSaved() {
        var marked: Owner? = null
        CoroutineScope(Dispatchers.Unconfined).launch {
            app.graph.recordings.changes.drop(1).first()
            marked = app.graph.recordings.get(anas)!!.owner
            app.storeRecording(id = inProject, clientId = project)
        }
        benSignsIn()
        assertNotNull("the sign-in had looked by then", marked)
    }

    /**
     * Nobody has read whose account Ana's was: [known] is what the phone has kept of it. Her recording is in her project,
     * with the [session] its captions opened, and the server refuses that project to everyone else.
     */
    private fun anaWasNeverRead(known: Owner?, session: String? = null) {
        runBlocking { app.graph.settings.update { it.copy(account = known) } }
        app.graph.recordings.update(anas) { it.copy(clientId = project, serverSessionId = session) }
        server.on("POST", "$create|$finish") { request -> if (project in request.bodyText()) projectGone else taken }
    }

    /** The upload of [id] runs now, to its end. */
    private fun upload(id: String) {
        val upload = TestListenableWorkerBuilder<UploadWorker>(app).setInputData(workDataOf("recording_id" to id)).build().startWork()
        pumpUntil("the upload to end") { upload.isDone }
    }

    /** The key [id] is sent with when its upload runs now; none: nothing of it leaves the phone. */
    private fun sentWith(id: String): List<String?> {
        val before = server.requestsTo("POST", create).size
        upload(id)
        return server.requestsTo("POST", create).drop(before).map { it.headers["Authorization"] }.distinct()
    }

    /** Whether each request to [path] named Ana's project, in order. */
    private fun namedHers(path: String): List<Boolean> = server.requestsTo("POST", path).map { project in it.bodyText() }

    /** The upload of [id] that WorkManager holds (it starts none by itself in a test). */
    private fun asked(id: String) = WorkManager.getInstance(app).getWorkInfosForUniqueWork("upload-$id").get().map { it.id }

    private fun assertWaitsForAna(id: String = anas) {
        val rec = app.graph.recordings.get(id)!!
        assertEquals(ana, rec.owner)
        assertEquals("queued", rec.state)
        assertEquals("its line", UploadWorker.held(ana), rec.lastError)
        assertTrue("its sound is here", app.graph.recordings.encryptedFile(id).exists())
    }

    private fun assertStaysInHerProject(id: String = anas) {
        val rec = app.graph.recordings.get(id)!!
        assertEquals(project, rec.clientId)
        assertEquals("made under an account nobody has read", unread, rec.owner)
        assertEquals("with Try again", "failed", rec.state)
        assertTrue("its sound is here", app.graph.recordings.encryptedFile(id).exists())
    }

    @Test
    fun `an upload that runs while the new account is still being read sends nothing of the one before`() {
        vm.signInUntilRead(server, answer, "ben@example.com", "2|ben")

        assertEquals("while Ben is being read", nothing, sentWith(anas))
        assertWaitsForAna()
        untilSignedIn()
        assertEquals("nor afterwards", nothing, sentWith(anas))
    }

    @Test
    fun `nor does it while only the server knows who has signed in`() {
        vm.signInUntilRead(server, answer, "ben@example.com", "2|ben", typed = false)

        assertEquals("while the phone does not know that it is Ben", nothing, sentWith(anas))
        assertWaitsForAna()
        untilSignedIn()
        assertEquals("ben@example.com", settings().account?.email)
        assertEquals("nor as Ben", nothing, sentWith(anas))
    }

    @Test
    fun `when the app ends before the new account was read the recordings of the one before still wait`() {
        vm.signInUntilRead(server, answer, "ben@example.com", "2|ben")
        vm.viewModelScope.cancel()
        answer.open()
        awaitAppIdle()

        assertEquals("the phone names Ben", "ben@example.com", settings().account?.email)
        assertEquals(nothing, sentWith(anas))
        assertWaitsForAna()
    }

    @Test
    fun `what the new person records while the account is still being read is theirs`() {
        vm.signInUntilRead(server, answer, "ben@example.com", "2|ben")
        app.storeRecording(id = bens)
        untilSignedIn()

        assertNull(app.graph.recordings.get(bens)!!.owner)
        assertEquals(listOf("Bearer 2|ben"), sentWith(bens))
    }

    @Test
    fun `the same person without a typed email gets everything sent once the server has said who it is`() {
        vm.signInUntilRead(server, answer, "ana@example.com", "3|ana", typed = false)
        assertEquals("until then it waits", nothing, sentWith(anas))
        untilSignedIn()

        pumpUntil("its upload to be asked for") { asked(anas).isNotEmpty() }
        assertEquals(ana, settings().account)
        assertEquals(listOf("Bearer 3|ana"), sentWith(anas))
        assertNotEquals("no line says that it waits", UploadWorker.held(ana), app.graph.recordings.get(anas)!!.lastError)
    }

    @Test
    fun `an account that could not be read is learned from the next read and what waited for it goes`() {
        server.on("POST", "/api/devices/register", FakeServer.json(201, ServerFixtures.registerResponse(token = "3|ana")))
        server.on("GET", "/api/account", FakeServer.json(500, """{"message":"Server error"}"""))
        vm.pairWith(PairingPayload(server.baseUrl, "TEST2345", emptyList()), "Phone")
        untilSignedIn()
        pumpUntil("its upload to be asked for") { asked(anas).isNotEmpty() }
        assertEquals("while nobody knows whose the key is", nothing, sentWith(anas))
        assertWaitsForAna()

        val before = asked(anas)
        server.on("GET", "/api/account", FakeServer.json(200, """{"email":"ana@example.com"}"""))
        vm.refresh()
        pumpUntil("its upload to be asked for again") { asked(anas) != before }
        assertEquals(ana, settings().account)
        assertEquals(listOf("Bearer 3|ana"), sentWith(anas))
    }

    @Test
    fun `an account the phone never kept is learned from the next read and what was made under it waits for it`() {
        runBlocking {
            app.signInLocally(server, "ana@example.com", "1|ana")
            app.graph.settings.update { it.copy(account = null) }
        }
        app.storeRecording(id = inProject, clientId = project)
        server.on("GET", "/api/account", FakeServer.json(200, """{"email":"ana@example.com"}"""))
        vm.refresh()
        pumpUntil("her account to be known") { settings().account == ana }
        awaitAppIdle()
        runBlocking { app.signOutLocally() }

        benSignsIn()

        assertEquals("ben@example.com", settings().account?.email)
        listOf(anas, inProject).forEach { id ->
            assertEquals("nothing of $id", nothing, sentWith(id))
            assertWaitsForAna(id)
        }
        assertEquals(project, app.graph.recordings.get(inProject)!!.clientId)
    }

    @Test
    fun `a recording in a project stays in it when nobody ever read whose account it was made under`() {
        anaWasNeverRead(known = unread)
        benSignsIn()

        upload(anas)

        assertEquals("asked for once, in her project", listOf(true), namedHers(create))
        assertStaysInHerProject()
    }

    @Test
    fun `it stays in it when the phone kept nothing of that account and only the server knows who signs in next`() {
        anaWasNeverRead(known = null)
        benSignsIn(typed = false)

        upload(anas)

        assertEquals("ben@example.com", settings().account?.email)
        assertEquals("asked for once, in her project", listOf(true), namedHers(create))
        assertStaysInHerProject()
    }

    @Test
    fun `one with an open session stays in its project as well and is asked for once`() {
        anaWasNeverRead(known = unread, session = openSession)
        benSignsIn()

        upload(anas)

        assertEquals(listOf(true), namedHers(finish))
        assertEquals("no other session", 0, server.requestsTo("POST", create).size)
        assertStaysInHerProject()
        assertEquals("its session stays too", openSession, app.graph.recordings.get(anas)!!.serverSessionId)
    }

    @Test
    fun `it stays in its project when that session is not there for the next person`() {
        anaWasNeverRead(known = unread, session = openSession)
        server.on("POST", finish, sessionGone)
        benSignsIn()

        upload(anas)

        assertEquals(listOf(true), namedHers(finish))
        assertEquals("nor is a new one asked for without her project", listOf(true), namedHers(create))
        assertStaysInHerProject()
    }

    @Test
    fun `back with the person who made it such a recording goes into its project`() {
        anaWasNeverRead(known = unread)
        benSignsIn()
        upload(anas)
        assertStaysInHerProject()
        awaitAppIdle()
        runBlocking { app.signOutLocally() }

        server.on("POST", create, taken)
        vm.signInUntilRead(server, answer, "ana@example.com", "3|ana")
        untilSignedIn()
        vm.retryUpload(anas)
        pumpUntil("it to wait again") { app.peekRecording(anas)?.state == "queued" }

        assertEquals(listOf("Bearer 3|ana"), sentWith(anas))
        assertEquals("in her project", listOf(true, true), namedHers(create))
        assertNull("sent, so no longer on the phone", app.graph.recordings.get(anas))
    }

    @Test
    fun `one that was still being saved when the sign-in looked at the library waits for Ana as well`() {
        benSignsInAsOneIsSaved()

        assertEquals(nothing, sentWith(inProject))
        assertWaitsForAna(inProject)
    }

    @Test
    fun `such a one stays in its project when nobody ever read whose account hers was`() {
        anaWasNeverRead(known = unread)
        benSignsInAsOneIsSaved()

        upload(inProject)

        assertEquals("asked for once, in her project", listOf(true), namedHers(create))
        assertStaysInHerProject(inProject)
    }

    @Test
    fun `a project chosen under another account is gone once the new key is here`() {
        chosenBefore()
        vm.signInUntilRead(server, answer, "ben@example.com", "2|ben")

        assertNull("while Ben is being read", settings().clientId)
        untilSignedIn()
        assertNull("nor afterwards", settings().clientId)
    }

    @Test
    fun `a project chosen on another server is gone once the new key is here`() {
        chosenBefore(under = Owner.of("https://before.example.com", "ana@example.com"))
        vm.signInUntilRead(server, answer, "ana@example.com", "3|ana")

        assertNull(settings().clientId)
        untilSignedIn()
        assertNull(settings().clientId)
    }

    @Test
    fun `the same person keeps the chosen project`() {
        chosenBefore()
        vm.signInUntilRead(server, answer, "ana@example.com", "3|ana")

        assertEquals("while she is being read", project, settings().clientId)
        untilSignedIn()
        assertEquals("and afterwards", project, settings().clientId)
    }

    @Test
    fun `the same person keeps the chosen project while only the server knows who it is`() {
        chosenBefore()
        vm.signInUntilRead(server, answer, "ana@example.com", "3|ana", typed = false)

        assertEquals("while the phone does not know who it is", project, settings().clientId)
        untilSignedIn()
        assertEquals(ana, settings().account)
        assertEquals("once it does", project, settings().clientId)
    }
}
