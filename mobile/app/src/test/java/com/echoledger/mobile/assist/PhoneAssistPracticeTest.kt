package com.echoledger.mobile.assist

import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assistant.Prep
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.async
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener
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
 * A practice and a prep on the phone's session (V23-24): the prep's brief and preparation reach the relay (the
 * preparation once, only to a relay that takes it); practice's answers, retries and English go only to a relay that
 * lists `prep` and `practice_feedback`; each question the relay asks is posted with the turns as the other side's.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class PhoneAssistPracticeTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private lateinit var server: MockWebServer
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val sockets = CopyOnWriteArrayList<WebSocket>()
    private val frames = LinkedBlockingQueue<JsonObject>()

    private class Server : AssistServer {
        val rows = CopyOnWriteArrayList<TurnRow>()

        override suspend fun token(sessionId: String): RelayGrant? = null

        override suspend fun turns(sessionId: String, rows: List<TurnRow>): Boolean {
            this.rows += rows
            return true
        }

        override suspend fun action(sessionId: String, suggestionId: String, action: String, renderMs: Long?, e2eMs: Long?) = Unit

        override suspend fun end(sessionId: String) = Unit
    }

    @Before
    fun setUp() {
        server = MockWebServer()
        server.start()
        AssistHub.reset()
    }

    @After
    fun tearDown() {
        AssistHub.reset()
        scope.cancel()
        sockets.forEach { runCatching { it.cancel() } }
        server.close()
    }

    /** The relay: says [ready] on connect, then each of [then]. */
    private fun relay(ready: String, vararg then: String) {
        server.enqueue(
            MockResponse.Builder().webSocketUpgrade(
                object : WebSocketListener() {
                    override fun onOpen(webSocket: WebSocket, response: Response) {
                        sockets += webSocket
                        webSocket.send(ready)
                        then.forEach(webSocket::send)
                    }

                    override fun onMessage(webSocket: WebSocket, text: String) {
                        frames += Json.parseToJsonElement(text).jsonObject
                    }

                    override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                        webSocket.close(code, null)
                    }
                }
            ).build()
        )
    }

    private fun ready(vararg features: String) =
        """{"type":"ready","seq":1,"session_id":"s1","mode":"balanced","resumed":false,"features":[${features.joinToString(",") {
            "\"$it\""
        }}]}"""

    private val wsUrl get() = server.url("/v1/assist").toString().replaceFirst("http://", "ws://")

    private fun session(api: Server = Server(), prep: PrepContext? = null, practice: Boolean = true) = PhoneAssist(
        "s1",
        RelayGrant(wsUrl, "t1", null, emptyList()),
        MeetingType.Interview,
        api,
        scope,
        secondsLeft = 3600,
        elapsed = { 5_000 },
        prep = prep,
        practice = practice
    )

    private fun next(): JsonObject = frames.poll(5, TimeUnit.SECONDS) ?: error("no frame from the phone")

    private fun JsonObject.s(key: String) = this[key]?.jsonPrimitive?.content

    private fun prep(): PrepContext = PrepContext.of(
        Prep.of(
            Json.parseToJsonElement(
                """{"id":"p1","meeting_type":"interview","title":"Interview at Acme","my_name":"Ayesha","hint_level":"natural",
                   "prep":{"status":"ready","result":{"questions":[{"q":"Why Acme?","answer":"Because…"}]},"pack":"## Your preparation"}}"""
            )
        )!!,
        null
    )

    @Test
    fun `practice steps go only to a relay that takes them`() = runBlocking {
        relay(ready("prep"))
        val assist = session()
        assist.start()
        withTimeout(5_000) { assist.features.first { it != null } }
        assertEquals("context_update", next().s("type"))
        assertFalse(assist.takesPracticeFeedback)
        assertFalse(assist.practiceAnswered("q-1"))
        assertFalse(assist.practiceRetry())
        assertFalse(assist.practiceInEnglish("q-1"))
        assertNull("nothing was sent", frames.poll(300, TimeUnit.MILLISECONDS))
        assist.end()
    }

    @Test
    fun `a relay with practice feedback gets the answer, the retry and the English`() = runBlocking {
        relay(ready("prep", "practice_feedback"))
        val assist = session()
        assist.start()
        withTimeout(5_000) { assist.features.first { it != null } }
        assertEquals("context_update", next().s("type"))
        assertTrue(assist.practiceAnswered("q-1"))
        assertTrue(assist.practiceRetry())
        assertTrue(assist.practiceInEnglish("q-1"))
        assist.practiceNext()
        val sent = (1..4).map { next() }
        assertEquals(listOf("practice_answered", "practice_retry", "practice_in_english", "practice_next"), sent.map { it.s("type") })
        assertEquals("q-1", sent[0].s("question_id"))
        assertEquals("q-1", sent[2].s("question_id"))
        assist.end()
    }

    @Test
    fun `the prep's brief goes first and its preparation once, to a relay that takes it`() = runBlocking {
        relay(ready("prep"))
        val assist = session(prep = prep(), practice = false)
        assist.start()
        withTimeout(5_000) { assist.features.first { it != null } }
        // Sent before the connection opened, the settings and the brief reach the relay as one update.
        val first = next()
        assertEquals("context_update", first.s("type"))
        assertTrue(first.containsKey("settings"))
        assertEquals("Ayesha", first["brief"]!!.jsonObject.s("me_name"))
        val prepared = next()
        assertEquals("context_update", prepared.s("type"))
        assertTrue(prepared.containsKey("prep"))
        assertTrue("its questions go with it", prepared["prep"].toString().contains("Why Acme?"))
        assertNull("the preparation is sent once", frames.poll(300, TimeUnit.MILLISECONDS))
        assist.end()
    }

    @Test
    fun `each question asked is posted with the turns as the other side's question`() = runBlocking {
        val api = Server()
        relay(
            ready("prep", "practice_feedback"),
            """{"type":"practice_question","seq":2,"question_id":"q-1","turn_id":"o-1","index":1,"total":3,"text":"Why Acme?","prepared":true}"""
        )
        val assist = session(api)
        val asked = async(start = CoroutineStart.UNDISPATCHED) { withTimeout(5_000) { assist.practiceEvents.first() } }
        assist.start()
        assertTrue(asked.await() is PracticeEvent.Question)
        assist.end()
        withTimeout(5_000) { while (api.rows.isEmpty()) kotlinx.coroutines.delay(50) }
        val row = api.rows.single()
        assertEquals("q-1", row.clientRef)
        assertTrue(row.other)
        assertTrue(row.isQuestion)
        assertEquals("Why Acme?", row.text)
    }
}
