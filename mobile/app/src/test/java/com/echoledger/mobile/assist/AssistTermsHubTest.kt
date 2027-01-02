package com.echoledger.mobile.assist

import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.AssistTerms
import com.echoledger.mobile.testsupport.EndsTheApp
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.runBlocking
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * The session's names on the recording's captions (V23-32, API_ASSIST 1.9.0-w) as the phone's sessions give them: its
 * start's `captions` go out at once, a token refresh's replace them, its end puts the terms back; practice never.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class AssistTermsHubTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val closing = CopyOnWriteArrayList<AutoCloseable>()
    private val terms = AssistTerms()
    private val heard = CopyOnWriteArrayList<String>()
    private val before = AssistTerms.shared

    /** The server's answer to the session's end waits for this (null: answers at once). */
    @Volatile private var endGate: java.util.concurrent.CountDownLatch? = null
    private val endsAnswered = java.util.concurrent.atomic.AtomicInteger()

    @Before
    fun setUp() {
        AssistHub.reset()
        AssistTerms.shared = terms
        // An open captions stream of the recording, begun before the session.
        terms.listen("rec-1").begin { heard += it }
    }

    @After
    fun tearDown() {
        AssistHub.reset()
        AssistTerms.shared = before
        scope.cancel()
        closing.forEach { runCatching { it.close() } }
    }

    private fun captions(name: String) = """{"keyterms":["$name"],"assemblyai":{
            "update":{"type":"UpdateConfiguration","keyterms_prompt":["$name"],"min_turn_silence":128},
            "restore":{"type":"UpdateConfiguration","keyterms_prompt":["Acme Holdings"],"min_turn_silence":80}}}"""

    /**
     * Sessions on HTTP mode whose live stream ends at once ([ends]) or stays open, with [startNames] and [refreshNames];
     * on the relay at [relayUrl] when given.
     */
    private val tokensAsked = java.util.concurrent.atomic.AtomicInteger()

    private fun server(
        startNames: String?,
        refreshNames: String? = null,
        ends: Boolean = true,
        relayUrl: String? = null,
        startCaptions: String? = startNames?.let(::captions)
    ): ApiClient {
        val api = MockWebServer()
        api.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                val path = request.url.encodedPath
                val http = """{"live_url":"${request.url.newBuilder().encodedPath("/api/assist/sessions/a1/live").build()}",
                    "ready":{"protocol":1,"session_id":"a1","mode":"balanced","allowed_modes":["balanced"],"resumed":false,"practice":false}}"""
                return when {
                    path == "/api/assist/sessions" -> json(
                        201,
                        """{"session":{"id":"a1","auto_saved":false,"mode":"balanced","practice":false},${transport(relayUrl, http)},
                            "stt":null,"captions":${startCaptions ?: "null"},
                            "plan":{"modes":["balanced"],"seconds_left":1200}}"""
                    )

                    path == "/api/assist/sessions/a1/token" -> {
                        tokensAsked.incrementAndGet()
                        json(
                            200,
                            """{"transport":"http","http":$http,"stt":null,"captions":${refreshNames?.let(::captions) ?: "null"},
                            "plan":{"modes":["balanced"],"seconds_left":1100}}"""
                        )
                    }

                    path == "/api/assist/sessions/a1/end" -> {
                        endGate?.await(5, java.util.concurrent.TimeUnit.SECONDS)
                        endsAnswered.incrementAndGet()
                        json(200, "{}")
                    }

                    path.endsWith("/live") && request.method == "GET" -> if (ends) {
                        MockResponse.Builder().code(
                            200
                        ).addHeader("Content-Type", "text/event-stream").body("event: end\ndata: {}\n\n").build()
                    } else {
                        MockResponse.Builder().code(200).addHeader("Content-Type", "text/event-stream").body(": waiting\n\n").build()
                    }

                    else -> json(200, "{}")
                }
            }
        }
        api.start()
        closing += api
        return ApiClient(api.url("/").toString(), emptyList(), "7|token", whose = AssistHub.whose)
    }

    /** A relay that takes the session and says ready; its address. */
    private fun relay(sockets: MutableList<okhttp3.WebSocket> = CopyOnWriteArrayList()): String {
        val relay = MockWebServer()
        relay.enqueue(
            MockResponse.Builder().webSocketUpgrade(
                object : okhttp3.WebSocketListener() {
                    override fun onOpen(webSocket: okhttp3.WebSocket, response: okhttp3.Response) {
                        sockets += webSocket
                        webSocket.send("""{"type":"ready","seq":1,"session_id":"a1","mode":"balanced","resumed":false}""")
                    }

                    override fun onClosing(webSocket: okhttp3.WebSocket, code: Int, reason: String) {
                        webSocket.close(code, null)
                    }
                }
            ).build()
        )
        relay.start()
        closing += relay
        return relay.url("/v1/assist").toString().replaceFirst("http://", "ws://")
    }

    private val pins = listOf("sha256/" + "A".repeat(43) + "=")

    /** A start's `captions` with a recording beside the session but no AssemblyAI names yet. */
    private val besideNoNames = """{"keyterms":["Laravel"],"assemblyai":null}"""

    private fun transport(relayUrl: String?, http: String) = if (relayUrl == null) {
        """"transport":"http","relay":null,"http":$http"""
    } else {
        """"transport":"relay","relay":{"url":"$relayUrl","token":"t1","expires_at":null},"http":null"""
    }

    private fun json(code: Int, body: String) =
        MockResponse.Builder().code(code).addHeader("Content-Type", "application/json").body(body).build()

    private fun awaitHeard(count: Int) {
        val deadline = System.nanoTime() + 5_000_000_000L
        while (heard.size < count && System.nanoTime() < deadline) Thread.sleep(10)
        assertTrue("expected $count frames: $heard", heard.size >= count)
    }

    @Test
    fun `a session beside a recording says its names at its start and puts the terms back at its end`() = runBlocking {
        AssistHub.recordingSession("rec-1")
        val started = AssistHub.start(server(startNames = "Mehran Foods", ends = false), emptyList(), scope)
        assertTrue("$started", started is AssistHub.Start.Started)
        awaitHeard(1)
        AssistHub.end()
        awaitHeard(2)
        assertTrue(heard[0], heard[0].contains("Mehran Foods") && heard[0].contains("\"min_turn_silence\":128"))
        assertTrue("the restore is last", heard[1].contains("Acme Holdings") && heard[1].contains("\"min_turn_silence\":80"))
        Thread.sleep(200)
        assertEquals(2, heard.size)
    }

    @Test
    fun `a token refresh while the session runs replaces its names, another session's changes nothing`() = runBlocking {
        val api = server(startNames = null, refreshNames = "Laravel")
        terms.sessionStarted("a1", kotlinx.serialization.json.Json.parseToJsonElement(captions("Mehran Foods")), recording = "rec-1")
        val refreshed = ApiAssistServer({ api }, { emptyList() }).token("a1")
        assertNotNull(refreshed)
        assertTrue(heard.last(), heard.last().contains("Laravel"))
        assertEquals(true, terms.frame()?.onBegin)

        terms.sessionEnded("a1")
        val count = heard.size
        ApiAssistServer({ api }, { emptyList() }).token("a1")
        assertEquals("a refresh answered after the end sends nothing", count, heard.size)
    }

    @Test
    fun `practice never touches the captions`() = runBlocking {
        val started = AssistHub.startPractice(
            server(startNames = "Mehran Foods", ends = false),
            emptyList(),
            scope,
            null,
            "gentle",
            "en",
            recordingNow = false
        )
        assertTrue("$started", started is AssistHub.Start.Started)
        AssistHub.end()
        val deadline = System.nanoTime() + 5_000_000_000L
        while (AssistHub.active.value != null && System.nanoTime() < deadline) Thread.sleep(10)
        assertNull("the practice ended", AssistHub.active.value)
        Thread.sleep(200)
        assertEquals(emptyList<String>(), heard)
        assertNull(terms.frame())
    }

    /**
     * A session that started with no names (no recording beside it then) learns them from a token refresh when the
     * recording's captions stream begins, so its end puts the terms back even before its first refresh.
     */
    @Test
    fun `a stream that begins during a session with no names asks the session's token for them, and its end puts them back`() =
        runBlocking {
            AssistHub.recordingSession("rec-1")
            val api = server(startNames = null, refreshNames = "Laravel", ends = false, relayUrl = relay(), startCaptions = besideNoNames)
            val started = AssistHub.start(api, pins, scope)
            assertTrue("$started", started is AssistHub.Start.Started)
            assertEquals(emptyList<String>(), heard)
            terms.listen("rec-1").begin {}
            awaitHeard(1)
            assertTrue(heard[0], heard[0].contains("Laravel"))
            AssistHub.end()
            awaitHeard(2)
            assertTrue("the restore is last", heard[1].contains("Acme Holdings"))
        }

    /** Until the server has answered the session's end, a captions token still carries its names: Begin puts them back. */
    @Test
    fun `a token asked before the server answered the end gets the restore at its Begin, one asked after doesn't`() = runBlocking {
        val gate = java.util.concurrent.CountDownLatch(1)
        endGate = gate
        AssistHub.recordingSession("rec-1")
        val started = AssistHub.start(server(startNames = "Mehran Foods", ends = false), emptyList(), scope)
        assertTrue("$started", started is AssistHub.Start.Started)
        AssistHub.end()
        awaitHeard(2)
        val window = terms.listen("rec-1")
        gate.countDown()
        val deadline = System.nanoTime() + 5_000_000_000L
        while (terms.listen("rec-1").atBegin() != null && System.nanoTime() < deadline) Thread.sleep(10)
        assertEquals(1, endsAnswered.get())
        assertEquals("asked while the end was on its way", false, window.atBegin()?.onBegin)
        assertNull("asked after the server's answer", terms.listen("rec-1").atBegin())
    }

    /** The recording ends while the server hasn't answered its session's end: the next recording's captions owe nothing. */
    @Test
    fun `the next recording's captions never say the last session's restore`() = runBlocking {
        val gate = java.util.concurrent.CountDownLatch(1)
        endGate = gate
        try {
            AssistHub.recordingSession("rec-1")
            val started = AssistHub.start(server(startNames = "Mehran Foods", ends = false), emptyList(), scope)
            assertTrue("$started", started is AssistHub.Start.Started)
            awaitHeard(1)
            AssistHub.recordingSession(null)
            awaitHeard(2)
            AssistHub.recordingSession("rec-2")
            val next = CopyOnWriteArrayList<String>()
            val stream = terms.listen("rec-2")
            assertNull(stream.atBegin())
            stream.begin { next += it }
            Thread.sleep(100)
            assertEquals(emptyList<String>(), next)
            assertEquals(0, endsAnswered.get())
        } finally {
            gate.countDown()
        }
    }

    /**
     * Taken over by another connection (4409), the session goes on elsewhere: its end isn't asked, so a token of its
     * recording may carry its names until the recording ends; then the note goes.
     */
    @Test
    fun `a session that goes on elsewhere keeps its note on its recording until the recording ends`() = runBlocking {
        val relay = MockWebServer()
        val sockets = CopyOnWriteArrayList<okhttp3.WebSocket>()
        relay.enqueue(
            MockResponse.Builder().webSocketUpgrade(
                object : okhttp3.WebSocketListener() {
                    override fun onOpen(webSocket: okhttp3.WebSocket, response: okhttp3.Response) {
                        sockets += webSocket
                        webSocket.send("""{"type":"ready","seq":1,"session_id":"a1","mode":"balanced","resumed":false}""")
                    }

                    override fun onClosing(webSocket: okhttp3.WebSocket, code: Int, reason: String) {
                        webSocket.close(code, null)
                    }
                }
            ).build()
        )
        relay.start()
        closing += relay
        val ws = relay.url("/v1/assist").toString().replaceFirst("http://", "ws://")
        AssistHub.recordingSession("rec-1")
        val pins = listOf("sha256/" + "A".repeat(43) + "=")
        val started = AssistHub.start(server(startNames = "Mehran Foods", relayUrl = ws), pins, scope)
        assertTrue("$started", started is AssistHub.Start.Started)
        started as AssistHub.Start.Started
        awaitHeard(1)
        val deadline = System.nanoTime() + 5_000_000_000L
        while (sockets.isEmpty() && System.nanoTime() < deadline) Thread.sleep(10)
        sockets[0].close(4409, "replaced")
        while (!started.assist.ended && System.nanoTime() < deadline) Thread.sleep(10)
        assertTrue(started.assist.ended)
        awaitHeard(2)
        Thread.sleep(300)
        assertEquals("the session goes on elsewhere: its end isn't asked", 0, endsAnswered.get())
        assertEquals("a token of its recording may still carry its names", false, terms.listen("rec-1").atBegin()?.onBegin)
        AssistHub.recordingSession(null)
        assertNull("the recording ended: the note went with it", terms.listen("rec-1").atBegin())
    }

    /**
     * Only a session beside a recording (its start's `captions` an object) on the relay is asked for its names: one that
     * can never bring any isn't (each ask is a whole new token), nor an HTTP session (its token's `http` block is its
     * connection's own), nor a practice.
     */
    @Test
    fun `only a session beside a recording on the relay is asked for its names`() = runBlocking {
        val captions = kotlinx.serialization.json.Json.parseToJsonElement(besideNoNames)
        assertTrue(AssistHub.asksForNames(captions, http = false, practice = false))
        assertTrue(!AssistHub.asksForNames(null, http = false, practice = false))
        assertTrue(!AssistHub.asksForNames(kotlinx.serialization.json.JsonNull, http = false, practice = false))
        assertTrue(!AssistHub.asksForNames(captions, http = true, practice = false))
        assertTrue(!AssistHub.asksForNames(captions, http = false, practice = true))

        // Through the hub: an HTTP session beside the recording, and a relay session with no recording beside it.
        AssistHub.recordingSession("rec-1")
        val http = AssistHub.start(
            server(startNames = null, refreshNames = "Laravel", ends = false, startCaptions = besideNoNames),
            pins,
            scope
        )
        assertTrue("$http", http is AssistHub.Start.Started)
        terms.listen("rec-1").begin {}
        Thread.sleep(300)
        assertEquals("HTTP mode never asks", 0, tokensAsked.get())
        AssistHub.end()
        val deadline = System.nanoTime() + 5_000_000_000L
        while (AssistHub.active.value != null && System.nanoTime() < deadline) Thread.sleep(10)

        val alone = AssistHub.start(server(startNames = null, refreshNames = "Laravel", ends = false, relayUrl = relay()), pins, scope)
        assertTrue("$alone", alone is AssistHub.Start.Started)
        terms.listen("rec-1").begin {}
        Thread.sleep(300)
        assertEquals("no recording beside it: it can never bring names", 0, tokensAsked.get())
        assertEquals(emptyList<String>(), heard)
    }
}
