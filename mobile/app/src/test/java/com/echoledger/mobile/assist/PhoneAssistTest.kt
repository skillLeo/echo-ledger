package com.echoledger.mobile.assist

import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.ThinkingLevel
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.boolean
import kotlinx.serialization.json.double
import kotlinx.serialization.json.int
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
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** A phone session end to end: captions to the relay and the server, the card's commands, its reports and the end. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class PhoneAssistTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private lateinit var server: MockWebServer
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val sockets = CopyOnWriteArrayList<WebSocket>()
    private val frames = LinkedBlockingQueue<JsonObject>()
    private val calls = LinkedBlockingQueue<String>()

    /** The server side, recorded: what the phone asked of the REST API. */
    private inner class Server : AssistServer {
        val rows = CopyOnWriteArrayList<TurnRow>()
        var acceptTurns = true

        /** The answer to the next batch of turns, when the test gives it later. */
        @Volatile var heldAnswer: CompletableDeferred<Boolean>? = null
        var grant: RelayGrant? = null

        override suspend fun token(sessionId: String): RelayGrant? = grant

        override suspend fun turns(sessionId: String, rows: List<TurnRow>): Boolean {
            // Read before the call is told: the test changes them as soon as it hears of it.
            val held = heldAnswer.also { heldAnswer = null }
            val accepted = acceptTurns
            calls += "turns"
            val answer = held?.await() ?: accepted
            if (answer) this.rows += rows
            return answer
        }

        override suspend fun action(sessionId: String, suggestionId: String, action: String, renderMs: Long?, e2eMs: Long?) {
            calls += "action $suggestionId $action ${renderMs ?: ""} ${e2eMs?.let { "e2e $it" } ?: ""}".trim()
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
    fun `the end waits for the turns on their way, and sends them again when they did not arrive`() {
        accept()
        val answer = CompletableDeferred<Boolean>()
        val api = Server().apply { heldAnswer = answer }
        val assist = session(api)
        assist.start()
        repeat(TurnBatch.AT_MOST) { assist.caption(other = it % 2 == 0, "Line $it", final = true, startMs = 0, endMs = 1) }
        assertEquals("turns", calls.poll(5, TimeUnit.SECONDS))
        assist.end()
        assertNull("the session ended while its last turns were on their way", calls.poll(500, TimeUnit.MILLISECONDS))
        answer.complete(false)
        assertEquals("turns", calls.poll(5, TimeUnit.SECONDS))
        assertEquals("end s1", calls.poll(5, TimeUnit.SECONDS))
        assertEquals(TurnBatch.AT_MOST, api.rows.size)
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

    /**
     * Contract 1.10.1 (CA-A10): card v2 shows the upgrade line itself, so its session says so in its first settings; on
     * Free the relay lists no Go deeper, and a press goes as the deeper rewrite all the same: the relay answers with the
     * line and starts nothing. A session that doesn't show it never says so, and never sends an unlisted Go deeper.
     */
    @Test
    fun `card v2 declares the upgrade line, and on free its go deeper goes for the relay's line`() = runBlocking {
        acceptWith(
            """{"type":"ready","seq":1,"session_id":"s1","mode":"fast","rewrites":["shorter","detailed"],"features":["plan_limits"]}"""
        )
        val free = PhoneAssist(
            "s1",
            RelayGrant(wsUrl, "t1", null, emptyList()),
            null,
            Server(),
            scope,
            3600,
            elapsed = { 0 },
            markKeyWords = true,
            showsUpgradeHint = true
        )
        free.start()
        val features = firstSettings()["app_features"]!!.jsonArray.map { it.jsonPrimitive.content }
        assertEquals(listOf("upgrade_hint"), features)
        pumpReady(free)
        assertTrue(free.snapshot().filterIsInstance<AssistMessage.Ready>().single().upgradeHint)
        free.send(SendKind.Deeper)
        assertEquals("deeper", next().s("type"))
        // Its later settings keep it (each one replaces the list before).
        free.setHintLevel(HintLevel.Keywords)
        assertEquals(features, next()["settings"]!!.jsonObject["app_features"]!!.jsonArray.map { it.jsonPrimitive.content })
        free.end()

        acceptWith("""{"type":"ready","seq":1,"session_id":"s1","mode":"fast","rewrites":["shorter","detailed"]}""")
        val old = session()
        old.start()
        assertNull(firstSettings()["app_features"])
        pumpReady(old)
        assertFalse(old.snapshot().filterIsInstance<AssistMessage.Ready>().single().upgradeHint)
        old.send(SendKind.Deeper)
        old.send(SendKind.HelpNow)
        assertEquals("Go deeper was not sent", "help_now", next().s("type"))
        old.end()
    }

    /**
     * Free's Go deeper is the upgrade line only where the relay says it holds the plan's limits (`ready.features` lists
     * `plan_limits`, as the desktop's card): a relay that doesn't list it, and any practice, have no Go deeper unlisted.
     */
    @Test
    fun `on free go deeper stays only where the relay lists plan_limits, and never in a practice`() = runBlocking {
        fun free(practice: Boolean) = PhoneAssist(
            "s1",
            RelayGrant(wsUrl, "t1", null, emptyList()),
            null,
            Server(),
            scope,
            3600,
            elapsed = { 0 },
            practice = practice,
            markKeyWords = true,
            showsUpgradeHint = true
        )
        // No plan_limits: no Go deeper, though the card shows the line itself.
        acceptWith(
            """{"type":"ready","seq":1,"session_id":"s1","mode":"fast","rewrites":["shorter","detailed"],"features":["go_deeper"]}"""
        )
        val unlisted = free(practice = false)
        unlisted.start()
        firstSettings()
        pumpReady(unlisted)
        assertFalse(unlisted.snapshot().filterIsInstance<AssistMessage.Ready>().single().upgradeHint)
        unlisted.send(SendKind.Deeper)
        unlisted.send(SendKind.HelpNow)
        assertEquals("Go deeper was not sent", "help_now", next().s("type"))
        unlisted.end()

        // A practice: none, even from a relay that lists plan_limits.
        acceptWith(
            """{"type":"ready","seq":1,"session_id":"s1","mode":"fast","rewrites":["shorter","detailed"],"features":["plan_limits"]}"""
        )
        val practice = free(practice = true)
        practice.start()
        firstSettings()
        pumpReady(practice)
        assertFalse(practice.snapshot().filterIsInstance<AssistMessage.Ready>().single().upgradeHint)
        practice.send(SendKind.Deeper)
        practice.send(SendKind.HelpNow)
        // A practice may send its own frames first: none of them is Go deeper.
        val types = generateSequence { next().s("type") }.takeWhile { it != "help_now" }.toList()
        assertFalse("Go deeper was not sent: $types", "deeper" in types)
        practice.end()
    }

    /** A one-click start (V23-10): the card asks what kind of call it is, beginning with the one last picked. */
    @Test
    fun `a one-click start sends the kind of call last picked, and a pick on the card goes once, never over a prep's own`() = runBlocking {
        accept()
        val assist = PhoneAssist(
            "s1",
            RelayGrant(wsUrl, "t1", null, emptyList()),
            null,
            Server(),
            scope,
            3600,
            elapsed = { 0 },
            oneClick = true,
            startType = MeetingType.Interview
        )
        assertTrue(assist.oneClick)
        assist.start()
        // Queued before the relay is ready, it goes with the session's settings, in their frame.
        val first = next()
        assertEquals("context_update", first.s("type"))
        assertTrue(first.containsKey("settings"))
        assertEquals("interview", first["brief"]!!.jsonObject.s("meeting_type"))
        assertTrue(AssistMessage.MeetingChosen(MeetingType.Interview) in assist.snapshot())
        pumpReady(assist)

        assist.setMeetingType(MeetingType.ExistingClient)
        assist.setMeetingType(MeetingType.ExistingClient)
        assist.send(SendKind.HelpNow)
        val changed = next()
        assertEquals("existing_client", changed["brief"]!!.jsonObject.s("meeting_type"))
        assertEquals("the same pick again sends nothing", "help_now", next().s("type"))
        assertEquals(
            AssistMessage.MeetingChosen(MeetingType.ExistingClient),
            assist.snapshot().last {
                it is AssistMessage.MeetingChosen
            }
        )
        assist.end()

        // A session with a prep has its own type: nothing is sent at the start or from the card.
        accept()
        val prepared = PhoneAssist(
            "s1",
            RelayGrant(wsUrl, "t1", null, emptyList()),
            MeetingType.Boss,
            Server(),
            scope,
            3600,
            elapsed = { 0 },
            oneClick = false,
            startType = MeetingType.Interview
        )
        prepared.start()
        assertNull(next()["brief"])
        prepared.setMeetingType(MeetingType.Interview)
        prepared.send(SendKind.HelpNow)
        assertEquals("help_now", next().s("type"))
        assertFalse(prepared.snapshot().any { it is AssistMessage.MeetingChosen })
        prepared.end()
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
            val client = ApiClient(api.url("/").toString(), emptyList(), "7|token", whose = AssistHub.whose)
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
        listOf(4409 to "replaced", 4403 to "someone else's").forEach { (code, why) ->
            accept()
            val assist = session()
            val serverEnded = java.util.concurrent.atomic.AtomicBoolean(false)
            assist.whenServerEnded = { serverEnded.set(true) }
            val before = sockets.size
            assist.start()
            val deadline = System.currentTimeMillis() + 5_000
            while (sockets.size == before && System.currentTimeMillis() < deadline) Thread.sleep(10)
            sockets[before].close(code, why)
            while (!assist.ended && System.currentTimeMillis() < deadline) Thread.sleep(10)
            assertTrue(assist.ended)
            Thread.sleep(300)
            assertFalse(calls.any { it.startsWith("end") })
            assertTrue(runBlocking { assist.snapshot() }.last() == AssistMessage.Ended)
            // The session goes on elsewhere: its end isn't confirmed here (the recording's end confirms it).
            assertFalse("$code", serverEnded.get())
        }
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
            val client = ApiClient(api.url("/").toString(), emptyList(), "7|token", whose = AssistHub.whose)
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
            val client = ApiClient(api.url("/").toString(), emptyList(), "7|token", whose = AssistHub.whose)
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

    // V23-26, speed (desktop V23-25): real silence from the other side's own channel, whether the person speaks
    // (me_speaking, no words), the early start on a real pause and the end-to-end time. Level fixtures: test resources,
    // levels/ (RMS 0-1 every 20 ms, the block the capture reads; two channels: ms, microphone, other side; one track: ms,
    // the mixed level).

    /** A level fixture: how many channels, whether headphones, and its frames. */
    private class LevelFixture(val channels: Int, val headphones: Boolean, val frames: List<List<Double>>)

    private fun fixture(name: String): LevelFixture {
        val o = Json.parseToJsonElement(javaClass.getResource("/levels/$name")!!.readText()).jsonObject
        return LevelFixture(
            o["channels"]!!.jsonPrimitive.int,
            o["headphones"]!!.jsonPrimitive.boolean,
            o["frames"]!!.jsonArray.map { frame -> frame.jsonArray.map { it.jsonPrimitive.double } }
        )
    }

    /**
     * Plays [name] into [feeder], its clock ([clock]) at each frame's ms; [at] runs first at each frame (a partial then).
     * Every message the looks sent, with the ms it went at.
     */
    private fun play(
        feeder: TurnFeeder,
        clock: LongArray,
        name: String,
        headphones: Boolean? = null,
        at: (Long) -> Unit = {}
    ): List<Pair<Long, ClientMessage>> {
        val fixture = fixture(name)
        val sent = mutableListOf<Pair<Long, ClientMessage>>()
        for (frame in fixture.frames) {
            val ms = frame[0].toLong()
            clock[0] = ms
            at(ms)
            val other = if (fixture.channels == 2) frame[2].toFloat() else Float.NaN
            feeder.tick(frame[1].toFloat(), other, headphones ?: fixture.headphones).forEach { sent += ms to it }
        }
        return sent
    }

    private fun meSpeaking(sent: List<Pair<Long, ClientMessage>>): List<Pair<Long, Boolean>> =
        sent.mapNotNull { (ms, m) -> (m as? ClientMessage.MeSpeaking)?.let { ms to it.on } }

    private fun partials(sent: List<Pair<Long, ClientMessage>>): List<Pair<Long, Long?>> =
        sent.mapNotNull { (ms, m) -> (m as? ClientMessage.TurnPartial)?.let { ms to it.turn.silenceMs } }

    /** Two channels, on a relay whose ready lists me_speaking. */
    private fun feeder(clock: LongArray, config: SpeechConfig = SpeechConfig()) =
        TurnFeeder(twoChannel = true, config = config) { clock[0] }.apply { meSpeaking = true }

    private fun silenceOf(message: ClientMessage?): Long? = (message as? ClientMessage.TurnPartial)?.turn?.silenceMs

    @Test
    fun `two channels with speakers, the other side heard in the microphone never counts as the person`() {
        val clock = longArrayOf(0)
        val feeder = feeder(clock)
        val sent = play(feeder, clock, "speakers_other_talking.json")
        assertEquals("me_speaking stays off", emptyList<Pair<Long, Boolean>>(), meSpeaking(sent))
        assertFalse(feeder.meOn)
    }

    @Test
    fun `two channels with speakers, the echo trailing the other side never counts as the person`() {
        val clock = longArrayOf(0)
        val sent = play(feeder(clock), clock, "speakers_echo_tail.json")
        assertEquals("the 150 ms echo after their words is theirs", emptyList<Pair<Long, Boolean>>(), meSpeaking(sent))
        // The fixture needs the loudest of the last 300 ms: the same moment's level alone takes the echo for the person.
        val sameMoment = longArrayOf(0)
        val naive = play(feeder(sameMoment, SpeechConfig(echoWindowMs = 0)), sameMoment, "speakers_echo_tail.json")
        assertEquals(1_500L to true, meSpeaking(naive).first())
    }

    @Test
    fun `two channels with speakers, the person talking over a quiet other side turns on within 300 ms`() {
        val clock = longArrayOf(0)
        val sent = meSpeaking(play(feeder(clock), clock, "speakers_me_over_quiet_other.json"))
        val (at, on) = sent.first()
        assertTrue("on at $at ms", on && at in 1_000..1_300)
        // Said again while it goes on past 2 s (the relay holds one about 4 s), then off 400 ms after their speech.
        val ons = sent.filter { it.second }.map { it.first }
        assertTrue("$sent", ons.size >= 2 && ons[1] - ons[0] in 2_000..2_100)
        val (offAt, last) = sent.last()
        assertTrue("$sent", !last && offAt in 4_380..4_500)
    }

    @Test
    fun `two channels with headphones, the person talking turns on within 300 ms and off after the hold`() {
        val clock = longArrayOf(0)
        val sent = meSpeaking(play(feeder(clock), clock, "headphones_me_talking.json"))
        val (at, on) = sent.first()
        assertTrue("on at $at ms, the other side's sound in the ears never mattering", on && at in 1_000..1_300)
        // The same levels through speakers: the other side is louder until 1300 ms, so it waits for them and their echo.
        val speakers = longArrayOf(0)
        val held = meSpeaking(play(feeder(speakers), speakers, "headphones_me_talking.json", headphones = false))
        assertTrue("$held", held.first().second && held.first().first >= 1_300)
        // Off 400 ms after their speech ends.
        val quiet = longArrayOf(0)
        val one = feeder(quiet)
        assertEquals(listOf(ClientMessage.MeSpeaking(true)), one.tick(0.05f, 0f, headphones = true))
        quiet[0] = 300
        assertEquals("held", emptyList<ClientMessage>(), one.tick(0f, 0f, headphones = true))
        quiet[0] = 420
        assertEquals(listOf(ClientMessage.MeSpeaking(false)), one.tick(0f, 0f, headphones = true))
    }

    @Test
    fun `me_speaking is never sent to a relay that doesn't take it`() {
        val clock = longArrayOf(0)
        val older = TurnFeeder(twoChannel = true) { clock[0] }
        val sent = play(older, clock, "headphones_me_talking.json")
        assertTrue(meSpeaking(sent).isEmpty())
        assertTrue("the person is still heard", older.meOn)
    }

    @Test
    fun `the early start fires once on a real pause after a question`() {
        val clock = longArrayOf(0)
        val feeder = feeder(clock)
        val question = "so what is your notice period"
        var first: ClientMessage? = null
        var during: ClientMessage? = null
        val sent = play(feeder, clock, "other_pauses_after_question.json") { ms ->
            // While they still speak: the levels' silence, one look ago at most.
            if (ms == 1_400L) first = feeder.partial(other = true, question).first
            // The same words again during the pause carry the real silence, not the words' age.
            if (ms == 1_800L) during = feeder.partial(other = true, question).first
        }
        assertTrue("${silenceOf(first)}", silenceOf(first)!! <= 20)
        assertTrue("${silenceOf(during)}", silenceOf(during)!! in 300..400)
        // Quiet from 1500 ms: the partial goes again 150-250 ms into the pause, with that silence, once.
        val early = partials(sent)
        assertEquals("$early", 1, early.size)
        val (at, silence) = early.single()
        assertTrue("$at ms, silence $silence", at in 1_650..1_750 && silence!! in 150..250)
        assertEquals("o-1", (sent.single().second as ClientMessage.TurnPartial).turn.turnId)
    }

    @Test
    fun `a pause after words that are no question starts nothing`() {
        val clock = longArrayOf(0)
        val feeder = feeder(clock)
        val sent = play(feeder, clock, "other_pauses_after_question.json") { ms ->
            if (ms == 1_400L) feeder.partial(other = true, "okay that sounds good")
        }
        assertTrue(partials(sent).isEmpty())
        assertTrue(questionLike("What is your notice period") && questionLike("so what is your notice period"))
        assertTrue(questionLike("aap kaise hain") && questionLike("notice period kitna hai") && questionLike("notice period?"))
        assertTrue(questionLike("آپ کیسے ہیں") && questionLike("کیا آپ تیار ہیں؟"))
        assertFalse(questionLike("okay great") || questionLike("so that is fine") || questionLike(""))
    }

    @Test
    fun `fresh words carry the real silence, as on the desktop, and the early start never sends them twice`() {
        val clock = longArrayOf(0)
        val feeder = feeder(clock)
        var changed: ClientMessage? = null
        var again: ClientMessage? = null
        val sent = play(feeder, clock, "other_pauses_after_question.json") { ms ->
            if (ms == 1_400L) feeder.partial(other = true, "so what is your")
            // The last words arrive after the speech (captions trail the sound): they say how long it has been quiet.
            if (ms == 1_900L) changed = feeder.partial(other = true, "so what is your notice period").first
            if (ms == 2_200L) again = feeder.partial(other = true, "so what is your notice period").first
        }
        assertTrue("the level's silence, not the words' age 0: ${silenceOf(changed)}", silenceOf(changed)!! in 400..440)
        assertTrue("${silenceOf(again)}", silenceOf(again)!! in 700..740)
        // The early start went for the first words; the new words were already a pause, so nothing goes again.
        val early = partials(sent)
        assertEquals("$early", listOf(1_680L), early.map { it.first })
    }

    @Test
    fun `a quiet speaker below the voice level still speaks, so their silence is 0 until they stop`() {
        val clock = longArrayOf(0)
        val feeder = feeder(clock)
        var loud: ClientMessage? = null
        var quiet: ClientMessage? = null
        var after: ClientMessage? = null
        val sent = play(feeder, clock, "other_quiet_speaker.json") { ms ->
            if (ms == 900L) loud = feeder.partial(other = true, "so what is").first
            if (ms == 1_600L) quiet = feeder.partial(other = true, "so what is your notice period").first
            if (ms == 2_400L) after = feeder.partial(other = true, "so what is your notice period please").first
        }
        assertTrue("${silenceOf(loud)}", silenceOf(loud)!! <= 20)
        assertEquals("still speaking, quietly", 0L, silenceOf(quiet))
        assertTrue("after they stop, the real silence: ${silenceOf(after)}", silenceOf(after)!! in 1_400..1_440)
        // The early start waits out the quiet words: 150 ms after their level stops, once.
        val early = partials(sent)
        assertEquals("$early", 1, early.size)
        assertTrue("$early", early.single().first in 2_140..2_180)
        // By the voice level alone, the quiet words would read as a pause and start drafting mid-sentence.
        val levelOnly = longArrayOf(0)
        val naive = feeder(levelOnly, SpeechConfig(quietHoldMs = 0))
        val started = play(naive, levelOnly, "other_quiet_speaker.json") { ms ->
            if (ms == 900L) naive.partial(other = true, "so what is")
        }
        assertTrue("$started", partials(started).first().first in 1_180..1_220)
    }

    @Test
    fun `an early start always leaves before its turn's final`() {
        val clock = longArrayOf(0)
        val order = CopyOnWriteArrayList<String>()
        var closer: Thread? = null
        lateinit var feeder: TurnFeeder
        feeder = TurnFeeder(twoChannel = true, out = {
            // The captions' thread closes the turn while the look sends: it waits for the send.
            closer = Thread {
                feeder.final(other = true, "so what is your notice period", 0, 1_500)
                order += "final"
            }.apply { start() }
            Thread.sleep(200)
            order += "early"
        }) { clock[0] }
        feeder.look(0f, 0.08f, headphones = false)
        feeder.partial(other = true, "so what is your notice period")
        clock[0] = 300
        feeder.look(0f, 0f, headphones = false)
        closer!!.join(5_000)
        assertEquals(listOf("early", "final"), order)
    }

    @Test
    fun `until the other side is voiced once, silence stays partial-based, and it is never more than a minute`() {
        val clock = longArrayOf(0)
        val feeder = feeder(clock)
        val said = mutableListOf<Long?>()
        val sent = play(feeder, clock, "other_never_voiced.json") { ms ->
            if (ms == 500L || ms == 800L) said += silenceOf(feeder.partial(other = true, "what is your notice period").first)
        }
        assertEquals("the words' age, never a made-up pause", listOf(0L, 300L), said)
        assertTrue("no early start without real silence", partials(sent).isEmpty())
        // Never more than a minute: the words' age, and the real silence.
        val old = TurnFeeder { clock[0] }
        clock[0] = 0
        old.partial(other = true, "so")
        clock[0] = 600_000
        assertEquals(60_000L, silenceOf(old.partial(other = true, "so").first))
        val voiced = feeder(clock)
        clock[0] = 1_000
        voiced.tick(0f, 0.08f, headphones = false)
        voiced.partial(other = true, "so")
        clock[0] = 500_000
        assertEquals(60_000L, silenceOf(voiced.partial(other = true, "so").first))
    }

    @Test
    fun `mono, no me_speaking is ever sent and silence stays partial-based`() {
        val clock = longArrayOf(0)
        val mono = TurnFeeder(twoChannel = false) { clock[0] }.apply { meSpeaking = true }
        val said = mutableListOf<Long?>()
        val sent = play(mono, clock, "mono_one_track.json") { ms ->
            if (ms == 1_400L || ms == 1_900L) said += silenceOf(mono.partial(other = true, "what is your notice period").first)
        }
        assertTrue("$sent", sent.isEmpty())
        assertEquals("the words' age", listOf(0L, 500L), said)
        // Two levels given by mistake change nothing: a mono session never reads them.
        assertTrue(play(mono, clock, "speakers_me_over_quiet_other.json").isEmpty())
        assertFalse(mono.meOn)
        assertNull(mono.e2eMs())
    }

    @Test
    fun `end to end counts from the other side's last voiced moment to the first word painted`() {
        assertEquals(1_150L, e2eMs(10_000, 11_150))
        assertNull(e2eMs(null, 11_150))
        assertNull("painted before: another question's", e2eMs(10_000, 9_000))
        assertNull("more than a minute: not this answer's", e2eMs(10_000, 80_000))
        val clock = longArrayOf(0)
        val feeder = feeder(clock)
        play(feeder, clock, "other_pauses_after_question.json")
        // They went on from 2600 ms; the last voiced look is the fixture's last.
        clock[0] = 3_480
        assertEquals(500L, feeder.e2eMs())
    }

    @Test
    fun `headphones come from the output device's type, never its name`() {
        val speaker = android.media.AudioDeviceInfo.TYPE_BUILTIN_SPEAKER
        val earpiece = android.media.AudioDeviceInfo.TYPE_BUILTIN_EARPIECE
        val a2dp = android.media.AudioDeviceInfo.TYPE_BLUETOOTH_A2DP
        val sco = android.media.AudioDeviceInfo.TYPE_BLUETOOTH_SCO
        val wired = android.media.AudioDeviceInfo.TYPE_WIRED_HEADSET
        val usb = android.media.AudioDeviceInfo.TYPE_USB_HEADSET
        for (type in listOf(
            wired,
            android.media.AudioDeviceInfo.TYPE_WIRED_HEADPHONES,
            usb,
            android.media.AudioDeviceInfo.TYPE_BLE_HEADSET,
            android.media.AudioDeviceInfo.TYPE_HEARING_AID,
            sco
        )) {
            assertTrue("$type", Headphones.inUse(route = type, outputs = listOf(speaker, earpiece)))
        }
        for (type in listOf(
            speaker,
            earpiece,
            a2dp,
            android.media.AudioDeviceInfo.TYPE_BLE_SPEAKER,
            android.media.AudioDeviceInfo.TYPE_HDMI
        )) {
            assertFalse("$type", Headphones.inUse(route = type, outputs = listOf(speaker, earpiece, wired)))
        }
        // No call route known (Android 10 and 11): wired and USB headsets, and Bluetooth only with its headset profile.
        assertTrue(Headphones.inUse(route = null, outputs = listOf(speaker, earpiece, android.media.AudioDeviceInfo.TYPE_WIRED_HEADPHONES)))
        assertTrue(Headphones.inUse(route = null, outputs = listOf(speaker, earpiece, wired)))
        assertTrue(Headphones.inUse(route = null, outputs = listOf(speaker, earpiece, usb)))
        assertTrue("earbuds: A2DP and hands-free", Headphones.inUse(route = null, outputs = listOf(speaker, earpiece, a2dp, sco)))
        assertFalse("A2DP alone: perhaps a speaker", Headphones.inUse(route = null, outputs = listOf(speaker, earpiece, a2dp)))
        assertFalse(Headphones.inUse(route = null, outputs = listOf(speaker, earpiece, android.media.AudioDeviceInfo.TYPE_BLE_SPEAKER)))
        assertFalse(Headphones.inUse(route = null, outputs = listOf(speaker, earpiece)))
    }

    @Test
    fun `headphones are looked up on the main thread as the outputs change, never by the capture`() {
        val context = androidx.test.core.app.ApplicationProvider.getApplicationContext<android.content.Context>()
        val audio = context.getSystemService(android.media.AudioManager::class.java)
        val shadow = org.robolectric.Shadows.shadowOf(audio)
        val threads = CopyOnWriteArrayList<Thread>()
        // As before Android 12, from the connected outputs only (the test's own look).
        val watch = HeadphonesWatch(context) {
            threads += Thread.currentThread()
            Headphones.inUse(null, audio.getDevices(android.media.AudioManager.GET_DEVICES_OUTPUTS).map { it.type })
        }
        watch.start()
        org.robolectric.Shadows.shadowOf(android.os.Looper.getMainLooper()).idle()
        assertFalse(watch.inUse)
        val headset = org.robolectric.shadows.AudioDeviceInfoBuilder.newBuilder().setType(
            android.media.AudioDeviceInfo.TYPE_WIRED_HEADSET
        ).build()
        shadow.addOutputDevice(headset, true)
        org.robolectric.Shadows.shadowOf(android.os.Looper.getMainLooper()).idle()
        assertTrue("plugged in", watch.inUse)
        shadow.removeOutputDevice(headset, true)
        org.robolectric.Shadows.shadowOf(android.os.Looper.getMainLooper()).idle()
        assertFalse("unplugged", watch.inUse)
        assertEquals("every look on the main thread", setOf(android.os.Looper.getMainLooper().thread), threads.toSet())
        val looks = threads.size
        watch.stop()
        shadow.addOutputDevice(headset, true)
        org.robolectric.Shadows.shadowOf(android.os.Looper.getMainLooper()).idle()
        assertEquals("stopped: no more looks", looks, threads.size)
    }

    /** A relay of V23-06: its ready lists what it takes beyond protocol 1, me_speaking among them. */
    private val readyWithFeatures = """{"type":"ready","seq":1,"session_id":"s1","mode":"balanced","resumed":false,
        "features":["go_deeper","me_speaking"]}"""

    /** Feeds [name] to [assist] as the recording's hook does (its clock at each frame's ms). */
    private fun feed(assist: PhoneAssist, clock: LongArray, name: String, headphones: Boolean = false) {
        val fixture = fixture(name)
        for (frame in fixture.frames) {
            clock[0] = frame[0].toLong()
            assist.levels(frame[1].toFloat(), if (fixture.channels == 2) frame[2].toFloat() else Float.NaN, headphones)
        }
    }

    private fun clocked(clock: LongArray, autoSuggestions: Boolean = true, api: Server = Server()) = PhoneAssist(
        "s1",
        RelayGrant(wsUrl, "t1", null, emptyList()),
        null,
        api,
        scope,
        secondsLeft = 3600,
        elapsed = { clock[0] },
        autoSuggestions = autoSuggestions
    )

    @Test
    fun `the recording's levels tell a relay that takes it when the person speaks`() {
        acceptWith(readyWithFeatures)
        val clock = longArrayOf(0)
        val assist = clocked(clock)
        assist.start()
        firstSettings()
        pumpReady(assist)
        feed(assist, clock, "speakers_me_over_quiet_other.json")
        val said = (1..3).map { next() }
        assertEquals(listOf("me_speaking"), said.map { it.s("type") }.distinct())
        assertEquals(listOf("true", "true", "false"), said.map { it.s("on") })
        assertEquals("no words: type, seq and on only", setOf("type", "seq", "on"), said[0].keys)
        assertNull(frames.poll(200, TimeUnit.MILLISECONDS))
        // The card hears the stop once: a new question's answer waiting off the card takes it then.
        val heard = runBlocking { assist.snapshot() }
        assertEquals(1, heard.count { it == AssistMessage.MeStopped })
        assist.end()
    }

    /** The card's own steps go into the history a card opened later replays, never back to the card that took them. */
    @Test
    fun `the card's own steps are kept for a card opened later`() = runBlocking {
        accept()
        val assist = session()
        val heard = mutableListOf<AssistMessage>()
        val listening = scope.launch(start = kotlinx.coroutines.CoroutineStart.UNDISPATCHED) { assist.messages.collect { heard += it } }
        assist.recordLocal(AssistMessage.ShowWaiting)
        assist.recordLocal(AssistMessage.HintSeen)
        val history = assist.snapshot()
        assertEquals(
            listOf(AssistMessage.ShowWaiting, AssistMessage.HintSeen),
            history.filter {
                it == AssistMessage.ShowWaiting ||
                    it == AssistMessage.HintSeen
            }
        )
        kotlinx.coroutines.delay(100)
        assertTrue("never sent to the card again: $heard", heard.none { it == AssistMessage.ShowWaiting || it == AssistMessage.HintSeen })
        listening.cancel()
        assist.end()
    }

    @Test
    fun `no me_speaking before a ready that lists it, nor on a mono recording`() {
        acceptWith("""{"type":"ready","seq":1,"session_id":"s1","mode":"balanced","resumed":false,"features":["go_deeper"]}""")
        val clock = longArrayOf(0)
        val older = clocked(clock)
        older.start()
        firstSettings()
        pumpReady(older)
        feed(older, clock, "headphones_me_talking.json", headphones = true)
        older.send(SendKind.HelpNow)
        assertEquals("nothing went before it", "help_now", next().s("type"))
        older.end()

        // Mono: one mixed track, so the other side has no channel of its own; partials keep the words' age.
        acceptWith(readyWithFeatures)
        val mono = clocked(clock, autoSuggestions = false)
        clock[0] = 0
        mono.start()
        assertEquals("paused", firstSettings().s("assist"))
        pumpReady(mono)
        val fixture = fixture("mono_one_track.json")
        for (frame in fixture.frames) {
            clock[0] = frame[0].toLong()
            if (clock[0] == 1_400L || clock[0] == 1_900L) mono.caption(other = true, "what is your notice period", final = false)
            mono.levels(frame[1].toFloat(), Float.NaN, headphones = true)
        }
        val sent = (1..2).map { next() }
        assertEquals(listOf("turn_partial", "turn_partial"), sent.map { it.s("type") })
        assertEquals(listOf("0", "500"), sent.map { it.s("silence_ms") })
        assertNull("no me_speaking, no early start", frames.poll(300, TimeUnit.MILLISECONDS))
        mono.end()
    }

    @Test
    fun `HTTP mode never sends me_speaking nor the early start, whatever its ready lists`() {
        val bodies = LinkedBlockingQueue<String>()
        val api = object : AssistServer by Server() {
            override suspend fun liveCall(url: String, json: String): okhttp3.Call? {
                bodies += json
                kotlinx.coroutines.awaitCancellation()
            }
        }
        val ready = RelayDecoder.decode(readyWithFeatures, 0, null) as RelayEvent.Ready
        val clock = longArrayOf(0)
        val assist = PhoneAssist("s1", HttpGrant("https://example.test/live", ready), null, api, scope, elapsed = { clock[0] })
        assist.start()
        feed(assist, clock, "headphones_me_talking.json", headphones = true)
        assist.caption(other = true, "what is your notice period?", final = true, startMs = 0, endMs = 900)
        val types = generateSequence { bodies.poll(2, TimeUnit.SECONDS) }.take(2).map { Json.parseToJsonElement(it).jsonObject.s("type") }
        assertEquals(listOf("context_update", "turn_final"), types.toList())
        assist.end()
    }

    @Test
    fun `the shown report carries e2e_ms when the other side's last voiced moment is known`() {
        val clock = longArrayOf(0)
        val assist = clocked(clock)
        assist.reportShown("g0", 120)
        assertEquals("nothing heard from them yet: no e2e", "action g0 shown 120", calls.poll(5, TimeUnit.SECONDS))
        feed(assist, clock, "other_pauses_after_question.json")
        clock[0] = 3_610
        assist.reportShown("g1", 180)
        assertEquals("action g1 shown 180 e2e 630", calls.poll(5, TimeUnit.SECONDS))
    }

    @Test
    fun `the shown report sends e2e_ms to the server, numbers only`() = runBlocking {
        val bodies = LinkedBlockingQueue<String>()
        val api = MockWebServer()
        api.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                bodies += request.body!!.utf8()
                return MockResponse.Builder().code(200).addHeader("Content-Type", "application/json").body("{}").build()
            }
        }
        api.start()
        try {
            val server = ApiAssistServer({ ApiClient(api.url("/").toString(), emptyList(), "7|token") }, { emptyList() })
            server.action("a1", "g1", "shown", 140, e2eMs = 1_150)
            val body = Json.parseToJsonElement(bodies.poll(5, TimeUnit.SECONDS)!!).jsonObject
            assertEquals(
                mapOf("action" to "shown", "render_ms" to "140", "e2e_ms" to "1150"),
                body.mapValues {
                    it.value.jsonPrimitive.content
                }
            )
            server.action("a1", "g1", "shown", 140)
            assertNull(Json.parseToJsonElement(bodies.poll(5, TimeUnit.SECONDS)!!).jsonObject["e2e_ms"])
        } finally {
            api.close()
        }
    }

    @Test
    fun `the recording hands the live levels to the session, the other side only from its own channel`() {
        val service = java.io.File("src/main/java/com/echoledger/mobile/recording/RecordingService.kt").readText()
        val consume = service.substring(service.indexOf("fun consume("), service.indexOf("private var meHeard"))
        assertTrue(
            consume.contains("AssistHub.active.value?.levels(meLevel, if (channels == 2) clientLevel else Float.NaN, headphones.inUse)")
        )
        // Headphones are watched on the main thread for the service's life; the capture only reads the answer.
        assertTrue(service.contains("com.echoledger.mobile.assist.HeadphonesWatch(this)"))
        assertTrue(service.contains("headphones.start()") && service.contains("headphones.stop()"))
        assertFalse(consume.contains("Headphones.now"))
    }

    /**
     * A captions stream asks the session for its names (V23-32) with a whole new token each time: one ask at a time, and
     * at least [PhoneAssist.ASK_AGAIN_AFTER_MS] between asks (the desktop's), however many streams begin.
     */
    @Test
    fun `the session is asked for its names once at a time and at most once every 30 seconds`() {
        accept()
        val asked = java.util.concurrent.atomic.AtomicInteger()
        val gate = java.util.concurrent.CountDownLatch(1)
        val counting = object : AssistServer {
            override suspend fun token(sessionId: String): LiveGrant? {
                asked.incrementAndGet()
                gate.await(5, TimeUnit.SECONDS)
                return null
            }

            override suspend fun turns(sessionId: String, rows: List<TurnRow>): Boolean = true

            override suspend fun action(sessionId: String, suggestionId: String, action: String, renderMs: Long?, e2eMs: Long?) = Unit

            override suspend fun end(sessionId: String) = Unit
        }
        var now = 1_000_000L
        val assist = PhoneAssist("s1", RelayGrant(wsUrl, "t1", null, emptyList()), null, counting, scope, elapsed = { now })
        fun settle(count: Int) {
            val deadline = System.nanoTime() + 5_000_000_000L
            while (asked.get() < count && System.nanoTime() < deadline) Thread.sleep(10)
            Thread.sleep(100)
        }
        assist.askNames()
        assist.askNames()
        settle(1)
        assertEquals("one at a time", 1, asked.get())
        gate.countDown()
        Thread.sleep(100)
        now += PhoneAssist.ASK_AGAIN_AFTER_MS - 1
        assist.askNames()
        settle(1)
        assertEquals("not again within 30 s", 1, asked.get())
        now += 1
        assist.askNames()
        settle(2)
        assertEquals("again after 30 s", 2, asked.get())
        assist.end()
    }
}
