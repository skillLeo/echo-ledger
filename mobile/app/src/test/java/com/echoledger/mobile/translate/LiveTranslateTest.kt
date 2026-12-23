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
    fun `the first frame is the configuration with the key, the model, the hints and the translation`() {
        val json = Json.parseToJsonElement(SonioxProtocol.config(token(), SpeedPreset.FASTEST)).jsonObject

        assertEquals("temp:abc", json["api_key"]!!.jsonPrimitive.content)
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

        assertTrue("the configuration comes first", (received[0] as String).contains("\"api_key\":\"temp:abc\""))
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

    /** A stand-in for Soniox refusing a key that ran out: an error for its configuration, then its close. */
    private fun refusesRanOutKey() {
        server.enqueue(
            MockResponse.Builder().webSocketUpgrade(object : WebSocketListener() {
                override fun onMessage(webSocket: WebSocket, text: String) {
                    webSocket.send("""{"error_code":401,"error_message":"Invalid API key."}""")
                }

                override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                    webSocket.close(code, null)
                }
            }).build()
        )
    }

    /**
     * API 2.0.0-by: a key that ran out before its stream was heard (a slow network) is replaced at once and the stream
     * opened again, the box saying nothing; the run-out key's stream is reported at 0 ms under its grant. Once: the next
     * key running out too is a failure as before ("No connection").
     */
    @Test
    fun `a key that ran out before its stream was heard is replaced at once with nothing said, once`() {
        refusesRanOutKey()
        upgrade()
        val keys = listOf(token(expiresAt = "2020-01-01T00:00:00Z", grantId = "grant-1"), token(grantId = "grant-2"))
        val asked = java.util.concurrent.atomic.AtomicInteger()
        val recorded = Recorded()
        val session = LiveTranslateSession(OkHttpClient(), scope, SpeedPreset.BALANCED, fetchToken = {
            keys[asked.getAndIncrement()]
        }, backoffMs = { 20 }, usage = recorded)
        val seen = CopyOnWriteArrayList<TranslateFeed>()

        session.send(speech())
        assertTrue(opened.await(10, TimeUnit.SECONDS))
        waitFor("the second stream's configuration") {
            seen += session.feed.value
            received.any { it is String && it.contains("temp:abc") }
        }
        seen += session.feed.value
        assertEquals(2, asked.get())
        assertTrue("nothing said: ${seen.map { it.notice }.toSet()}", seen.all { it.notice == null })
        assertTrue("never reconnecting: ${seen.map { it.status }.toSet()}", seen.none { it.status == TranslateFeed.Status.RECONNECTING })
        assertEquals(listOf("open grant-1", "closed grant-1 0", "open grant-2"), recorded.said.take(3))
        session.stop()

        // Once: two keys that ran out make the second a failure as before.
        val twice = Recorded()
        refusesRanOutKey()
        refusesRanOutKey()
        val old = java.util.concurrent.atomic.AtomicInteger()
        val again = LiveTranslateSession(OkHttpClient(), scope, SpeedPreset.BALANCED, fetchToken = {
            token(expiresAt = "2020-01-01T00:00:00Z", grantId = "old-${old.incrementAndGet()}")
        }, backoffMs = { 60_000 }, usage = twice)
        again.send(speech())
        waitFor("the second failure said") { again.feed.value.notice == LiveTranslateSession.NO_CONNECTION }
        assertEquals(TranslateFeed.Status.RECONNECTING, again.feed.value.status)
        Thread.sleep(300)
        // A key that ran out at its open also has its next one fetched ahead (as any key near its end): the streams count.
        assertEquals("two streams, then the wait", 4, server.requestCount)
        again.stop()
    }
}
