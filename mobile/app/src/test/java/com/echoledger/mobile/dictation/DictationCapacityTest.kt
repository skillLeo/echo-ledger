package com.echoledger.mobile.dictation

import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.atomic.AtomicInteger
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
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
    private fun busyAssemblyAi() = MockResponse.Builder().webSocketUpgrade(
        object : WebSocketListener() {
            override fun onOpen(webSocket: WebSocket, response: okhttp3.Response) {
                webSocket.send("""{"type":"Error","error_code":1008,"error":"Unauthorized Connection: Too many concurrent sessions"}""")
                webSocket.close(1008, "Unauthorized Connection: Too many concurrent sessions")
            }
        }
    ).build()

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
        assertTrue(tokens.all { it.contains("\"protocols\":[\"soniox_rt\"]") })
        assertTrue("its configuration first", sonioxText.first().contains("stt-rt-v5"))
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
    }

    /**
     * API 2.0.0-by: a long dictation moves to its next token shortly before the grant ends: the old stream is told to finish
     * only once the new one began, no audio goes to both or to neither, its last words come before the new one's even when
     * they come later, nothing is said, and each stream is reported under its own token's grant.
     */
    @Test
    fun `a long dictation moves to its next token before the grant ends, every word kept in order and nothing said`() {
        tone()
        val first = com.echoledger.mobile.testsupport.HandOverStream(lastWords = "first part", lastWordsAfterMs = 600)
        val second = com.echoledger.mobile.testsupport.HandOverStream(firstWords = "second part", beginAfterMs = 300)
        listOf(first, second).forEach { provider.enqueue(MockResponse.Builder().webSocketUpgrade(it).build()) }
        provider.start()
        val ws = provider.url("/").toString().replaceFirst("http", "ws")
        val granted = AtomicInteger()
        server.on("POST", "/api/stt/token") { _ ->
            val grant = "01kxsamplegrant000000000%02d".format(granted.incrementAndGet())
            FakeServer.json(200, ServerFixtures.assemblyAiGrants(listOf("me"), emptyList(), wsUrl = ws + "assemblyai", grantId = grant))
        }
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
        val asked = AtomicInteger()
        val before = com.echoledger.mobile.net.SttHandOver.timing
        com.echoledger.mobile.net.SttHandOver.timing = { if (asked.getAndIncrement() == 0) 500L else null }
        val typed = CopyOnWriteArrayList<String>()
        val messages = CopyOnWriteArrayList<String?>()
        // Waits so long that a reconnect could never come back within the test.
        val session =
            DictationSession(app, scope, {
                typed += it
            }, plan = { SttCapacity.Plan(firstWaitsMs = listOf(60_000L), liveWaitsMs = listOf(60_000L)) })
        try {
            session.start()
            pumpUntil("both parts heard") {
                messages += session.ui.value.message
                session.ui.value.preview.contains("second part")
            }
            val preview = session.ui.value.preview
            assertTrue(preview, preview.indexOf("first part") in 0 until preview.indexOf("second part"))
            val tokens = server.requestsTo("POST", "/api/stt/token").map { it.bodyText() }
            assertEquals(2, tokens.size)
            assertTrue(tokens.all { it.contains("\"use_case\":\"dictation\"") && !it.contains("\"fallback\"") })
            assertTrue("the old stream was told to finish only once the new one began", first.terminatedAt > second.beganAt)
            assertEquals("no audio to the old stream after that", 0, first.framesAfterTerminate)
            assertTrue("no audio to the new stream before it began", second.firstFrameAt > second.beganAt)
            assertEquals(DictationPhase.Listening, session.ui.value.phase)
            assertFalse("nothing said: ${messages.toSet()}", messages.any { it != null })

            session.finish()
            pumpUntil("the words to be typed") { typed.isNotEmpty() }
            val text = typed.single().lowercase()
            assertTrue(text, text.indexOf("first part") in 0 until text.indexOf("second part"))
            pumpUntil("both streams' reports") { dictationGrants().size >= 2 }
            assertEquals(
                listOf("01kxsamplegrant00000000001", "01kxsamplegrant00000000002"),
                dictationGrants().map { it.second }.sortedBy { it }
            )
            // Debug builds write one line for it: timings and frame counts, never words.
            val lines = { org.robolectric.shadows.ShadowLog.getLogsForTag(com.echoledger.mobile.net.SttHandOver.TAG).map { it.msg } }
            pumpUntil("the hand-over's debug line") { lines().any { it.startsWith("hand-over: token to start") } }
            val line = lines().single { it.startsWith("hand-over: token to start") }
            val shape = Regex("""hand-over: token to start \d+ ms, overlap \d+ ms, frames in the last second: old \d+, new \d+""")
            assertTrue(line, shape.matches(line))
            assertFalse(line, line.contains("part"))
        } finally {
            com.echoledger.mobile.net.SttHandOver.timing = before
        }
    }

    /**
     * API 2.0.0-by: a dictation token that ran out before its stream opened is replaced at once, before anything is said,
     * the run-out grant settled at 0 ms.
     */
    @Test
    fun `a dictation token that ran out before its stream opened is replaced at once with nothing said`() {
        tone()
        provider.enqueue(MockResponse.Builder().code(401).build())
        provider.enqueue(
            MockResponse.Builder().webSocketUpgrade(com.echoledger.mobile.testsupport.HandOverStream(firstWords = "hello there")).build()
        )
        provider.start()
        val ws = provider.url("/").toString().replaceFirst("http", "ws")
        val granted = AtomicInteger()
        server.on("POST", "/api/stt/token") { _ ->
            val n = granted.incrementAndGet()
            val grant = "01kxsamplegrant000000000%02d".format(n)
            val redeemBy = if (n == 1) ServerFixtures.RAN_OUT else ServerFixtures.openUntil()
            FakeServer.json(
                200,
                ServerFixtures.assemblyAiGrants(listOf("me"), emptyList(), wsUrl = ws + "x", grantId = grant, redeemBy = redeemBy)
            )
        }
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
        val typed = CopyOnWriteArrayList<String>()
        val messages = CopyOnWriteArrayList<String?>()
        val session =
            DictationSession(app, scope, {
                typed += it
            }, plan = { SttCapacity.Plan(firstWaitsMs = listOf(60_000L), liveWaitsMs = listOf(60_000L)) })

        session.start()
        pumpUntil("the new token's words") {
            messages += session.ui.value.message
            session.ui.value.preview.contains("hello there")
        }
        assertEquals(2, server.requestsTo("POST", "/api/stt/token").size)
        assertFalse("nothing said: ${messages.toSet()}", messages.any { it != null })
        session.finish()
        pumpUntil("the words to be typed") { typed.isNotEmpty() }
        pumpUntil("both reports") { dictationGrants().size >= 2 }
        val ranOut = "01kxsamplegrant00000000001"
        val settled = com.echoledger.mobile.net.UsageQueue.of(app).all().filter { it.grantId == ranOut }.map { it.streamedMs } +
            server.requestsTo("POST", "/api/usage").map { it.bodyText() }.filter { it.contains(ranOut) }
                .map { it.substringAfter("\"streamed_ms\":").takeWhile(Char::isDigit).toLong() }
        assertEquals("the run-out grant settled at 0 ms", listOf(0L), settled)
    }
}
