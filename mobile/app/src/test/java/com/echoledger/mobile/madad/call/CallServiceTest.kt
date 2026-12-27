package com.echoledger.mobile.madad.call

import android.content.Intent
import android.os.ParcelFileDescriptor
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.calls.Decisions
import com.echoledger.mobile.capture.ICallListener
import com.echoledger.mobile.capture.ICaptureHelper
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.madad.keeper.Follower
import com.echoledger.mobile.madad.keeper.MadadLibrary
import com.echoledger.mobile.madad.sound.voice
import com.echoledger.mobile.recording.CallEar
import com.echoledger.mobile.recording.CallJournal
import com.echoledger.mobile.recording.CaptureLog
import com.echoledger.mobile.recording.Pcm
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpStep
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.shell.UiFlags
import java.io.File
import java.time.Duration
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.atomic.AtomicInteger
import kotlinx.coroutines.runBlocking
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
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
import org.robolectric.android.controller.ServiceController
import org.robolectric.shadows.ShadowSettings
import org.robolectric.shadows.ShadowSystemClock

/**
 * A recorded call through the recording service itself, with a server, an engine and the capture helper that are played
 * here: with the call window switched off nothing of the checks is there, and with it on the call has them, its captions
 * cost no more than before, and its recording is the same.
 */
class CallServiceTest : AppTest() {
    /** Both sides of a call, all of it at once (Robolectric's pipe is a file). */
    private class Helper(private val pcm: ShortArray) : ICaptureHelper.Stub() {
        @Volatile var listener: ICallListener? = null

        @Volatile private var sink: ParcelFileDescriptor? = null

        override fun version() = 1

        override fun uid() = 2000

        override fun capabilities() = ""

        override fun startCapture(sink: ParcelFileDescriptor?, sampleRate: Int, micSource: Int): Boolean {
            val mine = sink!!.dup()
            this.sink = mine
            java.io.FileOutputStream(mine.fileDescriptor).write(Pcm.toLittleEndianBytes(pcm))
            return true
        }

        override fun startPhoneCapture(sink: ParcelFileDescriptor?, sampleRate: Int, micSource: Int) =
            startCapture(sink, sampleRate, micSource)

        override fun arm(on: Boolean): String = if (on) "armed" else "disarmed"

        override fun setCallApps(packages: Array<out String>?) = Unit

        override fun selfTest(): String = "ok"

        override fun captureChannels(): Int = 2

        override fun players(): String = "[]"

        override fun armApps(uids: IntArray?, voiceChat: Boolean): String = "armed"

        override fun startAppCapture(sink: ParcelFileDescriptor?, uid: Int, usage: Int, voiceChat: Boolean): Boolean = false

        override fun stopAppCapture() = Unit

        override fun stopCapture() {
            runCatching { sink?.close() }
        }

        override fun setCallListener(listener: ICallListener?) {
            this.listener = listener
        }

        override fun destroy() = Unit
    }

    /** Two people talk at the same time; what they say comes again every four seconds. */
    private val helper = Helper(
        listOf(voice(4_000, 1), voice(4_000, 2)).let { (me, them) ->
            ShortArray(2 * SECONDS * Pcm.CAPTURE_RATE) { (if (it % 2 == 0) me else them)[it / 2 % me.size] }
        }
    )
    private lateinit var service: ServiceController<RecordingService>
    private val engine = MockWebServer()
    private val said = AtomicInteger()

    /** When the recorder last took sound out of the pipe. */
    @Volatile private var lastSound = 0L

    /** What the service made for the calls of a test. */
    private val calls = CopyOnWriteArrayList<CallEar?>()

    /** An engine that says one word on each stream as soon as it hears something. */
    @Before
    fun engine() {
        engine.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest) = MockResponse.Builder().webSocketUpgrade(
                object : WebSocketListener() {
                    private var heard = false

                    override fun onOpen(webSocket: WebSocket, response: Response) = Unit

                    override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                        webSocket.close(code, reason)
                    }

                    override fun onMessage(webSocket: WebSocket, bytes: ByteString) {
                        if (heard || bytes.size == 0) return
                        heard = true
                        val word = if (said.incrementAndGet() % 2 == 1) "Salaam" else "Hello"
                        webSocket.send(
                            """{"tokens":[{"text":"$word","is_final":true,"start_ms":0,"end_ms":400,"confidence":0.99,"language":"en"},""" +
                                """{"text":"<end>","is_final":true}]}"""
                        )
                    }
                }
            ).build()
        }
        engine.start()
    }

    /** So many times slower than the real clock goes the phone's. */
    private var slower = { 1 }

    /** The phone's clock goes on with the real one, or a call would wait for its end for ever. */
    @Before
    fun clock() {
        var told = System.nanoTime()
        pumpStep = {
            val times = slower()
            val ms = (System.nanoTime() - told) / 1_000_000 / times
            told += ms * times * 1_000_000
            if (ms > 0) ShadowSystemClock.advanceBy(Duration.ofMillis(ms))
        }
    }

    @After
    fun close() {
        pumpStep = null
        // A stream that is still open here says nothing about the call: its test is over.
        runCatching { engine.close() }
    }

    private fun grants(): String {
        val ws = engine.url("/").toString().replaceFirst("http", "ws")
        return ServerFixtures.sonioxGrants(listOf("me", "client"), wsUrl = ws, grantId = "01kxsamplegrant00000000001")
    }

    private fun on(flag: Boolean) {
        ShadowSettings.setCanDrawOverlays(true)
        // The pill's dot beats without an end, and a frame here takes no time: the main thread would never be idle again.
        android.provider.Settings.Global.putFloat(app.contentResolver, android.provider.Settings.Global.ANIMATOR_DURATION_SCALE, 0f)
        runBlocking {
            app.pairLocally(server)
            app.graph.settings.update {
                it.copy(
                    serverApiVersion = "2.0.0",
                    captionsEnabled = true,
                    captionsDuringCalls = true,
                    uiFlags = it.uiFlags + (UiFlags.CALL_WINDOW to flag)
                )
            }
        }
        val opened = """{"session":${ServerFixtures.libraryItem(
            ServerFixtures.SESSION_ID
        )},"recordings":[],"required_artifacts":["primary"]}"""
        server.on("POST", "/api/sessions", FakeServer.json(201, opened))
        server.on("POST", "/api/stt/token", FakeServer.json(200, grants()))
        server.on("POST", "/api/usage", FakeServer.json(201, """{"report":{},"usage":{}}"""))
        app.graph.helper.attach(helper, source = "adb")
        service =
            buildService(
                RecordingService::class.java,
                Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_ARM)
            ).create()
        service.startCommand(0, 1)
        pumpUntil("armed") { runBlocking { app.graph.settings.current() }.autoRecordArmed && helper.listener != null }
        // The recorder's pipe is a file here: whoever takes the sound sets the pace, ten times as fast as a call.
        val own = service.get().callEar
        service.get().callEar = { id ->
            val real = own(id).also { calls += it }
            object : CallEar {
                override fun put(stereo: ShortArray, recordedFrames: Long, pipedFrames: Long) {
                    lastSound = System.nanoTime()
                    real?.put(stereo, recordedFrames, pipedFrames)
                    Thread.sleep(2)
                }

                override fun over() {
                    real?.over()
                }
            }
        }
    }

    /** A call from its ring to its end, which is there when it [isOver]; [during] runs in its middle. What was kept of it. */
    private fun call(
        isOver: (id: String) -> Boolean = { id -> CallJournal.book(app).calls.first { it.id == id }.finished },
        during: () -> Unit
    ): Pair<Long, String>? {
        val before = CallJournal.book(app).calls.map { it.id }
        helper.listener!!.onCallStarted("com.whatsapp")
        pumpUntil("the call to start") { RecordingService.isRecording && CallJournal.book(app).calls.any { it.id !in before } }
        val id = CallJournal.book(app).calls.first { it.id !in before }.id
        val began = System.nanoTime()
        during()
        // A call shorter than 3 seconds is a missed or rejected one, and all of its sound is to be in both recordings.
        // It is over when nothing more comes out of the pipe: how fast that goes is up to the machine.
        pumpUntil("the whole call", timeoutMs = 90_000) {
            val now = System.nanoTime()
            now - began > (SECONDS * 100 + 1_500) * 1_000_000L && now - lastSound > 1_500_000_000L
        }
        helper.listener!!.onCallEnded()
        pumpUntil("the call to be finished") {
            !RecordingService.isRecording && !RecordingService.isSaving && isOver(id)
        }
        return app.graph.recordings.get(id)?.let { it.plainSize to it.sha256 }
    }

    private fun asked(path: String) = server.requestsTo("POST", path).size

    private fun ours(): Set<Thread> = Thread.getAllStackTraces().keys.filter {
        it.name.startsWith("madad") || it.name == "call-screen"
    }.toSet()

    private fun linesCame() = pumpUntil("both captions") {
        RecordingService.captionFeed.value.lines.map { it.text }.toSet() ==
            setOf("Salaam", "Hello")
    }

    @Test
    fun `with the call window switched off the call is as it always was`() {
        on(false)
        // The call of another test can still wait for its last results.
        val before = ours()
        var threads = emptyList<String>()
        call {
            linesCame()
            threads = (ours() - before).map { it.name }
        }
        assertEquals("a thread of the checks", emptyList<String>(), threads)
        assertNull("a call was made", calls.single())
        assertEquals(listOf(1, 1, 0, 0), listOf("/api/sessions", "/api/stt/token", EAR, TICKET).map(::asked))
        assertEquals("one stream for each side", 2, engine.requestCount)
        assertEquals("nothing of it waits for the server", emptyList<String>(), lastLines())
    }

    @Test
    fun `with it on the call has its checks, its captions cost the same, and its recording is the same`() {
        MadadLibrary.need()
        on(false)
        val without = call { linesCame() }!!
        val streams = engine.requestCount
        runBlocking { app.graph.settings.update { it.copy(uiFlags = it.uiFlags + (UiFlags.CALL_WINDOW to true)) } }
        pumpUntil("the switch to be read") { runBlocking { app.graph.settings.current() }.uiFlags[UiFlags.CALL_WINDOW] == true }
        RecordingService.captionFeed.value = com.echoledger.mobile.overlay.CaptionFeed()
        said.set(0)
        val with = call {
            pumpUntil("its first sound") { calls.size == 2 }
            linesCame()
        }!!
        val call = calls.last() as CheckedCall
        assertEquals("the recording", without, with)
        // The server that knows no checks says no once to each, and the captions come as before: two streams, not four.
        assertEquals(1, asked(EAR))
        assertEquals(2, asked("/api/stt/token"))
        assertEquals(2, engine.requestCount - streams)
        assertTrue(asked(TICKET) >= 1)
        assertFalse("somebody still hears", call.hears && RecordingService.isRecording)
    }

    @Test
    fun `the words of both sides are in the call's record`() {
        MadadLibrary.need()
        on(true)
        val messages = CopyOnWriteArrayList<String>()
        call {
            pumpUntil("its first sound") { calls.isNotEmpty() }
            (calls.single() as CheckedCall).follow(Follower { messages.add(it.json) }, from = 1)
            linesCame()
        }
        pumpUntil("the end of the call") { messages.any { "\"ended\"" in it } }
        val whole = messages.joinToString("\n")
        assertTrue(whole, "\"Salaam\"" in whole && "\"Hello\"" in whole)
        assertTrue("both sides", "\"me-1\"" in whole && "\"them-1\"" in whole)
    }

    /** The ticket with the translation opens the recording's session itself: a start that waits for it hears of it. */
    @Test
    fun `with translated captions Call Assistant knows the call's session as well`() {
        MadadLibrary.need()
        on(true)
        server.on("POST", EAR, FakeServer.json(200, grants()))
        call {
            pumpUntil("the session") { AssistHub.recordingSessionId.value == ServerFixtures.SESSION_ID }
            linesCame()
            assertEquals("nobody pays for plain captions beside them", listOf(1, 0), listOf(EAR, "/api/stt/token").map(::asked))
        }
        assertEquals("the call is over", null, AssistHub.recordingSessionId.value)
    }

    /** A call in whose middle [change] is saved: from then on nobody asks for a way to the relay. */
    private fun loses(what: String, change: (AppSettings) -> AppSettings) {
        on(true)
        call {
            pumpUntil("a way to the relay") { calls.isNotEmpty() && asked(TICKET) >= 1 }
            val call = calls.single() as CheckedCall
            runBlocking { app.graph.settings.update(change) }
            pumpUntil(what) { call.noChecks.value == NoChecks.LET_GO }
            val before = asked(TICKET)
            pumpFor(3_000)
            assertEquals(what, before, asked(TICKET))
        }
    }

    @Test
    fun `another sign-in in the middle of a call ends its way to the relay`() {
        MadadLibrary.need()
        loses("the sign-in") { it.copy(signIns = it.signIns + 1) }
    }

    @Test
    fun `the window switched off in the middle of a call ends its way to the relay`() {
        MadadLibrary.need()
        loses("the switch") { it.copy(uiFlags = it.uiFlags + (UiFlags.CALL_WINDOW to false)) }
    }

    @Test
    fun `a recording that is deleted right after its call takes the call's last words with it`() {
        MadadLibrary.need()
        on(true)
        val messages = CopyOnWriteArrayList<String>()
        call {
            pumpUntil("its first sound") { calls.isNotEmpty() }
            (calls.single() as CheckedCall).follow(Follower { messages.add(it.json) }, from = 1)
            linesCame()
            // Two seconds after the recording a call says its end. A slow machine saves for longer, and that is not meant here.
            slower = { if (RecordingService.isRecording) 1 else 10 }
        }
        val id = CallJournal.book(app).calls.first().id
        runBlocking { Decisions.apply(app, id, keep = false) }
        slower = { 1 }
        val before = messages.size
        pumpFor(4_000)
        assertEquals(before, messages.size)
        assertFalse("its end was told to somebody", messages.any { "\"ended\"" in it })
    }

    private fun lastLines() = File(app.noBackupFilesDir, "last-lines").list().orEmpty().toList()

    @Test
    fun `when a call is over its lines wait beside its recording, and go with it`() {
        MadadLibrary.need()
        on(true)
        call {
            pumpUntil("its first sound") { calls.isNotEmpty() }
            linesCame()
        }
        val id = CallJournal.book(app).calls.first().id
        pumpUntil("its lines") { lastLines() == listOf("$id.recording") }
        val file = File(app.noBackupFilesDir, "last-lines/$id.recording").readText()
        assertTrue("both sides", "Salaam" in file && "Hello" in file && "\"me-1\"" in file && "\"them-1\"" in file)
        runBlocking { Decisions.apply(app, id, keep = false) }
        assertEquals(emptyList<String>(), lastLines())
    }

    /** A full phone at the end of a call: its recording is kept and saved later, so its checks are kept as well. */
    @Test
    fun `a call whose recording is saved later tells its end like any other`() {
        MadadLibrary.need()
        on(true)
        val messages = CopyOnWriteArrayList<String>()
        val library = File(app.noBackupFilesDir, "recordings")
        call(isOver = { CaptureLog.lines(app).any { "the sound is kept and tried again" in it } }) {
            pumpUntil("its first sound") { calls.isNotEmpty() }
            (calls.single() as CheckedCall).follow(Follower { messages.add(it.json) }, from = 1)
            linesCame()
            library.deleteRecursively()
            library.writeText("")
        }
        pumpUntil("the end of the call") { messages.any { "\"ended\"" in it } }
        library.delete()
        library.mkdirs()
    }

    /** The app can be gone at any moment: a next start finds nothing of the checks that it could send again. */
    @Test
    fun `not one word of a call is in a file while it runs`() {
        MadadLibrary.need()
        on(true)
        var with = emptyList<String>()
        call {
            pumpUntil("its first sound") { calls.isNotEmpty() }
            linesCame()
            with = app.dataDir.walk().filter { file ->
                file.isFile && file.readBytes().toString(Charsets.ISO_8859_1).let { "Salaam" in it || "Hello" in it }
            }.map { it.name }.toList()
        }
        assertEquals(emptyList<String>(), with)
    }

    private fun pumpFor(ms: Long) {
        val end = System.nanoTime() + ms * 1_000_000
        pumpUntil("some time") { System.nanoTime() > end }
    }

    private companion object {
        const val SECONDS = 40
        const val EAR = "/api/madad/calls/${ServerFixtures.SESSION_ID}/ear1"
        const val TICKET = "/api/madad/calls/${ServerFixtures.SESSION_ID}/ticket"
    }
}
