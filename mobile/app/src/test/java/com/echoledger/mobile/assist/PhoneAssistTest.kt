package com.echoledger.mobile.assist

import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.ThinkingLevel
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
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** A phone session end to end: captions to the relay and the server, the card's commands, its reports and the end. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class PhoneAssistTest {
    private lateinit var server: MockWebServer
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val sockets = CopyOnWriteArrayList<WebSocket>()
    private val frames = LinkedBlockingQueue<JsonObject>()
    private val calls = LinkedBlockingQueue<String>()

    /** The server side, recorded: what the phone asked of the REST API. */
    private inner class Server : AssistServer {
        val rows = CopyOnWriteArrayList<TurnRow>()
        var acceptTurns = true
        var grant: RelayGrant? = null

        override suspend fun token(sessionId: String): RelayGrant? = grant

        override suspend fun turns(sessionId: String, rows: List<TurnRow>): Boolean {
            calls += "turns"
            if (acceptTurns) this.rows += rows
            return acceptTurns
        }

        override suspend fun action(sessionId: String, suggestionId: String, action: String, renderMs: Long?) {
            calls += "action $suggestionId $action ${renderMs ?: ""}".trim()
        }

        override suspend fun end(sessionId: String) {
            calls += "end $sessionId"
        }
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

    private fun accept() {
        server.enqueue(
            MockResponse.Builder().webSocketUpgrade(
                object : WebSocketListener() {
                    override fun onOpen(webSocket: WebSocket, response: Response) {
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

    private val wsUrl get() = server.url("/v1/assist").toString().replaceFirst("http://", "ws://")

    private fun session(
        api: Server = Server(),
        autoSuggestions: Boolean = true,
        remembered: AssistChoice = AssistChoice(),
        onChosen: (AssistChoice) -> Unit = {}
    ) = PhoneAssist(
        "s1",
        RelayGrant(wsUrl, "t1", null, emptyList()),
        null,
        api,
        scope,
        secondsLeft = 3600,
        elapsed = { 0 },
        autoSuggestions = autoSuggestions,
        remembered = remembered,
        onChosen = onChosen
    )

    /** A relay of 1.9.0-s: its `ready` tells the thinking level and each level's wait. */
    private val readyWithControls = """{"type":"ready","seq":1,"session_id":"s1","mode":"balanced","resumed":false,
        "thinking":{"level":"less","model":"claude-haiku-5-5","first_words_ms":{"less":380,"medium":1500,"more":3000,"measured":true}}}"""

    /** The relay side, saying ready with [ready] (its own JSON) as soon as the phone connects. */
    private fun acceptWith(ready: String) {
        server.enqueue(
            MockResponse.Builder().webSocketUpgrade(
                object : WebSocketListener() {
                    override fun onOpen(webSocket: WebSocket, response: Response) {
                        sockets += webSocket
                        webSocket.send(ready)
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

    private fun next(): JsonObject = frames.poll(5, TimeUnit.SECONDS) ?: error("no frame from the phone")

    private fun JsonObject.s(key: String) = this[key]?.jsonPrimitive?.content

    /** The session's settings, which go to the relay first: their `settings` object. */
    private fun firstSettings(): JsonObject {
        val first = next()
        assertEquals("context_update", first.s("type"))
        return first["settings"]!!.jsonObject
    }

    @Test
    fun `the other side's words reach the relay as they come, the phone's own only when finished`() = runBlocking {
        accept()
        val assist = session()
        assist.start()
        assist.caption(other = true, "What is", final = false)
        assist.caption(other = false, "Well", final = false)
        assist.caption(other = true, "What is the price?", final = true, startMs = 1000, endMs = 2400)
        assist.caption(other = false, "It is ten.", final = true, startMs = 2600, endMs = 3500)
        firstSettings()
        val sent = (1..3).map { next() }
        assertEquals(listOf("turn_partial", "turn_final", "turn_final"), sent.map { it.s("type") })
        assertEquals(listOf("o-1", "o-1", "m-1"), sent.map { it.s("turn_id") })
        assertNull(frames.poll(200, TimeUnit.MILLISECONDS))

        val lines = assist.snapshot().filterIsInstance<AssistMessage.Turn>()
        assertEquals(4, lines.size)
        assertTrue(assist.snapshot().first() is AssistMessage.Budget)
        assist.end()
    }

    @Test
    fun `final turns go to the server with the relay's turn ids, and a failed batch is sent again`() {
        accept()
        val api = Server().apply { acceptTurns = false }
        val assist = session(api)
        assist.start()
        repeat(TurnBatch.AT_MOST) { assist.caption(other = it % 2 == 0, "Line $it", final = true, startMs = 0, endMs = 1) }
        assertEquals("turns", calls.poll(5, TimeUnit.SECONDS))
        assertTrue(api.rows.isEmpty())
        api.acceptTurns = true
        assist.end()
        // The end sends what waits before ending the session.
        assertEquals("turns", calls.poll(5, TimeUnit.SECONDS))
        assertEquals("end s1", calls.poll(5, TimeUnit.SECONDS))
        assertEquals(TurnBatch.AT_MOST, api.rows.size)
        assertEquals("o-1", api.rows.first().clientRef)
        assertEquals("m-1", api.rows[1].clientRef)
    }

    @Test
    fun `the card's commands go to the relay, Explain in Urdu asks for Urdu whatever the phone's language`() {
        accept()
        val assist = session()
        assist.start()
        firstSettings()
        assist.send(SendKind.HelpNow)
        assist.send(SendKind.Translate)
        assertEquals(SendKind.HelpNow.wire, next().s("type"))
        val translate = next()
        assertEquals(SendKind.Translate.wire, translate.s("type"))
        assertEquals("urdu", translate.s("language"))
        assist.end()
    }

    /** V23-10, contract 1.9.0-t: Go deeper only to a relay that lists it; the other explain languages go as asked. */
    @Test
    fun `go deeper goes only to a relay whose ready lists it, and each explain language goes as asked`() {
        acceptWith("""{"type":"ready","seq":1,"session_id":"s1","mode":"balanced","rewrites":["shorter","detailed"]}""")
        val assist = session()
        assist.start()
        firstSettings()
        assist.send(SendKind.Deeper)
        assist.send(SendKind.TranslateRomanUrdu)
        val translate = next()
        assertEquals("Go deeper was not sent: the relay doesn't list it", "translate", translate.s("type"))
        assertEquals("roman_urdu", translate.s("language"))
        assist.end()

        acceptWith("""{"type":"ready","seq":1,"session_id":"s1","mode":"balanced","rewrites":["shorter","detailed","deeper"]}""")
        val deeper = session()
        deeper.start()
        firstSettings()
        pumpReady(deeper)
        deeper.send(SendKind.Deeper)
        assertEquals("deeper", next().s("type"))
        deeper.end()
    }

    /** Card v2 tints key words: a session asks for the marks only from a relay that says it marks them. */
    @Test
    fun `card v2 asks a relay that marks key words for the marks, and an older relay never hears the setting`() = runBlocking {
        acceptWith("""{"type":"ready","seq":1,"session_id":"s1","mode":"balanced","key_words":true,"rewrites":["shorter"]}""")
        val marked =
            PhoneAssist("s1", RelayGrant(wsUrl, "t1", null, emptyList()), null, Server(), scope, 3600, elapsed = { 0 }, markKeyWords = true)
        marked.start()
        assertNull("not before the relay says it marks them", firstSettings()["key_words"])
        assertEquals("marked", firstSettings().s("key_words"))
        val ready = marked.snapshot().filterIsInstance<AssistMessage.Ready>().single()
        assertTrue(ready.keyWords)
        assertEquals(listOf("shorter"), ready.rewrites)
        marked.end()

        acceptWith("""{"type":"ready","seq":1,"session_id":"s1","mode":"balanced"}""")
        val older =
            PhoneAssist("s1", RelayGrant(wsUrl, "t1", null, emptyList()), null, Server(), scope, 3600, elapsed = { 0 }, markKeyWords = true)
        older.start()
        assertNull(firstSettings()["key_words"])
        older.send(SendKind.HelpNow)
        assertEquals("no second settings frame", "help_now", next().s("type"))
        older.end()
    }

    /** Waits until [assist] has heard its relay's ready. */
    private fun pumpReady(assist: PhoneAssist) {
        val until = System.currentTimeMillis() + 5_000
        while (System.currentTimeMillis() < until && runBlocking { assist.snapshot() }.none { it is AssistMessage.Ready }) Thread.sleep(20)
    }

    @Test
    fun `a mono recording starts with automatic suggestions paused, and the card says so`() = runBlocking {
        accept()
        val assist = session(autoSuggestions = false)
        assist.start()
        assertEquals("paused", firstSettings().s("assist"))
        assertTrue(AssistMessage.AutoPaused in assist.snapshot())
        // Help me now still asks.
        assist.send(SendKind.HelpNow)
        assertEquals(SendKind.HelpNow.wire, next().s("type"))
        assist.end()
    }

    @Test
    fun `both sides recorded apart, nothing is paused`() = runBlocking {
        accept()
        val assist = session()
        assist.start()
        assertEquals("on", firstSettings().s("assist"))
        assist.send(SendKind.HelpNow)
        assertEquals(SendKind.HelpNow.wire, next().s("type"))
        assertFalse(AssistMessage.AutoPaused in assist.snapshot())
        assist.end()
    }

    @Test
    fun `every token refresh brings the month's assist time to the card`() = runBlocking {
        val expires = java.time.Instant.ofEpochMilli(System.currentTimeMillis() + 120_000 + 200).toString()
        acceptWith("""{"type":"ready","seq":1,"session_id":"s1","mode":"balanced","resumed":false,"expires_at":"$expires"}""")
        val api = Server().apply { grant = RelayGrant(wsUrl, "t2", null, emptyList(), secondsLeft = 1200) }
        val assist = session(api)
        assist.start()
        firstSettings()
        assertEquals("token_refresh", next().s("type"))
        assertEquals(AssistMessage.Budget(1200, null), assist.snapshot().filterIsInstance<AssistMessage.Budget>().last())
        assist.end()
    }

    @Test
    fun `the first settings go as any relay takes them, the whole choice once its ready takes the answer controls`() = runBlocking {
        acceptWith(readyWithControls)
        val kept = CopyOnWriteArrayList<AssistChoice>()
        val assist = session(remembered = AssistChoice(HintLevel.Natural, ThinkingLevel.More), onChosen = { kept += it })
        assist.start()
        val first = firstSettings()
        assertEquals("natural goes as full before the relay says it takes it", "full", first.s("hint_level"))
        assertNull("no thinking level before then", first["thinking"])
        val whole = firstSettings()
        // V23-10: a thinking level kept from before is ignored (live answers never think): every session starts at less.
        assertEquals(listOf("natural", "on", "less"), listOf(whole.s("hint_level"), whole.s("assist"), whole.s("thinking")))
        // The card hears the session's style and the level just sent with the ready.
        val ready = assist.snapshot().filterIsInstance<AssistMessage.Ready>().single()
        assertEquals(HintLevel.Natural, ready.hintLevel)
        assertEquals(ThinkingLevel.Less, ready.thinking?.level)
        assertEquals(3000L, ready.thinking?.firstWordsMs?.more)

        assist.send(SendKind.Detailed)
        assertEquals("detailed", next().s("type"))
        assist.send(SendKind.Humanize)
        assertEquals("humanize", next().s("type"))

        // Picked on the card: the relay hears the whole settings, the card shows it, and it is kept for the next call.
        assist.setThinking(ThinkingLevel.Medium)
        val thinking = firstSettings()
        assertEquals(listOf("natural", "on", "medium"), listOf(thinking.s("hint_level"), thinking.s("assist"), thinking.s("thinking")))
        assist.setHintLevel(HintLevel.Keywords)
        assertEquals("keywords", firstSettings().s("hint_level"))
        assertEquals(
            listOf(AssistChoice(HintLevel.Natural, ThinkingLevel.Medium), AssistChoice(HintLevel.Keywords, ThinkingLevel.Medium)),
            kept.toList()
        )
        assertEquals(AssistMessage.Choice(HintLevel.Keywords, ThinkingLevel.Medium), assist.snapshot().last())
        assist.end()
    }

    @Test
    fun `picking the style or level already in use sends nothing and keeps nothing`() = runBlocking {
        acceptWith(readyWithControls)
        val kept = CopyOnWriteArrayList<AssistChoice>()
        val assist = session(remembered = AssistChoice(HintLevel.Natural, ThinkingLevel.More), onChosen = { kept += it })
        assist.start()
        firstSettings()
        firstSettings()
        val before = assist.snapshot().size
        assist.setHintLevel(HintLevel.Natural)
        // Every session starts at less (V23-10: a level kept from before is ignored).
        assist.setThinking(ThinkingLevel.Less)
        assertNull(frames.poll(300, TimeUnit.MILLISECONDS))
        assertTrue(kept.isEmpty())
        assertEquals(before, assist.snapshot().size)
        assist.end()
    }

    @Test
    fun `a relay without the answer controls never gets them`() = runBlocking {
        accept()
        val assist = session(remembered = AssistChoice(HintLevel.Natural, ThinkingLevel.More))
        assist.start()
        val first = firstSettings()
        assertEquals("full", first.s("hint_level"))
        assertNull(first["thinking"])
        // Its ready has no thinking: nothing more is sent, and Detailed and Humanize stay on the phone.
        assist.send(SendKind.Detailed)
        assist.send(SendKind.Humanize)
        assist.send(SendKind.Shorter)
        assertEquals("shorter", next().s("type"))
        // A new thinking level: the relay hears the rest of the settings, as it takes them.
        assist.setThinking(ThinkingLevel.More)
        val chosen = firstSettings()
        assertEquals("full", chosen.s("hint_level"))
        assertNull(chosen["thinking"])
        assertNull(assist.snapshot().filterIsInstance<AssistMessage.Ready>().single().thinking)
        assist.end()
    }

    @Test
    fun `the hub starts with the style last chosen, and a prep's own style wins`() = runBlocking {
        val api = MockWebServer()
        api.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse = MockResponse.Builder().code(201)
                .addHeader("Content-Type", "application/json")
                .body("""{"session":{"id":"a3"},"relay":{"url":"$wsUrl","token":"t1"}}""").build()
        }
        api.start()
        try {
            val client = ApiClient(api.url("/").toString(), emptyList(), "7|token")
            val pins = listOf("sha256/" + "A".repeat(43) + "=")
            AssistHub.recordingSession("rec-1")
            acceptWith(readyWithControls)
            val remembered = AssistChoice(HintLevel.Keywords, ThinkingLevel.Medium)
            AssistHub.start(client, pins, scope, remembered = remembered) as AssistHub.Start.Started
            firstSettings()
            assertEquals(listOf("keywords", "less"), firstSettings().let { listOf(it.s("hint_level"), it.s("thinking")) })
            AssistHub.end()
            assertNull(AssistHub.active.value)

            acceptWith(readyWithControls)
            AssistHub.start(client, pins, scope, prepHintLevel = "full", remembered = remembered) as AssistHub.Start.Started
            firstSettings()
            assertEquals(listOf("full", "less"), firstSettings().let { listOf(it.s("hint_level"), it.s("thinking")) })
            AssistHub.end()
        } finally {
            api.close()
        }
    }

    @Test
    fun `a suggestion is reported shown once, with its render time`() {
        val assist = session()
        assist.reportShown("g1", 180)
        assist.reportShown("g1", 900)
        assist.feedback("g1", used = true)
        val got = listOfNotNull(calls.poll(5, TimeUnit.SECONDS), calls.poll(5, TimeUnit.SECONDS)).sorted()
        assertEquals(listOf("action g1 shown 180", "action g1 used"), got)
        assertNull(calls.poll(200, TimeUnit.MILLISECONDS))
    }

    @Test
    fun `replaced by another connection, this phone stops following without ending the session`() {
        accept()
        val assist = session()
        assist.start()
        val deadline = System.currentTimeMillis() + 5_000
        while (sockets.isEmpty() && System.currentTimeMillis() < deadline) Thread.sleep(10)
        sockets[0].close(4409, "replaced")
        while (!assist.ended && System.currentTimeMillis() < deadline) Thread.sleep(10)
        assertTrue(assist.ended)
        Thread.sleep(300)
        assertFalse(calls.any { it.startsWith("end") })
        assertTrue(runBlocking { assist.snapshot() }.last() == AssistMessage.Ended)
    }

    @Test
    fun `the hub starts a session on the recording under way, linked to it`() = runBlocking {
        val requests = LinkedBlockingQueue<RecordedRequest>()
        val api = MockWebServer()
        api.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                requests += request
                return MockResponse.Builder().code(201).addHeader("Content-Type", "application/json").body(
                    """{"session":{"id":"a1","auto_saved":false,"mode":"balanced","practice":false},
                        "relay":{"url":"$wsUrl","token":"t1","expires_at":null},"stt":null,
                        "plan":{"modes":["fast","balanced"],"seconds_left":3600}}"""
                ).build()
            }
        }
        api.start()
        try {
            val client = ApiClient(api.url("/").toString(), emptyList(), "7|token")
            val pins = listOf("sha256/" + "A".repeat(43) + "=")
            assertEquals(AssistHub.Start.NoRecording, AssistHub.start(client, pins, scope))
            AssistHub.recordingSession("rec-1", bothSides = false)
            // The relay is always offered first (HTTP mode is the server's fallback, never the phone's choice); a session
            // the server puts on the relay while this phone has no relay pins can't be trusted, so it is ended at once.
            assertEquals(AssistHub.Start.NotSetUp, AssistHub.start(client, emptyList(), scope))
            val offered = Json.parseToJsonElement(requests.poll(5, TimeUnit.SECONDS)!!.body!!.utf8()).jsonObject
            assertEquals(listOf("relay", "http"), offered["transports"]!!.jsonArray.map { it.jsonPrimitive.content })
            assertEquals("/api/assist/sessions/a1/end", requests.poll(5, TimeUnit.SECONDS)!!.url.encodedPath)
            assertNull(AssistHub.active.value)

            accept()
            val started = AssistHub.start(client, pins, scope) as AssistHub.Start.Started
            assertEquals("a1", started.assist.sessionId)
            val body = Json.parseToJsonElement(requests.poll(5, TimeUnit.SECONDS)!!.body!!.utf8()).jsonObject
            assertEquals("android", body.s("platform"))
            assertEquals("rec-1", body.s("recording_session_id"))
            assertEquals("false", body.s("practice"))
            assertEquals(listOf("relay", "http"), body["transports"]!!.jsonArray.map { it.jsonPrimitive.content })
            assertEquals(started.assist, AssistHub.active.value)

            // A mono recording: automatic suggestions paused from the start.
            assertEquals("paused", next()["settings"]!!.jsonObject.s("assist"))
            // Captions now reach it; the recording's end ends it and the hub forgets it.
            AssistHub.caption(other = true, "Hello?", final = true, startMs = 0, endMs = 500)
            assertEquals("turn_final", next().s("type"))
            AssistHub.recordingSession(null)
            assertTrue(started.assist.ended)
            assertNull(AssistHub.active.value)
            val end = requests.poll(5, TimeUnit.SECONDS)!!
            val last = generateSequence { requests.poll(1, TimeUnit.SECONDS) }.lastOrNull() ?: end
            assertEquals("/api/assist/sessions/a1/end", last.url.encodedPath)
        } finally {
            api.close()
        }
    }

    @Test
    fun `a session already on (409) is busy, with the person's say-so it is ended and this one starts`() = runBlocking {
        val paths = CopyOnWriteArrayList<String>()
        var starts = 0
        val api = MockWebServer()
        api.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                paths += request.url.encodedPath
                return when (request.url.encodedPath) {
                    "/api/assist/sessions" -> if (starts++ < 2) {
                        MockResponse.Builder().code(409).addHeader("Content-Type", "application/json")
                            .body(
                                """{"code":"session_active","message":"A session is on.","session_id":"old-1","practice":false}"""
                            ).build()
                    } else {
                        MockResponse.Builder().code(201).addHeader("Content-Type", "application/json").body(
                            """{"session":{"id":"a2"},"relay":{"url":"$wsUrl","token":"t1"}}"""
                        ).build()
                    }

                    else -> MockResponse.Builder().code(
                        200
                    ).addHeader("Content-Type", "application/json").body("""{"report":"queued"}""").build()
                }
            }
        }
        api.start()
        try {
            val client = ApiClient(api.url("/").toString(), emptyList(), "7|token")
            val pins = listOf("sha256/" + "A".repeat(43) + "=")
            AssistHub.recordingSession("rec-1")
            assertEquals(AssistHub.Start.Busy, AssistHub.start(client, pins, scope))
            accept()
            val started = AssistHub.start(client, pins, scope, endOther = true)
            assertTrue(started is AssistHub.Start.Started)
            assertEquals(
                listOf("/api/assist/sessions", "/api/assist/sessions", "/api/assist/sessions/old-1/end", "/api/assist/sessions"),
                paths
            )
            AssistHub.end()
        } finally {
            api.close()
        }
    }

    @Test
    fun `turn rows are sent as the contract's batch`() = runBlocking {
        val bodies = LinkedBlockingQueue<String>()
        val api = MockWebServer()
        api.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                bodies += request.url.encodedPath + " " + request.body!!.utf8()
                return MockResponse.Builder().code(200).addHeader("Content-Type", "application/json").body("""{"accepted":1}""").build()
            }
        }
        api.start()
        try {
            val server = ApiAssistServer({ ApiClient(api.url("/").toString(), emptyList(), "7|token") }, { emptyList() })
            assertTrue(server.turns("a1", listOf(TurnRow("o-4", true, 81200, 86400, "When can you start?", "en", true))))
            val (path, body) = bodies.poll(5, TimeUnit.SECONDS)!!.split(" ", limit = 2)
            assertEquals("/api/assist/sessions/a1/turns", path)
            val turn = Json.parseToJsonElement(body).jsonObject["turns"]!!.jsonArray.single().jsonObject
            assertEquals("o-4", turn.s("client_ref"))
            assertEquals("other", turn.s("channel"))
            assertEquals("81200", turn.s("start_ms"))
            assertEquals("true", turn.s("is_question"))

            server.action("a1", "g1", "shown", 140)
            val (actionPath, actionBody) = bodies.poll(5, TimeUnit.SECONDS)!!.split(" ", limit = 2)
            assertEquals("/api/assist/sessions/a1/suggestions/g1/action", actionPath)
            assertEquals("140", Json.parseToJsonElement(actionBody).jsonObject.s("render_ms"))

            // A token refresh carries the month's assist time.
            api.dispatcher = object : Dispatcher() {
                override fun dispatch(request: RecordedRequest): MockResponse = MockResponse.Builder().code(200)
                    .addHeader("Content-Type", "application/json")
                    .body("""{"relay":{"url":"wss://relay.example/v1/assist","token":"t9"},"stt":null,"plan":{"seconds_left":900}}""")
                    .build()
            }
            val fresh = server.token("a1") as RelayGrant
            assertEquals("t9", fresh.token)
            assertEquals(900L, fresh.secondsLeft)
        } finally {
            api.close()
        }
    }
}
