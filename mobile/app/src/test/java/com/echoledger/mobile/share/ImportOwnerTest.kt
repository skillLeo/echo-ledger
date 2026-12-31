package com.echoledger.mobile.share

import android.content.Intent
import android.net.Uri
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.net.UploadWorker
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.sampleBytes
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.testsupport.signOutLocally
import com.echoledger.mobile.testsupport.whileSaving
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Robolectric

/**
 * Whose a picked or a shared file is: it stays with the account it was read under, whoever signs in before it is in the
 * library. It is read for a project that the server has for nobody who asks here.
 */
class ImportOwnerTest : AppTest() {
    private val chosen = "01JPROJECT0000000000000000"
    private val note = Uri.parse("content://test.audio/files/1")
    private val ana: Owner get() = Owner.of(server.baseUrl, "ana@example.com")

    @Before
    fun aFileAndItsServer() {
        ShareImportActivityTest.SharedFiles.files.clear()
        ShareImportActivityTest.SharedFiles.files["1"] = "Voice note.opus" to sampleBytes(2_500)
        ShareImportActivity.importing = null
        Robolectric.setupContentProvider(ShareImportActivityTest.SharedFiles::class.java, "test.audio")
        server.on("POST", "/api/sessions") { request ->
            if (chosen in request.bodyText()) {
                FakeServer.json(404, """{"message":"Project not found.","code":"client_not_found"}""")
            } else {
                FakeServer.json(200, ServerFixtures.sessionCreated(uploadStatus = "ready"))
            }
        }
    }

    /** This phone is signed in, with the project chosen: as Ana, or ([read] false) while nobody has read whose account it is. */
    private fun signedIn(read: Boolean) = runBlocking {
        if (read) app.signInLocally(server, "ana@example.com") else app.pairLocally(server)
        app.graph.settings.update { it.copy(clientId = chosen) }
    }

    private fun benSignsIn() {
        runBlocking {
            app.signOutLocally()
            app.signInLocally(server, "ben@example.com", "2|ben")
        }
    }

    /** The file picked in Voice notes & files for the project, as it is stored. */
    private fun picked(): LocalRecording {
        val read = FileImport.import(app, app.graph, listOf(FileImport.describe(app, note)), clientId = chosen, language = null)
        return app.graph.recordings.get(read.imported.single())!!
    }

    /** The file shared into the app, as it is stored. [meanwhile] happens while the sheet asks what to do with it. */
    private fun shared(meanwhile: () -> Unit = {}): LocalRecording {
        val intent = Intent(Intent.ACTION_SEND).setType("audio/ogg").putExtra(Intent.EXTRA_STREAM, note)
        val sheet = buildActivity(ShareImportActivity::class.java, intent).create().get()
        pumpUntil("the sheet to ask") { sheet.asking != null }
        meanwhile()
        sheet.choose(true)
        pumpUntil("the share to finish") { sheet.isFinishing }
        return app.graph.recordings.all().single()
    }

    /** The upload of [id] runs now, to its end: each session it asked the server for, with which key and whether in the project. */
    private fun asked(id: String): List<Pair<String?, Boolean>> {
        val upload = TestListenableWorkerBuilder<UploadWorker>(app).setInputData(workDataOf("recording_id" to id)).build().startWork()
        pumpUntil("the upload to end") { upload.isDone }
        return server.requestsTo("POST", "/api/sessions").map { it.headers["Authorization"] to (chosen in it.bodyText()) }
    }

    /** [rec] was read before Ben signed in, and nobody can say whether that was someone else. */
    private fun assertStaysInProject(rec: LocalRecording) {
        assertEquals("read under an account nobody has read", Owner.of(server.baseUrl, null), rec.owner)
        assertEquals("asked for once, as Ben and in its project", listOf("Bearer 2|ben" to true), asked(rec.id))
        assertHere(rec.id, state = "failed")
    }

    private fun assertWaitsForAna(rec: LocalRecording) {
        assertEquals(ana, rec.owner)
        assertTrue("the server is asked nothing", asked(rec.id).isEmpty())
        assertHere(rec.id, state = "queued")
    }

    private fun assertHere(id: String, state: String) {
        val here = app.graph.recordings.get(id)!!
        assertEquals(state, here.state)
        assertEquals("it keeps its project", chosen, here.clientId)
        assertTrue("its sound is here", app.graph.recordings.encryptedFile(id).exists())
    }

    /** [rec] was read while nobody else signed in: it leaves a project that is gone, as any other recording does. */
    private fun assertGoesOn(rec: LocalRecording) {
        assertNull(rec.owner)
        assertEquals("read for the project", chosen, rec.clientId)
        assertEquals(listOf("Bearer 7|eld_testtoken" to true, "Bearer 7|eld_testtoken" to false), asked(rec.id))
        assertNull("sent, so no longer on the phone", app.graph.recordings.get(rec.id))
    }

    @Test
    fun `a picked file stays in its project when someone signs in while it is read under an account nobody ever read`() {
        app.whileSaving { benSignsIn() }
        signedIn(read = false)

        assertStaysInProject(picked())
    }

    @Test
    fun `so does a shared file`() {
        app.whileSaving { benSignsIn() }
        signedIn(read = false)

        assertStaysInProject(shared())
    }

    @Test
    fun `and one that is shared by a sheet that was open before they signed in`() {
        signedIn(read = false)

        assertStaysInProject(shared { benSignsIn() })
    }

    @Test
    fun `a picked file waits for the account it was read under when that one is known`() {
        app.whileSaving { benSignsIn() }
        signedIn(read = true)

        assertWaitsForAna(picked())
    }

    @Test
    fun `a shared file waits for the account its sheet was opened under when that one is known`() {
        signedIn(read = true)

        assertWaitsForAna(shared { benSignsIn() })
    }

    @Test
    fun `while the same one stays signed in a picked file goes on as before, also when the account is read meanwhile`() {
        app.whileSaving { runBlocking { app.graph.settings.update { it.copy(account = ana) } } }
        signedIn(read = false)

        assertGoesOn(picked())
    }

    @Test
    fun `and so does a shared file`() {
        signedIn(read = false)

        assertGoesOn(shared())
    }
}
