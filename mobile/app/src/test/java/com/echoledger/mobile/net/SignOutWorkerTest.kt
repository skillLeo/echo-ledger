package com.echoledger.mobile.net

import android.content.Context
import androidx.work.BackoffPolicy
import androidx.work.CoroutineWorker
import androidx.work.Data
import androidx.work.ListenableWorker
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkInfo
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.testing.WorkManagerTestInitHelper
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.data.EndedSignIn
import com.echoledger.mobile.notify.ActivityWorker
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.DEFAULT_RECORDING_ID
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.awaitJobOver
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.testsupport.whileItReads
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.util.AppClock
import java.io.File
import java.time.Instant
import java.time.ZoneOffset
import java.util.UUID
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.async
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import mockwebserver3.SocketEffect
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.shadows.ShadowLog

/** A job that runs until the test lets it end. WorkManager makes it, so it is no test's own. */
class BusyJob(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        over.await()
        return Result.success()
    }

    companion object {
        @Volatile var over = CompletableDeferred<Unit>()
    }
}

/**
 * Sign out on the phone ends the sign-in on its server too (docs/API.md, `POST /api/devices/sign-out`): at once when the
 * server can be reached, else later, each with the key it was signed in with. The phone was signed out before any of this.
 */
class SignOutWorkerTest : AppTest() {
    private val path = "/api/devices/sign-out"
    private val done = ListenableWorker.Result.success()
    private val later = ListenableWorker.Result.retry()

    @After
    fun noKeyWasWrittenDown() {
        AppClock.reset()
        val said = ShadowLog.getLogs().filter { "eld_" in "${it.tag} ${it.msg} ${it.throwable?.stackTraceToString()}" }
        assertEquals("a key in the log", emptyList<ShadowLog.LogItem>(), said)
    }

    /** Signed in at [at] with [key], then signed out on the phone. */
    private fun signedOut(key: String, at: FakeServer = server) = runBlocking {
        app.pairLocally(at, key)
        app.graph.settings.clearPairing(tellServer = true)
        app.graph.invalidateApi()
    }

    private fun run(): ListenableWorker.Result {
        val run = TestListenableWorkerBuilder<SignOutWorker>(app).build().startWork()
        pumpUntil("the servers to be asked") { run.isDone }
        return run.get()
    }

    private fun kept(): List<String> = runBlocking { app.graph.settings.endedSignIns().map { it.key } }

    private fun key(): String? = runBlocking { app.graph.settings.token() }

    /** The keys [at] was told to end, in order. */
    private fun told(at: FakeServer = server): List<String?> = at.requestsTo("POST", path).map { it.headers["Authorization"] }

    private fun jobs(): List<WorkInfo> = WorkManager.getInstance(app).getWorkInfosForUniqueWork(SignOutWorker.NAME).get()

    private fun waiting(): WorkInfo = jobs().single { it.state == WorkInfo.State.ENQUEUED }

    /** Runs a job that waits, as with a connection and with its time come. */
    private fun runNow(job: WorkInfo) {
        val driver = WorkManagerTestInitHelper.getTestDriver(app)!!
        if (job.initialDelayMillis > 0) driver.setInitialDelayMet(job.id)
        driver.setAllConstraintsMet(job.id)
        pumpUntil("the job to run") { jobs().first { it.id == job.id }.state.isFinished }
        awaitJobOver(job.id)
    }

    /** What Android's own list of work has under [field] of [job], beyond what it tells everybody. */
    private fun written(job: WorkInfo, field: String): Any? {
        val work = WorkManager.getInstance(app)
        val list = work.javaClass.getMethod("getWorkDatabase").invoke(work)!!
        val rows = list.javaClass.getMethod("workSpecDao").invoke(list)!!
        val row = rows.javaClass.getMethod("getWorkSpec", String::class.java).invoke(rows, "${job.id}")!!
        return row.javaClass.getField(field).get(row)
    }

    private fun clock(at: Instant) = AppClock.fix(at, ZoneOffset.UTC)

    // ---- what the server says ------------------------------------------------------------------------------------------

    @Test
    fun `a sign-out is told with the key that ended, and forgotten once the server has ended it`() {
        signedOut("1|eld_first")
        server.on("POST", path, FakeServer.empty(204))

        assertEquals(done, run())

        assertEquals(listOf("Bearer 1|eld_first"), told())
        assertEquals(emptyList<String>(), kept())
        assertEquals(done, run())
        assertEquals("told once", 1, told().size)
    }

    @Test
    fun `a sign-in the server has ended before is forgotten too`() {
        signedOut("1|eld_first")
        server.on("POST", path, FakeServer.json(401, """{"message":"Unauthenticated.","code":"unauthenticated"}"""))

        assertEquals(done, run())

        assertEquals(listOf("Bearer 1|eld_first"), told())
        assertEquals(emptyList<String>(), kept())
    }

    @Test
    fun `every other answer keeps it for the next try`() {
        signedOut("1|eld_first")
        val codes = mapOf(
            401 to "otp_required",
            403 to "account_suspended",
            404 to "not_found",
            405 to "method_not_allowed",
            426 to "update_required",
            429 to "rate_limited",
            500 to "server_error",
            503 to "maintenance"
        )
        val refusals = codes.map { (status, code) -> FakeServer.json(status, """{"message":"Not now.","code":"$code"}""") }
        val pages = listOf(200, 401, 403, 404, 503).map { status ->
            MockResponse.Builder().code(status).addHeader("Content-Type", "text/html").body("<html>Sign in to this Wi-Fi</html>").build()
        }
        val redirects = listOf(301, 302, 303, 307, 308).map { status ->
            MockResponse.Builder().code(status).addHeader("Location", "${server.baseUrl}/elsewhere").build()
        }
        val odd = listOf(FakeServer.empty(200), FakeServer.empty(401), FakeServer.json(401, """{"message":"Unauthenticated."}"""))
        server.on(FakeServer.ANY, "/elsewhere", FakeServer.empty(204))
        for (answer in refusals + pages + redirects + odd) {
            server.on("POST", path, answer)
            assertEquals("$answer", later, run())
            assertEquals("$answer", listOf("1|eld_first"), kept())
        }
        assertTrue("no key follows a redirect", server.requests.none { it.url.encodedPath == "/elsewhere" })
    }

    @Test
    fun `without internet it is kept, and told later`() {
        val away = FakeServer()
        signedOut("1|eld_first", away)
        away.close()
        signedOut("2|eld_second")
        server.on("POST", path, MockResponse.Builder().onResponseStart(SocketEffect.CloseSocket()).build())
        assertEquals("nobody is there, or the line breaks", later, run())
        assertEquals(listOf("1|eld_first", "2|eld_second"), kept())
        assertEquals(listOf("Bearer 2|eld_second"), told())

        server.on("POST", path, FakeServer.empty(204))
        assertEquals("one of them is still away", later, run())
        assertEquals(listOf("1|eld_first"), kept())
    }

    // ---- whose key goes where ------------------------------------------------------------------------------------------

    @Test
    fun `two sign-outs without internet are both told later, each with its own key to its own server`() {
        FakeServer().use { other ->
            signedOut("1|eld_first")
            signedOut("2|eld_second", other)
            assertEquals(listOf("1|eld_first", "2|eld_second"), kept())
            server.on("POST", path, FakeServer.empty(503))
            other.on("POST", path, FakeServer.empty(204))

            assertEquals("one server is away: the other is told all the same", later, run())
            assertEquals(listOf("1|eld_first"), kept())

            server.on("POST", path, FakeServer.empty(204))
            assertEquals(done, run())
            assertEquals(emptyList<String>(), kept())
            assertEquals(listOf("Bearer 1|eld_first", "Bearer 1|eld_first"), told())
            assertEquals(listOf("Bearer 2|eld_second"), told(other))
        }
    }

    @Test
    fun `whoever has signed in since stays signed in`() {
        signedOut("1|eld_first")
        runBlocking { app.pairLocally(server, "2|eld_second") }
        server.on("POST", path, FakeServer.empty(204))

        assertEquals(done, run())

        assertEquals("never with the key that is here now", listOf("Bearer 1|eld_first"), told())
        assertEquals("2|eld_second", key())
        assertTrue(runBlocking { app.graph.settings.current().paired })
    }

    @Test
    fun `the phone's own key is never sent, also when it is the one that was kept`() {
        signedOut("1|eld_first")
        runBlocking { app.pairLocally(server, "1|eld_first") }
        server.on("POST", path, FakeServer.empty(204))

        assertEquals(done, run())

        assertTrue(server.requests.isEmpty())
        assertEquals(emptyList<String>(), kept())
        assertEquals("1|eld_first", key())
    }

    @Test
    fun `a sign-out that comes while the server answers is not lost`() {
        signedOut("1|eld_first")
        server.on("POST", path) {
            signedOut("2|eld_second")
            FakeServer.empty(204)
        }

        assertEquals(done, run())

        assertEquals(listOf("2|eld_second"), kept())
    }

    @Test
    fun `its server is asked with the pins it was signed in with`() {
        val ended = EndedSignIn("https://echo.example.com", listOf(ServerFixtures.PIN_A), "1|eld_first", 0)

        val pin = SignOutWorker.client(ended).http.certificatePinner.pins.single()

        assertEquals("echo.example.com", pin.pattern)
        assertEquals(ServerFixtures.PIN_A, "$pin")
    }

    // ---- a recording on its way up -------------------------------------------------------------------------------------

    /** An upload runs in Android's list of work: the server has its first question, and answers once [gate] opens. */
    private fun uploadRuns(gate: FakeServer.Hold): UUID {
        app.storeRecording()
        server.on("POST", "/api/sessions") {
            gate.await(60)
            FakeServer.json(201, ServerFixtures.sessionCreated(uploadStatus = "ready"))
        }
        UploadWorker.enqueue(app, DEFAULT_RECORDING_ID)
        val work = WorkManager.getInstance(app)
        val upload = work.getWorkInfosForUniqueWork("upload-$DEFAULT_RECORDING_ID").get().single().id
        WorkManagerTestInitHelper.getTestDriver(app)!!.setAllConstraintsMet(upload)
        pumpUntil("the upload to be on its way") { server.requestsTo("POST", "/api/sessions").size == 1 }
        assertEquals(WorkInfo.State.RUNNING, work.getWorkInfoById(upload).get()!!.state)
        return upload
    }

    @Test
    fun `a recording on its way up goes to its end first, then the sign-out is told`() {
        val gate = server.hold()
        runBlocking { app.pairLocally(server, "1|eld_first") }
        val upload = uploadRuns(gate)
        server.on("POST", path, FakeServer.empty(204))
        runBlocking {
            app.graph.settings.clearPairing(tellServer = true)
            app.graph.invalidateApi()
            SignOutWorker.start(app)
        }

        runNow(waiting())
        assertEquals("the key is still the upload's", emptyList<String?>(), told())
        assertEquals(listOf("1|eld_first"), kept())
        assertTrue("${waiting().initialDelayMillis} ms", waiting().initialDelayMillis in 1..60_000)
        runNow(waiting())
        assertEquals("and still", emptyList<String?>(), told())

        gate.open()
        pumpUntil("the upload's end") { WorkManager.getInstance(app).getWorkInfoById(upload).get()!!.state.isFinished }
        awaitJobOver(upload)
        assertNull("the recording arrived", app.graph.recordings.get(DEFAULT_RECORDING_ID))
        assertEquals("Bearer 1|eld_first", server.requestsTo("POST", "/api/sessions").single().headers["Authorization"])

        runNow(waiting())
        assertEquals(listOf("Bearer 1|eld_first"), told())
        assertEquals(emptyList<String>(), kept())
        assertTrue("no job is left", jobs().all { it.state.isFinished })
    }

    @Test
    fun `it is not waited for longer than ten minutes after the sign-out`() {
        val gate = server.hold()
        val start = Instant.parse("2027-01-01T08:00:00Z")
        clock(start)
        runBlocking { app.pairLocally(server, "1|eld_first") }
        val upload = uploadRuns(gate)
        server.on("POST", path, FakeServer.empty(204))
        runBlocking { app.graph.settings.clearPairing(tellServer = true) }

        clock(start.plusSeconds(570))
        assertEquals(done, run())
        assertEquals(emptyList<String?>(), told())
        assertEquals("it comes again when the ten minutes are over", 30_000L, waiting().initialDelayMillis)

        clock(start.plusSeconds(600))
        assertEquals(done, run())
        assertEquals(listOf("Bearer 1|eld_first"), told())
        assertEquals(emptyList<String>(), kept())

        gate.open()
        awaitJobOver(upload)
    }

    /** A job of the kind [name] runs until [BusyJob.over] opens. */
    private fun runs(name: String): UUID {
        BusyJob.over = CompletableDeferred()
        val job = OneTimeWorkRequestBuilder<BusyJob>().addTag(name).build()
        WorkManager.getInstance(app).enqueue(job)
        pumpUntil("$name to run") { WorkManager.getInstance(app).getWorkInfoById(job.id).get()!!.state == WorkInfo.State.RUNNING }
        return job.id
    }

    @Test
    fun `what the person has begun or asked for goes up first, and no other job is waited for`() {
        server.on("POST", path, FakeServer.empty(204))
        for ((i, kind) in (SignOutWorker.GOES_UP + ActivityWorker::class).withIndex()) {
            signedOut("$i|eld_key")
            val job = runs(kind.java.name)

            assertEquals(done, run())
            assertEquals("${kind.simpleName} is waited for", kind in SignOutWorker.GOES_UP, kept().isNotEmpty())

            BusyJob.over.complete(Unit)
            awaitJobOver(job)
            assertEquals(done, run())
            assertEquals("${kind.simpleName} is over", emptyList<String>(), kept())
        }
        assertEquals("each told once", SignOutWorker.GOES_UP.size + 1, told().size)
    }

    /** A new job has to be put on one side: does it send what the person began or asked for, which nobody sends again? */
    @Test
    fun `every job of the app is either waited for or needs no key to the end`() {
        val job = Regex("""class (\w+)\(context: Context, params: WorkerParameters\)""")
        val all = File("src/main/java").walkTopDown().filter { it.extension == "kt" }.flatMap { job.findAll(it.readText()) }
        val others = setOf(
            // Only read, or say what is there.
            "ActivityWorker", "ReadyWatchWorker", "SharedNotesWorker", "WhatNowWorker", "StorageResumeWorker",
            // What it reports stays on the phone until the person is back.
            "MissedUploadWorker",
            // At work on the phone alone. What they decide goes up with one of those that are waited for.
            "MissedRecordingWorker", "DecisionTimeoutWorker", "DiscardLaterWorker", "UndecidedKeepWorker", "SaveAgainWorker",
            "KeepArmedWorker", "ReadinessWorker", "Worker", "OldCardsWorker",
            // The sign-out itself.
            "SignOutWorker"
        )
        assertEquals(others + SignOutWorker.GOES_UP.map { it.java.simpleName }, all.map { it.groupValues[1] }.toSet())
    }

    // ---- the job -------------------------------------------------------------------------------------------------------

    @Test
    fun `it is one job with a connection, at once for a new sign-out, and it says nothing of whom it is for`() {
        signedOut("1|eld_first")
        runBlocking { SignOutWorker.start(app) }
        val first = jobs().single()
        assertEquals(WorkInfo.State.ENQUEUED, first.state)
        assertEquals(NetworkType.CONNECTED, first.constraints.requiredNetworkType)
        assertEquals(0L, first.initialDelayMillis)
        assertEquals(setOf(SignOutWorker::class.java.name), first.tags)
        assertEquals("that list is not encrypted", Data.EMPTY, written(first, "input"))
        assertEquals(BackoffPolicy.EXPONENTIAL, written(first, "backoffPolicy"))
        assertEquals(60_000L, written(first, "backoffDelayDuration"))

        runBlocking { SignOutWorker.ifNeeded(app) }
        assertEquals("the app's start leaves one that waits", first.id, jobs().single().id)
        signedOut("2|eld_second")
        runBlocking { SignOutWorker.start(app) }
        assertNotEquals("a new sign-out waits for nobody's next try", first.id, jobs().single().id)
    }

    @Test
    fun `opening the app asks at once again where the next try is far away, and leaves one that runs alone`() {
        runBlocking { SignOutWorker.soon(app) }
        assertEquals("nothing to tell", emptyList<WorkInfo>(), jobs())
        signedOut("1|eld_first")
        runBlocking { SignOutWorker.start(app) }
        server.on("POST", path, FakeServer.empty(503))
        val first = jobs().single()
        WorkManagerTestInitHelper.getTestDriver(app)!!.setAllConstraintsMet(first.id)
        pumpUntil("the server's no") { jobs().single().runAttemptCount == 1 && jobs().single().state == WorkInfo.State.ENQUEUED }

        runBlocking { SignOutWorker.soon(app) }
        val next = jobs().single()
        assertNotEquals("the pause is over", first.id, next.id)
        assertEquals(0, next.runAttemptCount)

        val gate = server.hold()
        server.on("POST", path) {
            gate.await()
            FakeServer.empty(204)
        }
        WorkManagerTestInitHelper.getTestDriver(app)!!.setAllConstraintsMet(next.id)
        pumpUntil("the second question") { told().size == 2 }
        runBlocking { SignOutWorker.soon(app) }
        assertEquals("it has asked already", next.id, jobs().single().id)
        gate.open()
        awaitJobOver(next.id)
        assertEquals(emptyList<String>(), kept())
    }

    // ---- Call Assistant in the middle of a call ------------------------------------------------------------------------

    private val help = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val sessions = "/api/assist/sessions"

    @After
    fun noHelpRuns() {
        AssistHub.reset()
        help.cancel()
    }

    /** Signed in with a call being recorded; the server answers a start once [started] is open, and an end once [ended] is. */
    private fun helpFor(started: FakeServer.Hold, ended: FakeServer.Hold): MainViewModel {
        val live = "${server.baseUrl}$sessions/a1/live"
        val session = """{"session":{"id":"a1","auto_saved":true,"mode":"fast","practice":false},"transport":"http","relay":null,
            "http":{"live_url":"$live","ready":{"protocol":1,"session_id":"a1","mode":"fast","allowed_modes":["fast"],
            "resumed":false,"practice":false}},"stt":null,"plan":{"modes":["fast"],"seconds_left":1200}}"""
        server.on("POST", sessions) { FakeServer.json(201, session).also { started.await() } }
        server.on("POST", "$sessions/a1/live", FakeServer.json(200, "{}"))
        server.on("POST", "$sessions/a1/end") { FakeServer.json(200, "{}").also { ended.await() } }
        server.on("POST", path, FakeServer.empty(204))
        runBlocking { app.pairLocally(server, "1|eld_first") }
        app.graph.invalidateApi()
        AssistHub.recordingSession("rec-1")
        return MainViewModel(app).clearedAfterTest()
    }

    private fun helpStarts() = help.async { AssistHub.start(app.graph.api()!!, emptyList(), help) }

    private fun ends(): List<String?> = server.requestsTo("POST", "$sessions/a1/end").map { it.headers["Authorization"] }

    /** With another key, or none, its server would say no and keep the session open. */
    @Test
    fun `a Call Assistant session ends at once with the key it began with, and only then the sign-in does`() {
        val ended = server.hold()
        val vm = helpFor(server.hold().also { it.open() }, ended)
        val start = helpStarts()
        pumpUntil("help on the call") { start.isCompleted && AssistHub.active.value != null }
        // A meeting waits for its call as well. What could be offered in the very moment in which the session is over:
        AssistHub.arm("prep-1", fromMs = 0, untilMs = Long.MAX_VALUE, AssistHub.whose)
        val offered = CopyOnWriteArrayList<String>()
        help.launch(Dispatchers.Unconfined) { AssistHub.active.collect { if (it == null) offered += "${AssistHub.armedNow()}" } }

        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }
        assertNull("it ends with its person", AssistHub.active.value)
        assertEquals("the meeting is gone before it", listOf("null"), offered.toList())
        assertEquals("the recording goes on", "rec-1", AssistHub.recordingSessionId.value)
        pumpUntil("its end to be sent") { ends().isNotEmpty() }
        runNow(waiting())
        assertEquals("its end has no answer yet", emptyList<String?>(), told())

        ended.open()
        pumpUntil("the answer") { !AssistHub.needsItsKey }
        assertEquals(listOf("Bearer 1|eld_first"), ends())
        runNow(waiting())
        assertEquals(listOf("Bearer 1|eld_first"), told())
    }

    @Test
    fun `a start of Call Assistant that is on its way ends itself when its person leaves`() {
        val started = server.hold()
        val vm = helpFor(started, server.hold().also { it.open() })
        val start = helpStarts()
        pumpUntil("the server to be asked") { server.requestsTo("POST", sessions).isNotEmpty() }

        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }
        runNow(waiting())
        assertEquals("the start has no answer yet", emptyList<String?>(), told())

        // Its card would show even if the session were there for a moment only.
        val shown = CopyOnWriteArrayList<String>()
        help.launch(Dispatchers.Unconfined) { AssistHub.active.collect { if (it != null) shown += "a session" } }
        started.open()
        pumpUntil("the start to end itself") { start.isCompleted && !AssistHub.needsItsKey }
        assertEquals(AssistHub.Start.NoRecording, runBlocking { start.await() })
        assertEquals("nobody sees it", emptyList<String>(), shown.toList())
        assertEquals(listOf("Bearer 1|eld_first"), ends())
        runNow(waiting())
        assertEquals(listOf("Bearer 1|eld_first"), told())
    }

    /** The recording's captions had not opened it on the server yet: for nobody who has left anything is asked there. */
    @Test
    fun `a start that waits for its recording asks the server for nothing once its person has left`() {
        val vm = helpFor(server.hold().also { it.open() }, server.hold().also { it.open() })
        AssistHub.recordingSession(null)
        AssistHub.recordingUnderWay(AssistHub.Recording("local-1", call = true))
        val waits = CompletableDeferred<Unit>()
        AssistHub.captions = AssistHub.Captions { AssistHub.ForStart.Running.also { waits.complete(Unit) } }
        val start = helpStarts()
        pumpUntil("the start to wait") { waits.isCompleted }

        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }
        AssistHub.recordingSession("rec-1")
        pumpUntil("the start to give up") { start.isCompleted }
        assertEquals(AssistHub.Start.NoRecording, runBlocking { start.await() })
        assertEquals(0, server.requestsTo("POST", sessions).size)
    }

    /** Their key was read, and before the start began with it they had left: somebody else may be here by then. */
    @Test
    fun `a start with the key of somebody who has left starts nothing for whoever is here`() {
        val vm = helpFor(server.hold().also { it.open() }, server.hold().also { it.open() })
        val theirs = runBlocking { app.graph.api()!! }
        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }
        runBlocking { app.pairLocally(server, "2|eld_second") }

        assertEquals(AssistHub.Start.NoRecording, runBlocking { AssistHub.start(theirs, emptyList(), help) })
        AssistHub.recordingSession(null)
        val practice = runBlocking { AssistHub.startPractice(theirs, emptyList(), help, null, "medium", "en", recordingNow = false) }
        assertEquals(AssistHub.Start.NoRecording, practice)
        assertEquals("nothing is asked for there", 0, server.requestsTo(FakeServer.ANY, "/api/assist/.*").size)
        assertNull("and nothing shows", AssistHub.active.value)

        // With their own key it goes as ever.
        AssistHub.recordingSession("rec-1")
        val start = helpStarts()
        pumpUntil("help for whoever is here") { start.isCompleted && AssistHub.active.value != null }
        assertEquals(listOf("Bearer 2|eld_second"), server.requestsTo("POST", sessions).map { it.headers["Authorization"] })
    }

    /** The phone takes a moment to read a key: who leaves in it has left with that key. */
    @Test
    fun `a key that was still being read when its person left starts nothing either`() {
        helpFor(server.hold().also { it.open() }, server.hold().also { it.open() })
        app.graph.invalidateApi()
        var theirs: ApiClient? = null
        app.whileItReads({ AssistHub.personLeft() }) { theirs = runBlocking { app.graph.api() } }

        assertEquals(AssistHub.Start.NoRecording, runBlocking { AssistHub.start(theirs!!, emptyList(), help) })
        assertEquals(0, server.requestsTo("POST", sessions).size)
        // And the phone does not go on with a client that is nobody's.
        val start = helpStarts()
        pumpUntil("help with a key that was read anew") { start.isCompleted && AssistHub.active.value != null }
    }

    /** Their preps come from the server after they have left: none of them waits for the next person's call. */
    @Test
    fun `the preps of somebody who has left wait for nobody`() {
        val vm = helpFor(server.hold().also { it.open() }, server.hold().also { it.open() })
        val answer = server.hold()
        val until = Instant.now().plusSeconds(600)
        val armed = """{"data":[{"id":"p1","meeting_type":"existing_client","status":"armed","armed_until":"$until"}]}"""
        server.on("GET", "/api/assist/preps") { FakeServer.json(200, armed).also { answer.await() } }
        val whose = AssistHub.whose
        val read = help.async { AssistHub.rearmFromServer(app.graph.api()!!) }
        pumpUntil("the preps to be asked for") { server.requestsTo("GET", "/api/assist/preps").isNotEmpty() }

        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }
        answer.open()
        pumpUntil("the answer") { read.isCompleted }
        AssistHub.arm("p2", fromMs = 0, untilMs = Long.MAX_VALUE, whose)
        AssistHub.rearm(listOf(AssistHub.Armed("p3", 0, Long.MAX_VALUE)), whose)
        assertEquals(emptyList<AssistHub.Armed>(), AssistHub.armed.value)

        runBlocking { app.pairLocally(server, "2|eld_second") }
        runBlocking { AssistHub.rearmFromServer(app.graph.api()!!) }
        assertEquals("their own do", listOf("p1"), AssistHub.armed.value.map { it.prepId })
    }

    @Test
    fun `at the app's start it is asked for when a sign-in is still to be ended, and only then`() {
        runBlocking { SignOutWorker.ifNeeded(app) }
        runBlocking { SignOutWorker.start(app) }
        assertEquals("nothing to tell", emptyList<WorkInfo>(), jobs())

        signedOut("1|eld_first")
        runBlocking { SignOutWorker.ifNeeded(app) }
        server.on("POST", path, FakeServer.empty(204))
        runNow(waiting())
        assertEquals(listOf("Bearer 1|eld_first"), told())

        // The start reads the settings a moment after the app is up, off the main thread, and looks then.
        val start = File("src/main/java/com/echoledger/mobile/EchoLedgerApp.kt").readText()
            .substringAfter("val warm = Runnable {").substringBefore("main.postDelayed(warm, SETTINGS_WARM_MS)")
        assertTrue(start, "graph.scope.launch(Dispatchers.IO)" in start && "SignOutWorker.ifNeeded(this@EchoLedgerApp)" in start)
    }
}
