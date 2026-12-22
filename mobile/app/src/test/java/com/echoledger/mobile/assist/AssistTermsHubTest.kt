package com.echoledger.mobile.assist

import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.AssistTerms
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
        // An open captions stream, begun before the session.
        terms.listen().begin { heard += it }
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

    /** Sessions on HTTP mode whose live stream ends at once ([ends]) or stays open, with [startNames] and [refreshNames]. */
    private fun server(startNames: String?, refreshNames: String? = null, ends: Boolean = true): ApiClient {
        val api = MockWebServer()
        api.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                val path = request.url.encodedPath
                val http = """{"live_url":"${request.url.newBuilder().encodedPath("/api/assist/sessions/a1/live").build()}",
                    "ready":{"protocol":1,"session_id":"a1","mode":"balanced","allowed_modes":["balanced"],"resumed":false,"practice":false}}"""
                return when {
                    path == "/api/assist/sessions" -> json(
                        201,
                        """{"session":{"id":"a1","auto_saved":false,"mode":"balanced","practice":false},"transport":"http","relay":null,
                            "http":$http,"stt":null,"captions":${startNames?.let(::captions) ?: "null"},
                            "plan":{"modes":["balanced"],"seconds_left":1200}}"""
                    )

                    path == "/api/assist/sessions/a1/token" -> json(
                        200,
                        """{"transport":"http","http":$http,"stt":null,"captions":${refreshNames?.let(::captions) ?: "null"},
                            "plan":{"modes":["balanced"],"seconds_left":1100}}"""
                    )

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
        return ApiClient(api.url("/").toString(), emptyList(), "7|token")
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
        terms.sessionStarted("a1", kotlinx.serialization.json.Json.parseToJsonElement(captions("Mehran Foods")))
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
            val started = AssistHub.start(server(startNames = null, refreshNames = "Laravel", ends = false), emptyList(), scope)
            assertTrue("$started", started is AssistHub.Start.Started)
            assertEquals(emptyList<String>(), heard)
            terms.listen().begin {}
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
        val window = terms.listen()
        gate.countDown()
        val deadline = System.nanoTime() + 5_000_000_000L
        while (terms.listen().atBegin() != null && System.nanoTime() < deadline) Thread.sleep(10)
        assertEquals(1, endsAnswered.get())
        assertEquals("asked while the end was on its way", false, window.atBegin()?.onBegin)
        assertNull("asked after the server's answer", terms.listen().atBegin())
    }
}
