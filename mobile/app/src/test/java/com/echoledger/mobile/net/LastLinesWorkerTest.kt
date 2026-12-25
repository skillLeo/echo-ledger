package com.echoledger.mobile.net

import androidx.work.ListenableWorker
import androidx.work.NetworkType
import androidx.work.WorkInfo
import androidx.work.WorkManager
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import com.echoledger.mobile.calls.Decisions
import com.echoledger.mobile.calls.SkippedCalls
import com.echoledger.mobile.calls.UndecidedKeepWorker
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.madad.call.LastLines
import com.echoledger.mobile.madad.call.Whose
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.DEFAULT_RECORDING_ID
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.ui.v2.shell.UiFlags
import java.io.File
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import mockwebserver3.SocketEffect
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * The last lines of a call on their way: with their recording, to the server once, and what every answer of
 * docs/MADAD_API.md (`PUT /api/madad/calls/{session}/lines`) does to them. All words are invented.
 */
class LastLinesWorkerTest : AppTest() {
    private val id = DEFAULT_RECORDING_ID
    private val sid = ServerFixtures.SESSION_ID
    private val path = "/api/madad/calls/$sid/lines"
    private val line = """{"id":"them-1","side":"them","n":1,"rev":2,"state":"settled","shown":{"text":"Salaam","from":"ear1"}}"""
    private val body = """{"contract":"1.3.0","lines":[$line]}"""
    private val lines: LastLines get() = app.graph.recordings.lines

    @Before
    fun pair() {
        runBlocking { app.pairLocally(server) }
        change {
            it.copy(
                account = Owner.of(server.baseUrl, "a@x.test"),
                plan = it.plan.copy(workspaceId = 7),
                uiFlags = it.uiFlags + (UiFlags.CALL_WINDOW to true)
            )
        }
    }

    private fun change(how: (AppSettings) -> AppSettings) = runBlocking { app.graph.settings.update(how) }

    private fun me() = Whose.now(runBlocking { app.graph.settings.current() })

    private fun files() = File(app.noBackupFilesDir, "last-lines").list().orEmpty().sorted()

    private fun keep(recording: String = id) =
        lines.keep(recording, "1.3.0", listOf("""{"type":"call.snapshot","data":{"part":1,"card":{"text":"PRIVATE"},"lines":[$line]}}"""))

    /** The recording is on the server and its lines wait for the session. */
    private fun waits(whose: Whose = me(), recording: String = id, session: String = sid) {
        keep(recording)
        assertTrue(lines.uploaded(recording, session, whose, wanted = true))
    }

    private fun run(attempt: Int = 0): ListenableWorker.Result {
        val worker = TestListenableWorkerBuilder<LastLinesWorker>(app)
            .setInputData(workDataOf(LastLinesWorker.KEY_SESSION to sid)).setRunAttemptCount(attempt).build()
        val future = worker.startWork()
        pumpUntil("the worker to finish") { future.isDone }
        return future.get()
    }

    private fun queued(session: String = sid): List<WorkInfo> =
        WorkManager.getInstance(app).getWorkInfosForUniqueWork(LastLinesWorker.workName(session)).get()

    private fun asked() = server.requestsTo("PUT", path)

    private fun answers(status: Int, code: String?) =
        server.on("PUT", path, FakeServer.json(status, code?.let { """{"code":"$it","message":"no"}""" } ?: "{}"))

    @Test
    fun `they go to the server once, whole, and nothing of them stays`() {
        answers(201, null)
        waits()
        assertEquals(ListenableWorker.Result.success(), run())
        assertEquals(body, asked().single().bodyText())
        assertEquals("Bearer 7|eld_testtoken", asked().single().headers["Authorization"])
        assertEquals(emptyList<String>(), files())
        assertEquals(ListenableWorker.Result.success(), run())
        assertEquals("once is enough", 1, asked().size)
    }

    @Test
    fun `every answer of the server throws them away or lets them come again`() {
        val last = listOf(
            200 to null, 201 to null, 403 to "not_allowed", 404 to "session_not_found", 409 to "keep_nothing", 409 to "audio_only",
            413 to "too_large", 413 to null, 422 to "validation_failed"
        )
        val again = listOf(
            404 to "not_found", 404 to null, 409 to "no_captions_yet", 409 to null, 403 to null, 401 to "unauthenticated",
            429 to "too_many_requests", 500 to null, 502 to null, 503 to "maintenance"
        )
        for ((answer, stays) in last.map { it to false } + again.map { it to true }) {
            answers(answer.first, answer.second)
            waits()
            assertEquals("$answer", if (stays) ListenableWorker.Result.retry() else ListenableWorker.Result.success(), run())
            assertEquals("$answer", if (stays) listOf("$sid.session") else emptyList(), files())
        }
    }

    @Test
    fun `where nobody knows the workspace a recording that is not found is not gone`() {
        for ((status, code) in listOf(404 to "session_not_found", 403 to "not_allowed")) {
            answers(status, code)
            waits(me().copy(workspace = null))
            assertEquals(ListenableWorker.Result.retry(), run())
            assertEquals(listOf("$sid.session"), files())
        }
        // This one says something about the recording itself, so it was found.
        answers(409, "audio_only")
        assertEquals(ListenableWorker.Result.success(), run())
        assertEquals(emptyList<String>(), files())
    }

    @Test
    fun `another account, another workspace, a switch that is off and a phone that is signed out send nothing and lose nothing`() {
        answers(201, null)
        waits()
        val before = runBlocking { app.graph.settings.current() }
        val changes = mapOf<String, (AppSettings) -> AppSettings>(
            "account" to { it.copy(account = Owner.of(server.baseUrl, "b@x.test")) },
            "workspace" to { it.copy(plan = it.plan.copy(workspaceId = 8)) },
            "switch" to { it.copy(uiFlags = it.uiFlags - UiFlags.CALL_WINDOW) },
            "signed out" to { it.copy(serverUrl = null) }
        )
        for ((what, how) in changes) {
            change(how)
            assertEquals(what, ListenableWorker.Result.retry(), run())
            change { before }
        }
        assertTrue(asked().isEmpty())
        assertEquals(ListenableWorker.Result.success(), run())
        assertEquals("back again they go", 1, asked().size)
    }

    @Test
    fun `without a network they wait`() {
        waits()
        server.on("PUT", path, MockResponse.Builder().onResponseStart(SocketEffect.CloseSocket()).build())
        assertEquals(ListenableWorker.Result.retry(), run())
        assertEquals(listOf("$sid.session"), files())
    }

    @Test
    fun `they are queued once a session, need a connection, and never come before the server wants them again`() {
        LastLinesWorker.enqueue(app, sid)
        LastLinesWorker.enqueue(app, sid)
        assertEquals(NetworkType.CONNECTED, queued().single().constraints.requiredNetworkType)

        val busy = { seconds: Int ->
            MockResponse.Builder().code(429).addHeader("Retry-After", "$seconds").body("""{"code":"too_many_requests"}""").build()
        }
        waits()
        server.on("PUT", path, busy(50))
        assertEquals("the pause is longer", ListenableWorker.Result.retry(), run())
        server.on("PUT", path, busy(600))
        assertEquals(ListenableWorker.Result.success(), run())
        assertTrue("${queued()}", queued().any { it.initialDelayMillis == TimeUnit.SECONDS.toMillis(600) })
        assertEquals("later the pause is longer than that", ListenableWorker.Result.retry(), run(attempt = 4))
    }

    // ---- with the recording

    @Test
    fun `however a recording is thrown away, skipped or kept without words, its lines go at once`() {
        for (id in listOf("discard", "discard-undo", "delete", "audio-only", "skipped")) {
            app.storeRecording(id = id, state = "pending_decision")
            keep(id)
            assertEquals(listOf("$id.recording"), files())
            runBlocking {
                when (id) {
                    "discard" -> Decisions.discardLater(app, id)

                    "discard-undo" -> {
                        Decisions.discardLater(app, id)
                        Decisions.undoDiscard(app, id)
                    }

                    "delete" -> Decisions.apply(app, id, keep = false)

                    "audio-only" -> Decisions.keepFor(app, id, transcribe = false, uploadAfterMs = 10_000)

                    else -> app.graph.recordings.update(id) { it.copy(state = SkippedCalls.STATE) }
                }
            }
            assertEquals(id, emptyList<String>(), files())
            keep(id)
            assertEquals("$id, and its last words come after that", emptyList<String>(), files())
        }
    }

    @Test
    fun `a call that is kept keeps its lines`() {
        app.storeRecording(state = "pending_decision")
        keep()
        runBlocking { Decisions.keepFor(app, id, transcribe = true, uploadAfterMs = 10_000) }
        runBlocking { Decisions.undoKeep(app, id) }
        runBlocking { Decisions.apply(app, id, keep = true) }
        assertEquals(listOf("$id.recording"), files())
    }

    private fun upload(recording: String = id): ListenableWorker.Result {
        val rec = ServerFixtures.RECORDING_ID
        server.on(
            "POST",
            "/api/sessions",
            FakeServer.json(
                201,
                ServerFixtures.sessionCreated(chunkSize = 1_000, totalChunks = 3, received = emptyList(), uploadStatus = "pending")
            )
        )
        server.on("POST", "/api/recordings/$rec/chunks") { request ->
            FakeServer.json(200, ServerFixtures.chunkAck(listOf(request.headers["Upload-Chunk-Index"]!!.toInt()), 3))
        }
        server.on("POST", "/api/recordings/$rec/complete", FakeServer.json(202, """{"status":"ready"}"""))
        server.on("POST", "/api/sessions/$sid/transcripts", FakeServer.json(201, ServerFixtures.transcript(kind = "live")))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        val worker = TestListenableWorkerBuilder<UploadWorker>(app).setInputData(workDataOf("recording_id" to recording)).build()
        val future = worker.startWork()
        pumpUntil("the upload to finish") { future.isDone }
        return future.get()
    }

    private val said = listOf(SegmentDto(2, "Client", 0, 400, "Salaam"))

    @Test
    fun `they go after the recording and its live captions, as the account and in the workspace it was sent to`() {
        app.storeRecording(liveSegments = said)
        keep()
        assertTrue("not before the recording is there", queued().isEmpty())
        assertEquals(ListenableWorker.Result.success(), upload())
        assertNull(app.graph.recordings.get(id))
        assertEquals(1, server.requestsTo("POST", "/api/sessions/$sid/transcripts").size)
        assertEquals(me(), lines.waiting(sid)!!.whose)
        assertEquals(WorkInfo.State.ENQUEUED, queued().single().state)
        answers(201, null)
        run()
        assertEquals(body, asked().single().bodyText())
        assertEquals(emptyList<String>(), files())
    }

    @Test
    fun `a call on the server before its last words were done has them wait for its session`() {
        app.storeRecording(liveSegments = said)
        upload()
        assertTrue(queued().isEmpty())
        assertEquals(sid, keep())
        assertEquals(me(), lines.waiting(sid)!!.whose)
    }

    @Test
    fun `without live captions on the server nothing is sent, and a call without checks sends nothing`() {
        app.storeRecording()
        keep()
        upload()
        assertEquals(emptyList<String>(), files())
        app.storeRecording(id = "rec-2", liveSegments = said)
        upload("rec-2")
        assertEquals(emptyList<String>(), files())
        assertTrue(queued().isEmpty())
    }

    @Test
    fun `a call deleted in the library while its lines wait leaves no word and no request`() {
        server.on("DELETE", "/api/(sessions|bin)/$sid", FakeServer.empty(204))
        server.on("POST", "/api/sessions/bulk", FakeServer.json(200, """{"changed":1}"""))
        val api = runBlocking { app.graph.api()!! }
        for (way in listOf("delete", "delete-many", "erase")) {
            waits(recording = way)
            runBlocking { api.bulk(listOf(sid), "pin") }
            assertEquals("$way: any other change leaves them", listOf("$sid.session"), files())
            runBlocking {
                when (way) {
                    "delete" -> api.deleteSession(sid)
                    "delete-many" -> api.bulk(listOf("other", sid), "delete")
                    else -> api.eraseFromBin(sid)
                }
            }
            assertEquals(way, emptyList<String>(), files())
            assertEquals(ListenableWorker.Result.success(), run())
        }
        assertTrue(asked().isEmpty())
    }

    @Test
    fun `the hourly check throws away what is older than 14 days and asks again for the rest`() {
        waits()
        waits(recording = "rec-2", session = "S2")
        val old = File(app.noBackupFilesDir, "last-lines/S2.session")
        assertTrue(old.setLastModified(System.currentTimeMillis() - LastLines.KEPT_MS - 60_000))
        val future = TestListenableWorkerBuilder<UndecidedKeepWorker>(app).build().startWork()
        pumpUntil("the check to finish") { future.isDone }
        assertEquals(listOf("$sid.session"), files())
        assertEquals(1, queued().size)
        assertTrue(queued("S2").isEmpty())
        assertFalse(old.exists())
    }
}
