package com.echoledger.mobile.assist

import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.JsonObject
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * V23-27 on a phone session: Your notes go to the card at its start; a two-sided call that listens 10 s with nothing
 * from the other side says so on the card, and stops once they are heard; a mono recording, a paused one and a practice
 * never say it; the connection down 5 s offers Your notes, and its return takes the line away.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class PhoneAssistCallLinesTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private lateinit var server: MockWebServer
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val sockets = CopyOnWriteArrayList<WebSocket>()

    @Volatile private var clock = 0L

    private val ready = """{"type":"ready","seq":1,"session_id":"s1","mode":"balanced","resumed":false}"""

    private class Server : AssistServer {
        override suspend fun token(sessionId: String): RelayGrant? = null

        override suspend fun turns(sessionId: String, rows: List<TurnRow>): Boolean = true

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

    /** One relay connection: it says [ready] as it opens, when given. */
    private fun accept(ready: String? = this.ready) {
        server.enqueue(
            MockResponse.Builder().webSocketUpgrade(
                object : WebSocketListener() {
                    override fun onOpen(webSocket: WebSocket, response: Response) {
                        sockets += webSocket
                        ready?.let(webSocket::send)
                    }

                    override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                        webSocket.close(code, null)
                    }
                }
            ).build()
        )
    }

    private val story = CallNotes.Story("Cut checkout time", "Two seconds faster")
    private val notes = CallNotes("Thanks for the time today.", null, listOf(story), emptyList())
    private val prep = PrepContext(JsonObject(emptyMap()), null, null, null, null, null, notes = notes)

    private fun session(autoSuggestions: Boolean = true, practice: Boolean = false, prep: PrepContext? = null) = PhoneAssist(
        "s1",
        RelayGrant(server.url("/v1/assist").toString().replaceFirst("http://", "ws://"), "t1", null, emptyList()),
        null,
        Server(),
        scope,
        3600,
        elapsed = { clock },
        relayPolicy = RelayPolicy(backoffMs = listOf(20), readyTimeoutMs = 10_000),
        autoSuggestions = autoSuggestions,
        prep = prep,
        practice = practice
    )

    private suspend fun PhoneAssist.lines() = snapshot().filter { it is AssistMessage.OtherSilent || it is AssistMessage.Offline }

    private fun waitFor(what: String, check: () -> Boolean) {
        val until = System.currentTimeMillis() + 5_000
        while (!check()) {
            check(System.currentTimeMillis() < until) { "timed out waiting: $what" }
            Thread.sleep(10)
        }
    }

    /** [seconds] of a call, a second at a time: its levels ([other] the other side's), then the session's look. */
    private fun call(assist: PhoneAssist, from: Int, seconds: Int, other: Float = 0f, levels: Boolean = true) {
        for (s in from until from + seconds) {
            clock = s * 1_000L
            if (levels) assist.levels(0f, other, false)
            assist.look()
        }
    }

    @Test
    fun `your notes go to the card at the start of a call, never of a practice`() = runBlocking {
        accept()
        val call = session(prep = prep)
        call.start()
        assertEquals(listOf(notes), call.snapshot().filterIsInstance<AssistMessage.Notes>().map { it.notes })
        call.end()

        accept()
        val practice = session(prep = prep, practice = true)
        practice.start()
        assertTrue(practice.snapshot().none { it is AssistMessage.Notes })
        practice.end()
    }

    @Test
    fun `nothing from the other side for 10 s of a two-sided call is said once, and goes once they are heard`() = runBlocking {
        accept()
        val assist = session()
        assist.start()
        call(assist, 0, 10)
        assertEquals("9 s listened", emptyList<AssistMessage>(), assist.lines())
        call(assist, 10, 3)
        assertEquals(listOf(AssistMessage.OtherSilent(true)), assist.lines())
        call(assist, 13, 1, other = 0.2f)
        assertEquals(listOf(AssistMessage.OtherSilent(true), AssistMessage.OtherSilent(false)), assist.lines())
        call(assist, 14, 20)
        assertEquals("heard once is heard", 2, assist.lines().size)
        assist.end()
    }

    @Test
    fun `a mono recording, a paused one and a practice never say the other side is unheard`() = runBlocking {
        accept()
        val mono = session(autoSuggestions = false)
        mono.start()
        call(mono, 0, 30, other = Float.NaN)
        assertTrue(mono.lines().isEmpty())
        mono.end()

        accept()
        val paused = session()
        paused.start()
        call(paused, 0, 30, levels = false)
        assertTrue("a paused recording sends no levels", paused.lines().isEmpty())
        paused.end()

        accept()
        val practice = session(practice = true)
        practice.start()
        call(practice, 0, 30)
        assertTrue(practice.lines().isEmpty())
        practice.end()
    }

    @Test
    fun `the connection down 5 s offers your notes, and its return takes the line away`() = runBlocking {
        accept()
        accept(ready = null)
        val assist = session(prep = prep)
        assist.start()
        waitFor("ready") { runBlocking { assist.snapshot().any { it is AssistMessage.Ready } } }
        clock = 1_000
        sockets[0].close(1012, "restarting")
        waitFor("the second connection") { sockets.size == 2 }
        clock = 5_900
        assist.look()
        assertTrue("4.9 s down", assist.lines().isEmpty())
        clock = 6_000
        assist.look()
        assertEquals(listOf(AssistMessage.Offline(true)), assist.lines())
        sockets[1].send(ready.replace("\"resumed\":false", "\"resumed\":true"))
        waitFor("ready again") { runBlocking { assist.snapshot().count { it is AssistMessage.Ready } == 2 } }
        clock = 7_000
        assist.look()
        assertEquals(listOf(AssistMessage.Offline(true), AssistMessage.Offline(false)), assist.lines())
        assist.end()
    }
}
