package com.echoledger.mobile.assist

import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.ScreenRequest
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.int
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
 * Screen help through a phone session (V23-28): the request goes on the relay with its picture, its answer comes as
 * screen help's own messages, and an error about it (its `in_reply_to`, or its suggestion) is screen help's, never the
 * card's problem. HTTP mode can't carry a picture: it says so at once.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class PhoneAssistScreenTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private lateinit var server: MockWebServer
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val sockets = LinkedBlockingQueue<WebSocket>()
    private val opened = CopyOnWriteArrayList<WebSocket>()
    private val frames = LinkedBlockingQueue<JsonObject>()

    private class Server : AssistServer {
        override suspend fun token(sessionId: String): LiveGrant? = null
        override suspend fun turns(sessionId: String, rows: List<TurnRow>): Boolean = true
        override suspend fun action(sessionId: String, suggestionId: String, action: String, renderMs: Long?, e2eMs: Long?) = Unit
        override suspend fun end(sessionId: String) = Unit
    }

    @Before
    fun setUp() {
        server = MockWebServer()
        server.start()
        server.enqueue(
            MockResponse.Builder().webSocketUpgrade(
                object : WebSocketListener() {
                    override fun onOpen(webSocket: WebSocket, response: Response) {
                        opened += webSocket
                        sockets += webSocket
                        webSocket.send("""{"type":"ready","seq":1,"session_id":"s1","mode":"balanced","resumed":false}""")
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

    @After
    fun tearDown() {
        scope.cancel()
        opened.forEach { runCatching { it.cancel() } }
        server.close()
    }

    private fun session(waitMs: Long = ScreenHelp.ANSWER_WAIT_MS) = PhoneAssist(
        "s1",
        RelayGrant(server.url("/v1/assist").toString().replaceFirst("http://", "ws://"), "t1", null, emptyList()),
        null,
        Server(),
        scope,
        elapsed = { 0 },
        clock = { 42_000 },
        screenWaitMs = waitMs
    )

    /** The phone's next frame of [type], others passed over. */
    private fun next(type: String): JsonObject {
        while (true) {
            val f = frames.poll(5, TimeUnit.SECONDS) ?: error("no $type from the phone")
            if (f["type"]?.jsonPrimitive?.content == type) return f
        }
    }

    private val picture = ScreenHelp.Encoded(byteArrayOf(1, 2, 3), "AQID", 720, 1600)

    /** What the card heard, in order, until [last] came. */
    private fun heard(assist: PhoneAssist, last: (AssistMessage) -> Boolean): List<AssistMessage> = runBlocking {
        withTimeout(5_000) {
            while (assist.snapshot().none(last)) kotlinx.coroutines.delay(20)
        }
        assist.snapshot()
    }

    @Test
    fun `a look goes on the relay and its answer comes back as screen help's own`() {
        val assist = session()
        assist.start()
        val relay = sockets.poll(5, TimeUnit.SECONDS)!!
        assertTrue(assist.screenHelp)
        assertTrue(assist.screenHelp(ScreenRequest("What is this page?", picture)))
        val sent = next("screen_help")
        assertEquals("What is this page?", sent["question"]!!.jsonPrimitive.content)
        assertEquals("AQID", sent["frame"]!!.jsonObject["data"]!!.jsonPrimitive.content)
        relay.send("""{"type":"suggestion_start","seq":2,"suggestion_id":"h1","kind":"screen_help","mode":"balanced"}""")
        relay.send("""{"type":"say_delta","seq":3,"suggestion_id":"h1","text":"This is the orders page.","reset":false}""")
        relay.send(
            """{"type":"screen_answer","seq":4,"suggestion_id":"h1","intent":"explain","say":"This is the orders page.","looks_left":4}"""
        )
        relay.send("""{"type":"suggestion_end","seq":5,"suggestion_id":"h1","status":"done"}""")
        val got = heard(assist) { it is AssistMessage.SuggestionEnd }
        val asked = got.filterIsInstance<AssistMessage.ScreenAsked>().single().ask
        assertTrue(asked.looked)
        assertEquals(42_000L, asked.atMs)
        assertTrue(got.contains(AssistMessage.ScreenStart("h1")))
        assertTrue(got.contains(AssistMessage.SayDelta("h1", "This is the orders page.", false)))
        assertEquals(4, got.filterIsInstance<AssistMessage.ScreenAnswered>().single().answer.looksLeft)
        assertTrue("a screen answer is never the card's suggestion", got.none { it is AssistMessage.SuggestionStart })
        assist.end()
    }

    @Test
    fun `an error about the request is screen help's, an error about something else stays the card's`() {
        val assist = session()
        assist.start()
        val relay = sockets.poll(5, TimeUnit.SECONDS)!!
        assist.screenHelp(ScreenRequest("", picture))
        val seq = next("screen_help")["seq"]!!.jsonPrimitive.int
        relay.send("""{"type":"error","seq":9,"code":"rate_limited","message":"Too fast.","retry":true,"in_reply_to":${seq + 50}}""")
        relay.send("""{"type":"error","seq":10,"code":"screen_help_limit","message":"No looks left.","retry":false,"in_reply_to":$seq}""")
        val got = heard(assist) { it is AssistMessage.ScreenFailed }
        assertEquals("screen_help_limit", got.filterIsInstance<AssistMessage.ScreenFailed>().single().code)
        assertEquals("rate_limited", got.filterIsInstance<AssistMessage.Error>().single().code)
        assist.end()
    }

    @Test
    fun `a refusal for the plan says what it was about, and a failed answer is screen help's by its suggestion`() {
        val assist = session()
        assist.start()
        val relay = sockets.poll(5, TimeUnit.SECONDS)!!
        assist.screenHelp(ScreenRequest("", picture, deeper = true, again = ScreenHelp.Again.Deeper))
        val deeper = next("screen_help")
        assertTrue(deeper["deeper"]!!.jsonPrimitive.content.toBoolean())
        relay.send("""{"type":"upgrade_hint","seq":5,"code":"tier_locked","tier":"standard","feature":"screen_help"}""")
        relay.send(
            """{"type":"error","seq":6,"code":"tier_locked","message":"","retry":false,"in_reply_to":${deeper["seq"]!!.jsonPrimitive.int}}"""
        )
        heard(assist) { it is AssistMessage.ScreenFailed }

        assist.screenHelp(ScreenRequest("Explain it", picture))
        val plain = next("screen_help")
        relay.send(
            """{"type":"error","seq":7,"code":"tier_locked","message":"","retry":false,"in_reply_to":${plain["seq"]!!.jsonPrimitive.int}}"""
        )
        heard(assist) { m -> m is AssistMessage.ScreenFailed && m.code == "screen_help_not_in_plan" }

        assist.screenHelp(ScreenRequest("Explain it", picture))
        next("screen_help")
        relay.send("""{"type":"suggestion_start","seq":8,"suggestion_id":"h9","kind":"screen_help"}""")
        relay.send("""{"type":"error","seq":9,"code":"provider_unavailable","message":"Busy.","retry":true,"suggestion_id":"h9"}""")
        val got = heard(assist) { m -> m is AssistMessage.ScreenFailed && m.suggestionId == "h9" }
        val failed = got.filterIsInstance<AssistMessage.ScreenFailed>()
        assertEquals(listOf("deeper_locked", "screen_help_not_in_plan", "provider_unavailable"), failed.map { it.code })
        assertTrue("the plan's line still reaches the card", got.any { it is AssistMessage.UpgradeHint })
        assertTrue("no screen error is the card's problem", got.none { it is AssistMessage.Error })
        assist.end()
    }

    @Test
    fun `no answer in time is given up, and an answer ends the wait`() = runBlocking {
        val assist = session(waitMs = 300)
        assist.start()
        sockets.poll(5, TimeUnit.SECONDS)!!
        assist.screenHelp(ScreenRequest("Explain it", null))
        next("screen_help")
        val gaveUp = scope.launch { withTimeout(3_000) { assist.messages.first { it == AssistMessage.ScreenGaveUp } } }
        gaveUp.join()
        assertFalse(gaveUp.isCancelled)
        assertTrue(assist.snapshot().contains(AssistMessage.ScreenGaveUp))
        assist.end()
    }

    @Test
    fun `http mode carries no picture, so screen help says it can't look, and nothing is sent`() {
        val ready = RelayEvent.Ready(
            "s1",
            com.echoledger.mobile.ui.v2.assist.LiveMode.Balanced,
            emptyList(),
            false,
            false,
            null,
            40,
            1_000_000
        )
        val assist = PhoneAssist("s1", HttpGrant("https://example.invalid/live", ready), null, Server(), scope, elapsed = { 0 })
        assertFalse(assist.screenHelp)
        assertFalse(assist.screenHelp(ScreenRequest("Explain it", picture)))
        val got = runBlocking { assist.snapshot() }
        assertEquals(PhoneAssist.HTTP_UNAVAILABLE, got.filterIsInstance<AssistMessage.ScreenFailed>().single().code)
        assertNull(frames.poll(200, TimeUnit.MILLISECONDS))
    }
}
