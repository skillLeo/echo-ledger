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

    /** The phone's own clock stands still in a test. */
    private val realClock = { System.nanoTime() / 1_000_000 }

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

    /** AssemblyAI with room: it says [words] once the sound has ended, and keeps what it heard in [sound]. */
    private fun hearing(sound: AtomicInteger, words: String?) = MockResponse.Builder().webSocketUpgrade(
        object : WebSocketListener() {
            override fun onOpen(webSocket: WebSocket, response: okhttp3.Response) {
                webSocket.send("""{"type":"Begin","id":"s","expires_at":1790000000}""")
            }

            override fun onMessage(webSocket: WebSocket, bytes: ByteString) {
                sound.addAndGet(bytes.size)
            }

            override fun onMessage(webSocket: WebSocket, text: String) {
                if ("Terminate" !in text) return
                words?.let {
                    webSocket.send(
                        """{"type":"Turn","turn_order":0,"end_of_turn":true,"turn_is_formatted":true,""" +
                            """"transcript":"$it","words":[]}"""
                    )
                }
                webSocket.send("""{"type":"Termination","audio_duration_seconds":1,"session_duration_seconds":1}""")
            }

            // The app closes once it is told that all is said, and an engine answers that.
            override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                webSocket.close(code, null)
            }
        }
    ).build()

    /** An engine that takes the stream and closes it with [code] and [reason] at once. */
    private fun closing(code: Int, reason: String) = MockResponse.Builder().webSocketUpgrade(
        object : WebSocketListener() {
            override fun onOpen(webSocket: WebSocket, response: okhttp3.Response) {
                webSocket.close(code, reason)
            }
        }
    ).build()

    /** A dictation at [engines], one after the other, each new start [wait] after the one before. */
    private fun dictate(engines: List<MockResponse>, wait: Long, typed: MutableList<String>): DictationSession {
        tone()
        engines.forEach { provider.enqueue(it) }
        provider.start()
        val ws = provider.url("/").toString().replaceFirst("http", "ws")
        val grants = ServerFixtures.assemblyAiGrants(listOf("me"), emptyList(), wsUrl = ws + "x")
        server.on("POST", "/api/stt/token", FakeServer.json(200, grants))
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
        val session = DictationSession(app, scope, { typed += it }, plan = { SttCapacity.Plan(firstWaitsMs = listOf(wait)) })
        session.start()
        pumpUntil("the first engine to be asked") { provider.requestCount >= 1 && session.ui.value.phase == DictationPhase.Listening }
        return session
    }

    @Test
    fun `a dictation let go while a full engine is waited for types its words a little later`() {
        val typed = CopyOnWriteArrayList<String>()
        val sound = AtomicInteger()
        val session = dictate(listOf(busyAssemblyAi(), hearing(sound, "Hello there.")), wait = 1_500, typed)
        Thread.sleep(600)
        session.finish()

        pumpUntil("the words of the wait") { typed.isNotEmpty() }
        assertTrue(typed.single(), typed.single().contains("Hello there"))
        assertTrue("all that was said before the finger left: ${sound.get()} bytes", sound.get() >= 500 * 32)
        pumpUntil("the end") { session.ui.value.phase == DictationPhase.Idle }
        assertEquals(null, session.ui.value.message)
    }

    @Test
    fun `a dictation whose key is refused says so after the finger has left, never silence`() {
        val typed = CopyOnWriteArrayList<String>()
        val session = dictate(listOf(closing(1008, "Unauthorized Connection: Invalid API key")), wait = 50, typed)
        Thread.sleep(300)
        session.finish()

        pumpUntil("the end") { session.ui.value.phase == DictationPhase.Idle }
        assertEquals(DictationTokens.UNAVAILABLE, session.ui.value.message)
        assertEquals(emptyList<String>(), typed)
    }

    @Test
    fun `a dictation that lost its connection says so after the finger has left`() {
        val typed = CopyOnWriteArrayList<String>()
        val session = dictate(listOf(closing(1011, "gone")), wait = 50, typed)
        Thread.sleep(300)
        session.finish()

        pumpUntil("the end") { session.ui.value.phase == DictationPhase.Idle }
        assertEquals(DictationTokens.UNAVAILABLE, session.ui.value.message)
    }

    @Test
    fun `a dictation in which nobody spoke ends without a word, as always`() {
        val typed = CopyOnWriteArrayList<String>()
        val sound = AtomicInteger()
        val session = dictate(listOf(hearing(sound, null)), wait = 50, typed)
        pumpUntil("the engine to hear") { sound.get() > 0 }
        session.finish()

        pumpUntil("the end") { session.ui.value.phase == DictationPhase.Idle }
        assertEquals(null, session.ui.value.message)
        assertEquals(emptyList<String>(), typed)
    }

    /** An answer of the server that no engine has room, to be asked again after a second. */
    private val full = """{"message":"Every engine is full.","code":"engines_full","retry_after_ms":1000}"""

    @Test
    fun `when no engine has room the person speaks all the same, sees why, and the first one with room gets it all`() {
        tone()
        val sound = AtomicInteger()
        provider.enqueue(hearing(sound, "Hello there."))
        provider.start()
        val ws = provider.url("/").toString().replaceFirst("http", "ws")
        val asked = AtomicInteger()
        server.on("POST", "/api/stt/token") { _ ->
            if (asked.getAndIncrement() < 2) {
                FakeServer.json(429, full)
            } else {
                FakeServer.json(200, ServerFixtures.assemblyAiGrants(listOf("me"), emptyList(), wsUrl = ws + "x"))
            }
        }
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
        val typed = CopyOnWriteArrayList<String>()
        val session = DictationSession(app, scope, { typed += it })
        session.start()
        pumpUntil("the microphone to open") { session.ui.value.phase == DictationPhase.Listening }
        assertEquals("no engine was asked yet", 0, provider.requestCount)
        assertEquals(DictationTokens.WAITS, session.ui.value.message)
        assertTrue(session.ui.value.starting)
        pumpUntil("an engine with room") { sound.get() > 0 }
        pumpUntil("the reason to go") { session.ui.value.message == null }
        session.finish()

        pumpUntil("the words") { typed.isNotEmpty() }
        assertTrue(typed.single(), typed.single().contains("Hello there"))
        assertTrue("the seconds of the wait among them: ${sound.get()} bytes", sound.get() >= 1_800 * 32)
    }

    @Test
    fun `an engine that refuses is named and another one takes over at once`() {
        val typed = CopyOnWriteArrayList<String>()
        val sound = AtomicInteger()
        tone()
        listOf(busyAssemblyAi(), hearing(sound, "Hello there.")).forEach { provider.enqueue(it) }
        provider.start()
        val ws = provider.url("/").toString().replaceFirst("http", "ws")
        val grants = ServerFixtures.assemblyAiGrants(listOf("me"), emptyList(), wsUrl = ws + "x")
        server.on("POST", "/api/stt/token", FakeServer.json(200, grants.replaceFirst("{", "{\"other_engine\":true,")))
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
        // The plan's own wait would be a minute.
        val session = DictationSession(app, scope, { typed += it }, plan = { SttCapacity.Plan(firstWaitsMs = listOf(60_000L)) })
        session.start()
        pumpUntil("the second engine to hear") { sound.get() > 0 }
        session.finish()
        pumpUntil("the words") { typed.isNotEmpty() }
        val refused = server.requestsTo("POST", "/api/stt/token").map { "\"refused\":\"assemblyai\"" in it.bodyText() }
        assertEquals(listOf(false, true), refused)
    }

    @Test
    fun `words that come long after the finger has left are copied, never typed into another field`() {
        val typed = CopyOnWriteArrayList<String>()
        val sound = AtomicInteger()
        tone()
        listOf(busyAssemblyAi(), hearing(sound, "Hello there.")).forEach { provider.enqueue(it) }
        provider.start()
        val ws = provider.url("/").toString().replaceFirst("http", "ws")
        val grants = ServerFixtures.assemblyAiGrants(listOf("me"), emptyList(), wsUrl = ws + "x")
        server.on("POST", "/api/stt/token", FakeServer.json(200, grants))
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
        val session =
            DictationSession(app, scope, { typed += it }, plan = { SttCapacity.Plan(firstWaitsMs = listOf(1_500L)) }, typedWithinMs = 500)
        session.start()
        pumpUntil("the refusal") { session.ui.value.message == DictationTokens.WAITS }
        session.finish()
        // The keyboard is closed meanwhile: the words still come.
        pumpUntil("the finger to have left") { session.ui.value.phase == DictationPhase.Finishing }
        session.cancel()

        pumpUntil("the end") { session.ui.value.phase == DictationPhase.Idle }
        assertEquals(DictationTokens.COPIED, session.ui.value.message)
        assertEquals(emptyList<String>(), typed)
        val clip = app.getSystemService(android.content.ClipboardManager::class.java).primaryClip!!
        assertTrue(clip.getItemAt(0).text.toString().contains("Hello there"))
        assertTrue("not shown in the clipboard's preview", clip.description.extras.getBoolean("android.content.extra.IS_SENSITIVE"))
    }

    /** The keyboard stays open, but so long after the finger has left the person may be in another field of the same app. */
    @Test
    fun `late words are copied by their time alone, also with the keyboard still open`() {
        val typed = CopyOnWriteArrayList<String>()
        val sound = AtomicInteger()
        tone()
        listOf(busyAssemblyAi(), hearing(sound, "Hello there.")).forEach { provider.enqueue(it) }
        provider.start()
        val ws = provider.url("/").toString().replaceFirst("http", "ws")
        val grants = ServerFixtures.assemblyAiGrants(listOf("me"), emptyList(), wsUrl = ws + "x")
        server.on("POST", "/api/stt/token", FakeServer.json(200, grants))
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
        val plan = { SttCapacity.Plan(firstWaitsMs = listOf(1_500L)) }
        val session = DictationSession(app, scope, { typed += it }, plan = plan, typedWithinMs = 500, clock = realClock)
        session.start()
        pumpUntil("the refusal") { session.ui.value.message == DictationTokens.WAITS }
        session.finish()

        pumpUntil("the end") { session.ui.value.phase == DictationPhase.Idle }
        assertEquals(DictationTokens.COPIED, session.ui.value.message)
        assertEquals(emptyList<String>(), typed)
    }

    /** Its last turn is still on its way, as in every dictation, when the person leaves the field. */
    @Test
    fun `a dictation whose keyboard is closed while its last words come is copied, never typed elsewhere`() {
        val typed = CopyOnWriteArrayList<String>()
        val sound = AtomicInteger()
        val session = dictate(listOf(hearing(sound, "Hello there.")), wait = 50, typed)
        pumpUntil("the engine to hear") { sound.get() > 0 }
        session.finish()
        pumpUntil("the finger to have left") { session.ui.value.phase == DictationPhase.Finishing }
        session.cancel()

        pumpUntil("the end") { session.ui.value.phase == DictationPhase.Idle }
        assertEquals(emptyList<String>(), typed)
        assertEquals(DictationTokens.COPIED, session.ui.value.message)
    }

    @Test
    fun `a dictation no engine ever had room for says that it is busy, never silence`() {
        val typed = CopyOnWriteArrayList<String>()
        tone()
        server.on("POST", "/api/stt/token", FakeServer.json(429, full))
        val session = DictationSession(app, scope, { typed += it }, lateMs = 1_500, clock = realClock)
        session.start()
        pumpUntil("the microphone to open") { session.ui.value.phase == DictationPhase.Listening }
        session.finish()
        pumpUntil("the end") { session.ui.value.phase == DictationPhase.Idle }
        assertEquals(DictationTokens.BUSY, session.ui.value.message)
        assertEquals(emptyList<String>(), typed)
    }

    private companion object {
        const val GRANT_1 = "01kxsamplegrant0000000000a"
    }
}
