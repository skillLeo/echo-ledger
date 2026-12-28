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

        /** The server has another engine; who was named as full, a token at a time. */
        var otherEngine: Boolean? = null
        val refused = CopyOnWriteArrayList<String?>()

        override suspend fun token(language: String?, fallback: Boolean, refusedBy: String?): SttTokenResponse {
            refused += refusedBy
            return token(language, fallback).copy(otherEngine = otherEngine)
        }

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

        override fun stream(grant: Grant, onEvent: (SttEvent) -> Unit, onEnd: (SttCapacity.End) -> Unit): PracticeMic.Stream =
            FakeStream(grant.protocol, connects).also {
                it.events = onEvent
                it.ends = onEnd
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

    @Test
    fun `no engine with room is waited out as the server says too`() = runTest {
        parts.queued += ApiException(429, "Every engine is full.", code = "engines_full", retryAfterSeconds = 3)
        assertTrue(mic.start())
        assertEquals(2, parts.tokens.size)
        assertEquals(emptyList<PracticeMic.Trouble>(), troubles.toList())
        mic.stop()
    }

    @Test
    fun `a full engine is named and another one takes over at once`() = runTest {
        parts.otherEngine = true
        assertTrue(mic.start())
        parts.streams.single().ends(SttCapacity.End.Busy)
        assertEquals("at once", listOf(0L), parts.waits.toList())
        assertEquals(2, parts.streams.size)
        assertEquals(listOf(null, "assemblyai"), parts.refused.toList())
        assertEquals("the server chooses", listOf(false, false), parts.fallbacks.toList())
        mic.stop()
    }
}
