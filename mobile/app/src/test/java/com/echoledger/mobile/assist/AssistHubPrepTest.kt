package com.echoledger.mobile.assist

import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.testsupport.EndsTheApp
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.boolean
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * A prep made on the phone is used on the call (V23-24): a prep armed for the next call is the one a start without a
 * prep of its own uses, read first so its brief reaches the session; a practice never starts while something records.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class AssistHubPrepTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val requests = LinkedBlockingQueue<RecordedRequest>()
    private val closing = CopyOnWriteArrayList<AutoCloseable>()

    @Before
    fun setUp() = AssistHub.reset()

    @After
    fun tearDown() {
        AssistHub.reset()
        scope.cancel()
        closing.forEach { runCatching { it.close() } }
    }

    /** The server: Get ready's prep p1, sessions on HTTP mode, and a live stream that ends at once. */
    private fun server(): ApiClient {
        val api = MockWebServer()
        api.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                requests += request
                val path = request.url.encodedPath
                return when {
                    path == "/api/assist/sessions" -> json(
                        201,
                        """{"session":{"id":"a1","auto_saved":true,"mode":"balanced","practice":false},"transport":"http","relay":null,
                            "http":{"live_url":"${request.url.newBuilder().encodedPath("/api/assist/sessions/a1/live").build()}",
                            "ready":{"protocol":1,"session_id":"a1","mode":"balanced","allowed_modes":["balanced"],"resumed":false,"practice":false}},
                            "stt":null,"plan":{"modes":["balanced"],"seconds_left":1200}}"""
                    )

                    path == "/api/assist/preps" -> json(
                        200,
                        """{"data":[{"id":"p1","meeting_type":"existing_client","status":"armed",
                            "armed_until":"${java.time.Instant.ofEpochMilli(System.currentTimeMillis() + 600_000)}"},
                            {"id":"p9","meeting_type":"interview","status":"draft","title":"Later"}]}"""
                    )

                    path == "/api/assist/preps/p1" -> json(
                        200,
                        """{"id":"p1","meeting_type":"existing_client","title":"Acme weekly","my_name":"Ayesha","goals":"Ship the dashboard",
                            "hint_level":"full","mode":"fast","language_help":"urdu","items":[],"prep":{"status":"none"}}"""
                    )

                    path.endsWith("/live") && request.method == "GET" ->
                        MockResponse.Builder().code(
                            200
                        ).addHeader("Content-Type", "text/event-stream").body("event: end\ndata: {}\n\n").build()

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

    private fun next(): RecordedRequest = requests.poll(5, TimeUnit.SECONDS) ?: error("no request")

    private fun RecordedRequest.json(): JsonObject = Json.parseToJsonElement(body!!.utf8()).jsonObject

    @Test
    fun `a prep is armed from its window's start until its end, and only that prep is let go`() {
        var now = 1_000L
        AssistHub.now = { now }
        AssistHub.arm("p1", 0, 5_000, AssistHub.whose)
        assertEquals("p1", AssistHub.armedNow())
        AssistHub.disarm("p2")
        assertEquals("p1", AssistHub.armedNow())
        now = 5_000
        assertNull("its time passed", AssistHub.armedNow())
        // A later time: not before its window.
        AssistHub.arm("p1", 8_000, 9_000, AssistHub.whose)
        assertNull(AssistHub.armedNow())
        now = 8_000
        assertEquals("p1", AssistHub.armedNow())
        AssistHub.disarm("p1")
        assertEquals(emptyList<AssistHub.Armed>(), AssistHub.armed.value)
    }

    @Test
    fun `the arms are rebuilt from the server's times, the ones over left out`() {
        AssistHub.now = { 10_000L }
        AssistHub.arm("old", 0, 20_000, AssistHub.whose)
        AssistHub.rearm(
            listOf(AssistHub.Armed("p1", 9_000, 12_000), AssistHub.Armed("gone", 0, 9_000), AssistHub.Armed("p2", 50_000, 60_000)),
            AssistHub.whose
        )
        assertEquals(listOf("p1", "p2"), AssistHub.armed.value.map { it.prepId })
        assertEquals("p1", AssistHub.armedNow())
        assertTrue(AssistHub.isArmed("p2"))
    }

    @Test
    fun `practice turns language help on, Urdu unless the prep chose another`() {
        assertEquals("urdu", AssistHub.practiceLanguageHelp(null))
        assertEquals("urdu", AssistHub.practiceLanguageHelp("off"))
        assertEquals("roman_urdu", AssistHub.practiceLanguageHelp("roman_urdu"))
        assertEquals("arabic", AssistHub.practiceLanguageHelp("arabic"))
    }

    @Test
    fun `a start on the call uses the armed prep, it is read, its brief and style reach the session, and it is let go`() = runBlocking {
        val api = server()
        AssistHub.recordingSession("rec-1")
        AssistHub.arm("p1", 0, System.currentTimeMillis() + 60_000, AssistHub.whose)
        val started = AssistHub.start(api, emptyList(), scope)
        assertTrue(started is AssistHub.Start.Started)
        assertEquals("/api/assist/preps/p1", next().url.encodedPath)
        val start = next()
        assertEquals("/api/assist/sessions", start.url.encodedPath)
        val body = start.json()
        assertEquals("p1", body["prep_id"]!!.jsonPrimitive.content)
        assertEquals("the prep's own mode", "fast", body["mode"]!!.jsonPrimitive.content)
        assertEquals("rec-1", body["recording_session_id"]!!.jsonPrimitive.content)
        assertEquals("used once", emptyList<AssistHub.Armed>(), AssistHub.armed.value)
        // Its settings, then its brief, to the session's live address.
        val sent = mutableListOf<JsonObject>()
        val until = System.currentTimeMillis() + 5_000
        while ((sent.none { it.containsKey("settings") } || sent.none { it.containsKey("brief") }) && System.currentTimeMillis() < until) {
            val r = requests.poll(200, TimeUnit.MILLISECONDS) ?: continue
            if (r.method == "POST" && r.url.encodedPath.endsWith("/live")) sent += r.json()
        }
        val settings = sent.first { it.containsKey("settings") }["settings"]!!.jsonObject
        assertEquals("full", settings["hint_level"]!!.jsonPrimitive.content)
        assertEquals("urdu", settings["language_help"]!!.jsonPrimitive.content)
        val brief = sent.first { it.containsKey("brief") }
        assertEquals("Ayesha", brief["brief"]!!.jsonObject["me_name"]!!.jsonPrimitive.content)
        assertEquals("Ship the dashboard", brief["brief"]!!.jsonObject["goals"]!!.jsonPrimitive.content)
        AssistHub.end()
    }

    @Test
    fun `after a restart the arms are read from the server before a start without a prep, and the armed one is used`() = runBlocking {
        val api = server()
        // Nothing records: nothing is read.
        AssistHub.rearmFromServer(api)
        assertNull(requests.poll(200, TimeUnit.MILLISECONDS))
        AssistHub.recordingSession("rec-1")
        assertNull("the arms went with the app", AssistHub.armedNow())
        AssistHub.rearmFromServer(api)
        assertEquals("/api/assist/preps", next().url.encodedPath)
        assertEquals("p1", AssistHub.armedNow())
        // An arm that covers now: nothing is read again.
        AssistHub.rearmFromServer(api)
        assertNull(requests.poll(200, TimeUnit.MILLISECONDS))
        val started = AssistHub.start(api, emptyList(), scope)
        assertTrue(started is AssistHub.Start.Started)
        assertEquals("/api/assist/preps/p1", next().url.encodedPath)
        assertEquals("p1", next().json()["prep_id"]!!.jsonPrimitive.content)
        AssistHub.end()
    }

    @Test
    fun `a practice never starts while something records, and asks the server for nothing then`() = runBlocking {
        val api = server()
        AssistHub.recordingSession("rec-1")
        val refused = AssistHub.startPractice(api, emptyList(), scope, "p1", "gentle", "en", recordingNow = false)
        assertEquals(AssistHub.Start.Refused(AssistHub.PRACTICE_DURING_RECORDING), refused)
        AssistHub.recordingSession(null)
        val starting = AssistHub.startPractice(api, emptyList(), scope, null, "gentle", "en", recordingNow = true)
        assertEquals(AssistHub.Start.Refused(AssistHub.PRACTICE_DURING_RECORDING), starting)
        assertNull(requests.poll(200, TimeUnit.MILLISECONDS))
    }

    @Test
    fun `a practice is a session of its own with no recording, and a recording that starts ends it`() = runBlocking {
        val api = server()
        val started = AssistHub.startPractice(api, emptyList(), scope, null, "tough", "ur", recordingNow = false)
        assertTrue(started is AssistHub.Start.Started)
        val body = next().json()
        assertTrue(body["practice"]!!.jsonPrimitive.boolean)
        assertFalse(body.containsKey("recording_session_id"))
        val assist = (started as AssistHub.Start.Started).assist
        assertTrue(assist.practice)
        // A recording's captions never reach a practice.
        AssistHub.caption(other = true, "From the call", final = true)
        AssistHub.recordingStarting()
        val until = System.currentTimeMillis() + 5_000
        while (AssistHub.active.value != null && System.currentTimeMillis() < until) Thread.sleep(20)
        assertNull(AssistHub.active.value)
    }
}
