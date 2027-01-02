package com.echoledger.mobile.assist

import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.testsupport.EndsTheApp
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.async
import kotlinx.coroutines.cancel
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * A start on a call that still records after the session Help on every call started ended (its captions stopped with
 * it): Get help in the notification or the hub, and Start on a prep, turn the captions on again first, as On every call
 * does. They stop again at once when nothing starts, else when that session ends; captions already running are left
 * alone. The same on a recording whose captions nobody opened: they open its session on the server, the start waits for
 * it, and never longer than its limit.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class CaptionsForStartTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val closing = CopyOnWriteArrayList<AutoCloseable>()

    /** What happened, in order: "captions on", "session asked", "captions off". */
    private val steps = CopyOnWriteArrayList<String>()

    /** The server's answer to a start: 201 starts it, 409 says one runs elsewhere. */
    private var startStatus = 201

    /** Runs while the server takes a start, before it answers (a test holds it there). */
    @Volatile private var holdStart: () -> Unit = {}

    /** The bodies of the starts the server was asked for. */
    private val asked = CopyOnWriteArrayList<String>()

    /** The Call Assistant sessions the phone ended on the server. */
    private val ended = CopyOnWriteArrayList<String>()

    /** The answers a test holds back; all go when it ends. */
    private val gates = CopyOnWriteArrayList<CountDownLatch>()

    @Before
    fun setUp() = AssistHub.reset()

    @After
    fun tearDown() {
        gates.forEach { it.countDown() }
        AssistHub.reset()
        scope.cancel()
        closing.forEach { runCatching { it.close() } }
    }

    /**
     * The recording's captions: off ([running] false) until a start turns them on; [inSettings] false: off in Settings.
     * [then] happens a moment after they went on (they open the recording's session, or can't).
     */
    private fun captions(running: Boolean = false, inSettings: Boolean = true, then: () -> Unit = {}) {
        var on = running
        AssistHub.captions = AssistHub.Captions {
            when {
                on -> AssistHub.ForStart.Running

                !inSettings -> AssistHub.ForStart.Off

                else -> {
                    on = true
                    steps += "captions on"
                    scope.launch {
                        delay(50)
                        then()
                    }
                    AssistHub.ForStart.Started {
                        on = false
                        steps += "captions off"
                    }
                }
            }
        }
    }

    private fun server(): ApiClient {
        val api = MockWebServer()
        api.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                val path = request.url.encodedPath
                return when {
                    path == "/api/assist/preps" -> json(200, """{"data":[]}""")

                    path == "/api/assist/sessions" && request.method == "POST" -> {
                        steps += "session asked"
                        asked += request.body!!.utf8()
                        holdStart()
                        if (startStatus == 409) {
                            json(409, """{"error":"session_active","message":"A session is running.","session_id":"other"}""")
                        } else {
                            val live = request.url.newBuilder().encodedPath("/api/assist/sessions/a1/live").build()
                            json(
                                201,
                                """{"session":{"id":"a1","auto_saved":true,"mode":"fast","practice":false},"transport":"http",
                                    "relay":null,"http":{"live_url":"$live",
                                    "ready":{"protocol":1,"session_id":"a1","mode":"fast","allowed_modes":["fast"],"resumed":false,
                                    "practice":false}},"stt":null,"plan":{"modes":["fast"],"seconds_left":1200}}"""
                            )
                        }
                    }

                    path.endsWith("/end") -> {
                        ended += path.removeSuffix("/end").substringAfterLast('/')
                        json(200, "{}")
                    }

                    else -> json(200, "{}")
                }
            }
        }
        api.start()
        closing += api
        return ApiClient(api.url("/").toString(), emptyList(), "7|token", whose = AssistHub.whose)
    }

    private fun json(code: Int, body: String) =
        MockResponse.Builder().code(code).addHeader("Content-Type", "application/json").body(body).build()

    private fun start(api: ApiClient) = runBlocking { AssistHub.start(api, emptyList(), scope) }

    private fun waitFor(what: String, done: () -> Boolean) {
        val until = System.currentTimeMillis() + 5_000
        while (!done() && System.currentTimeMillis() < until) Thread.sleep(20)
        assertTrue(what, done())
    }

    @Test
    fun `a start turns the stopped captions on first, and they stop when its session ends`() {
        val api = server()
        AssistHub.recordingSession("rec-1")
        captions()
        val started = start(api)
        assertTrue("$started", started is AssistHub.Start.Started)
        assertEquals("on before the session is asked for", listOf("captions on", "session asked"), steps)
        // The session ends, the call still records: its captions stop with it.
        AssistHub.end()
        waitFor("the captions stopped with the session") { steps.lastOrNull() == "captions off" }
        assertEquals(listOf("captions on", "session asked", "captions off"), steps)
        // The recording's session stays, so the next start turns them on again.
        assertEquals("rec-1", AssistHub.recordingSessionId.value)
    }

    @Test
    fun `a start that does not happen stops the captions it turned on, at once`() {
        startStatus = 409
        val api = server()
        AssistHub.recordingSession("rec-1")
        captions()
        assertEquals(AssistHub.Start.Busy, start(api))
        assertEquals(listOf("captions on", "session asked", "captions off"), steps)
    }

    @Test
    fun `captions already running are left alone, also after the session ends`() {
        val api = server()
        AssistHub.recordingSession("rec-1")
        captions(running = true)
        assertTrue(start(api) is AssistHub.Start.Started)
        AssistHub.end()
        waitFor("the session ended") { AssistHub.active.value == null }
        assertEquals(listOf("session asked"), steps)
    }

    @Test
    fun `with captions off in Settings a start says so and asks the server for nothing`() {
        val api = server()
        AssistHub.recordingSession("rec-1")
        captions(inSettings = false)
        assertEquals(AssistHub.Start.CaptionsOff, start(api))
        assertTrue("no session asked for", steps.isEmpty())
        assertEquals(null, AssistHub.active.value)
    }

    @Test
    fun `a start cancelled while its session is asked for stops the captions it turned on`() = runBlocking {
        val api = server()
        AssistHub.recordingSession("rec-1")
        captions()
        val asked = kotlinx.coroutines.CompletableDeferred<Unit>()
        val hold = kotlinx.coroutines.CompletableDeferred<Unit>()
        holdStart = {
            asked.complete(Unit)
            runBlocking { hold.await() }
        }
        val start = scope.launch { AssistHub.start(api, emptyList(), scope) }
        asked.await()
        start.cancel()
        hold.complete(Unit)
        start.join()
        waitFor("the captions stopped") { steps.lastOrNull() == "captions off" }
        assertEquals(listOf("captions on", "session asked", "captions off"), steps)
    }

    @Test
    fun `nothing recording turns nothing on`() {
        val api = server()
        captions()
        assertEquals(AssistHub.Start.NoRecording, start(api))
        assertTrue(steps.isEmpty())
    }

    // ---- a recording whose captions nobody opened -------------------------------------------------------------------

    /** A recording starts on this phone; the server knows nothing of it yet. */
    private fun records(call: Boolean = true) = AssistHub.recordingUnderWay(AssistHub.Recording("local-1", call))

    /** Holds the server's answer to a start until [CountDownLatch.countDown]. */
    private fun heldStart(): CountDownLatch {
        val gate = CountDownLatch(1).also { gates += it }
        holdStart = { gate.await(10, TimeUnit.SECONDS) }
        return gate
    }

    @Test
    fun `a start on a recording whose captions nobody opened waits for the session they open`() {
        val api = server()
        records()
        captions { AssistHub.recordingSession("rec-1") }
        val started = start(api)
        assertTrue("$started", started is AssistHub.Start.Started)
        assertEquals(listOf("captions on", "session asked"), steps)
        assertTrue("$asked", asked.single().contains("\"recording_session_id\":\"rec-1\""))
    }

    @Test
    fun `a recording that ends while a start waits for its session starts nothing`() {
        val api = server()
        records()
        captions { AssistHub.recordingUnderWay(null) }
        assertEquals(AssistHub.Start.NoRecording, start(api))
        assertEquals(listOf("captions on", "captions off"), steps)
    }

    @Test
    fun `captions that can't open the recording's session say why nothing started, and the next start tries again`() {
        val api = server()
        records()
        var reachable = false
        captions { if (reachable) AssistHub.recordingSession("rec-1") else AssistHub.recordingNotOpened(Problems.SERVER) }
        assertEquals(AssistHub.Start.Failed(Problems.SERVER), start(api))
        assertEquals(listOf("captions on", "captions off"), steps)
        // What went wrong then is over once a start asks again (the recording's own captions forget it as they start).
        assertTrue(AssistHub.openAgain())
        assertFalse("asked once", AssistHub.openAgain())
        reachable = true
        assertTrue(start(api) is AssistHub.Start.Started)
    }

    @Test
    fun `a start on a network that never answers ends at its limit, with its captions off, and can be tried again`() {
        val api = server()
        records()
        captions()
        AssistHub.startWithinMs = 300
        assertEquals(AssistHub.Start.Failed(Problems.OFFLINE), start(api))
        assertEquals(listOf("captions on", "captions off"), steps)
        assertEquals("the limit people get", 20_000L, AssistHub.START_WITHIN_MS)

        AssistHub.startWithinMs = AssistHub.START_WITHIN_MS
        AssistHub.recordingSession("rec-1")
        assertTrue(start(api) is AssistHub.Start.Started)
    }

    @Test
    fun `a session the server makes after the start gave up is ended there`() {
        val api = server()
        AssistHub.recordingSession("rec-1")
        captions()
        val answer = heldStart()
        AssistHub.startWithinMs = 2_000
        assertEquals(AssistHub.Start.Failed(Problems.OFFLINE), start(api))
        assertTrue("its captions stopped: $steps", "captions off" in steps)
        assertNull(AssistHub.active.value)
        waitFor("the server took the request") { "session asked" in steps }
        assertTrue("not made yet", ended.isEmpty())
        answer.countDown()
        waitFor("the late session ended on the server") { ended.toList() == listOf("a1") }
    }

    @Test
    fun `a recording that ends while the server starts the session leaves none running`() = runBlocking {
        val api = server()
        AssistHub.recordingSession("rec-1")
        captions()
        val answer = heldStart()
        val start = scope.async { AssistHub.start(api, emptyList(), scope) }
        waitFor("the session asked for") { steps.lastOrNull() == "session asked" }
        AssistHub.recordingSession(null)
        answer.countDown()
        assertEquals(AssistHub.Start.NoRecording, start.await())
        assertNull(AssistHub.active.value)
        waitFor("the session ended on the server") { ended.toList() == listOf("a1") }
        assertEquals(listOf("captions on", "session asked", "captions off"), steps)
    }

    @Test
    fun `two ways in pressed at once end in one session`() = runBlocking {
        val api = server()
        records()
        captions { AssistHub.recordingSession("rec-1") }
        val first = scope.async { AssistHub.start(api, emptyList(), scope) }
        val second = scope.async { AssistHub.start(api, emptyList(), scope) }
        assertSame((first.await() as AssistHub.Start.Started).assist, (second.await() as AssistHub.Start.Started).assist)
        assertEquals(listOf("captions on", "session asked"), steps)
    }

    @Test
    fun `a call has help from its first moment, a voice note once its captions ran`() {
        assertFalse("nothing is recorded", AssistHub.onCall.value)
        records(call = true)
        assertTrue(AssistHub.onCall.value)
        AssistHub.recordingUnderWay(null)
        assertFalse(AssistHub.onCall.value)

        records(call = false)
        assertFalse("a voice note is no call", AssistHub.onCall.value)
        assertEquals("the start screen starts on it all the same", "local-1", AssistHub.underWay.value?.id)
        AssistHub.recordingSession("rec-1")
        assertTrue(AssistHub.onCall.value)
        AssistHub.recordingSession(null)
        assertFalse(AssistHub.onCall.value)
        assertNull(AssistHub.underWay.value)
    }
}
