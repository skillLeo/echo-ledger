package com.echoledger.mobile.translate

import com.echoledger.mobile.data.LiveTranslateToken
import com.echoledger.mobile.data.LiveTranslation
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.OkHttpClient
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import okio.ByteString
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/** Live Translate (Phase B) against a stand-in for Soniox's real-time WebSocket: the protocol and the session. */
class LiveTranslateTest {
    private lateinit var server: MockWebServer
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val received = CopyOnWriteArrayList<Any>()
    private var soniox: WebSocket? = null
    private val opened = CountDownLatch(1)

    @Before
    fun start() {
        server = MockWebServer()
        server.start()
    }

    @After
    fun finish() {
        scope.cancel()
        runCatching { soniox?.close(1000, null) }
        server.close()
    }

    private fun token(expiresAt: String = "2099-01-01T00:00:00Z", grantId: String? = null) = LiveTranslateToken(
        provider = "soniox",
        apiKey = "temp:abc",
        expiresAt = expiresAt,
        websocketUrl = server.url("/transcribe-websocket").toString().replaceFirst("http", "ws"),
        model = "stt-rt-v5",
        translation = LiveTranslation("one_way", "en"),
        languageHints = listOf("ar"),
        grantId = grantId
    )

    /** What a session reported (API 2.0.0-bx): "open <grant>", "closed <grant> <ms>", "unused <grant>", in order. */
    private class Recorded : TranslateUsageSink {
        val said = CopyOnWriteArrayList<String>()
        val running = CopyOnWriteArrayList<() -> Long>()

        override fun opened(key: LiveTranslateToken, openMs: () -> Long): TranslateUsageSink.Stream {
            said += "open ${key.grantId}"
            running += openMs
            return TranslateUsageSink.Stream { ms -> said += "closed ${key.grantId} $ms" }
        }

        override fun unused(key: LiveTranslateToken) {
            said += "unused ${key.grantId}"
        }
    }

    /** The next stream opens. As the real server's, it closes when the app does: a stand-in that never does can't be shut down. */
    private fun upgrade() {
        server.enqueue(
            MockResponse.Builder().webSocketUpgrade(object : WebSocketListener() {
                override fun onOpen(webSocket: WebSocket, response: Response) {
                    soniox = webSocket
                    opened.countDown()
                }

                override fun onMessage(webSocket: WebSocket, text: String) {
                    received += text
                }

                override fun onMessage(webSocket: WebSocket, bytes: ByteString) {
                    received += bytes.toByteArray()
                }

                override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                    webSocket.close(code, reason)
                }
            }).build()
        )
    }

    private fun waitFor(what: String, condition: () -> Boolean) {
        val deadline = System.currentTimeMillis() + 10_000
        while (!condition()) {
            if (System.currentTimeMillis() > deadline) throw AssertionError("timed out waiting for $what")
            Thread.sleep(10)
        }
    }

    @Test
    fun `the first frame is the configuration with the model, the hints and the translation, never the key`() {
        val frame = SonioxProtocol.config(token(), SpeedPreset.FASTEST)
        val json = Json.parseToJsonElement(frame).jsonObject

        // From 15 January 2027 Soniox refuses a key sent only in the first message (MA-01): it goes with the connection.
        assertNull(json["api_key"])
        assertFalse(frame, frame.contains("temp:abc"))
        assertEquals("stt-rt-v5", json["model"]!!.jsonPrimitive.content)
        assertEquals("pcm_s16le", json["audio_format"]!!.jsonPrimitive.content)
        assertEquals(16_000, json["sample_rate"]!!.jsonPrimitive.int)
        assertEquals(500, json["max_endpoint_delay_ms"]!!.jsonPrimitive.int)
        assertEquals("en", json["translation"]!!.jsonObject["target_language"]!!.jsonPrimitive.content)
        assertEquals("ar", (json["language_hints"] as kotlinx.serialization.json.JsonArray).single().jsonPrimitive.content)
    }

    @Test
    fun `a reply separates what was said from its translation, final from still heard, and the end of a sentence`() {
        val reply = SonioxProtocol.parse(
            """{"tokens":[
              {"text":"مرحبا","is_final":true,"translation_status":"original","language":"ar"},
              {"text":"Hello","is_final":true,"translation_status":"translation","language":"en"},
              {"text":" يا","is_final":false,"translation_status":"original","language":"ar"},
              {"text":"<end>","is_final":true}
            ]}"""
        )

        assertEquals("مرحبا", reply.finalOriginal)
        assertEquals("Hello", reply.finalTranslation)
        assertEquals(" يا", reply.partialOriginal)
        assertEquals("ar", reply.language)
        assertTrue(reply.endpoint)
        assertEquals(400, SonioxProtocol.parse("""{"error_code":400,"error_message":"bad"}""").errorCode)
        assertEquals(-1, SonioxProtocol.parse("not json").errorCode)
    }

    @Test
    fun `the key goes with the connection as a bearer header, the one way`() {
        val opening = SonioxProtocol.request(token())

        assertEquals("Bearer temp:abc", opening.header("Authorization"))
        // Soniox refuses the header and the protocols list together.
        assertNull(opening.header("Sec-WebSocket-Protocol"))
    }

    private fun speech(frames: Int = 2) = List(frames) { ShortArray(1_600) { (if (it % 8 < 4) 3_000 else -3_000).toShort() } }

    @Test
    fun `the stream opens only when speech arrives, sends the configuration first, then the waiting audio`() {
        upgrade()
        val session = LiveTranslateSession(OkHttpClient(), scope, SpeedPreset.BALANCED, fetchToken = { token() })
        Thread.sleep(200)
        assertEquals("nothing is opened before someone speaks", 0, server.requestCount)

        session.send(speech(2))
        assertTrue(opened.await(10, TimeUnit.SECONDS))
        waitFor("the configuration and the audio") { received.size >= 3 }

        assertTrue("the configuration comes first", (received[0] as String).contains("\"model\":\"stt-rt-v5\""))
        assertFalse("no frame carries the key", received.any { it is String && (it.contains("api_key") || it.contains("temp:abc")) })
        assertEquals("the key goes with the connection", "Bearer temp:abc", server.takeRequest().headers["Authorization"])
        assertEquals(3_200, (received[1] as ByteArray).size)
        assertEquals(3_200, (received[2] as ByteArray).size)
        session.stop()
    }

    @Test
    fun `replies build the translation as it is heard, settled words solid and changing ones apart`() {
        upgrade()
        val sentences = CopyOnWriteArrayList<TranslatedSentence>()
        val session = LiveTranslateSession(OkHttpClient(), scope, SpeedPreset.FASTEST, fetchToken = { token() }, onSentence = {
            sentences +=
                it
        })
        session.send(speech())
        assertTrue(opened.await(10, TimeUnit.SECONDS))
        waitFor("the stream is live") { session.feed.value.status == TranslateFeed.Status.LIVE }

        soniox!!.send(
            """{"tokens":[{"text":"مرحبا","is_final":true,"translation_status":"original","language":"ar"},{"text":"Hel","is_final":false,"translation_status":"translation"}]}"""
        )
        waitFor("the changing words") { session.feed.value.partial == "Hel" }
        assertEquals("مرحبا", session.feed.value.original)
        soniox!!.send(
            """{"tokens":[{"text":"<end>","is_final":true},{"text":"Hello.","is_final":true,"translation_status":"translation"}]}"""
        )
        waitFor("the settled words") { session.feed.value.text == "Hello." }

        assertEquals("", session.feed.value.partial)
        assertEquals("Hello.", session.feed.value.shown)
        waitFor("the finished sentence") { sentences.isNotEmpty() }
        assertEquals("Hello.", sentences.single().text)
        session.stop()
        assertEquals(TranslateFeed.Status.STOPPED, session.feed.value.status)
    }

    @Test
    fun `rest closes the stream and reports how long it was open`() {
        upgrade()
        var openMs = -1L
        var clock = 1_000L
        val session =
            LiveTranslateSession(
                OkHttpClient(),
                scope,
                SpeedPreset.BALANCED,
                fetchToken = { token() },
                elapsed = { clock },
                usage = TranslateUsageSink.openMs { openMs = it }
            )
        session.send(speech())
        assertTrue(opened.await(10, TimeUnit.SECONDS))
        waitFor("the stream is live") { session.feed.value.status == TranslateFeed.Status.LIVE }
        clock += 42_000

        session.rest()

        assertEquals(42_000L, openMs)
        assertEquals(TranslateFeed.Status.QUIET, session.feed.value.status)
        waitFor("the end of audio") { received.any { it is String && it.isEmpty() } }
    }

    @Test
    fun `a key no stream used is reported at 0 ms when the box stops, so the server closes it at nothing`() {
        // The provider never takes the stream: the key is fetched, no socket opens.
        repeat(20) { server.enqueue(MockResponse.Builder().code(404).build()) }
        val reports = CopyOnWriteArrayList<Long>()
        var asked = 0
        val session = LiveTranslateSession(OkHttpClient(), scope, SpeedPreset.BALANCED, fetchToken = {
            asked++
            token()
        }, backoffMs = { 50 }, usage = TranslateUsageSink.openMs { reports += it })

        session.send(speech())
        waitFor("the stream to be tried") { server.requestCount >= 1 }
        assertTrue("nothing reported while it is still wanted", reports.isEmpty())
        session.stop()

        assertEquals("one key, kept for the retries", 1, asked)
        assertEquals(listOf(0L), reports.toList())
    }

    @Test
    fun `a quiet box fetches no next key, and a key its stream used adds no 0-ms report`() {
        upgrade()
        val reports = CopyOnWriteArrayList<Long>()
        var asked = 0
        var clock = 1_000L
        // The next key would be fetched 3 s after the stream opened (90 s before this one runs out).
        val soon = java.time.Instant.now().plusMillis(93_000).toString()
        val session = LiveTranslateSession(OkHttpClient(), scope, SpeedPreset.BALANCED, fetchToken = {
            asked++
            token(expiresAt = soon)
        }, elapsed = { clock }, usage = TranslateUsageSink.openMs { reports += it })
        session.send(speech())
        assertTrue(opened.await(10, TimeUnit.SECONDS))
        waitFor("the stream is live") { session.feed.value.status == TranslateFeed.Status.LIVE }
        clock += 5_000

        session.rest()
        Thread.sleep(4_000)
        session.stop()

        assertEquals("no key fetched for a quiet box", 1, asked)
        assertEquals(listOf(5_000L), reports.toList())
    }

    /** API 2.0.0-bx: a stream's time is reported under the key it opened with, checkpointed meanwhile from its open time. */
    @Test
    fun `a stream's time is reported under the key it opened with, and its open time can be read while it runs`() {
        upgrade()
        var clock = 1_000L
        val recorded = Recorded()
        val session = LiveTranslateSession(OkHttpClient(), scope, SpeedPreset.BALANCED, fetchToken = {
            token(grantId = "grant-1")
        }, elapsed = { clock }, usage = recorded)
        session.send(speech())
        assertTrue(opened.await(10, TimeUnit.SECONDS))
        waitFor("the stream is live") { session.feed.value.status == TranslateFeed.Status.LIVE }
        clock += 31_000
        assertEquals("open so far, for its checkpoint", 31_000L, recorded.running.single()())
        clock += 11_000

        session.rest()
        session.stop()

        assertEquals(listOf("open grant-1", "closed grant-1 42000"), recorded.said.toList())
    }

    /**
     * API 2.0.0-bx: a report closes only the key it names. A key put aside for a newer one before any stream used it (it
     * ran low while the provider would not take the stream) is reported at 0 ms at once, under its own grant, and the
     * last one when the box stops: every key once.
     */
    @Test
    fun `every key no stream used is reported at 0 ms under its own grant, once`() {
        repeat(40) { server.enqueue(MockResponse.Builder().code(404).build()) }
        val recorded = Recorded()
        val asked = java.util.concurrent.atomic.AtomicInteger()
        // 30 s left: too little to open a stream with, so each try asks for a new key.
        val low = java.time.Instant.now().plusSeconds(30).toString()
        val session = LiveTranslateSession(OkHttpClient(), scope, SpeedPreset.BALANCED, fetchToken = {
            token(expiresAt = low, grantId = "grant-${asked.incrementAndGet()}")
        }, backoffMs = { 20 }, usage = recorded)

        session.send(speech())
        waitFor("three keys") { asked.get() >= 3 }
        session.stop()
        Thread.sleep(200) // a key on its way when it stopped is reported too

        val keys = (1..asked.get()).map { "unused grant-$it" }
        assertEquals(keys, recorded.said.toList())
    }

    @Test
    fun `without a key it says No connection once and keeps retrying quietly`() {
        var asked = 0
        val session = LiveTranslateSession(OkHttpClient(), scope, SpeedPreset.BALANCED, fetchToken = {
            asked++
            error("offline")
        }, backoffMs = { 20 })

        session.send(speech())
        waitFor("a few retries") { asked >= 3 }

        assertEquals(LiveTranslateSession.NO_CONNECTION, session.feed.value.notice)
        assertEquals(TranslateFeed.Status.RECONNECTING, session.feed.value.status)
        assertTrue(session.feed.value.reconnects >= 3)
        session.stop()
    }

    @Test
    fun `a refused key ends Live Translate with the server's own words instead of retrying`() {
        var asked = 0
        val session = LiveTranslateSession(OkHttpClient(), scope, SpeedPreset.BALANCED, fetchToken = {
            asked++
            throw TokenUnavailable("Soniox has no credit left. Add credit to the Soniox account, then try again.", permanent = true)
        }, backoffMs = { 20 })

        session.send(speech())
        waitFor("the end") { session.feed.value.status == TranslateFeed.Status.STOPPED }
        Thread.sleep(200)
        session.send(speech())
        Thread.sleep(200)

        assertTrue(session.feed.value.notice!!.startsWith("Soniox has no credit left"))
        assertEquals("asked once, never again", 1, asked)
    }

    @Test
    fun `a key Soniox refuses at the handshake is dropped and a new one asked for`() {
        // Since the key goes with the connection (MA-01) Soniox can refuse it before any reply: HTTP 401 at the upgrade.
        server.enqueue(MockResponse.Builder().code(401).body("""{"error_code":401}""").build())
        upgrade()
        val recorded = Recorded()
        var asked = 0
        val session = LiveTranslateSession(OkHttpClient(), scope, SpeedPreset.BALANCED, fetchToken = {
            asked++
            token(grantId = "grant-$asked")
        }, backoffMs = { 20 }, usage = recorded)

        session.send(speech())
        assertTrue("the next key opened the stream", opened.await(10, TimeUnit.SECONDS))
        assertEquals("a new key after the refusal, not the refused one again", 2, asked)
        val givenBack = recorded.said.filter { it.startsWith("unused") }
        assertEquals("the refused key is given back at once, once", listOf("unused grant-1"), givenBack)
        session.stop()
        assertEquals(1, recorded.said.count { it == "unused grant-1" })
    }

    /** The next stream: once the configuration is there, Soniox sends [replies]. */
    private fun upgradeThatSays(vararg replies: String) {
        server.enqueue(
            MockResponse.Builder().webSocketUpgrade(object : WebSocketListener() {
                override fun onMessage(webSocket: WebSocket, text: String) {
                    replies.forEach { webSocket.send(it) }
                }

                override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                    webSocket.close(code, reason)
                }
            }).build()
        )
    }

    @Test
    fun `after a refusal on an open stream each wait is longer until a reply comes`() {
        val refused = """{"error_code":401,"error_message":"unauthenticated"}"""
        upgradeThatSays(refused)
        upgradeThatSays(refused)
        upgradeThatSays("""{"tokens":[{"text":"Hello","is_final":true}]}""", refused)
        upgrade()
        val asked = java.util.concurrent.atomic.AtomicInteger()
        val waits = CopyOnWriteArrayList<Int>()
        val session = LiveTranslateSession(OkHttpClient(), scope, SpeedPreset.BALANCED, fetchToken = {
            asked.incrementAndGet()
            token()
        }, refusedMs = { attempt ->
            waits += attempt
            20
        })

        session.send(speech())
        assertTrue("the fourth stream opened", opened.await(10, TimeUnit.SECONDS))
        assertEquals("longer after each refusal, from the start again after a reply", listOf(0, 1, 0), waits.toList())
        assertEquals("a refused key is never used again", 4, asked.get())
        session.stop()
    }

    @Test
    fun `a printed key response never holds the key`() {
        val printed = token(grantId = "grant-1").toString()
        assertFalse(printed, printed.contains(token().apiKey))
        assertTrue(printed, printed.contains("grant-1"))
    }

    @Test
    fun `one key opens the stream, and keepalive and rotation stay inside Soniox limits`() {
        upgrade()
        var asked = 0
        val session = LiveTranslateSession(OkHttpClient(), scope, SpeedPreset.BALANCED, fetchToken = {
            asked++
            token()
        })
        session.send(speech())
        assertTrue(opened.await(10, TimeUnit.SECONDS))
        assertEquals(1, asked)
        assertEquals("""{"type":"keepalive"}""", SonioxProtocol.KEEPALIVE)
        assertTrue(LiveTranslateSession.KEEPALIVE_EVERY_MS < 20_000)
        assertTrue(LiveTranslateSession.ROTATE_AFTER_MS < 300L * 60_000L)
        session.stop()
    }
}
