package com.echoledger.mobile.net

import com.echoledger.mobile.data.AudioSpec
import com.echoledger.mobile.data.Grant
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.long
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import okio.ByteString
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** One provider streaming session over a real WebSocket: message order, framing, buffering and shutdown. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class SttStreamerTest {
    private lateinit var server: MockWebServer
    private val received = CopyOnWriteArrayList<Any>() // String for text frames, ByteArray for binary frames
    private val events = CopyOnWriteArrayList<SttEvent>()
    private var serverSocket: WebSocket? = null
    private val connected = CountDownLatch(1)
    private val closedByServer = CountDownLatch(1)

    @Before
    fun startServer() {
        server = MockWebServer()
        server.start()
    }

    @After
    fun stopServer() {
        runCatching { serverSocket?.close(1000, null) }
        server.close()
    }

    private fun listener(onOpenMessage: String? = null, thenClose: Pair<Int, String>? = null) = object : WebSocketListener() {
        override fun onOpen(webSocket: WebSocket, response: Response) {
            serverSocket = webSocket
            onOpenMessage?.let { webSocket.send(it) }
            thenClose?.let { (code, reason) -> webSocket.close(code, reason) }
            connected.countDown()
        }

        override fun onMessage(webSocket: WebSocket, text: String) {
            received += text
        }

        override fun onMessage(webSocket: WebSocket, bytes: ByteString) {
            received += bytes.toByteArray()
        }

        override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
            webSocket.close(code, null)
            closedByServer.countDown()
        }
    }

    private fun upgrade(onOpenMessage: String?, thenClose: Pair<Int, String>? = null) {
        server.enqueue(MockResponse.Builder().webSocketUpgrade(listener(onOpenMessage, thenClose)).build())
    }

    private fun grant(
        protocol: String = "assemblyai_v3",
        frameMs: Int? = 50,
        initMessages: List<String> = emptyList(),
        url: String? = null
    ) = Grant(
        channel = "me",
        transport = "websocket",
        protocol = protocol,
        wsUrl = url ?: server.url("/stream").toString().replaceFirst("http", "ws"),
        audio = frameMs?.let { AudioSpec("pcm_s16le", 16_000, 1, it) },
        initMessages = initMessages.map { Json.parseToJsonElement(it) }
    )

    private fun streamer(grant: Grant) = SttStreamer(grant, { events += it })

    private fun awaitFrames(count: Int, timeoutMs: Long = 5_000) {
        val deadline = System.nanoTime() + timeoutMs * 1_000_000
        while (received.size < count && System.nanoTime() < deadline) Thread.sleep(10)
        assertTrue("expected $count frames but saw ${received.size}", received.size >= count)
    }

    private fun awaitEvent(predicate: (SttEvent) -> Boolean) {
        val deadline = System.nanoTime() + 5_000_000_000L
        while (events.none(predicate) && System.nanoTime() < deadline) Thread.sleep(10)
        assertTrue("event not seen: $events", events.any(predicate))
    }

    private val begin = """{"type":"Begin","id":"s1"}"""

    @Test
    fun `init messages go first after the session begins and audio follows in frames of the advertised size`() {
        upgrade(begin)
        val sut = streamer(grant(initMessages = listOf("""{"type":"UpdateConfiguration","keyterms_prompt":["Acme"]}""")))

        sut.start()
        awaitEvent { it == SttEvent.Started }
        sut.sendPcm(ByteArray(1_600 * 3 + 500) { 1 })
        awaitFrames(1 + 3)

        assertEquals("""{"type":"UpdateConfiguration","keyterms_prompt":["Acme"]}""", received[0])
        assertEquals(listOf(1_600, 1_600, 1_600), received.drop(1).take(3).map { (it as ByteArray).size })
        Thread.sleep(150)
        assertEquals("the incomplete tail stays buffered", 4, received.size)

        sut.sendPcm(ByteArray(1_100) { 2 })
        awaitFrames(5)
        assertEquals(1_600, (received[4] as ByteArray).size)
        assertTrue(
            "buffered bytes keep their order",
            (received[4] as ByteArray).take(500).all { it == 1.toByte() } && (received[4] as ByteArray).drop(500).all { it == 2.toByte() }
        )
    }

    @Test
    fun `audio queued before the session begins is delivered after the init messages`() {
        upgrade(null)
        val sut = streamer(grant(initMessages = listOf("""{"type":"UpdateConfiguration"}""")))
        sut.start()
        assertTrue(connected.await(5, TimeUnit.SECONDS))
        sut.sendPcm(ByteArray(3_200) { 9 })
        Thread.sleep(200)
        assertEquals("nothing may be sent before the provider says Begin", 0, received.size)

        serverSocket!!.send(begin)
        awaitFrames(3)

        assertTrue(received[0] is String)
        assertEquals(1_600, (received[1] as ByteArray).size)
        assertEquals(1_600, (received[2] as ByteArray).size)
    }

    @Test
    fun `audio queued before the session begins is capped at about ten seconds`() {
        upgrade(null)
        val sut = streamer(grant())
        sut.start()
        assertTrue(connected.await(5, TimeUnit.SECONDS))
        repeat(300) { sut.sendPcm(ByteArray(1_600)) } // 15 s of audio

        serverSocket!!.send(begin)
        awaitFrames(200)
        Thread.sleep(300)

        assertEquals("only the most recent 200 frames are kept", 200, received.size)
    }

    @Test
    fun `the frame size follows frame_ms within the supported range`() {
        mapOf(null to 1_600, 20 to 1_600, 50 to 1_600, 100 to 3_200, 250 to 8_000, 500 to 8_000).forEach { (frameMs, expected) ->
            received.clear()
            events.clear()
            upgrade(begin)
            val sut = streamer(grant(frameMs = frameMs))
            sut.start()
            awaitEvent { it == SttEvent.Started }
            sut.sendPcm(ByteArray(expected))
            awaitFrames(1)
            assertEquals("frame_ms=$frameMs", expected, (received[0] as ByteArray).size)
            sut.stop()
            val deadline = System.nanoTime() + 5_000_000_000L
            while (received.none { it == """{"type":"Terminate"}""" } && System.nanoTime() < deadline) Thread.sleep(10)
            serverSocket?.close(1000, null)
        }
    }

    @Test
    fun `provider events reach the callback and a termination closes the socket`() {
        upgrade(begin)
        val sut = streamer(grant())
        sut.start()
        awaitEvent { it == SttEvent.Started }

        serverSocket!!.send("""{"type":"Turn","transcript":"hello wor","end_of_turn":false}""")
        serverSocket!!.send(
            """{"type":"Turn","transcript":"Hello world.","end_of_turn":true,"turn_is_formatted":true,"words":[{"start":10,"end":900}]}"""
        )
        serverSocket!!.send("""{"type":"Termination"}""")

        awaitEvent { it == SttEvent.Terminated }
        assertTrue(events.contains(SttEvent.Partial("hello wor")))
        assertTrue(events.contains(SttEvent.Final("Hello world.", 10, 900)))
        assertTrue("the client answers a termination by closing", closedByServer.await(5, TimeUnit.SECONDS))
    }

    @Test
    fun `stopping asks the provider to finish with a Terminate message`() {
        upgrade(begin)
        val sut = streamer(grant())
        sut.start()
        awaitEvent { it == SttEvent.Started }

        sut.stop()

        awaitFrames(1)
        assertEquals("""{"type":"Terminate"}""", received[0])
    }

    @Test
    fun `audio sent after stopping is dropped`() {
        upgrade(begin)
        val sut = streamer(grant())
        sut.start()
        awaitEvent { it == SttEvent.Started }
        sut.stop()
        awaitFrames(1)

        sut.sendPcm(ByteArray(1_600))
        Thread.sleep(200)

        assertEquals(1, received.size)
    }

    @Test
    fun `stopping twice sends one terminate`() {
        upgrade(begin)
        val sut = streamer(grant())
        sut.start()
        awaitEvent { it == SttEvent.Started }

        sut.stop()
        sut.stop()
        Thread.sleep(300)

        assertEquals(1, received.count { it == """{"type":"Terminate"}""" })
    }

    @Test
    fun `a dropped connection is reported as an error event`() {
        upgrade(begin)
        val sut = streamer(grant())
        sut.start()
        awaitEvent { it == SttEvent.Started }

        server.close()

        awaitEvent { it is SttEvent.Error }
    }

    @Test
    fun `a server that refuses the upgrade is reported as an error event`() {
        server.enqueue(MockResponse.Builder().code(401).body("""{"message":"token expired"}""").build())

        streamer(grant()).start()

        awaitEvent { it is SttEvent.Error }
    }

    @Test
    fun `an error after stopping is not reported`() {
        upgrade(begin)
        val sut = streamer(grant())
        sut.start()
        awaitEvent { it == SttEvent.Started }

        sut.stop()
        server.close()
        Thread.sleep(300)

        assertTrue(events.none { it is SttEvent.Error })
    }

    @Test
    fun `a grant without a socket address cannot start`() {
        val grant = Grant(channel = "me", transport = "websocket", protocol = "assemblyai_v3", wsUrl = null)

        assertThrows(IllegalStateException::class.java) { SttStreamer(grant, {}).start() }
    }

    @Test
    fun `ElevenLabs audio is sent as base64 JSON chunks and stopping commits`() {
        upgrade("""{"message_type":"session_started"}""")
        val sut = streamer(grant(protocol = "elevenlabs_realtime", frameMs = 100))
        sut.start()
        awaitEvent { it == SttEvent.Started }

        val pcm = ByteArray(3_200) { (it % 7).toByte() }
        sut.sendPcm(pcm)
        awaitFrames(1)
        val chunk = Json.parseToJsonElement(received[0] as String).toString()
        assertTrue(chunk, chunk.contains("\"message_type\":\"input_audio_chunk\""))
        assertTrue(chunk, chunk.contains("\"commit\":false"))
        assertTrue(chunk, chunk.contains("\"sample_rate\":16000"))
        val decoded = java.util.Base64.getDecoder().decode(Regex("\"audio_base_64\":\"([^\"]*)\"").find(chunk)!!.groupValues[1])
        assertTrue(pcm.contentEquals(decoded))

        sut.stop()
        awaitFrames(2)
        assertTrue(received[1] as String, (received[1] as String).contains("\"commit\":true"))
    }

    // ---- V23-32: a Call Assistant session's names on the captions ---------------------------------------------------

    private fun captions(vararg names: String, silence: Int = 128) = Json.parseToJsonElement(
        """{"keyterms":${names.toList().map { "\"$it\"" }},"assemblyai":{
            "update":{"type":"UpdateConfiguration","keyterms_prompt":${names.toList().map { "\"$it\"" }},"min_turn_silence":$silence},
            "restore":{"type":"UpdateConfiguration","keyterms_prompt":["Acme Holdings"],"min_turn_silence":80}}}"""
    )

    /** The text frames in order, without the audio. */
    private fun texts() = received.filterIsInstance<String>()

    private fun isUpdate(frame: String, name: String) = frame.contains("UpdateConfiguration") && frame.contains(name)

    private fun isRestore(frame: String) = frame.contains("UpdateConfiguration") && frame.contains("\"min_turn_silence\":80")

    private fun named(terms: AssistTerms, grant: Grant) = SttStreamer(grant, { events += it }, terms = terms.listen().forSocket())

    @Test
    fun `a stream that opens while a session runs says its names after the init frames and before any audio`() {
        val terms = AssistTerms()
        terms.sessionStarted("as-1", captions("Mehran Foods", "Sara Khan"))
        upgrade(null)
        val sut = named(terms, grant(initMessages = listOf("""{"type":"UpdateConfiguration","keyterms_prompt":["Acme"]}""")))
        sut.start()
        assertTrue(connected.await(5, TimeUnit.SECONDS))
        sut.sendPcm(ByteArray(1_600) { 3 })
        Thread.sleep(150)
        assertEquals("nothing before Begin", 0, received.size)

        serverSocket!!.send(begin)
        awaitFrames(3)
        assertEquals("""{"type":"UpdateConfiguration","keyterms_prompt":["Acme"]}""", received[0])
        assertTrue(received[1] as String, isUpdate(received[1] as String, "Mehran Foods"))
        assertTrue("then the audio", received[2] is ByteArray)
    }

    @Test
    fun `a refresh and the session's end reach the open stream in order, the restore last, and nothing after stop`() {
        val terms = AssistTerms()
        terms.sessionStarted("as-1", captions("Mehran Foods"))
        upgrade(begin)
        val sut = named(terms, grant())
        sut.start()
        awaitEvent { it == SttEvent.Started }
        awaitFrames(1)

        terms.sessionRefreshed("as-1", captions("Mehran Foods", "Laravel"))
        terms.sessionEnded("as-1")
        awaitFrames(3)
        val frames = texts()
        assertTrue(frames[1], isUpdate(frames[1], "Laravel"))
        assertTrue("the restore is the last frame", isRestore(frames[2]))

        sut.stop()
        awaitFrames(4)
        assertEquals("""{"type":"Terminate"}""", received[3])
        terms.sessionStarted("as-2", captions("Bilal"))
        Thread.sleep(200)
        assertEquals("a stopped stream hears no more names", 4, received.size)
    }

    @Test
    fun `a stream whose token was asked during the session and whose Begin came after its end puts the terms back first`() {
        val terms = AssistTerms()
        terms.sessionStarted("as-1", captions("Mehran Foods"))
        upgrade(null)
        val sut = named(terms, grant())
        sut.start()
        assertTrue(connected.await(5, TimeUnit.SECONDS))
        terms.sessionEnded("as-1")

        serverSocket!!.send(begin)
        awaitFrames(1)
        assertTrue(received[0] as String, isRestore(received[0] as String))
        Thread.sleep(150)
        assertEquals("once", 1, received.size)
    }

    /**
     * The real order of a call's end (as the desktop's test): the recording stops, its captions socket with it, then the
     * session ends and the server never answers that end. The next recording's captions socket says nothing of it: its
     * own terms, then its audio, never the last session's restore.
     */
    @Test
    fun `the next recording's socket sends nothing of a session whose end was never answered, in the real order`() {
        val terms = AssistTerms()
        assertTrue(terms.sessionStarted("as-1", captions("Mehran Foods"), recording = "rec-1"))
        upgrade(begin)
        val first = SttStreamer(grant(), { events += it }, terms = terms.listen("rec-1").forSocket())
        first.start()
        awaitFrames(1)
        assertTrue(received[0] as String, isUpdate(received[0] as String, "Mehran Foods"))
        // The recording stops (its captions with it) and ends; then the session ends, never answered.
        first.stop()
        awaitFrames(2)
        terms.recordingEnded("rec-1")
        assertTrue("its restore goes to its own recording's sockets", terms.sessionEnded("as-1"))

        received.clear()
        upgrade(begin)
        val own = """{"type":"UpdateConfiguration","keyterms_prompt":["Bolt Logistics"]}"""
        val next = SttStreamer(grant(initMessages = listOf(own)), { events += it }, terms = terms.listen("rec-2").forSocket())
        next.sendPcm(ByteArray(1_600) { 4 })
        next.start()
        awaitFrames(2)
        Thread.sleep(200)
        assertEquals("its own terms first", Json.parseToJsonElement(own), Json.parseToJsonElement(received[0] as String))
        assertTrue("then its audio", received[1] is ByteArray)
        assertTrue("never the last session's names or restore: ${texts()}", texts().none { isRestore(it) || it.contains("Mehran Foods") })
        next.stop()
    }

    /**
     * 1.10.8: the stream's own model, read from its address, picks its turn silence in `turn_silence`. A Fast English
     * stream beside a session whose messages carry Universal-3.6 Pro's 128 and 80 gets its own 320 at Begin and at the end.
     */
    @Test
    fun `a Fast English stream sends the session's names and its restore with its own model's turn silence`() {
        val terms = AssistTerms()
        val listed = Json.parseToJsonElement(
            """{"universal-3-6-pro":{"update":128,"restore":80},"assemblyai-stt-3-7-realtime":{"update":320,"restore":320}}"""
        )
        val block = captions("Mehran Foods").jsonObject
        val withModels = JsonObject(
            block + ("assemblyai" to JsonObject(block["assemblyai"]!!.jsonObject + ("turn_silence" to listed)))
        )
        assertTrue(terms.sessionStarted("as-1", withModels, recording = "rec-1"))
        upgrade(begin)
        val url = server.url("/stream?sample_rate=16000&speech_model=assemblyai-stt-3-7-realtime").toString().replaceFirst("http", "ws")
        val sut = SttStreamer(grant(url = url), { events += it }, terms = terms.listen("rec-1").forSocket())
        sut.start()
        awaitFrames(1)
        assertTrue(texts().joinToString(), isUpdate(texts()[0], "Mehran Foods"))
        assertEquals(320L, Json.parseToJsonElement(texts()[0]).jsonObject["min_turn_silence"]!!.jsonPrimitive.long)
        assertTrue(terms.sessionEnded("as-1"))
        awaitFrames(2)
        val restore = Json.parseToJsonElement(texts()[1]).jsonObject
        assertEquals("""["Acme Holdings"]""", restore["keyterms_prompt"].toString())
        assertEquals("its grant's own, not the 80 of the message", 320L, restore["min_turn_silence"]!!.jsonPrimitive.long)
        sut.stop()
    }

    @Test
    fun `ElevenLabs and a stream without the session's names never get them`() {
        val terms = AssistTerms()
        terms.sessionStarted("as-1", captions("Mehran Foods"))
        upgrade("""{"message_type":"session_started"}""")
        val eleven = named(terms, grant(protocol = "elevenlabs_realtime", frameMs = 100))
        eleven.start()
        awaitEvent { it == SttEvent.Started }
        terms.sessionRefreshed("as-1", captions("Mehran Foods", "Laravel"))
        terms.sessionEnded("as-1")
        Thread.sleep(200)
        assertTrue("$received", texts().none { it.contains("UpdateConfiguration") })
        eleven.stop()
    }

    @Test
    fun `dictation's stream, made without names, hears no session`() {
        val terms = AssistTerms()
        terms.sessionStarted("as-1", captions("Mehran Foods"))
        upgrade(begin)
        val plain = streamer(grant())
        plain.start()
        awaitEvent { it == SttEvent.Started }
        terms.sessionEnded("as-1")
        Thread.sleep(200)
        assertEquals(0, received.size)
    }

    // ---- ADM-01: AssemblyAI's refusals are reported ------------------------------------------------------------------

    private val kinds = CopyOnWriteArrayList<String>()

    /** Reports go to [kinds] while [block] runs. */
    private fun reporting(block: () -> Unit) {
        SttRefusals.resetForTest()
        SttRefusals.install(kotlinx.coroutines.CoroutineScope(kotlinx.coroutines.Dispatchers.Unconfined)) { kinds += it }
        try {
            block()
        } finally {
            SttRefusals.resetForTest()
        }
    }

    /** Waits until the streamer has answered the provider's close (it reports, if at all, before it answers). */
    private fun afterTheClose() {
        assertTrue("the streamer answered the close", closedByServer.await(5, TimeUnit.SECONDS))
    }

    @Test
    fun `assemblyAI refusing the session for no credit is reported once, as no credit`() = reporting {
        upgrade(
            """{"type":"Error","error_code":1008,"error":"Unauthorized Connection: Insufficient funds"}""",
            thenClose = 1008 to "Unauthorized Connection: Insufficient funds"
        )
        streamer(grant()).start()
        awaitEvent { it is SttEvent.Error }
        afterTheClose()
        assertEquals(listOf(SttRefusals.NO_CREDIT), kinds)
    }

    @Test
    fun `too many sessions is reported as too_many, and an expired token is no refusal`() {
        reporting {
            upgrade("""{"type":"Error","error_code":1008,"error":"Unauthorized Connection: Too many concurrent sessions"}""")
            streamer(grant()).start()
            // Busy is no error for the stream's users (CA-A9): only the report says it.
            val deadline = System.nanoTime() + 5_000_000_000L
            while (kinds.isEmpty() && System.nanoTime() < deadline) Thread.sleep(10)
            assertEquals(listOf("too_many"), kinds)
        }
        events.clear()
        kinds.clear()
        reporting {
            upgrade("""{"type":"Error","error":"Unauthorized Connection: Signature has expired"}""")
            streamer(grant()).start()
            awaitEvent { it is SttEvent.Error }
            assertEquals(emptyList<String>(), kinds)
        }
    }

    @Test
    fun `a 1008 close with no Error before it is reported by its reason`() = reporting {
        upgrade(null, thenClose = 1008 to "Insufficient funds")
        streamer(grant()).start()
        afterTheClose()
        assertEquals(listOf("no_credit"), kinds)
    }

    @Test
    fun `an ordinary close is no refusal`() = reporting {
        upgrade(begin, thenClose = 1000 to "")
        streamer(grant()).start()
        afterTheClose()
        assertEquals(emptyList<String>(), kinds)
    }

    @Test
    fun `elevenLabs' Invalid API key sends nothing`() = reporting {
        upgrade("""{"message_type":"auth_error","error":"Invalid API key"}""", thenClose = 1008 to "Invalid API key")
        streamer(grant(protocol = "elevenlabs_realtime")).start()
        awaitEvent { it is SttEvent.Error }
        afterTheClose()
        assertEquals(emptyList<String>(), kinds)
    }

    @Test
    fun `an engine other than AssemblyAI's sends nothing, whatever its words`() = reporting {
        upgrade("""{"type":"Error","error":"Unauthorized Connection: Invalid API key"}""", thenClose = 1008 to "Invalid API key")
        streamer(grant(protocol = "another_v1")).start()
        awaitEvent { it is SttEvent.Error }
        afterTheClose()
        assertEquals(emptyList<String>(), kinds)
    }

    @Test
    fun `both channels refused at once make one report`() = reporting {
        val refusal = """{"type":"Error","error_code":1008,"error":"Unauthorized Connection: Invalid API key"}"""
        upgrade(refusal, thenClose = 1008 to "Unauthorized Connection: Invalid API key")
        upgrade(refusal, thenClose = 1008 to "Unauthorized Connection: Invalid API key")
        streamer(grant()).start()
        streamer(grant().copy(channel = "client")).start()
        val deadline = System.nanoTime() + 5_000_000_000L
        while (events.count { it is SttEvent.Error } < 2 && System.nanoTime() < deadline) Thread.sleep(10)
        assertEquals(2, events.count { it is SttEvent.Error })
        assertEquals(listOf(SttRefusals.BAD_KEY), kinds)
    }

    // ---- CA-A9: Soniox's real-time stream, and a busy provider -----------------------------------------------------

    private val ends = CopyOnWriteArrayList<SttCapacity.End>()

    private fun ending(grant: Grant, terms: AssistTerms.Listener? = null) =
        SttStreamer(grant, { events += it }, terms = terms, onEnd = { ends += it })

    private val sonioxConfig =
        """{"api_key":"temp:""" + "k".repeat(12) + """","model":"stt-rt-v5","audio_format":"pcm_s16le","sample_rate":16000,""" +
            """"num_channels":1,"enable_endpoint_detection":true,"language_hints":["ur","en"],"context":{"terms":["Acme Holdings"]}}"""

    private fun soniox() = grant(protocol = SttCapacity.SONIOX, initMessages = listOf(sonioxConfig))

    private fun awaitEnd(): SttCapacity.End {
        val deadline = System.nanoTime() + 5_000_000_000L
        while (ends.isEmpty() && System.nanoTime() < deadline) Thread.sleep(10)
        assertTrue("the stream never ended", ends.isNotEmpty())
        return ends.first()
    }

    @Test
    fun `a Soniox stream sends its configuration first, then the audio as binary frames, never the session's names`() {
        upgrade(null)
        val terms = AssistTerms()
        terms.sessionStarted("as-1", captions("Mehran Foods"))
        val sut = ending(soniox(), terms.listen().forSocket())
        sut.sendPcm(ByteArray(1_600) { 1 })
        sut.start()
        awaitFrames(2)
        sut.sendPcm(ByteArray(1_600) { 2 })
        awaitFrames(3)
        assertEquals(Json.parseToJsonElement(sonioxConfig), Json.parseToJsonElement(received[0] as String))
        assertTrue(received.drop(1).all { it is ByteArray && it.size == 1_600 })
        assertEquals("no names to Soniox", 1, texts().size)
        sut.stop()
    }

    @Test
    fun `Soniox's replies become caption lines, and its last reply ends the stream`() {
        upgrade(null)
        val sut = ending(soniox())
        sut.start()
        awaitFrames(1)
        serverSocket!!.send(
            """{"tokens":[{"text":"Hello","is_final":true,"start_ms":100,"end_ms":400},{"text":" the","is_final":false}]}"""
        )
        awaitEvent { it == SttEvent.Partial("Hello the") }
        assertEquals("its first reply: the stream has started", SttEvent.Started, events.first())
        serverSocket!!.send(
            """{"tokens":[{"text":" there.","is_final":true,"start_ms":420,"end_ms":900},{"text":"<end>","is_final":true}]}"""
        )
        awaitEvent { it is SttEvent.Final }
        assertEquals(SttEvent.Final("Hello there.", 100, 900), events.filterIsInstance<SttEvent.Final>().single())
        sut.stop()
        awaitFrames(2)
        assertEquals("stopping sends Soniox's empty end-of-audio frame", "", texts().last())
        serverSocket!!.send("""{"tokens":[],"finished":true}""")
        awaitEvent { it == SttEvent.Terminated }
        assertTrue(ends.isEmpty())
    }

    @Test
    fun `a Soniox stream that hears nothing back has started after a moment, never before it`() {
        upgrade(null)
        var startedAt = 0L
        val sut = SttStreamer(soniox(), {
            if (it == SttEvent.Started) startedAt = System.nanoTime()
            events += it
        }, onEnd = { ends += it })
        val began = System.nanoTime()
        sut.start()
        awaitEvent { it == SttEvent.Started }
        val afterMs = (startedAt - began) / 1_000_000
        assertTrue("started after $afterMs ms", afterMs >= SttCapacity.SONIOX_GRACE_MS)
        sut.stop()
    }

    /**
     * API 2.0.0-bf: a Soniox or ElevenLabs grant's `max_session_seconds` is what is left of the person's minutes, and the
     * app ends the stream there (those engines can't), as AssemblyAI ends its own: dropped once, its last words asked for.
     */
    @Test
    fun `a Soniox stream ends at its grant's max_session_seconds as dropped, once, with its end-of-audio frame`() {
        upgrade(null)
        val sut = ending(soniox().copy(maxSessionSeconds = 1))
        sut.start()
        awaitFrames(1)
        val opened = System.nanoTime()

        assertEquals(SttCapacity.End.Dropped, awaitEnd())
        val afterMs = (System.nanoTime() - opened) / 1_000_000
        assertTrue("ended after $afterMs ms", afterMs in 800..3_000)
        awaitFrames(2)
        assertEquals("its last words are asked for", "", texts().last())
        sut.sendPcm(ByteArray(1_600) { 3 })
        Thread.sleep(300)
        assertEquals("nothing after its end", 2, received.size)
        assertEquals(listOf(SttCapacity.End.Dropped), ends.toList())
        sut.stop()
    }

    @Test
    fun `an ElevenLabs stream ends at its limit too, committing what it heard`() {
        upgrade("""{"message_type":"session_started"}""")
        val sut = ending(grant(protocol = "elevenlabs_realtime", frameMs = 100).copy(maxSessionSeconds = 1))
        sut.start()
        awaitEvent { it == SttEvent.Started }

        assertEquals(SttCapacity.End.Dropped, awaitEnd())
        awaitFrames(1)
        assertTrue(texts().last(), texts().last().contains("\"commit\":true"))
    }

    @Test
    fun `an AssemblyAI stream is left to end itself at its limit, and a stream stopped first never ends later`() {
        upgrade(begin)
        val assembly = ending(grant().copy(maxSessionSeconds = 1))
        assembly.start()
        awaitEvent { it == SttEvent.Started }
        Thread.sleep(1_600)
        assertTrue("AssemblyAI ends its own: $ends", ends.isEmpty())
        assertTrue("no Terminate from the app", texts().none { it.contains("Terminate") })
        assembly.stop()

        upgrade(null)
        val stopped = ending(soniox().copy(maxSessionSeconds = 1))
        stopped.start()
        awaitFrames(2)
        stopped.stop()
        Thread.sleep(1_600)
        assertTrue("stopped before its limit: $ends", ends.isEmpty())
    }

    private fun quiet(grant: Grant, afterMs: Long = 300) = SttStreamer(grant, { events += it }, keepAliveAfterMs = afterMs)

    private fun keepAlives(text: String) = texts().count { it == text }

    /** SN-07: a call still ringing with captions open, or a paused recording, sends no audio for a while. */
    @Test
    fun `a quiet AssemblyAI session gets a KeepAlive after a while without audio, and none after stop`() {
        upgrade(begin)
        val sut = quiet(grant())
        sut.start()
        awaitEvent { it == SttEvent.Started }

        Thread.sleep(1_000)
        val quietOnes = keepAlives(SttProtocol.ASSEMBLYAI_KEEPALIVE)
        assertTrue("a KeepAlive after each 300 ms of quiet: $quietOnes", quietOnes in 1..6)

        sut.stop()
        val stopped = keepAlives(SttProtocol.ASSEMBLYAI_KEEPALIVE)
        Thread.sleep(800)
        assertEquals("none after stop", stopped, keepAlives(SttProtocol.ASSEMBLYAI_KEEPALIVE))
        assertEquals("the default is the desktop's 10 s", 10_000L, SttStreamer.KEEPALIVE_AFTER_MS)
    }

    @Test
    fun `no KeepAlive goes while audio goes`() {
        upgrade(begin)
        val sut = quiet(grant(), afterMs = 1_000)
        sut.start()
        awaitEvent { it == SttEvent.Started }
        repeat(50) {
            sut.sendPcm(ByteArray(1_600) { 1 })
            Thread.sleep(50)
        }
        assertEquals(texts().toString(), 0, keepAlives(SttProtocol.ASSEMBLYAI_KEEPALIVE))
        sut.stop()
    }

    @Test
    fun `a quiet Soniox stream gets Soniox's keepalive once it started, and ElevenLabs gets none`() {
        upgrade(null)
        val sut = quiet(soniox())
        sut.start()
        awaitFrames(1)
        Thread.sleep(SttCapacity.SONIOX_GRACE_MS + 1_000)
        assertTrue(texts().toString(), keepAlives(com.echoledger.mobile.translate.SonioxProtocol.KEEPALIVE) >= 1)
        assertTrue("never AssemblyAI's", keepAlives(SttProtocol.ASSEMBLYAI_KEEPALIVE) == 0)
        sut.stop()
        Thread.sleep(300)

        received.clear()
        upgrade("""{"message_type":"session_started"}""")
        val eleven = quiet(grant(protocol = "elevenlabs_realtime", frameMs = 100))
        eleven.start()
        awaitEvent { it == SttEvent.Started }
        Thread.sleep(1_000)
        assertTrue("nothing for ElevenLabs: ${texts()}", texts().none { it.contains("eep") })
        eleven.stop()
    }

    @Test
    fun `an AssemblyAI stream that has not begun gets no KeepAlive`() {
        upgrade(null)
        val sut = quiet(grant())
        sut.start()
        Thread.sleep(1_000)
        assertEquals(0, keepAlives(SttProtocol.ASSEMBLYAI_KEEPALIVE))
        sut.stop()
    }

    /**
     * The desktop's OPEN_TIMEOUT: a provider that takes the stream and never starts it (no Begin) ends it as dropped at
     * the limit, once, so the bubble never says "Connecting…" for ever.
     */
    @Test
    fun `a stream the provider never starts ends as dropped at its open limit, once`() {
        assertEquals(20_000L, SttStreamer.OPEN_TIMEOUT_MS)
        upgrade(null)
        val began = System.nanoTime()
        val sut = SttStreamer(grant(), { events += it }, onEnd = { ends += it }, openTimeoutMs = 400)
        sut.start()
        assertEquals(SttCapacity.End.Dropped, awaitEnd())
        val afterMs = (System.nanoTime() - began) / 1_000_000
        assertTrue("ended after $afterMs ms", afterMs >= 400)
        assertTrue("$events", events.none { it == SttEvent.Started })
        assertTrue("its users hear it went wrong, as a drop: $events", events.any { it is SttEvent.Error })
        Thread.sleep(300)
        assertEquals("once, never again when its socket goes", listOf(SttCapacity.End.Dropped), ends.toList())
        sut.stop()
    }

    @Test
    fun `a stream started within its open limit, or stopped before it, never ends by it`() {
        upgrade(begin)
        val started = SttStreamer(grant(), { events += it }, onEnd = { ends += it }, openTimeoutMs = 400)
        started.start()
        awaitEvent { it == SttEvent.Started }
        upgrade(null)
        val stopped = SttStreamer(grant(), { events += it }, onEnd = { ends += it }, openTimeoutMs = 400)
        stopped.start()
        Thread.sleep(100)
        stopped.stop()
        Thread.sleep(700)
        assertTrue("$ends", ends.isEmpty())
        assertTrue("$events", events.none { it is SttEvent.Error })
        started.stop()
    }

    /** Soniox says nothing first: its grace counts as its start, so a quiet Soniox stream never ends by the limit. */
    @Test
    fun `a quiet Soniox stream started by its grace never ends by the open limit`() {
        upgrade(null)
        val limit = SttCapacity.SONIOX_GRACE_MS + 500
        val sut = SttStreamer(soniox(), { events += it }, onEnd = { ends += it }, openTimeoutMs = limit)
        sut.start()
        awaitEvent { it == SttEvent.Started }
        Thread.sleep(900)
        assertTrue("$ends", ends.isEmpty())
        assertTrue("$events", events.none { it is SttEvent.Error })
        sut.stop()
    }

    @Test
    fun `a busy Soniox ends the stream as busy and never as an error, a refused key as refused`() {
        upgrade(null)
        ending(soniox()).start()
        awaitFrames(1)
        serverSocket!!.send("""{"error_code":503,"error_message":"Service unavailable."}""")
        assertEquals(SttCapacity.End.Busy, awaitEnd())
        // Past the grace: a refused stream never started.
        Thread.sleep(SttCapacity.SONIOX_GRACE_MS + 300)
        assertTrue("$events", events.none { it is SttEvent.Error })
        assertTrue("$events", events.none { it == SttEvent.Started })

        ends.clear()
        received.clear()
        upgrade(null)
        ending(soniox()).start()
        awaitFrames(1)
        events.clear()
        serverSocket!!.send("""{"error_code":401,"error_message":"Invalid API key."}""")
        assertEquals(SttCapacity.End.Refused, awaitEnd())
        awaitEvent { it is SttEvent.Error }
        Thread.sleep(SttCapacity.SONIOX_GRACE_MS + 300)
        assertTrue("$events", events.none { it == SttEvent.Started })
    }

    /** A provider that takes the connection and never answers: its socket, and the [ServerSocket] that accepted it. */
    private fun <T> silentProvider(block: (url: String, accepted: () -> java.net.Socket) -> T): T =
        java.net.ServerSocket(0).use { listening ->
            listening.soTimeout = 5_000
            block("ws://127.0.0.1:${listening.localPort}/stream") { listening.accept().apply { soTimeout = 3_000 } }
        }

    @Test
    fun `a stream stopped before it opened lets go of its connection at once and says no end`() = silentProvider { url, accepted ->
        val sut = ending(grant(url = url))
        sut.start()
        val socket = accepted()
        sut.stop()
        val began = System.nanoTime()
        // The phone closes the connection: the provider reads the request, then its end, well before any timeout.
        val buffer = ByteArray(4_096)
        socket.getInputStream().use { input -> while (input.read(buffer) >= 0) Unit }
        assertTrue("let go after ${(System.nanoTime() - began) / 1_000_000} ms", System.nanoTime() - began < 2_000_000_000L)
        Thread.sleep(200)
        assertTrue("a stop is no end: $ends", ends.isEmpty())
        socket.close()
    }

    @Test
    fun `a provider that takes the connection and never answers ends the stream as dropped`() {
        silentProvider { url, accepted ->
            val sut = SttStreamer(grant(url = url), { events += it }, SttStreamer.client(readTimeoutMs = 300), onEnd = { ends += it })
            sut.start()
            val socket = accepted()
            assertEquals(SttCapacity.End.Dropped, awaitEnd())
            socket.close()
        }
        // The phone's clients wait a set time for a provider to connect and to answer, and ping an open stream.
        val client = SttStreamer.client()
        assertEquals(SttStreamer.CONNECT_TIMEOUT_MS, client.connectTimeoutMillis.toLong())
        assertEquals(SttStreamer.READ_TIMEOUT_MS, client.readTimeoutMillis.toLong())
        assertEquals(20_000, client.pingIntervalMillis)
        assertTrue(SttStreamer.CONNECT_TIMEOUT_MS in 1..15_000 && SttStreamer.READ_TIMEOUT_MS in 1..20_000)
    }

    @Test
    fun `AssemblyAI's too many sessions ends the stream as busy, never as an error`() {
        upgrade(
            """{"type":"Error","error_code":1008,"error":"Unauthorized Connection: Too many concurrent sessions"}""",
            thenClose = 1008 to "Unauthorized Connection: Too many concurrent sessions"
        )
        ending(grant()).start()
        assertEquals(SttCapacity.End.Busy, awaitEnd())
        Thread.sleep(200)
        assertTrue("$events", events.none { it is SttEvent.Error })
        assertEquals("ended once", 1, ends.size)
    }

    @Test
    fun `a refused stream's waiting audio goes to the next one, before its own and in order`() {
        upgrade(begin)
        val refused = ending(grant())
        refused.sendPcm(ByteArray(1_600) { 1 })
        val next = ending(grant())
        next.sendPcm(ByteArray(1_600) { 2 })
        next.carry(refused.handOver())
        refused.sendPcm(ByteArray(1_600) { 9 })
        next.start()
        awaitFrames(2)
        Thread.sleep(200)
        val audio = received.filterIsInstance<ByteArray>()
        assertEquals(listOf<Byte>(1, 2), audio.map { it.first() })
        assertTrue("handed over: it takes no more", refused.handOver().isEmpty())
        next.stop()
    }

    /** API 2.0.0-by: its grant ends soon, said once at the hand-over's time from its socket's open, never after its hand-over. */
    @Test
    fun `a stream says its grant ends soon at the hand-over time from its open, once, and never after its hand-over`() {
        val before = SttHandOver.timing
        val lengths = CopyOnWriteArrayList<Long?>()
        SttHandOver.timing = { length ->
            lengths += length
            300L
        }
        try {
            upgrade(begin)
            val near = java.util.concurrent.atomic.AtomicInteger()
            val sut = SttStreamer(grant().copy(maxSessionSeconds = 900), { events += it }, onNearEnd = { near.incrementAndGet() })
            sut.start()
            awaitEvent { it == SttEvent.Started }
            val deadline = System.nanoTime() + 3_000_000_000L
            while (near.get() == 0 && System.nanoTime() < deadline) Thread.sleep(10)
            assertEquals(1, near.get())
            assertEquals("timed from its grant's length", listOf<Long?>(900L), lengths.toList())
            Thread.sleep(500)
            assertEquals("once", 1, near.get())
            sut.stop()

            upgrade(begin)
            val handed = SttStreamer(grant().copy(maxSessionSeconds = 900), { events += it }, onNearEnd = { near.incrementAndGet() })
            handed.start()
            val until = System.nanoTime() + 5_000_000_000L
            while (events.count { it == SttEvent.Started } < 2 && System.nanoTime() < until) Thread.sleep(10)
            handed.handOver()
            Thread.sleep(600)
            assertEquals("never after its hand-over", 1, near.get())
            handed.stop()

            // No hand-over asked for: nothing is timed.
            upgrade(begin)
            val plain = streamer(grant().copy(maxSessionSeconds = 900))
            plain.start()
            Thread.sleep(300)
            assertEquals(2, lengths.size)
            plain.stop()
        } finally {
            SttHandOver.timing = before
        }
    }

    /** What a stop is given runs once the socket closed: after the provider's last words, or at once for one never opened. */
    @Test
    fun `what a stop is given runs once the socket closed after the provider's last words, and at once for one never opened`() {
        server.enqueue(
            MockResponse.Builder().webSocketUpgrade(object : WebSocketListener() {
                override fun onOpen(webSocket: WebSocket, response: Response) {
                    webSocket.send(begin)
                }

                override fun onMessage(webSocket: WebSocket, text: String) {
                    if (text.contains("Terminate")) {
                        webSocket.send("""{"type":"Turn","transcript":"last words","end_of_turn":true,"turn_is_formatted":true}""")
                        webSocket.send("""{"type":"Termination"}""")
                    }
                }

                override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                    webSocket.close(code, null)
                }
            }).build()
        )
        val sut = streamer(grant())
        sut.start()
        awaitEvent { it == SttEvent.Started }
        val closed = CountDownLatch(1)
        val asked = System.nanoTime()
        sut.stop { closed.countDown() }
        assertTrue(closed.await(5, TimeUnit.SECONDS))
        assertTrue("as soon as it closed, before the 2.5 s close", (System.nanoTime() - asked) / 1_000_000 < 2_000)
        assertTrue("after its last words", events.any { it is SttEvent.Final && it.text == "last words" })

        var ran = 0
        val never = SttStreamer(grant(url = "ws://127.0.0.1:9/never"), {})
        never.stop { ran++ }
        assertEquals("at once, never opened", 1, ran)
        never.start()
        assertEquals("a stopped stream never opens", null, never.openedAt())
    }

    /** API 2.0.0-by: a turn that comes after the stream handed its audio over was cut by the switch; one before was not. */
    @Test
    fun `a turn that comes after the stream handed its audio over is marked as cut by the hand-over, and none before`() {
        server.enqueue(
            MockResponse.Builder().webSocketUpgrade(object : WebSocketListener() {
                override fun onOpen(webSocket: WebSocket, response: Response) {
                    webSocket.send(begin)
                    webSocket.send("""{"type":"Turn","transcript":"before the switch","end_of_turn":true,"turn_is_formatted":true}""")
                }

                override fun onMessage(webSocket: WebSocket, text: String) {
                    if (text.contains("Terminate")) {
                        webSocket.send("""{"type":"Turn","transcript":"half a","end_of_turn":true,"turn_is_formatted":true}""")
                        webSocket.send("""{"type":"Termination"}""")
                    }
                }

                override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                    webSocket.close(code, null)
                }
            }).build()
        )
        val sut = streamer(grant())
        sut.start()
        awaitEvent { it is SttEvent.Final && it.text == "before the switch" }
        sut.handOver()
        val closed = CountDownLatch(1)
        sut.stop { closed.countDown() }
        assertTrue(closed.await(5, TimeUnit.SECONDS))
        val finals = events.filterIsInstance<SttEvent.Final>().associate { it.text to it.cut }
        assertEquals(mapOf("before the switch" to false, "half a" to true), finals)
    }

    /** A hand-over's next stream times its words on from the audio this one sent; the debug line counts the last second's frames. */
    @Test
    fun `the audio sent is counted in whole frames, and the frames of the last second`() {
        upgrade(begin)
        val sut = streamer(grant(frameMs = 50))
        sut.start()
        awaitEvent { it == SttEvent.Started }
        sut.sendPcm(ByteArray(1_600 * 5 + 100))
        awaitFrames(5)
        assertEquals(250L, sut.sentAudioMs())
        assertEquals(5, sut.framesWithin(1_000))
        assertEquals("the part of a frame goes to the next stream", 100, sut.handOver().size)
        sut.stop()
    }
}
