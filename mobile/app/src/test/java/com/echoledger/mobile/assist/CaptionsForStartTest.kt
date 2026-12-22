package com.echoledger.mobile.assist

import com.echoledger.mobile.net.ApiClient
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * A start on a call that still records after the session Help on every call started ended (its captions stopped with
 * it): Get help in the notification or the hub, and Start on a prep, turn the captions on again first, as On every call
 * does. They stop again at once when nothing starts, else when that session ends; captions already running are left
 * alone.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class CaptionsForStartTest {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val closing = CopyOnWriteArrayList<AutoCloseable>()

    /** What happened, in order: "captions on", "session asked", "captions off". */
    private val steps = CopyOnWriteArrayList<String>()

    /** The server's answer to a start: 201 starts it, 409 says one runs elsewhere. */
    private var startStatus = 201

    /** Runs while the server takes a start, before it answers (a test holds it there). */
    @Volatile private var holdStart: () -> Unit = {}

    @Before
    fun setUp() = AssistHub.reset()

    @After
    fun tearDown() {
        AssistHub.reset()
        scope.cancel()
        closing.forEach { runCatching { it.close() } }
    }

    /** The recording's captions: off ([running] false) until a start turns them on; [inSettings] false: off in Settings. */
    private fun captions(running: Boolean = false, inSettings: Boolean = true) {
        var on = running
        AssistHub.captions = AssistHub.Captions {
            when {
                on -> AssistHub.ForStart.Running

                !inSettings -> AssistHub.ForStart.Off

                else -> {
                    on = true
                    steps += "captions on"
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
}
