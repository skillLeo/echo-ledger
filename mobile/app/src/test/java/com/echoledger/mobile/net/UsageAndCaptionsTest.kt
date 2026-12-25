package com.echoledger.mobile.net

import androidx.work.ListenableWorker
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import com.echoledger.mobile.data.OpenSessionRequest
import com.echoledger.mobile.data.UsageReport
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/** Streaming usage reports (A5.4), server-session deletes on Discard, and caption tokens with sessions (A5.1). */
class UsageAndCaptionsTest : AppTest() {
    private val open = OpenSessionRequest("rec-1", "whatsapp", null, "2026-10-25T09:00:00Z")
    private val openAnswer = """{"session":${ServerFixtures.libraryItem(
        ServerFixtures.SESSION_ID
    )},"recordings":[],"required_artifacts":["primary"]}"""

    @Before
    fun pair() {
        runBlocking { app.pairLocally(server) }
    }

    private inline fun <reified W : ListenableWorker> runWorker(vararg data: Pair<String, String>): ListenableWorker.Result {
        val future = TestListenableWorkerBuilder<W>(app).setInputData(workDataOf(*data)).build().startWork()
        pumpUntil("the worker to finish") { future.isDone }
        return future.get()
    }

    private fun report(id: String) = UsageReport(id, "live_captions", "assemblyai", null, 61_000, 2)

    // ---- usage queue ------------------------------------------------------------------------------------------------

    @Test
    fun `the usage queue keeps at most 500 reports and drops the oldest`() {
        val queue = UsageQueue(File(app.cacheDir, "usage-test.json"))
        repeat(UsageQueue.CAP + 5) { queue.add(report("rep-%08d".format(it))) }

        val all = queue.all()
        assertEquals(UsageQueue.CAP, all.size)
        assertEquals("rep-00000005", all.first().reportId)
    }

    @Test
    fun `sent reports leave the queue and refused ones are dropped`() {
        val queue = UsageQueue.of(app)
        queue.add(report("rep-accepted"))
        queue.add(report("rep-refused1"))
        server.on("POST", "/api/usage") { request ->
            if (request.bodyText().contains(
                    "rep-accepted"
                )
            ) {
                FakeServer.json(
                    201,
                    """{"report":{},"usage":{}}"""
                )
            } else {
                FakeServer.json(422, """{"message":"bad","code":"validation_failed"}""")
            }
        }

        assertEquals(ListenableWorker.Result.success(), runWorker<UsageWorker>())
        assertTrue(queue.all().isEmpty())
    }

    @Test
    fun `a report refused because this device may not record is dropped, not retried for ever`() {
        val queue = UsageQueue.of(app)
        queue.add(report("rep-viewer01"))
        server.on("POST", "/api/usage", FakeServer.json(403, """{"message":"Viewers cannot record.","code":"not_allowed"}"""))

        assertEquals(ListenableWorker.Result.success(), runWorker<UsageWorker>())
        assertTrue(queue.all().isEmpty())
    }

    @Test
    fun `reports stay queued while the server is unreachable`() {
        val queue = UsageQueue.of(app)
        queue.add(report("rep-waiting1"))
        server.on("POST", "/api/usage", FakeServer.json(503, """{"message":"down"}"""))

        assertEquals(ListenableWorker.Result.retry(), runWorker<UsageWorker>())
        assertEquals(listOf("rep-waiting1"), queue.all().map { it.reportId })
    }

    // ---- live streams' checkpoints (API 2.0.0-bx) -------------------------------------------------------------------

    @Test
    fun `a stream a crash ended is queued from its checkpoint at the app's next start, and sent under its grant`() {
        val grant = "01kxsamplegrant0000000000a"
        // The last process: a stream ran 41 s, last checkpointed at 30 s, and the process was killed.
        var streamed = 0L
        val last = LiveUsage(StreamingCheckpoints.of(app), ticks = null)
        val run = last.start { id ->
            UsageReport(id, "live_captions", "assemblyai", ServerFixtures.SESSION_ID, streamed, 2, "2026-12-23T10:00:30Z", grant)
        }
        streamed = 30_000
        run.checkpoint()
        assertTrue(File(app.noBackupFilesDir, "streaming.json").exists())
        assertTrue("nothing queued while it ran", UsageQueue.of(app).all().isEmpty())
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))

        // This process: the app's start finds it.
        val next = LiveUsage(StreamingCheckpoints.of(app), queued = { UsageWorker.schedule(app) }, ticks = null)
        assertEquals(listOf(run.reportId), next.recover().map { it.reportId })
        assertEquals(ListenableWorker.Result.success(), runWorker<UsageWorker>())

        val sent = server.requestsTo("POST", "/api/usage").single().bodyText()
        assertTrue(sent, sent.contains("\"report_id\":\"${run.reportId}\"") && sent.contains("\"streamed_ms\":30000"))
        assertTrue(sent, sent.contains("\"grant_id\":\"$grant\"") && sent.contains("\"ended_at\":\"2026-12-23T10:00:30Z\""))
        assertTrue(UsageQueue.of(app).all().isEmpty())
        assertTrue(StreamingCheckpoints.of(app).all().isEmpty())
        // The app's start does it, off the main thread, before anything else waits on it.
        val start = File("src/main/java/com/echoledger/mobile/EchoLedgerApp.kt").readText()
        assertTrue(start.contains("graph.scope.launch(Dispatchers.IO) { runCatching { graph.liveUsage.recover() } }"))
    }

    private val deviceA = "01JDEVICE0000000000000000A"
    private val deviceB = "01JDEVICE0000000000000000B"

    /** Signs out, and pairs this phone as another person ([device]) on the same server. */
    private fun pairAs(device: String) = runBlocking {
        app.graph.settings.clearPairing()
        app.pairLocally(server, token = "7|eld_$device")
        app.graph.settings.update { it.copy(deviceId = device) }
    }

    private fun usageSent(): List<String> = server.requestsTo("POST", "/api/usage").map { it.bodyText() }

    @Test
    fun `a token carries the pairing that got it, and its report goes only with that pairing`() {
        server.on("POST", "/api/stt/token", FakeServer.json(200, ServerFixtures.assemblyAiGrants(grantId = "01kxsamplegrant0000000000a")))
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
        val token = runBlocking { app.graph.api()!!.sttToken("dictation", listOf("me"), null) }
        assertEquals(com.echoledger.mobile.data.UsageAccount(server.baseUrl.trimEnd('/'), deviceA), token.account)

        // A run starts under A; A signs out and B signs in on this phone while it streams; then it ends.
        var streamed = 0L
        val run = app.graph.liveUsage.start { id ->
            UsageReport(id, "dictation", token.provider!!, null, streamed, 1, grantId = token.grantId, account = token.account)
        }
        pairAs(deviceB)
        streamed = 12_000
        run.end()

        assertEquals(ListenableWorker.Result.success(), runWorker<UsageWorker>())
        assertTrue("never sent under B: ${usageSent()}", usageSent().isEmpty())
        assertEquals("kept for A", listOf(run.reportId), UsageQueue.of(app).all().map { it.reportId })

        // A signs in again: it goes, with A's token.
        pairAs(deviceA)
        assertEquals(ListenableWorker.Result.success(), runWorker<UsageWorker>())
        val sent = usageSent().single()
        assertTrue(sent, sent.contains(run.reportId) && sent.contains("\"streamed_ms\":12000") && !sent.contains("account"))
        assertEquals("Bearer 7|eld_$deviceA", server.requestsTo("POST", "/api/usage").single().headers["Authorization"])
        assertTrue(UsageQueue.of(app).all().isEmpty())
    }

    @Test
    fun `a checkpoint of a crashed run is recovered for its own account only, after an account change`() {
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
        val a = com.echoledger.mobile.data.UsageAccount(server.baseUrl.trimEnd('/'), deviceA)
        // The last process: a run of A's, checkpointed at 30 s, then killed. Then B signed in before the app started again.
        val last = LiveUsage(StreamingCheckpoints.of(app), ticks = null)
        val run = last.start { id -> UsageReport(id, "live_captions", "assemblyai", null, 30_000, 2, account = a) }
        pairAs(deviceB)

        val next = LiveUsage(StreamingCheckpoints.of(app), queued = { UsageWorker.schedule(app) }, ticks = null)
        assertEquals(listOf(run.reportId), next.recover().map { it.reportId })
        assertEquals(ListenableWorker.Result.success(), runWorker<UsageWorker>())

        assertTrue("never sent under B", usageSent().isEmpty())
        assertEquals(listOf(a), UsageQueue.of(app).all().map { it.account })
        assertTrue("the checkpoint is gone, the report waits in the queue", StreamingCheckpoints.of(app).all().isEmpty())
        pairAs(deviceA)
        assertEquals(ListenableWorker.Result.success(), runWorker<UsageWorker>())
        assertTrue(usageSent().single().contains(run.reportId))
    }

    // ---- discard ----------------------------------------------------------------------------------------------------

    @Test
    fun `discarding deletes the server session and treats an already deleted one as done`() {
        server.on(
            "DELETE",
            "/api/sessions/${ServerFixtures.SESSION_ID}",
            FakeServer.json(404, """{"message":"Session not found.","code":"session_not_found"}""")
        )

        assertEquals(ListenableWorker.Result.success(), runWorker<DiscardWorker>(DiscardWorker.KEY_SESSION to ServerFixtures.SESSION_ID))
        assertEquals(1, server.requestsTo("DELETE", "/api/sessions/${ServerFixtures.SESSION_ID}").size)
    }

    // ---- caption tokens ---------------------------------------------------------------------------------------------

    private fun fetch(v11: Boolean, onClientGone: suspend () -> Unit = {}) = runBlocking {
        CaptionTokens(app.graph.api()!!).fetch(v11, open, listOf("me", "client"), existingSession = null, onClientGone = onClientGone)
    }

    @Test
    fun `on a v1_1 server the session is opened before the token is asked for`() {
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        server.on("POST", "/api/stt/token", FakeServer.json(200, ServerFixtures.assemblyAiGrants()))

        val outcome = fetch(v11 = true)

        assertTrue(outcome is CaptionTokens.Outcome.Token)
        assertEquals(ServerFixtures.SESSION_ID, outcome.sessionId)
        assertTrue(
            server.requestsTo("POST", "/api/stt/token").single().bodyText().contains("\"session_id\":\"${ServerFixtures.SESSION_ID}\"")
        )
        // API 2.0.0-bx: the phone reports every grant it gets.
        assertTrue(server.requestsTo("POST", "/api/stt/token").single().bodyText().contains("\"reports_all\":true"))
        assertTrue("no artifacts in an open session", !server.requestsTo("POST", "/api/sessions").single().bodyText().contains("artifacts"))
    }

    @Test
    fun `a v1 server gets the old token request without a session`() {
        server.on("POST", "/api/stt/token", FakeServer.json(200, ServerFixtures.assemblyAiGrants()))

        val outcome = fetch(v11 = false)

        assertNull(outcome.sessionId)
        assertTrue(server.requestsTo("POST", "/api/sessions").isEmpty())
    }

    @Test
    fun `the monthly limit is a caption message and the session is kept for the recording`() {
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        server.on(
            "POST",
            "/api/stt/token",
            FakeServer.json(403, """{"message":"Monthly transcription limit reached","code":"budget_exceeded"}""")
        )

        val outcome = fetch(v11 = true)

        assertEquals(CaptionTokens.Outcome.Refused(CaptionTokens.Why.BUDGET, ServerFixtures.SESSION_ID), outcome)
    }

    @Test
    fun `captions refused for the plan name the plan that has them, and a key that is no plan's names none`() {
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        val refusal = """{"message":"Live captions are not in your plan.","code":"feature_not_in_plan","feature":"live_captions""""
        server.on("POST", "/api/stt/token", FakeServer.json(403, """$refusal,"lowest_plan":"pro"}"""))
        val named = CaptionTokens.Outcome.Refused(CaptionTokens.Why.NOT_IN_PLAN, ServerFixtures.SESSION_ID, "pro")
        assertEquals(named, fetch(v11 = true))
        server.on("POST", "/api/stt/token", FakeServer.json(403, """$refusal,"lowest_plan":"pro plan!"}"""))
        assertEquals(CaptionTokens.Outcome.Refused(CaptionTokens.Why.NOT_IN_PLAN, ServerFixtures.SESSION_ID), fetch(v11 = true))
        server.on("POST", "/api/stt/token", FakeServer.json(403, "$refusal}"))
        assertEquals(CaptionTokens.Outcome.Refused(CaptionTokens.Why.NOT_IN_PLAN, ServerFixtures.SESSION_ID), fetch(v11 = true))
    }

    @Test
    fun `a client deleted on the server is forgotten and the request repeated without it`() {
        var cleared = false
        var calls = 0
        server.on("POST", "/api/stt/token") { _ ->
            if (++calls ==
                1
            ) {
                FakeServer.json(404, """{"message":"Client not found.","code":"client_not_found"}""")
            } else {
                FakeServer.json(200, ServerFixtures.assemblyAiGrants())
            }
        }

        val outcome = runBlocking {
            CaptionTokens(app.graph.api()!!).fetch(false, open.copy(clientId = "01JCLIENT00000000000000000"), listOf("me"), null) {
                cleared =
                    true
            }
        }

        assertTrue(outcome is CaptionTokens.Outcome.Token)
        assertTrue(cleared)
        assertTrue(!server.requestsTo("POST", "/api/stt/token").last().bodyText().contains("client_id"))
    }

    @Test
    fun `a server upgraded since the last config gets its session on the first refusal`() {
        var tokens = 0
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        server.on("POST", "/api/stt/token") { _ ->
            if (++tokens == 1) {
                FakeServer.json(422, """{"message":"The session id field is required for live captions.","code":"session_required"}""")
            } else {
                FakeServer.json(200, ServerFixtures.assemblyAiGrants())
            }
        }

        val outcome = fetch(v11 = false)

        assertTrue(outcome is CaptionTokens.Outcome.Token)
        assertEquals(ServerFixtures.SESSION_ID, outcome.sessionId)
    }

    @Test
    fun `a server upgraded since the last config that can't open the session refuses the captions, no worse`() {
        server.on("POST", "/api/sessions", FakeServer.json(503, """{"message":"down"}"""))
        server.on(
            "POST",
            "/api/stt/token",
            FakeServer.json(422, """{"message":"The session id field is required for live captions.","code":"session_required"}""")
        )

        assertEquals(CaptionTokens.Outcome.Refused(CaptionTokens.Why.UNAVAILABLE, null), fetch(v11 = false))
    }

    /** As the desktop's `open_failure`: silence and a failing server are asked again, a limit after its own time, a no never. */
    @Test
    fun `only what may be different later is asked again`() {
        fun api(status: Int, code: String? = null, after: Long? = null) = com.echoledger.mobile.net.ApiException(status, "no", code, after)
        assertEquals(0L, CaptionTokens.againMs(java.net.UnknownHostException("no network")))
        assertEquals(0L, CaptionTokens.againMs(java.net.SocketTimeoutException()))
        assertEquals(0L, CaptionTokens.againMs(api(408)))
        assertEquals(0L, CaptionTokens.againMs(api(502, "provider_error")))
        assertEquals(7_000L, CaptionTokens.againMs(api(429, after = 7)))
        assertEquals("a limit without a time", 15_000L, CaptionTokens.againMs(api(429)))
        assertEquals("a minute at most", 60_000L, CaptionTokens.againMs(api(429, after = 3_600)))
        for (final in listOf(api(403, "budget_exceeded"), api(422), api(503, "provider_not_configured"), NotPairedException())) {
            assertNull("$final", CaptionTokens.againMs(final))
        }
        server.on("POST", "/api/stt/token", FakeServer.json(502, """{"message":"Bad gateway","code":"provider_error"}"""))
        assertEquals("the answer carries it", 0L, (fetch(v11 = false) as CaptionTokens.Outcome.Refused).againMs)
    }

    /** A Call Assistant start waits for the recording's session: it hears why there is none, and nothing when there is. */
    @Test
    fun `what went wrong is told only while the recording has no session on the server`() {
        val told = mutableListOf<String>()
        fun fetchTelling(session: String?) = runBlocking {
            CaptionTokens(app.graph.api()!!).fetch(
                true,
                open,
                listOf("me", "client"),
                existingSession = session,
                onUnopened = { told += com.echoledger.mobile.core.Problems.text(it, "") },
                onClientGone = {}
            )
        }
        server.on("POST", "/api/sessions", FakeServer.json(503, """{"message":"down"}"""))
        assertEquals(CaptionTokens.Outcome.Refused(CaptionTokens.Why.UNAVAILABLE, null), fetchTelling(null))
        assertEquals(listOf(com.echoledger.mobile.core.Problems.SERVER), told)

        // Its session is open: a refused token is the captions' own affair.
        server.on("POST", "/api/stt/token", FakeServer.json(503, """{"message":"down"}"""))
        fetchTelling(ServerFixtures.SESSION_ID)
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        fetchTelling(null)
        assertEquals(1, told.size)
    }

    @Test
    fun `any other failure leaves captions off with a calm message`() {
        server.on("POST", "/api/stt/token", FakeServer.json(502, """{"message":"Bad gateway","code":"provider_error"}"""))

        assertEquals(CaptionTokens.Outcome.Refused(CaptionTokens.Why.UNAVAILABLE, null), fetch(v11 = false))
    }

    // ---- V23-32: a Call Assistant session's names in the captions token ---------------------------------------------

    private val names = kotlinx.serialization.json.Json.parseToJsonElement(
        """{"keyterms":["Mehran Foods"],"assemblyai":{
            "update":{"type":"UpdateConfiguration","keyterms_prompt":["Mehran Foods"],"min_turn_silence":128},
            "restore":{"type":"UpdateConfiguration","keyterms_prompt":["Acme Holdings"],"min_turn_silence":80}}}"""
    )

    private fun fetchNamed(terms: AssistTerms) = runBlocking {
        CaptionTokens(app.graph.api()!!, terms = terms).fetch(true, open, listOf("me", "client"), existingSession = null, onClientGone = {})
    }

    /**
     * Whether a session's names may be in the token is noted before the token is asked for: a session running then
     * (its names in the token) that ends before the stream begins is put back at its Begin.
     */
    @Test
    fun `a session that ends while the token is made is put back at the stream's Begin`() {
        val terms = AssistTerms()
        terms.sessionStarted("as-1", names, recording = ServerFixtures.SESSION_ID)
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        server.on("POST", "/api/stt/token") { _ ->
            terms.sessionEnded("as-1")
            FakeServer.json(200, ServerFixtures.assemblyAiGrants())
        }
        val token = fetchNamed(terms) as CaptionTokens.Outcome.Token
        val owed = token.names!!.forSocket().atBegin()
        assertEquals(false, owed?.onBegin)
        assertTrue(owed!!.text, owed.text.contains("Acme Holdings"))
    }

    @Test
    fun `a session that starts and ends while the token is made is put back too, and with no session nothing is owed`() {
        val terms = AssistTerms()
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        var asked = 0
        server.on("POST", "/api/stt/token") { _ ->
            if (asked++ == 0) {
                terms.sessionStarted("as-1", names, recording = ServerFixtures.SESSION_ID)
                terms.sessionEnded("as-1")
                // The server answered its end.
                terms.sessionEndConfirmed("as-1")
            }
            FakeServer.json(200, ServerFixtures.assemblyAiGrants())
        }
        val during = fetchNamed(terms) as CaptionTokens.Outcome.Token
        assertEquals(false, during.names!!.forSocket().atBegin()?.onBegin)
        val after = fetchNamed(terms) as CaptionTokens.Outcome.Token
        assertNull("asked after the session ended: its token has the plain terms", after.names!!.forSocket().atBegin())
    }

    /** The note is the recording's: a token for this recording owes another recording's ended session nothing. */
    @Test
    fun `a session that ended beside another recording owes this recording's token nothing`() {
        val terms = AssistTerms()
        terms.sessionStarted("as-0", names, recording = "rec-before")
        terms.sessionEnded("as-0")
        terms.sessionStarted("as-1", names, recording = ServerFixtures.SESSION_ID)
        terms.sessionEnded("as-1")
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        server.on("POST", "/api/stt/token", FakeServer.json(200, ServerFixtures.assemblyAiGrants()))
        val token = fetchNamed(terms) as CaptionTokens.Outcome.Token
        val owed = token.names!!.forSocket().atBegin()
        assertEquals("this recording's ended session is put back", false, owed?.onBegin)
        terms.sessionEndConfirmed("as-1")
        val next = fetchNamed(terms) as CaptionTokens.Outcome.Token
        assertNull("the other recording's never", next.names!!.forSocket().atBegin())
    }

    // ---- the server's queue of new live sessions (429 streaming_busy) ---------------------------------------------

    private val busyAnswer = """{"message":"Live captions are starting. Please wait a moment.","code":"streaming_busy"}"""

    private fun fetchQueued(
        waited: MutableList<Long>,
        busy: MutableList<Unit>,
        sessions: MutableList<String> = mutableListOf(),
        stillWanted: () -> Boolean = { true },
        language: () -> String? = { open.language },
        spread: Long = 0,
        fallback: Boolean = false,
        duringWait: () -> Unit = {}
    ) = runBlocking {
        CaptionTokens(app.graph.api()!!, wait = {
            waited += it
            duringWait()
        }, spread = { spread }).fetch(
            true,
            open,
            listOf("me", "client"),
            existingSession = null,
            stillWanted = stillWanted,
            language = language,
            onSession = { sessions += it },
            onBusy = { busy += Unit },
            fallback = fallback,
            onClientGone = {}
        )
    }

    @Test
    fun `a queued start says Starting, waits the Retry-After the server gave, then gets its token`() {
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        var asked = 0
        server.on("POST", "/api/stt/token") { _ ->
            asked++
            if (asked == 1) {
                FakeServer.json(429, busyAnswer).newBuilder().setHeader("Retry-After", "7").build()
            } else {
                FakeServer.json(200, ServerFixtures.assemblyAiGrants())
            }
        }
        val waited = mutableListOf<Long>()
        val busy = mutableListOf<Unit>()

        val outcome = fetchQueued(waited, busy)

        assertTrue(outcome is CaptionTokens.Outcome.Token)
        assertEquals(ServerFixtures.SESSION_ID, outcome.sessionId)
        assertEquals(listOf(7_000L), waited)
        assertEquals(1, busy.size)
        assertEquals("one session, opened once", 1, server.requestsTo("POST", "/api/sessions").size)
        assertEquals(2, server.requestsTo("POST", "/api/stt/token").size)
    }

    /** CA-A9: a busy start is never a failure: it waits, "Starting…", for as long as the recording wants captions. */
    @Test
    fun `a queue that doesn't free keeps the start waiting while the recording runs, never a failure`() {
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        server.on("POST", "/api/stt/token", FakeServer.json(429, busyAnswer))
        val waited = mutableListOf<Long>()
        val busy = mutableListOf<Unit>()
        var waits = 0

        val outcome = fetchQueued(waited, busy, stillWanted = { waits < 8 }, duringWait = { waits++ })

        assertEquals(CaptionTokens.Outcome.Abandoned(ServerFixtures.SESSION_ID), outcome)
        assertEquals("2 s each without a Retry-After", List(8) { 2_000L }, waited)
        assertEquals(8, busy.size)
        assertEquals(8, server.requestsTo("POST", "/api/stt/token").size)
    }

    @Test
    fun `the queue's retry_after_ms is waited out first, spread a little, and the ask for Soniox goes when asked for`() {
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        var asked = 0
        server.on("POST", "/api/stt/token") { _ ->
            asked++
            if (asked == 1) {
                FakeServer.json(429, """{"message":"Live captions are starting.","code":"streaming_busy","retry_after_ms":4500}""")
                    .newBuilder().setHeader("Retry-After", "5").build()
            } else {
                FakeServer.json(200, ServerFixtures.sonioxGrants(channels = listOf("me", "client")))
            }
        }
        val waited = mutableListOf<Long>()

        val outcome = fetchQueued(waited, mutableListOf(), spread = 700, fallback = true)

        assertEquals("soniox", (outcome as CaptionTokens.Outcome.Token).token.provider)
        assertEquals(listOf(5_200L), waited)
        val bodies = server.requestsTo("POST", "/api/stt/token").map { kotlinx.serialization.json.Json.parseToJsonElement(it.bodyText()) }
        assertTrue(
            bodies.all {
                it.toString().contains("\"fallback\":\"soniox\"") &&
                    it.toString().contains("\"protocols\":[\"soniox_rt_header\",\"soniox_rt\"]")
            }
        )
    }

    @Test
    fun `the caption notices are words of the app in English and Urdu, and only the waits are calm`() {
        val en = com.echoledger.mobile.ui.v2.V2Testing.resources(com.echoledger.mobile.ui.v2.theme.EchoLanguage.English)
        val ur = com.echoledger.mobile.ui.v2.V2Testing.resources(com.echoledger.mobile.ui.v2.theme.EchoLanguage.Urdu)
        val ids = CaptionTokens.Why.entries.map(CaptionTokens::words) +
            listOf(com.echoledger.mobile.R.string.v2_cap_notice_starting, com.echoledger.mobile.R.string.v2_cap_notice_off)
        assertEquals("one sentence each", ids.size, ids.toSet().size)
        for (id in ids) {
            assertTrue(en.getString(id).isNotBlank())
            assertTrue("${en.getString(id)} has its Urdu", ur.getString(id) != en.getString(id))
        }
        // A busy start (CA-A9) says the desktop's words: "Starting…", never a failure.
        assertEquals("Starting…", en.getString(com.echoledger.mobile.R.string.v2_cap_notice_starting))
        assertEquals("شروع ہو رہا ہے…", ur.getString(com.echoledger.mobile.R.string.v2_cap_notice_starting))
        // The plan's words, the same as the desktop's caption window (EN and UR).
        assertEquals(
            "Captions aren't available right now. Your recording is safe.",
            en.getString(CaptionTokens.words(CaptionTokens.Why.UNAVAILABLE))
        )
        assertEquals("کیپشنز ابھی دستیاب نہیں۔ آپ کی ریکارڈنگ محفوظ ہے۔", ur.getString(CaptionTokens.words(CaptionTokens.Why.UNAVAILABLE)))
        // Calm is the feed's own field, whatever the words say.
        val urduStarting = ur.getString(com.echoledger.mobile.R.string.v2_cap_notice_starting)
        assertTrue(com.echoledger.mobile.overlay.CaptionFeed(notice = urduStarting, calm = true).calm)
        assertTrue(!com.echoledger.mobile.overlay.CaptionFeed(notice = "Starting…").calm)
        assertTrue(!com.echoledger.mobile.overlay.CaptionFeed().calm)
    }

    @Test
    fun `the wait stays between a second and a minute`() {
        fun busyWaitMs(seconds: Long?) = SttCapacity.queueWaitMs(ApiException(429, "busy", "streaming_busy", retryAfterSeconds = seconds))
        assertEquals(2_000L, busyWaitMs(null))
        assertEquals(1_000L, busyWaitMs(0))
        assertEquals(42_000L, busyWaitMs(42))
        assertEquals(60_000L, busyWaitMs(600))
    }

    @Test
    fun `a stop, discard or call end during the wait asks for nothing more and says nothing more`() {
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        server.on("POST", "/api/stt/token", FakeServer.json(429, busyAnswer))
        var wanted = true
        val waited = mutableListOf<Long>()
        val busy = mutableListOf<Unit>()

        val outcome = fetchQueued(waited, busy, stillWanted = { wanted }, duringWait = { wanted = false })

        assertEquals(CaptionTokens.Outcome.Abandoned(ServerFixtures.SESSION_ID), outcome)
        assertEquals("one wait, then nothing", 1, waited.size)
        assertEquals(1, busy.size)
        assertEquals("no token asked for after the stop", 1, server.requestsTo("POST", "/api/stt/token").size)

        // Stopped before anything was asked: nothing is.
        val none = runBlocking {
            CaptionTokens(app.graph.api()!!).fetch(true, open, listOf("me"), null, stillWanted = { false }, onClientGone = {})
        }
        assertEquals(CaptionTokens.Outcome.Abandoned(null), none)
        assertEquals(1, server.requestsTo("POST", "/api/sessions").size)
    }

    @Test
    fun `the server session is handed out as soon as it opens, before any wait`() {
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        server.on("POST", "/api/stt/token", FakeServer.json(429, busyAnswer))
        val sessions = mutableListOf<String>()
        val seenAtWait = mutableListOf<List<String>>()
        var wanted = true

        fetchQueued(mutableListOf(), mutableListOf(), sessions, stillWanted = { wanted }, duringWait = {
            seenAtWait += sessions.toList()
            wanted = false
        })

        assertEquals("the stop saves it, and Discard deletes it", listOf(listOf(ServerFixtures.SESSION_ID)), seenAtWait)
        assertEquals(listOf(ServerFixtures.SESSION_ID), sessions)
    }

    @Test
    fun `a language chosen during the wait is the one the next token asks for`() {
        server.on("POST", "/api/sessions", FakeServer.json(201, openAnswer))
        var asked = 0
        server.on("POST", "/api/stt/token") { _ ->
            if (++asked == 1) FakeServer.json(429, busyAnswer) else FakeServer.json(200, ServerFixtures.assemblyAiGrants())
        }
        var language: String? = "en"

        val outcome = fetchQueued(mutableListOf(), mutableListOf(), language = { language }, duringWait = { language = "ur" })

        assertTrue(outcome is CaptionTokens.Outcome.Token)
        val tokens = server.requestsTo("POST", "/api/stt/token").map { it.bodyText() }
        assertTrue(tokens[0], tokens[0].contains("\"language\":\"en\""))
        assertTrue(tokens[1], tokens[1].contains("\"language\":\"ur\""))
    }
}
