package com.echoledger.mobile.madad.ear

import com.echoledger.mobile.data.AudioSpec
import com.echoledger.mobile.data.Grant
import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.net.SttEvent
import com.echoledger.mobile.net.SttStreamer
import com.echoledger.mobile.testsupport.EndsTheApp
import java.util.concurrent.CopyOnWriteArrayList
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import okio.ByteString
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The stream of today's captions for the ear, over a real connection: the engine's messages, and what never went out. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class StreamerStreamTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private val server = MockWebServer()
    private val sound = CopyOnWriteArrayList<ByteArray>()

    @Before
    fun start() = server.start()

    @After
    fun stop() = server.close()

    private val replies = listOf(
        """{"tokens":[{"text":"Good","start_ms":100,"end_ms":300,"confidence":0.9,"is_final":true,"translation_status":"original"}]}""",
        """{"tokens":[{"text":"Acha","is_final":true,"translation_status":"translation"},{"text":"<end>","is_final":true}]}""",
        """{"tokens":[],"finished":true}"""
    )

    /** An engine that answers the first piece of sound with everything it has. */
    private fun engine() = server.enqueue(
        MockResponse.Builder().webSocketUpgrade(
            object : WebSocketListener() {
                override fun onMessage(webSocket: WebSocket, bytes: ByteString) {
                    if (sound.isEmpty()) replies.forEach { webSocket.send(it) }
                    sound += bytes.toByteArray()
                }

                override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                    webSocket.close(code, null)
                }
            }
        ).build()
    )

    private fun grant() = Grant(
        channel = "client",
        transport = "websocket",
        protocol = SttCapacity.SONIOX_HEADER,
        wsUrl = server.url("/stream").toString().replaceFirst("http", "ws"),
        audio = AudioSpec("pcm_s16le", 16_000, 1, 50)
    )

    private fun await(what: String, there: () -> Boolean) {
        val end = System.nanoTime() + 10_000_000_000L
        while (!there() && System.nanoTime() < end) Thread.sleep(10)
        assertTrue(what, there())
    }

    @Test
    fun `the ear gets every message as it came, and the captions get what they get without it`() {
        engine()
        val alone = CopyOnWriteArrayList<SttEvent>()
        val today = SttStreamer(grant(), { alone += it }, SttStreamer.client())
        today.start()
        today.sendPcm(ByteArray(1_600))
        await("the stream ends") { SttEvent.Terminated in alone }

        sound.clear()
        engine()
        val all = CopyOnWriteArrayList<Any>()
        val stream = StreamerStream(
            grant(),
            object : EarStream.Listener {
                override fun message(raw: String) {
                    all += raw
                }

                override fun event(event: SttEvent) {
                    all += event
                }

                override fun ended(how: SttCapacity.End) {
                    all += how
                }
            },
            SttStreamer.client()
        )
        stream.start()
        stream.send(ByteArray(1_600))
        await("the stream ends") { SttEvent.Terminated in all }
        assertEquals(replies, all.filterIsInstance<String>())
        assertEquals(alone.toList(), all.filterIsInstance<SttEvent>())
        assertTrue("the message comes before what captions make of it", all.indexOf(replies[1]) < all.indexOfFirst { it is SttEvent.Final })
        assertEquals("all of the sound went out", 0, stream.lostMs())
        assertTrue(stream.opened())
    }

    @Test
    fun `sound that was let go before the engine took any is counted, and what waits is given back`() {
        val stream = StreamerStream(
            grant(),
            object : EarStream.Listener {
                override fun message(raw: String) = Unit

                override fun event(event: SttEvent) = Unit

                override fun ended(how: SttCapacity.End) = Unit
            },
            SttStreamer.client()
        )
        repeat(125) { stream.send(ByteArray(3_200) { _ -> it.toByte() }) }
        assertEquals("12.5 seconds came, the newest 10 wait", 2_500, stream.lostMs())
        val waits = stream.handOver()
        assertEquals(320_000, waits.size)
        assertEquals(25.toByte(), waits.first())
        assertEquals(0, stream.streamedMs())
    }
}
