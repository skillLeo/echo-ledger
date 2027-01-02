package com.echoledger.mobile.net

import com.echoledger.mobile.data.AudioSpec
import com.echoledger.mobile.data.Grant
import com.echoledger.mobile.data.LiveTranslateToken
import com.echoledger.mobile.data.LiveTranslation
import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.translate.SonioxProtocol
import com.echoledger.mobile.translate.SpeedPreset
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicReference
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import okio.ByteString.Companion.toByteString
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * Soniox's real service, by hand (MA-01): from 15 January 2027 Soniox refuses a stream whose key comes only in its first
 * message. These open Soniox the phone's way, the key sent with the connection, for fallback captions and for Live
 * Translate, and fail on any error Soniox answers. Each mints a short-lived key as the server does (the test key itself
 * never opens a stream) and sends silence only: no speech, no words. Skipped unless a test key with a small spend limit
 * is given in the environment; it is never printed:
 *   ECHOLEDGER_SONIOX_TEST_KEY=… gradlew :app:testFullDebugUnitTest --tests '*.SonioxRealServiceTest'
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class SonioxRealServiceTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private val testKey: String? = System.getenv("ECHOLEDGER_SONIOX_TEST_KEY")
    private val http = OkHttpClient()

    /** A key that opens one real-time stream within a minute, minted as the server's SonioxDriver does. */
    private fun temporaryKey(): String {
        assumeTrue("ECHOLEDGER_SONIOX_TEST_KEY is not set", !testKey.isNullOrBlank())
        val body = """{"usage_type":"transcribe_websocket","expires_in_seconds":60,"single_use":true,"max_session_duration_seconds":60}"""
            .toRequestBody("application/json".toMediaType())
        val asked = Request.Builder().url("https://api.soniox.com/v1/auth/temporary-api-key")
            .header("Authorization", "Bearer $testKey").post(body).build()
        http.newCall(asked).execute().use { answer ->
            assertTrue("no temporary key: HTTP ${answer.code}", answer.isSuccessful)
            return Json.parseToJsonElement(answer.body.string()).jsonObject.getValue("api_key").jsonPrimitive.content
        }
    }

    @Test
    fun `fallback captions open the real Soniox with the key on the connection`() {
        val key = temporaryKey()
        // The grant of API 2.0.0-ck: the key beside the first message, which carries none.
        val grant = Grant(
            channel = "me",
            transport = "websocket",
            protocol = SttCapacity.SONIOX_HEADER,
            wsUrl = WS_URL,
            audio = AudioSpec("pcm_s16le", 16_000, 1, 50),
            initMessages = listOf(
                Json.parseToJsonElement(
                    """{"model":"stt-rt-v6","audio_format":"pcm_s16le","sample_rate":16000,"num_channels":1,""" +
                        """"enable_endpoint_detection":true,"language_hints":["en"]}"""
                )
            ),
            apiKey = key
        )
        val events = CopyOnWriteArrayList<SttEvent>()
        val ended = CountDownLatch(1)
        val streamer = SttStreamer(grant, {
            events += it
            if (it == SttEvent.Terminated || it is SttEvent.Error) ended.countDown()
        }, onEnd = { ended.countDown() })
        streamer.start()
        repeat(SILENCE_CHUNKS) {
            streamer.sendPcm(ByteArray(CHUNK_BYTES))
            Thread.sleep(CHUNK_MS)
        }
        streamer.stop()
        assertTrue("Soniox did not finish: $events", ended.await(15, TimeUnit.SECONDS))
        assertTrue("Soniox refused the stream: $events", events.none { it is SttEvent.Error })
        assertTrue("the stream ended without Soniox's last reply: $events", SttEvent.Terminated in events)
    }

    @Test
    fun `Live Translate opens the real Soniox with the key on the connection`() {
        val token = LiveTranslateToken(
            provider = "soniox",
            apiKey = temporaryKey(),
            expiresAt = "",
            websocketUrl = WS_URL,
            model = "stt-rt-v6",
            translation = LiveTranslation("one_way", "en"),
            languageHints = listOf("ar")
        )
        val replies = CopyOnWriteArrayList<String>()
        val failure = AtomicReference<String?>()
        val done = CountDownLatch(1)
        val socket = http.newWebSocket(
            SonioxProtocol.request(token),
            object : WebSocketListener() {
                override fun onMessage(webSocket: WebSocket, text: String) {
                    replies += text
                    if (refused(text) || finished(text)) done.countDown()
                }

                override fun onFailure(webSocket: WebSocket, t: Throwable, response: Response?) {
                    failure.set("${t.javaClass.simpleName}, HTTP ${response?.code}")
                    done.countDown()
                }

                override fun onClosed(webSocket: WebSocket, code: Int, reason: String) {
                    done.countDown()
                }
            }
        )
        val first = SonioxProtocol.config(token, SpeedPreset.BALANCED)
        assertFalse("the first frame carries no key", first.contains("api_key"))
        socket.send(first)
        repeat(SILENCE_CHUNKS) {
            socket.send(ByteArray(CHUNK_BYTES).toByteString())
            Thread.sleep(CHUNK_MS)
        }
        socket.send("")
        assertTrue("Soniox did not finish", done.await(15, TimeUnit.SECONDS))
        socket.close(1000, null)
        assertNull(failure.get())
        assertTrue("Soniox refused the stream: ${replies.lastOrNull()}", replies.none(::refused))
        assertTrue("the stream closed before it finished", replies.any(::finished))
    }

    private fun refused(reply: String) = Json.parseToJsonElement(reply).jsonObject.containsKey("error_code")

    private fun finished(reply: String) = Json.parseToJsonElement(reply).jsonObject["finished"]?.jsonPrimitive?.booleanOrNull == true

    private companion object {
        const val WS_URL = "wss://stt-rt.soniox.com/transcribe-websocket"

        /** Two seconds of silence, 16 kHz mono s16le, in 100 ms chunks. */
        const val SILENCE_CHUNKS = 20
        const val CHUNK_BYTES = 3_200
        const val CHUNK_MS = 100L
    }
}
