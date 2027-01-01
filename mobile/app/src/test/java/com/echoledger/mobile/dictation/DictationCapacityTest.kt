package com.echoledger.mobile.dictation

import android.content.Intent
import android.os.Looper
import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.ui.keyboardStatus
import java.time.Duration
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicInteger
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.SocketEffect
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import okio.ByteString
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.shadows.ShadowAudioRecord

/**
 * Dictation on launch day (CA-A9, API 2.0.0-ba): the server's queue is waited out, and AssemblyAI refusing the stream
 * as busy is never "unavailable": new tokens after a short wait, the words said meanwhile kept, then Soniox's stream.
 */
class DictationCapacityTest : AppTest() {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val provider = MockWebServer()

    @Before
    fun pair() {
        runBlocking {
            app.pairLocally(server)
            app.graph.settings.update { it.copy(serverApiVersion = "2.0.0", dictationSounds = false) }
        }
    }

    @After
    fun close() {
        scope.cancel()
        ShadowAudioRecord.clearSource()
        provider.close()
    }

    private val busyAnswer =
        """{"message":"Live captions are starting. Please wait a moment.","code":"streaming_busy","retry_after_ms":1500}"""

    @Test
    fun `a queued dictation token is waited out as the server says while it is wanted, never refused`() {
        var asked = 0
        server.on("POST", "/api/stt/token") { _ ->
            if (asked++ < 2) FakeServer.json(429, busyAnswer) else FakeServer.json(200, ServerFixtures.assemblyAiGrants(listOf("me")))
        }
        val waited = mutableListOf<Long>()
        val outcome = runBlocking {
            DictationTokens(app.graph.api()!!, wait = { waited += it }, spread = { 0L }).fetch(null) {}
        }
        assertTrue(outcome is DictationTokens.Outcome.Token)
        assertEquals(listOf(1_500L, 1_500L), waited)

        server.on("POST", "/api/stt/token", FakeServer.json(429, busyAnswer))
        var wanted = 3
        val gone = runBlocking {
            DictationTokens(app.graph.api()!!, wait = { wanted-- }, spread = { 0L }).fetch(null, stillWanted = { wanted > 0 }) {}
        }
        assertEquals("let go while it waited: nothing to say", DictationTokens.Outcome.Abandoned, gone)
    }

    /** The dictation's usage reports (queued or sent) as their streamed milliseconds. */
    private fun dictationReports(): List<Long> =
        com.echoledger.mobile.net.UsageQueue.of(app).all().filter { it.useCase == "dictation" }.map { it.streamedMs } +
            server.requestsTo("POST", "/api/usage").map { kotlinx.serialization.json.Json.parseToJsonElement(it.bodyText()) }
                .filter { it.toString().contains("\"use_case\":\"dictation\"") }
                .map { it.toString().substringAfter("\"streamed_ms\":").takeWhile(Char::isDigit).toLong() }

    /** The dictation's usage reports (queued or sent) as their report ids and grants. */
    private fun dictationGrants(): List<Pair<String, String?>> =
        com.echoledger.mobile.net.UsageQueue.of(app).all().filter { it.useCase == "dictation" }.map { it.reportId to it.grantId } +
            server.requestsTo("POST", "/api/usage")
                .map { kotlinx.serialization.json.Json.parseToJsonElement(it.bodyText()) as kotlinx.serialization.json.JsonObject }
                .filter { it["use_case"].toString() == "\"dictation\"" }
                .map { it["report_id"]!!.toString().trim('"') to it["grant_id"]?.toString()?.trim('"') }

    private fun tone() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        ShadowAudioRecord.setSource(
            object : ShadowAudioRecord.AudioRecordSource {
                override fun readInShortArray(audioData: ShortArray, offsetInShorts: Int, sizeInShorts: Int, isBlocking: Boolean): Int {
                    for (i in 0 until sizeInShorts) audioData[offsetInShorts + i] = ((i % 40) * 300).toShort()
                    Thread.sleep(sizeInShorts * 1000L / 16_000)
                    return sizeInShorts
                }
            }
        )
    }

    @Test
    fun `a dictation the plan refuses says the plan that has it and opens Plan at that plan at once`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        server.on(
            "POST",
            "/api/stt/token",
            FakeServer.json(403, """{"message":"x","code":"feature_not_in_plan","feature":"dictation","lowest_plan":"pro"}""")
        )
        val session = DictationSession(app, scope, {})

        session.start()
        pumpUntil("the refusal") { session.ui.value.message != null }
        assertEquals("Dictation is in the Pro plan.", session.ui.value.message)
        assertEquals(DictationPhase.Idle, session.ui.value.phase)
        val opened = shadowOf(app).nextStartedActivity
        assertEquals(com.echoledger.mobile.MainActivity::class.java.name, opened?.component?.className)
        assertEquals(
            com.echoledger.mobile.MainActivity.OPEN_UPGRADE_PREFIX + "pro",
            opened?.getStringExtra(com.echoledger.mobile.MainActivity.EXTRA_OPEN)
        )
        // Any other refusal opens nothing.
        server.on("POST", "/api/stt/token", FakeServer.json(403, """{"message":"x","code":"budget_exceeded"}"""))
        val next = DictationSession(app, scope, {})
        next.start()
        pumpUntil("the second refusal") { next.ui.value.message != null }
        assertEquals(null, shadowOf(app).nextStartedActivity)
    }

    @Test
    fun `a dictation whose stream never opened reports 0 ms, so the server closes its token's grant at nothing`() {
        tone()
        // The provider never takes the stream.
        provider.enqueue(MockResponse.Builder().code(404).build())
        provider.start()
        val ws = provider.url("/").toString().replaceFirst("http", "ws")
        server.on(
            "POST",
            "/api/stt/token",
            FakeServer.json(200, ServerFixtures.assemblyAiGrants(listOf("me"), emptyList(), wsUrl = ws + "x", grantId = GRANT_1))
        )
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
        val session = DictationSession(app, scope, {}, plan = { SttCapacity.Plan(firstWaitsMs = listOf(50L, 100L, 150L, 200L)) })

        session.start()
        pumpUntil("the stream to be tried") { provider.requestCount >= 1 && session.ui.value.phase == DictationPhase.Listening }
        session.finish()

        pumpUntil("its report") { dictationReports().isNotEmpty() }
        assertEquals(listOf(0L), dictationReports())
        // API 2.0.0-bx: under its token's grant, and no checkpoint left behind.
        assertEquals(listOf(GRANT_1), dictationGrants().map { it.second })
        assertEquals(emptyMap<String, Any>(), com.echoledger.mobile.net.StreamingCheckpoints.of(app).all())
    }

    @Test
    fun `a dictation let go while its token came reports 0 ms for that token and opens nothing`() {
        tone()
        provider.start()
        val ws = provider.url("/").toString().replaceFirst("http", "ws")
        val gate = server.hold()
        server.on("POST", "/api/stt/token") { _ ->
            gate.await()
            FakeServer.json(200, ServerFixtures.assemblyAiGrants(listOf("me"), emptyList(), wsUrl = ws + "x", grantId = GRANT_1))
        }
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
        val session = DictationSession(app, scope, {}, plan = { SttCapacity.Plan(firstWaitsMs = listOf(50L, 100L, 150L, 200L)) })

        session.start()
        pumpUntil("the token to be asked for") { server.requestsTo("POST", "/api/stt/token").isNotEmpty() }
        session.finish()
        gate.open()

        pumpUntil("its report") { dictationReports().isNotEmpty() }
        assertEquals(listOf(0L), dictationReports())
        assertEquals("no stream was made", 0, provider.requestCount)
        // API 2.0.0-bx: the 0 ms report settles that token's own grant.
        assertEquals(listOf(GRANT_1), dictationGrants().map { it.second })
    }

    /** A provider's stream that refuses as AssemblyAI does when its minute is full (an Error, then close 1008). */
    private fun busyAssemblyAi(told: AtomicBoolean = AtomicBoolean()) =
        refusingAssemblyAi("Unauthorized Connection: Too many concurrent sessions", told)

    /** A stream AssemblyAI refuses with [words] (an Error, then close 1008); [told] once the phone has taken it in. */
    private fun refusingAssemblyAi(words: String, told: AtomicBoolean) = MockResponse.Builder().webSocketUpgrade(
        object : WebSocketListener() {
            override fun onOpen(webSocket: WebSocket, response: okhttp3.Response) {
                webSocket.send("""{"type":"Error","error_code":1008,"error":"$words"}""")
                webSocket.close(1008, words)
            }

            override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                told.set(true)
            }
        }
    ).build()

    /**
     * A stream of AssemblyAI that hears once [begins] is open: asked to finish it sends [said] as its last turn, if any
     * sound came, [thinksMs] later, and then its Termination. [heard] counts the sound's bytes; [letGo] is open once the
     * phone has asked it to finish, or has gone.
     */
    private fun hearingAssemblyAi(
        said: String? = null,
        begins: CountDownLatch = CountDownLatch(0),
        thinksMs: Long = 0,
        heard: AtomicInteger = AtomicInteger(),
        letGo: CountDownLatch = CountDownLatch(1)
    ) = MockResponse.Builder().webSocketUpgrade(
        object : WebSocketListener() {
            override fun onOpen(webSocket: WebSocket, response: okhttp3.Response) {
                begins.await(20, TimeUnit.SECONDS)
                webSocket.send(BEGIN)
            }

            override fun onMessage(webSocket: WebSocket, bytes: ByteString) {
                heard.addAndGet(bytes.size)
            }

            override fun onMessage(webSocket: WebSocket, text: String) {
                if (!text.contains("Terminate")) return
                letGo.countDown()
                Thread.sleep(thinksMs)
                if (said != null && heard.get() > 0) webSocket.send(turn(said))
                webSocket.send("""{"type":"Termination","audio_duration_seconds":1,"session_duration_seconds":1}""")
            }

            override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                webSocket.close(code, null)
            }

            override fun onFailure(webSocket: WebSocket, t: Throwable, response: okhttp3.Response?) {
                letGo.countDown()
            }
        }
    ).build()

    /** A stream of AssemblyAI that hears, says [said] if anything, and whose connection is then lost. */
    private fun lostAssemblyAi(said: String? = null) = MockResponse.Builder().webSocketUpgrade(
        object : WebSocketListener() {
            private var cut = false

            override fun onOpen(webSocket: WebSocket, response: okhttp3.Response) {
                webSocket.send(BEGIN)
                said?.let { webSocket.send(turn(it)) }
            }

            // Sound came, so the phone has taken the start in: a moment later the line goes, with no close and no word.
            override fun onMessage(webSocket: WebSocket, bytes: ByteString) {
                if (cut) return
                cut = true
                Thread.sleep(300)
                webSocket.cancel()
            }
        }
    ).build()

    private fun turn(words: String) = """{"type":"Turn","transcript":"$words","end_of_turn":true,"turn_is_formatted":true,"words":[]}"""

    /** The provider gives [answers] to the phone's streams one after the other, each on a token of its own. */
    private fun providerGives(vararg answers: MockResponse) {
        tone()
        answers.forEach(provider::enqueue)
        provider.start()
        server.on("POST", "/api/stt/token") { _ -> token() }
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
    }

    /** [other]: the server counts its engines' streams, and has another one with room or not. */
    private fun token(other: Boolean? = null): MockResponse {
        val ws = provider.url("/").toString().replaceFirst("http", "ws")
        val grants = ServerFixtures.assemblyAiGrants(listOf("me"), emptyList(), wsUrl = ws + "x", grantId = GRANT_1)
        return FakeServer.json(200, if (other == null) grants else grants.replaceFirst("{", "{\"other_engine\":$other,"))
    }

    private val typed = CopyOnWriteArrayList<String>()

    /**
     * A dictation of the hold-to-talk keyboard, whose new tries after a busy refusal come after [waitMs]. The phone's own
     * [clock] stands still in a test.
     */
    private fun dictation(
        waitMs: Long,
        lateMs: Long = DictationSession.LATE_MS,
        typedWithinMs: Long = DictationSession.TYPED_WITHIN_MS,
        clock: () -> Long = { 0L }
    ) = DictationSession(
        app,
        scope,
        { typed += it },
        plan = { SttCapacity.Plan(firstWaitsMs = listOf(waitMs)) },
        lateMs = lateMs,
        typedWithinMs = typedWithinMs,
        clock = clock
    )

    private fun DictationSession.line() = keyboardStatus(ui.value, holdToTalk = true)

    private fun DictationSession.saysWhileListening(words: String) = ui.value.phase == DictationPhase.Listening && line() == words

    /** Every line the keyboard showed until [condition]. */
    private fun DictationSession.linesUntil(what: String, condition: () -> Boolean): Set<String> {
        val lines = linkedSetOf<String>()
        pumpUntil(what) {
            lines += line()
            condition()
        }
        return lines
    }

    private fun DictationSession.letGo() {
        finish()
        pumpUntil("the end of the dictation") { ui.value.phase == DictationPhase.Idle }
    }

    @Test
    fun `let go while the engine is busy it says so, and it never said that it listens`() {
        val told = AtomicBoolean()
        providerGives(busyAssemblyAi(told))
        val session = dictation(waitMs = 60_000)

        session.start()
        val lines = session.linesUntil("the refusal") { told.get() && session.ui.value.phase == DictationPhase.Listening }
        assertEquals("Starting…", session.line())
        session.letGo()

        assertEquals("Dictation is busy right now. Try again in a minute.", session.line())
        assertFalse("$lines", lines.any { it.startsWith("Listening") })
        assertEquals(emptyList<String>(), typed)
        // The next dictation starts without the old reason.
        provider.enqueue(hearingAssemblyAi())
        session.start()
        pumpUntil("the next dictation to listen") { session.line() == "Listening… let go to insert" }
        session.letGo()
        assertEquals("Hold the microphone while you speak", session.line())
    }

    @Test
    fun `let go during the first wait the words are typed by the try that was on its way`() {
        val told = AtomicBoolean()
        providerGives(busyAssemblyAi(told), hearingAssemblyAi("Send the invoice.", thinksMs = 1_300))
        val session = dictation(waitMs = 1_000)

        session.start()
        pumpUntil("the refusal") { told.get() && session.ui.value.phase == DictationPhase.Listening }
        pumpUntil("some sound") { session.ui.value.level > 0f }
        session.letGo()

        assertTrue("$typed", typed.single().contains("Send the invoice"))
        assertEquals("Hold the microphone while you speak", session.line())
        assertEquals(2, provider.requestCount)
        pumpUntil("both tokens' reports") { dictationReports().size >= 2 }
        assertEquals(emptyMap<String, Any>(), com.echoledger.mobile.net.StreamingCheckpoints.of(app).all())
    }

    @Test
    fun `let go before the first stream has started its words are typed too`() {
        val begins = CountDownLatch(1)
        providerGives(hearingAssemblyAi("Yes please.", begins))
        val session = dictation(waitMs = 60_000)

        session.start()
        pumpUntil("some sound") { session.ui.value.phase == DictationPhase.Listening && session.ui.value.level > 0f }
        session.finish()
        session.untilFinishing()
        // Longer than an ordinary dictation waited for its last turn.
        Thread.sleep(1_200)
        begins.countDown()

        pumpUntil("the words") { typed.isNotEmpty() }
        assertTrue("$typed", typed.single().contains("Yes please"))
    }

    @Test
    fun `a try that starts after letting go and never gives the words back says so`() {
        val told = AtomicBoolean()
        providerGives(busyAssemblyAi(told), hearingAssemblyAi("Send the invoice.", thinksMs = 6_000))
        val session = dictation(waitMs = 1_000)

        session.start()
        pumpUntil("the refusal") { told.get() && session.ui.value.phase == DictationPhase.Listening }
        session.letGo()

        assertEquals(DictationTokens.UNAVAILABLE, session.line())
        assertEquals(emptyList<String>(), typed)
    }

    /** The dictation listens, and some sound has reached its stream. */
    private fun DictationSession.untilHeard() =
        pumpUntil("a stream that hears") { line() == "Listening… let go to insert" && ui.value.level > 0f }

    private fun DictationSession.untilFinishing() = pumpUntil("it to finish") { ui.value.phase == DictationPhase.Finishing }

    @Test
    fun `last words that take a while after letting go are still typed`() {
        providerGives(hearingAssemblyAi("Send the invoice.", thinksMs = 1_300))
        val session = dictation(waitMs = 50)

        session.start()
        session.untilHeard()
        session.letGo()

        assertTrue("$typed", typed.single().contains("Send the invoice"))
        assertEquals("Hold the microphone while you speak", session.line())
    }

    @Test
    fun `a line that goes dead without a word is said after letting go`() {
        providerGives(hearingAssemblyAi("Send the invoice.", thinksMs = 6_000))
        val session = dictation(waitMs = 50)

        session.start()
        session.untilHeard()
        session.letGo()

        assertEquals(DictationTokens.UNAVAILABLE, session.line())
        assertEquals(emptyList<String>(), typed)
    }

    @Test
    fun `a silent dictation on ElevenLabs, which never says that it is through, says nothing`() {
        providerGives(
            MockResponse.Builder().webSocketUpgrade(
                object : WebSocketListener() {
                    override fun onOpen(webSocket: WebSocket, response: okhttp3.Response) {
                        webSocket.send("""{"message_type":"session_started"}""")
                    }
                }
            ).build()
        )
        val ws = provider.url("/").toString().replaceFirst("http", "ws")
        val grants = ServerFixtures.assemblyAiGrants(listOf("me"), emptyList(), wsUrl = ws + "x", grantId = GRANT_1)
        server.on("POST", "/api/stt/token", FakeServer.json(200, grants.replace("assemblyai_v3", "elevenlabs_realtime")))
        val session = dictation(waitMs = 50)

        session.start()
        session.untilHeard()
        session.letGo()

        assertEquals("Hold the microphone while you speak", session.line())
        assertEquals(null, session.ui.value.message)
    }

    @Test
    fun `last words of a closed dictation never get into the next one`() {
        providerGives(hearingAssemblyAi("Old words.", thinksMs = 1_600), hearingAssemblyAi())
        val session = dictation(waitMs = 50)

        session.start()
        session.untilHeard()
        session.cancel()
        pumpUntil("the end of the first") { session.ui.value.phase == DictationPhase.Idle }
        session.start()
        val until = System.nanoTime() + 2_000_000_000
        val lines = session.linesUntil("the old words' time") { System.nanoTime() > until }
        session.letGo()

        assertFalse("$lines", lines.any { it.contains("Old words") })
        assertEquals(emptyList<String>(), typed)
        assertEquals("Hold the microphone while you speak", session.line())
    }

    @Test
    fun `held again while the words wait for a stream it goes on as one dictation`() {
        val told = AtomicBoolean()
        providerGives(busyAssemblyAi(told), hearingAssemblyAi("Send the invoice."))
        val session = dictation(waitMs = 1_500)

        session.start()
        pumpUntil("the refusal") { told.get() && session.ui.value.phase == DictationPhase.Listening }
        session.finish()
        session.untilFinishing()
        session.start()
        session.untilHeard()
        session.letGo()

        assertTrue("$typed", typed.single().contains("Send the invoice"))
        assertEquals("the first stream and its new try", 2, provider.requestCount)
        assertEquals("Hold the microphone while you speak", session.line())
    }

    @Test
    fun `held again while the last words come the next dictation starts after them`() {
        providerGives(hearingAssemblyAi("First sentence.", thinksMs = 1_300), hearingAssemblyAi("Second sentence."))
        val session = dictation(waitMs = 50)

        session.start()
        session.untilHeard()
        session.finish()
        session.untilFinishing()
        session.start()
        pumpUntil("the first words") { typed.isNotEmpty() }
        session.untilHeard()
        session.letGo()

        assertEquals("$typed", 2, typed.size)
        assertTrue("$typed", typed[0].contains("First sentence") && typed[1].contains("Second sentence"))
    }

    @Test
    fun `a new try refused for good while its words wait says that reason`() {
        val told = AtomicBoolean()
        providerGives(busyAssemblyAi(told))
        val asked = AtomicInteger()
        server.on("POST", "/api/stt/token") { _ ->
            if (asked.incrementAndGet() == 1) token() else FakeServer.json(403, """{"message":"x","code":"budget_exceeded"}""")
        }
        val session = dictation(waitMs = 1_000)

        session.start()
        pumpUntil("the refusal") { told.get() && session.ui.value.phase == DictationPhase.Listening }
        session.letGo()

        assertEquals(DictationTokens.BUDGET, session.line())
        assertEquals(emptyList<String>(), typed)
    }

    @Test
    fun `the keyboard closed while the words wait types nothing and says nothing`() {
        val told = AtomicBoolean()
        providerGives(busyAssemblyAi(told), hearingAssemblyAi("Send the invoice."))
        val session = dictation(waitMs = 1_500)

        session.start()
        pumpUntil("the refusal") { told.get() && session.ui.value.phase == DictationPhase.Listening }
        session.finish()
        session.untilFinishing()
        session.cancel()
        pumpUntil("the end of the dictation") { session.ui.value.phase == DictationPhase.Idle }
        Thread.sleep(2_000)

        assertEquals("no new try", 1, provider.requestCount)
        assertEquals(emptyList<String>(), typed)
        assertEquals("Hold the microphone while you speak", session.line())
    }

    @Test
    fun `the keyboard closed right after letting go types nothing into another field, the words stay in the history`() {
        providerGives(hearingAssemblyAi("Send the invoice.", thinksMs = 1_000))
        val session = dictation(waitMs = 50)

        session.start()
        session.untilHeard()
        session.finish()
        session.untilFinishing()
        session.cancel()
        pumpUntil("the end of the dictation") { session.ui.value.phase == DictationPhase.Idle }

        assertEquals(emptyList<String>(), typed)
        val kept = DictationHistory.of(app).all().map { it.text }
        assertTrue("$kept", kept.single().contains("Send the invoice"))
        assertEquals("Hold the microphone while you speak", session.line())
    }

    @Test
    fun `words that began before somebody else signed in are typed, and in nobody's history`() {
        runBlocking { app.signInLocally(server, "owner@example.test", "1|eld_first") }
        providerGives(hearingAssemblyAi("Send the invoice."))
        val session = dictation(waitMs = 50)

        session.start()
        session.untilHeard()
        runBlocking { app.signInLocally(server, "other@example.test", "2|eld_second") }
        session.letGo()

        assertTrue("$typed", typed.single().contains("Send the invoice"))
        assertEquals(emptyList<HistoryEntry>(), DictationHistory.of(app).all())
        val kept = app.noBackupFilesDir.listFiles { file -> file.name.startsWith("dictation") }.orEmpty()
        assertTrue("nor on the phone", kept.none { "invoice" in it.readText() })
    }

    private fun keyboard() = buildService(VoiceKeyboardService::class.java, Intent()).create().get()

    /** [pumpUntil] for the keyboard itself, which waits on the main thread, where a test's clock stands still. */
    private fun keyboardUntil(what: String, condition: () -> Boolean) = pumpUntil(what) {
        shadowOf(Looper.getMainLooper()).idleFor(Duration.ofMillis(5))
        condition()
    }

    @Test
    fun `the keyboard destroyed by Android while the last words come keeps them in the history`() {
        val heard = AtomicInteger()
        val letGo = CountDownLatch(1)
        providerGives(hearingAssemblyAi("Send the invoice.", thinksMs = 1_000, heard = heard, letGo = letGo))
        val keyboard = keyboard()

        keyboard.start()
        keyboardUntil("some sound at the engine") { heard.get() > 0 }
        keyboard.finish()
        keyboardUntil("the engine to be asked for the last words") { letGo.count == 0L }
        closeService(keyboard)

        keyboardUntil("the words in the history") { DictationHistory.of(app).all().isNotEmpty() }
        val kept = DictationHistory.of(app).all().map { it.text }
        assertTrue("$kept", kept.single().contains("Send the invoice"))
        keyboardUntil("its report") { dictationReports().isNotEmpty() }
        assertEquals(emptyMap<String, Any>(), com.echoledger.mobile.net.StreamingCheckpoints.of(app).all())
    }

    @Test
    fun `the keyboard destroyed by Android before its stream has begun leaves no stream open`() {
        val begins = CountDownLatch(1)
        val letGo = CountDownLatch(1)
        providerGives(hearingAssemblyAi("Send the invoice.", begins, letGo = letGo))
        val keyboard = keyboard()

        keyboard.start()
        keyboardUntil("the stream to be asked for") { provider.requestCount == 1 }
        keyboard.finish()
        closeService(keyboard)
        begins.countDown()

        keyboardUntil("the stream to be let go") { letGo.count == 0L }
        keyboardUntil("its report") { dictationReports().isNotEmpty() }
        assertEquals(emptyMap<String, Any>(), com.echoledger.mobile.net.StreamingCheckpoints.of(app).all())
    }

    @Test
    fun `the plan's refusal that comes after the keyboard closed opens nothing over the other app and says nothing`() {
        tone()
        val gate = server.hold()
        server.on("POST", "/api/stt/token") { _ ->
            gate.await()
            FakeServer.json(403, """{"message":"x","code":"feature_not_in_plan","feature":"dictation","lowest_plan":"pro"}""")
        }
        val session = dictation(waitMs = 50)

        session.start()
        pumpUntil("the token to be asked for") { server.requestsTo("POST", "/api/stt/token").isNotEmpty() }
        session.cancel()
        gate.open()
        pumpUntil("the end of the dictation") { session.ui.value.phase == DictationPhase.Idle }

        assertEquals(null, shadowOf(app).nextStartedActivity)
        assertEquals("Hold the microphone while you speak", session.line())
    }

    @Test
    fun `a refused key is said while the person speaks and stays after letting go`() {
        providerGives(refusingAssemblyAi("Unauthorized Connection: Invalid API key", AtomicBoolean()))
        val session = dictation(waitMs = 50)

        session.start()
        val lines = session.linesUntil("the reason") { session.saysWhileListening(DictationTokens.UNAVAILABLE) }
        assertFalse("$lines", lines.any { it.startsWith("Listening") })
        session.letGo()

        assertEquals(DictationTokens.UNAVAILABLE, session.line())
        assertEquals(emptyList<String>(), typed)
        assertEquals("a refused key is not tried again", 1, provider.requestCount)
    }

    @Test
    fun `a lost connection is said while the person speaks and stays after letting go`() {
        providerGives(lostAssemblyAi())
        val session = dictation(waitMs = 50)

        session.start()
        pumpUntil("the reason") { session.saysWhileListening(DictationTokens.UNAVAILABLE) }
        session.letGo()

        assertEquals(DictationTokens.UNAVAILABLE, session.line())
        assertEquals(emptyList<String>(), typed)
    }

    @Test
    fun `a connection lost after some words types them and says that the rest is missing for a reason`() {
        providerGives(lostAssemblyAi("Send the invoice."))
        val session = dictation(waitMs = 50)

        session.start()
        pumpUntil("the reason") { session.saysWhileListening(DictationTokens.UNAVAILABLE) }
        session.letGo()

        assertTrue("$typed", typed.single().contains("Send the invoice"))
        assertEquals(DictationTokens.UNAVAILABLE, session.line())
    }

    @Test
    fun `a silent dictation says nothing, and it listens only once its stream has started`() {
        val begins = CountDownLatch(1)
        providerGives(hearingAssemblyAi(begins = begins))
        val session = dictation(waitMs = 50)

        session.start()
        pumpUntil("the microphone") { session.ui.value.phase == DictationPhase.Listening }
        assertEquals("Starting…", session.line())
        begins.countDown()
        pumpUntil("the stream to start") { session.line() == "Listening… let go to insert" }
        session.letGo()

        assertEquals("Hold the microphone while you speak", session.line())
        assertEquals(null, session.ui.value.message)
        assertEquals(emptyList<String>(), typed)
    }

    @Test
    fun `let go while the server's queue holds the start it says busy, and a closed keyboard says nothing`() {
        tone()
        // Longer than this test waits for anything: letting go ends the wait.
        server.on("POST", "/api/stt/token", FakeServer.json(429, busyAnswer.replace("1500", "60000")))
        val session = dictation(waitMs = 50)

        session.start()
        pumpUntil("the queue") { server.requestsTo("POST", "/api/stt/token").isNotEmpty() }
        session.letGo()
        assertEquals("Dictation is busy right now. Try again in a minute.", session.line())

        session.start()
        pumpUntil("the queue again") { server.requestsTo("POST", "/api/stt/token").size >= 2 }
        session.cancel()
        pumpUntil("the end of the dictation") { session.ui.value.phase == DictationPhase.Idle }
        assertEquals("Hold the microphone while you speak", session.line())
    }

    /** The server's answer that no engine has room, to be asked again after a second. */
    private val full = """{"message":"Every engine is full.","code":"engines_full","retry_after_ms":1000}"""

    /** The provider's [answers], from a server that counts its engines' streams and finds none with room [fullFor] times. */
    private fun countedGives(vararg answers: MockResponse, other: Boolean = false, fullFor: Int = 0) {
        providerGives(*answers)
        val asked = AtomicInteger()
        server.on("POST", "/api/stt/token") { _ ->
            if (asked.getAndIncrement() < fullFor) FakeServer.json(429, full) else token(other)
        }
    }

    private fun tokensAsked() = server.requestsTo("POST", "/api/stt/token").size

    @Test
    fun `where the server looks for an engine with room the words let go wait longer than for the next try`() {
        val heard = AtomicInteger()
        countedGives(busyAssemblyAi(), hearingAssemblyAi("Send the invoice.", heard = heard))
        val session = dictation(waitMs = DictationSession.LAST_TRY_MS + 1_000)

        session.start()
        pumpUntil("the reason") { session.saysWhileListening(DictationTokens.WAITS) }
        Thread.sleep(600)
        session.finish()
        session.untilFinishing()
        assertEquals("said also after letting go", DictationTokens.WAITS, session.line())
        pumpUntil("the end of the dictation") { session.ui.value.phase == DictationPhase.Idle }

        assertTrue("$typed", typed.single().contains("Send the invoice"))
        assertTrue("all that was said before letting go: ${heard.get()} bytes", heard.get() >= 500 * 32)
        assertEquals("Hold the microphone while you speak", session.line())
    }

    @Test
    fun `when no engine has room the person speaks all the same, sees why, and the first one that has gets it all`() {
        val heard = AtomicInteger()
        countedGives(hearingAssemblyAi("Send the invoice.", heard = heard), fullFor = 3)
        val session = dictation(waitMs = 50)

        session.start()
        pumpUntil("the microphone") { session.saysWhileListening(DictationTokens.WAITS) }
        val since = System.nanoTime()
        assertEquals("no engine was asked yet", 0, provider.requestCount)
        pumpUntil("an engine with room") { heard.get() > 0 }
        // Let go while most of the wait's sound has still to leave.
        session.finish()
        val said = (System.nanoTime() - since) / 1_000_000
        pumpUntil("the end of the dictation") { session.ui.value.phase == DictationPhase.Idle }

        assertTrue("$typed", typed.single().contains("Send the invoice"))
        assertTrue("$said ms were said, ${heard.get() / 32} ms heard", said > 2_500 && heard.get() / 32 >= said - 500)
        assertEquals("Hold the microphone while you speak", session.line())
    }

    @Test
    fun `a lost connection or a server in trouble ends no wait for room, and the words are typed all the same`() {
        val heard = AtomicInteger()
        countedGives(hearingAssemblyAi("Send the invoice.", heard = heard))
        val answers = ArrayDeque(
            listOf(
                FakeServer.json(429, full),
                // Twice: the first may only be a connection of the pool that is asked for anew at once.
                MockResponse.Builder().onResponseStart(SocketEffect.CloseSocket()).build(),
                MockResponse.Builder().onResponseStart(SocketEffect.CloseSocket()).build(),
                FakeServer.json(503, "{}")
            )
        )
        server.on("POST", "/api/stt/token") { _ -> synchronized(answers) { answers.removeFirstOrNull() } ?: token(other = false) }
        val session = dictation(waitMs = 50)

        session.start()
        pumpUntil("the microphone") { session.saysWhileListening(DictationTokens.WAITS) }
        val lines = session.linesUntil("an engine with room") { heard.get() > 0 }
        session.letGo()

        assertTrue("$typed", typed.single().contains("Send the invoice"))
        assertFalse("the wait goes on: $lines", DictationTokens.OFFLINE in lines || DictationTokens.UNAVAILABLE in lines)
        assertEquals("Hold the microphone while you speak", session.line())
    }

    @Test
    fun `a wait whose connection stays lost says so after a minute, and a refusal for good at once`() {
        val time = AtomicInteger()
        for ((answer, why) in listOf(
            MockResponse.Builder().onResponseStart(SocketEffect.CloseSocket()).build() to DictationTokens.OFFLINE,
            FakeServer.json(403, """{"message":"x","code":"budget_exceeded"}""") to DictationTokens.BUDGET
        )) {
            time.set(0)
            val asked = AtomicInteger()
            server.on("POST", "/api/stt/token") { _ -> if (asked.getAndIncrement() == 0) FakeServer.json(429, full) else answer }
            tone()
            val session = dictation(waitMs = 50, clock = { time.get().toLong() })

            session.start()
            pumpUntil("the microphone") { session.saysWhileListening(DictationTokens.WAITS) }
            pumpUntil("the second question") { asked.get() >= 2 }
            if (why == DictationTokens.OFFLINE) time.set(60_000)
            pumpUntil("the reason") { session.ui.value.phase == DictationPhase.Idle }

            assertEquals(why, session.line())
        }
        assertEquals(emptyList<String>(), typed)
    }

    @Test
    fun `an engine that refuses is named and another one takes over at once`() {
        val heard = AtomicInteger()
        countedGives(busyAssemblyAi(), hearingAssemblyAi("Send the invoice.", heard = heard), other = true)
        // The plan's own wait would be a minute.
        val session = dictation(waitMs = 60_000)

        session.start()
        val lines = session.linesUntil("the second engine to hear") { heard.get() > 0 }
        session.letGo()

        assertTrue("$typed", typed.single().contains("Send the invoice"))
        val named = server.requestsTo("POST", "/api/stt/token").map { "\"refused\":\"assemblyai\"" in it.bodyText() }
        assertEquals(listOf(false, true), named)
        assertFalse("nothing to wait for: $lines", DictationTokens.WAITS in lines)
    }

    @Test
    fun `held again while no engine has room it goes on as one dictation`() {
        countedGives(hearingAssemblyAi("Send the invoice."), fullFor = 3)
        val session = dictation(waitMs = 50)

        session.start()
        pumpUntil("the microphone") { session.saysWhileListening(DictationTokens.WAITS) }
        session.finish()
        session.untilFinishing()
        session.start()
        pumpUntil("the microphone again") { session.ui.value.phase == DictationPhase.Listening }
        session.untilHeard()
        session.letGo()

        assertTrue("$typed", typed.single().contains("Send the invoice"))
        assertEquals("one stream", 1, provider.requestCount)
    }

    @Test
    fun `words that come long after letting go are copied, never typed into another field`() {
        countedGives(busyAssemblyAi(), hearingAssemblyAi("Send the invoice."))
        val session = dictation(waitMs = 1_500, typedWithinMs = 500, clock = { System.nanoTime() / 1_000_000 })

        session.start()
        pumpUntil("the reason") { session.saysWhileListening(DictationTokens.WAITS) }
        session.letGo()

        assertEquals(DictationTokens.COPIED, session.line())
        assertEquals(emptyList<String>(), typed)
        val clip = app.getSystemService(android.content.ClipboardManager::class.java).primaryClip!!
        assertTrue(clip.getItemAt(0).text.toString().contains("Send the invoice"))
        assertTrue("not shown in the clipboard's preview", clip.description.extras.getBoolean("android.content.extra.IS_SENSITIVE"))
        val kept = DictationHistory.of(app).all().map { it.text }
        assertTrue("$kept", kept.single().contains("Send the invoice"))
    }

    @Test
    fun `words copied long after letting go whose engine never said that they were all say so`() {
        countedGives(busyAssemblyAi(), lostAssemblyAi("Send the invoice."))
        val session = dictation(waitMs = 1_500, typedWithinMs = 500, clock = { System.nanoTime() / 1_000_000 })

        session.start()
        pumpUntil("the reason") { session.saysWhileListening(DictationTokens.WAITS) }
        session.letGo()

        assertEquals(DictationTokens.COPIED_IN_PART, session.line())
        assertEquals(emptyList<String>(), typed)
        val clip = app.getSystemService(android.content.ClipboardManager::class.java).primaryClip!!
        assertTrue(clip.getItemAt(0).text.toString().contains("Send the invoice"))
    }

    @Test
    fun `a dictation no engine ever had room for says that it is busy, never silence`() {
        countedGives(fullFor = Int.MAX_VALUE)
        val session = dictation(waitMs = 50, lateMs = 1_500)

        session.start()
        pumpUntil("the microphone") { session.saysWhileListening(DictationTokens.WAITS) }
        session.letGo()

        assertEquals(DictationTokens.BUSY, session.line())
        assertEquals(emptyList<String>(), typed)
    }

    @Test
    fun `after a minute without an engine it says busy while the person still speaks, and asks no more`() {
        countedGives(fullFor = Int.MAX_VALUE)
        val time = AtomicInteger()
        val session = dictation(waitMs = 50, clock = { time.get().toLong() })

        session.start()
        pumpUntil("the microphone") { session.saysWhileListening(DictationTokens.WAITS) }
        time.set(60_000)
        pumpUntil("the end of the wait") { session.saysWhileListening(DictationTokens.BUSY) }
        val asked = tokensAsked()
        Thread.sleep(1_500)
        assertEquals(asked, tokensAsked())
        session.letGo()

        assertEquals(DictationTokens.BUSY, session.line())
    }

    @Test
    fun `the keyboard closed while no engine has room lets the sound go, asks no more and says nothing`() {
        countedGives(fullFor = Int.MAX_VALUE)
        val session = dictation(waitMs = 50)

        session.start()
        pumpUntil("the microphone") { session.saysWhileListening(DictationTokens.WAITS) }
        session.finish()
        session.untilFinishing()
        session.cancel()
        pumpUntil("the end of the dictation") { session.ui.value.phase == DictationPhase.Idle }
        val asked = tokensAsked()
        Thread.sleep(1_500)

        assertEquals(asked, tokensAsked())
        assertEquals(emptyList<String>(), typed)
        assertEquals("Hold the microphone while you speak", session.line())
    }

    /** An engine that closes the stream with [code] and [reason] at once, without an Error before it. */
    private fun closing(code: Int, reason: String) = MockResponse.Builder().webSocketUpgrade(
        object : WebSocketListener() {
            override fun onOpen(webSocket: WebSocket, response: okhttp3.Response) {
                webSocket.close(code, reason)
            }
        }
    ).build()

    @Test
    fun `a stream that is closed for its key or for no reason is said, also where the server counts`() {
        countedGives(closing(1008, "Unauthorized Connection: Invalid API key"), closing(1011, "gone"), other = true)
        repeat(2) {
            val session = dictation(waitMs = 50)
            session.start()
            pumpUntil("the reason") { session.saysWhileListening(DictationTokens.UNAVAILABLE) }
            session.letGo()
            assertEquals(DictationTokens.UNAVAILABLE, session.line())
        }
        assertEquals("neither is a full engine", 2, provider.requestCount)
        assertEquals(emptyList<String>(), typed)
    }

    @Test
    fun `a dictation refused as busy starts again, then on Soniox, and types the words, never unavailable`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        ShadowAudioRecord.setSource(
            object : ShadowAudioRecord.AudioRecordSource {
                override fun readInShortArray(audioData: ShortArray, offsetInShorts: Int, sizeInShorts: Int, isBlocking: Boolean): Int {
                    for (i in 0 until sizeInShorts) audioData[offsetInShorts + i] = ((i % 40) * 300).toShort()
                    Thread.sleep(sizeInShorts * 1000L / 16_000)
                    return sizeInShorts
                }
            }
        )
        val sonioxText = CopyOnWriteArrayList<String>()
        val sonioxAudio = AtomicInteger()
        repeat(3) { provider.enqueue(busyAssemblyAi()) }
        provider.enqueue(
            MockResponse.Builder().webSocketUpgrade(
                object : WebSocketListener() {
                    override fun onMessage(webSocket: WebSocket, text: String) {
                        sonioxText += text
                        when {
                            sonioxText.size == 1 -> webSocket.send(
                                """{"tokens":[{"text":"Hello there.","is_final":true,"start_ms":0,"end_ms":800},{"text":"<end>","is_final":true}]}"""
                            )

                            text.isEmpty() -> webSocket.send("""{"tokens":[],"finished":true}""")
                        }
                    }

                    override fun onMessage(webSocket: WebSocket, bytes: ByteString) {
                        sonioxAudio.incrementAndGet()
                    }

                    override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                        webSocket.close(code, null)
                    }
                }
            ).build()
        )
        provider.start()
        val ws = provider.url("/").toString().replaceFirst("http", "ws")
        // Each token's own grant (API 2.0.0-bx).
        val granted = AtomicInteger()
        server.on("POST", "/api/stt/token") { request ->
            val grant = "01kxsamplegrant000000000%02d".format(granted.incrementAndGet())
            FakeServer.json(
                200,
                if (request.bodyText().contains("\"fallback\":\"soniox\"")) {
                    ServerFixtures.sonioxGrants(wsUrl = ws + "soniox", grantId = grant)
                } else {
                    ServerFixtures.assemblyAiGrants(listOf("me"), emptyList(), wsUrl = ws + "assemblyai", grantId = grant)
                }
            )
        }
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
        val typed = CopyOnWriteArrayList<String>()
        val messages = CopyOnWriteArrayList<String?>()
        val session =
            DictationSession(app, scope, { typed += it }, plan = { SttCapacity.Plan(firstWaitsMs = listOf(50L, 100L, 150L, 200L)) })

        session.start()
        pumpUntil("Soniox's stream to hear the words") {
            messages += session.ui.value.message
            sonioxAudio.get() > 0 && session.ui.value.preview.contains("Hello there.")
        }
        val tokens = server.requestsTo("POST", "/api/stt/token").map { it.bodyText() }
        assertEquals(listOf(false, false, false, true), tokens.map { it.contains("\"fallback\":\"soniox\"") })
        assertTrue(tokens.all { it.contains("\"protocols\":[\"soniox_rt_header\",\"soniox_rt\"]") })
        assertTrue("its configuration first", sonioxText.first().contains("stt-rt-v6"))
        assertFalse("never unavailable: ${messages.toSet()}", messages.any { it == DictationTokens.UNAVAILABLE })
        assertTrue(tokens.all { it.contains("\"reports_all\":true") })
        // While Soniox's stream runs, its report is checkpointed under its own token's grant (API 2.0.0-bx).
        pumpUntil("the busy streams' reports") { dictationGrants().size >= 3 }
        val running = com.echoledger.mobile.net.StreamingCheckpoints.of(app).all().values.single()
        assertEquals("01kxsamplegrant00000000004", running.grantId)

        session.finish()
        pumpUntil("the words to be typed") { typed.isNotEmpty() }
        assertTrue(typed.single(), typed.single().contains("Hello there"))
        assertEquals("stopping sends Soniox's end-of-audio frame", "", sonioxText.last())
        // Each token's period under its own grant, once; Soniox's final report took its checkpoint's place.
        pumpUntil("every token's report") { dictationGrants().size >= 4 }
        val reports = dictationGrants()
        assertEquals((1..4).map { "01kxsamplegrant000000000%02d".format(it) }, reports.map { it.second }.sortedBy { it })
        assertTrue("Soniox's report has its checkpoint's id", reports.any { it.first == running.reportId })
        assertEquals(4, reports.map { it.first }.toSet().size)
        assertEquals(emptyMap<String, Any>(), com.echoledger.mobile.net.StreamingCheckpoints.of(app).all())
    }

    private companion object {
        const val GRANT_1 = "01kxsamplegrant0000000000a"
        const val BEGIN = """{"type":"Begin","id":"x","expires_at":1}"""
    }
}
