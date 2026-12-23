package com.echoledger.mobile.assist

import com.echoledger.mobile.data.Grant
import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.data.UsageReport
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.LiveUsage
import com.echoledger.mobile.net.StreamingCheckpoints
import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.net.SttEvent
import com.echoledger.mobile.net.UsageQueue
import java.io.File
import java.nio.file.Files
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.Executors
import java.util.concurrent.ScheduledExecutorService
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.async
import kotlinx.coroutines.test.runTest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Practice's microphone (V23-24): a stop at any moment closes whatever opened, "Say it in Urdu first" opens the stream
 * again in Urdu and back, and a switch that can't open (or takes over 10 s) stops the microphone. Each stream's time
 * goes as `practice` usage.
 */
class PracticeMicTest {
    private class FakeStream(val protocol: String? = null, private val connects: Boolean = true) : PracticeMic.Stream {
        @Volatile var started = false

        @Volatile var stopped = false
        val sent = CopyOnWriteArrayList<Int>()
        lateinit var events: (SttEvent) -> Unit
        lateinit var ends: (SttCapacity.End) -> Unit

        /** Its grant ends soon (API 2.0.0-by): a test says so. */
        lateinit var nearEnd: () -> Unit

        /** It failed to open after its token's time to open ran out (API 2.0.0-by). */
        @Volatile var ranOut = false

        /** What its stop runs once its socket closed: held until the test closes it ([closeNow]). */
        @Volatile private var closes: (() -> Unit)? = null

        override fun ranOut(): Boolean = ranOut

        override fun stop(then: () -> Unit) {
            stop()
            closes = then
        }

        /** Its socket closed after its stop: its last words came. */
        fun closeNow() {
            closes?.invoke()
            closes = null
        }

        /** What it holds when handed over, and what an earlier one handed it. */
        var held = ByteArray(0)
        val carried = CopyOnWriteArrayList<ByteArray>()

        @Volatile var handedOver = false

        override fun handOver(): ByteArray {
            handedOver = true
            return held
        }

        override fun carry(audio: ByteArray) {
            carried += audio
        }

        override fun start() {
            started = true
        }

        override fun send(pcm: ByteArray) {
            sent += pcm.size
        }

        override fun stop() {
            stopped = true
        }

        override fun opened(): Boolean = started && connects

        // As SttStreamer's: 0 when its socket never opened.
        override fun streamedMs(): Long = if (opened()) 1_500 else 0
    }

    private class FakeMic(private val reads: (ShortArray) -> Int) : PracticeMic.Microphone {
        @Volatile var released = false

        override fun start() = Unit

        override fun read(into: ShortArray): Int = reads(into)

        override fun stop() = Unit

        override fun release() {
            released = true
        }
    }

    private class Parts : PracticeMic.Parts {
        val tokens = CopyOnWriteArrayList<String?>()
        val fallbacks = CopyOnWriteArrayList<Boolean>()
        val waits = CopyOnWriteArrayList<Long>()
        var gate: CompletableDeferred<Unit>? = null
        var refuse: Throwable? = null

        /** Refused once each, before the token (the server's queue). */
        val queued = CopyOnWriteArrayList<Throwable>()
        val streams = CopyOnWriteArrayList<FakeStream>()
        val mics = CopyOnWriteArrayList<FakeMic>()
        var reads: (ShortArray) -> Int = {
            Thread.sleep(5)
            it.size
        }
        var beforeMic: () -> Unit = {}
        var noMic = false

        /** Whether the provider takes the streams' sockets. */
        var connects = true

        /** A token whose grant is no stream the phone opens (another engine's). */
        var unusable = false

        /** The usage files of this phone, and the checkpoints' ticks (every 10 ms here). */
        val dir: File = Files.createTempDirectory("practice-usage").toFile()
        val ticks: ScheduledExecutorService = Executors.newSingleThreadScheduledExecutor()
        private val queue = UsageQueue(File(dir, "usage.json"))
        val checkpoints = StreamingCheckpoints(File(dir, "streaming.json"), queue)
        override val usage = LiveUsage(checkpoints, ticks = ticks, everyMs = 10)

        /** The reports queued, in order (API 2.0.0-bx: each under its token's grant). */
        val reports: List<UsageReport> get() = queue.all()

        override suspend fun token(language: String?, fallback: Boolean): SttTokenResponse {
            tokens += language
            fallbacks += fallback
            gate?.await()
            refuse?.let { throw it }
            if (queued.isNotEmpty()) throw queued.removeAt(0)
            val soniox = fallback
            // Each token its own grant (API 2.0.0-bx): the n-th token's is grant-n.
            val grantId = "grant-${tokens.size}"
            if (unusable) {
                return SttTokenResponse("azure_mai", "cloud", grants = listOf(Grant("me", "azure_speech_sdk")), grantId = grantId)
            }
            return SttTokenResponse(
                provider = if (soniox) "soniox" else "assemblyai",
                mode = "cloud",
                grants = listOf(
                    Grant("me", "websocket", protocol = if (soniox) "soniox_rt" else "assemblyai_v3", wsUrl = "wss://stt.example/x")
                ),
                grantId = grantId
            )
        }

        override fun stream(
            grant: Grant,
            onEvent: (SttEvent) -> Unit,
            onEnd: (SttCapacity.End) -> Unit,
            onNearEnd: () -> Unit
        ): PracticeMic.Stream = FakeStream(grant.protocol, connects).also {
            it.events = onEvent
            it.ends = onEnd
            it.nearEnd = onNearEnd
            streams += it
        }

        var now = 0L

        override fun plan() = SttCapacity.Plan(clock = { now })

        // A busy stream's new start runs here, at once, its wait noted.
        override fun later(ms: Long, work: () -> Unit) {
            waits += ms
            now += ms
            work()
        }

        override fun microphone(): PracticeMic.Microphone? {
            beforeMic()
            if (noMic) return null
            return FakeMic(reads).also { mics += it }
        }

        // Stopping runs here, at once.
        override fun background(work: () -> Unit) = work()
    }

    private val parts = Parts()

    @After
    fun clean() {
        parts.ticks.shutdownNow()
        parts.dir.deleteRecursively()
    }

    private val words = CopyOnWriteArrayList<PracticeMic.Words>()
    private val troubles = CopyOnWriteArrayList<PracticeMic.Trouble>()
    private val mic = PracticeMic("as-1", onWords = { words += it }, onTrouble = { troubles += it }, parts = parts)

    private fun waitFor(what: String, check: () -> Boolean) {
        val until = System.currentTimeMillis() + 3_000
        while (!check()) {
            if (System.currentTimeMillis() > until) throw AssertionError(what)
            Thread.sleep(5)
        }
    }

    @Test
    fun `a stop before the start opens nothing`() = runTest {
        mic.stop()
        assertFalse(mic.start())
        assertTrue("no token asked", parts.tokens.isEmpty())
        assertTrue(parts.streams.isEmpty())
        assertTrue(parts.mics.isEmpty())
        assertTrue(troubles.isEmpty())
    }

    @Test
    fun `a stop while the token comes opens no stream and says nothing`() = runTest {
        parts.gate = CompletableDeferred()
        val started = async { mic.start() }
        testScheduler.runCurrent()
        mic.stop()
        parts.gate!!.complete(Unit)
        assertFalse(started.await())
        assertTrue(parts.streams.isEmpty())
        assertTrue(parts.mics.isEmpty())
        assertTrue(troubles.isEmpty())
        // The token came all the same: 0 ms, so the server closes its grant at nothing (API 2.0.0-bx: that grant).
        val report = parts.reports.single()
        assertEquals(listOf("practice", "as-1", "grant-1"), listOf(report.useCase, report.sessionId, report.grantId))
        assertEquals(0L, report.streamedMs)
    }

    /** API 2.0.0-bx: a token none of whose streams the phone opens is settled at 0 ms under its grant. */
    @Test
    fun `a token with no stream the phone opens is settled at 0 ms, and practice says it is not set up`() = runTest {
        parts.unusable = true
        assertFalse(mic.start())
        assertEquals(listOf(PracticeMic.Trouble.NotSetUp), troubles.toList())
        val report = parts.reports.single()
        assertEquals(listOf("grant-1", "practice"), listOf(report.grantId, report.useCase))
        assertEquals(0L, report.streamedMs)
    }

    /**
     * API 2.0.0-bx: while a stream runs its report is checkpointed (the same report id, the time so far, its grant); the
     * stop queues the final report in its place. Each stream's report names its own token's grant.
     */
    @Test
    fun `a running stream is checkpointed under its grant, and its final report takes the checkpoint's place`() = runTest {
        assertTrue(mic.start())
        waitFor("the stream's time checkpointed") { parts.checkpoints.all().values.singleOrNull()?.streamedMs == 1_500L }
        val running = parts.checkpoints.all().values.single()
        assertEquals(listOf("grant-1", "practice", "as-1"), listOf(running.grantId, running.useCase, running.sessionId))
        assertTrue("nothing sent while it runs", parts.reports.isEmpty())

        assertTrue(mic.listenIn(PracticeMic.URDU))
        waitFor("the Urdu stream checkpointed") { parts.checkpoints.all().values.singleOrNull()?.grantId == "grant-2" }
        mic.stop()

        assertEquals(listOf("grant-1", "grant-2"), parts.reports.map { it.grantId })
        assertEquals("the first report has its checkpoint's id", running.reportId, parts.reports.first().reportId)
        assertEquals(listOf(1_500L, 1_500L), parts.reports.map { it.streamedMs })
        assertEquals(2, parts.reports.map { it.reportId }.toSet().size)
        Thread.sleep(50)
        assertTrue("no checkpoint left after the stop", parts.checkpoints.all().isEmpty())
    }

    @Test
    fun `a stream whose socket never opened reports 0 ms as practice, so its grant closes at nothing`() = runTest {
        parts.connects = false
        assertTrue(mic.start())
        mic.stop()
        val report = parts.reports.single()
        assertEquals(listOf("practice", "as-1", "assemblyai"), listOf(report.useCase, report.sessionId, report.provider))
        assertEquals(0L, report.streamedMs)
    }

    @Test
    fun `a stop while the microphone opens closes the stream and the microphone`() = runTest {
        parts.beforeMic = { mic.stop() }
        assertFalse(mic.start())
        val stream = parts.streams.single()
        assertTrue(stream.stopped)
        waitFor("the microphone is let go") { parts.mics.single().released }
        assertTrue(troubles.isEmpty())
        // Its time is reported once, as practice.
        assertEquals(1, parts.reports.size)
        assertEquals("practice", parts.reports.single().useCase)
    }

    @Test
    fun `say it in Urdu first opens the stream again in Urdu, then back, each stream's time reported`() = runTest {
        assertTrue(mic.start())
        waitFor("audio goes to the stream") { parts.streams.single().sent.isNotEmpty() }
        assertTrue(mic.listenIn(PracticeMic.URDU))
        assertEquals(listOf(null, "ur"), parts.tokens.toList())
        val (first, urdu) = parts.streams.toList()
        assertTrue("the old stream closed", first.stopped)
        assertTrue(urdu.started)
        assertEquals(PracticeMic.URDU, mic.language)
        waitFor("audio goes to the Urdu stream") { urdu.sent.isNotEmpty() }
        // The old stream's late words are not the answer.
        first.events(SttEvent.Final("late words", 0, 10))
        urdu.events(SttEvent.Final("Main designer hoon", 0, 900))
        assertEquals(listOf("Main designer hoon"), words.map { (it as PracticeMic.Words.Final).text })

        assertTrue(mic.listenIn(null))
        assertEquals(listOf(null, "ur", null), parts.tokens.toList())
        assertTrue(urdu.stopped)
        assertEquals(2, parts.reports.size)
        mic.stop()
        assertEquals(3, parts.reports.size)
        assertTrue(parts.reports.all { it.useCase == "practice" && it.sessionId == "as-1" })
    }

    @Test
    fun `a switch the server refuses stops the microphone, with its own words`() = runTest {
        assertTrue(mic.start())
        parts.refuse = ApiException(402, "Budget", code = "budget_exceeded")
        assertFalse(mic.listenIn(PracticeMic.URDU))
        assertEquals(listOf(PracticeMic.Trouble.Budget), troubles.toList())
        waitFor("the microphone stops") { parts.mics.single().released }
        assertTrue(parts.streams.single().stopped)
        assertFalse("nothing more opens", mic.listenIn(null))
    }

    @Test
    fun `a switch that takes over 10 s stops the microphone`() = runTest {
        assertTrue(mic.start())
        parts.gate = CompletableDeferred()
        assertFalse(mic.listenIn(PracticeMic.URDU))
        assertTrue(testScheduler.currentTime >= PracticeMic.SWITCH_MS)
        assertEquals(listOf(PracticeMic.Trouble.Unavailable), troubles.toList())
        waitFor("the microphone stops") { parts.mics.single().released }
        assertEquals("nothing streams", 1, parts.streams.size)
    }

    @Test
    fun `a microphone that fails says so and its stream closes`() = runTest {
        parts.reads = { -3 }
        assertTrue(mic.start())
        waitFor("said") { troubles.isNotEmpty() }
        assertEquals(listOf(PracticeMic.Trouble.NoMicrophone), troubles.toList())
        waitFor("closed") { parts.streams.single().stopped }
        waitFor("let go") { parts.mics.single().released }
    }

    @Test
    fun `no microphone at all is said, and the stream closes`() = runTest {
        parts.noMic = true
        assertFalse(mic.start())
        assertEquals(listOf(PracticeMic.Trouble.NoMicrophone), troubles.toList())
        assertTrue(parts.streams.single().stopped)
    }

    @Test
    fun `words heard while the phone reads the question are left out`() = runTest {
        assertTrue(mic.start())
        mic.hold(true)
        parts.streams.single().events(SttEvent.Partial("phone's own voice"))
        mic.hold(false)
        parts.streams.single().events(SttEvent.Partial("my answer"))
        assertEquals(listOf("my answer"), words.map { (it as PracticeMic.Words.Partial).text })
        mic.stop()
    }

    @Test
    fun `practice's own budget used up and a practice that ended are practice's words, never dictation's`() = runTest {
        parts.refuse = ApiException(402, "This month's Practice time is used up. It starts again next month.", code = "budget_exhausted")
        assertFalse(mic.start())
        assertEquals(listOf(PracticeMic.Trouble.PracticeBudget), troubles.toList())
        assertTrue(parts.mics.isEmpty())
        assertEquals(PracticeMic.Trouble.Ended, PracticeMic.troubleOf("session_ended"))
        assertEquals(PracticeMic.Trouble.Budget, PracticeMic.troubleOf("budget_exceeded"))
        assertEquals("practice", PracticeMic.USE_CASE)
    }

    // ---- CA-A9: a busy provider ---------------------------------------------------------------------------------------

    /**
     * A practice's stream AssemblyAI refuses as busy is never a trouble: it opens again on a new token after 2 and 4 s,
     * the audio the refused one held going first; after a refusal and its two retries the token asks for Soniox, and
     * each stream's time is reported as its own engine's.
     */
    @Test
    fun `a busy stream opens again on new tokens with its audio, then on Soniox, never a trouble`() = runTest {
        assertTrue(mic.start())
        repeat(3) { i ->
            val refused = parts.streams[i]
            refused.held = ByteArray(10 + i)
            refused.ends(SttCapacity.End.Busy)
            val next = parts.streams[i + 1]
            assertTrue("the refused one was handed over and closed", refused.handedOver && refused.stopped)
            assertEquals(listOf(10 + i), next.carried.map { it.size })
            assertTrue(next.started)
        }
        assertEquals(listOf(false, false, false, true), parts.fallbacks.toList())
        assertEquals(listOf(2_000L, 4_000L, 8_000L), parts.waits.toList())
        assertEquals("soniox_rt", parts.streams.last().protocol)
        assertEquals(emptyList<PracticeMic.Trouble>(), troubles.toList())

        // Its words are heard; a started stream clears the refusals.
        parts.streams.last().events(SttEvent.Started)
        parts.streams.last().events(SttEvent.Final("Salaam", 0, 400))
        assertEquals(listOf("Salaam"), words.map { (it as PracticeMic.Words.Final).text })
        mic.stop()
        assertEquals(listOf("assemblyai", "assemblyai", "assemblyai", "soniox"), parts.reports.map { it.provider })
        // A new start is a new token: each stream's period under its own token's grant (API 2.0.0-bx).
        assertEquals(listOf("grant-1", "grant-2", "grant-3", "grant-4"), parts.reports.map { it.grantId })
    }

    @Test
    fun `an older stream's busy end, or one after the stop, opens nothing`() = runTest {
        assertTrue(mic.start())
        val first = parts.streams.single()
        mic.stop()
        first.ends(SttCapacity.End.Busy)
        assertEquals(1, parts.streams.size)
        assertEquals(1, parts.tokens.size)
    }

    @Test
    fun `the server's queue is waited out as it says, never a trouble`() = runTest {
        parts.queued += ApiException(
            429,
            "Live captions are starting. Please wait a moment.",
            code = "streaming_busy",
            retryAfterSeconds = 3
        )
        assertTrue(mic.start())
        assertEquals(2, parts.tokens.size)
        assertEquals(emptyList<PracticeMic.Trouble>(), troubles.toList())
        mic.stop()
    }

    private fun finals() = words.filterIsInstance<PracticeMic.Words.Final>().map { it.text }

    private fun partials() = words.filterIsInstance<PracticeMic.Words.Partial>().map { it.text }

    /**
     * API 2.0.0-by: near its grant's end the stream hands over to the next token's (the same language, no Soniox) once that
     * one started. Until then every chunk goes to the old stream; from then on to the new one only, the old one's unsent
     * audio first. The old one stops only after the new one started, its last words still heard before the new one's,
     * and each stream reports under its own token's grant. Nothing is said.
     */
    @Test
    fun `near its grant's end a stream hands over to the next token's once it started, each chunk to one stream, nothing said`() = runTest {
        assertTrue(mic.start())
        val old = parts.streams.single()
        old.held = byteArrayOf(1, 2, 3)
        waitFor("audio to the stream") { old.sent.size >= 3 }
        old.nearEnd()
        waitFor("the next stream") { parts.streams.size == 2 }
        val next = parts.streams[1]
        assertTrue(next.started)
        assertEquals("the same language", listOf<String?>(null, null), parts.tokens.toList())
        assertEquals("no Soniox", listOf(false, false), parts.fallbacks.toList())
        val before = old.sent.size
        waitFor("more audio to the old stream while the new one opens") { old.sent.size >= before + 3 }
        assertTrue("nothing to the new stream before it started", next.sent.isEmpty())
        assertFalse(old.handedOver)
        assertFalse("the old one runs on", old.stopped)

        next.events(SttEvent.Started)
        assertTrue(old.handedOver)
        assertTrue("stopped once the new one started", old.stopped)
        assertEquals("the old one's unsent audio first", listOf(3), next.carried.map { it.size })
        val oldTotal = old.sent.size
        waitFor("audio to the new stream") { next.sent.size >= 3 }
        assertEquals("nothing more to the old one", oldTotal, old.sent.size)

        // The old stream's last words, then the new one's, in that order whatever order they came in. Its last turn was cut
        // by the switch: it is heard as one turn with the new stream's first, never as a finished turn alone.
        next.events(SttEvent.Partial("second"))
        next.events(SttEvent.Final("second", 0, 500))
        old.events(SttEvent.Final("first", 0, 500, cut = true))
        assertEquals(emptyList<String>(), finals())
        assertTrue("the old one is reported once it closed", parts.reports.isEmpty())
        old.closeNow()
        assertEquals(listOf("first second"), finals())
        assertEquals("the new stream's partial read on from the cut turn", listOf("first second"), partials())
        val joined = words.filterIsInstance<PracticeMic.Words.Final>().single()
        assertEquals("both parts' length", 1_000L, joined.endMs!! - joined.startMs!!)
        next.events(SttEvent.Final("third", 600, 900))
        assertEquals(listOf("first second", "third"), finals())
        assertEquals("a turn after it is as it came", PracticeMic.Words.Final("third", 600, 900), words.last())
        assertTrue("nothing said", troubles.isEmpty())
        assertTrue("no waits", parts.waits.isEmpty())

        assertEquals(listOf("grant-1"), parts.reports.map { it.grantId })
        waitFor("the new stream checkpointed under its own grant") {
            parts.checkpoints.all().values.singleOrNull()?.grantId == "grant-2"
        }
        mic.stop()
        waitFor("both reports") { parts.reports.size == 2 }
        assertEquals(listOf("grant-1", "grant-2"), parts.reports.map { it.grantId })
    }

    /** API 2.0.0-by: a turn the switch cut with nothing after it is heard as a finished turn when practice stops, once. */
    @Test
    fun `a turn the hand-over cut with no next turn is heard as a finished turn when practice stops, once`() = runTest {
        assertTrue(mic.start())
        val old = parts.streams.single()
        old.nearEnd()
        waitFor("the next stream") { parts.streams.size == 2 }
        val next = parts.streams[1]
        next.events(SttEvent.Started)
        old.events(SttEvent.Final("over to", 0, 400, cut = true))
        old.closeNow()
        assertEquals("held while the new stream may go on", emptyList<String>(), finals())
        mic.stop()
        assertEquals(listOf("over to"), finals())
        assertEquals(PracticeMic.Words.Final("over to", 0, 400), words.last())
        Thread.sleep(200)
        assertEquals("once", 1, finals().size)
    }

    /** A refused next token (too many live sessions) says nothing: the old stream runs to its end, as before; once a stream. */
    @Test
    fun `a refused next token leaves the old stream to its end with nothing said, and a stream hands over once`() = runTest {
        assertTrue(mic.start())
        val old = parts.streams.single()
        parts.refuse = ApiException(429, "Too many live sessions are open on your account.", code = "live_sessions_open")
        old.nearEnd()
        waitFor("the next token asked for") { parts.tokens.size == 2 }
        assertEquals("no new stream", 1, parts.streams.size)
        assertTrue("nothing said", troubles.isEmpty())
        assertFalse(old.handedOver)
        assertFalse(old.stopped)
        val before = old.sent.size
        waitFor("the audio still to the old stream") { old.sent.size >= before + 3 }

        old.nearEnd()
        assertEquals("once a stream", 2, parts.tokens.size)
        // Its end is as before: a dropped stream starts nothing and says nothing itself.
        old.ends(SttCapacity.End.Dropped)
        assertEquals(2, parts.tokens.size)
        assertTrue(troubles.isEmpty())
        assertTrue("no back-off", parts.waits.isEmpty())
        mic.stop()
    }

    @Test
    fun `a new stream that ends before it started is let go under its own grant, and the old one goes on`() = runTest {
        assertTrue(mic.start())
        val old = parts.streams.single()
        old.nearEnd()
        val next = parts.streams[1]
        next.ends(SttCapacity.End.Dropped)
        assertTrue(next.stopped)
        assertFalse(old.handedOver)
        assertEquals(listOf("grant-2"), parts.reports.map { it.grantId })
        next.events(SttEvent.Started)
        assertFalse("no switch once let go", old.handedOver)
        val before = old.sent.size
        waitFor("the audio still to the old stream") { old.sent.size >= before + 3 }
        assertTrue(troubles.isEmpty())
        mic.stop()
    }

    @Test
    fun `the old stream's end before the new one started lets the new one go, and that end is as before`() = runTest {
        assertTrue(mic.start())
        val old = parts.streams.single()
        old.nearEnd()
        val next = parts.streams[1]
        old.ends(SttCapacity.End.Dropped)
        assertTrue(next.stopped)
        assertEquals(listOf("grant-2"), parts.reports.map { it.grantId })
        next.events(SttEvent.Started)
        assertFalse(old.handedOver)
        assertEquals("no new start", 2, parts.tokens.size)
        assertTrue(troubles.isEmpty())
        mic.stop()
    }

    /**
     * API 2.0.0-by: a stream whose token ran out before it opened (a slow network) says nothing and opens again at once on
     * a new token, its audio carried, its grant settled at 0 ms. Once: the next one running out too is said as before.
     */
    @Test
    fun `a stream whose token ran out before it opened opens again at once on a new token, once, nothing said`() = runTest {
        assertTrue(mic.start())
        val first = parts.streams.single()
        first.held = byteArrayOf(9, 9)
        first.ranOut = true
        first.events(SttEvent.Error("connection failed"))
        first.ends(SttCapacity.End.Dropped)
        waitFor("a new stream") { parts.streams.size == 2 }
        val second = parts.streams[1]
        assertTrue(second.started)
        assertEquals("its audio carried", listOf(2), second.carried.map { it.size })
        assertTrue("nothing said", troubles.isEmpty())
        assertTrue("at once", parts.waits.isEmpty())
        val settled = parts.reports.single()
        assertEquals(listOf<Any?>("grant-1", 0L), listOf(settled.grantId, settled.streamedMs))

        second.ranOut = true
        second.events(SttEvent.Error("connection failed"))
        second.ends(SttCapacity.End.Dropped)
        assertEquals("the second time it is said", listOf(PracticeMic.Trouble.Unavailable), troubles.toList())
        assertEquals("no third token", 2, parts.tokens.size)
        mic.stop()
    }
}
