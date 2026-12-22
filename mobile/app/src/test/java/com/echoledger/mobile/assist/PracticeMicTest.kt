package com.echoledger.mobile.assist

import com.echoledger.mobile.data.Grant
import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.data.UsageReport
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.SttEvent
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.async
import kotlinx.coroutines.test.runTest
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
    private class FakeStream : PracticeMic.Stream {
        @Volatile var started = false

        @Volatile var stopped = false
        val sent = CopyOnWriteArrayList<Int>()
        lateinit var events: (SttEvent) -> Unit

        override fun start() {
            started = true
        }

        override fun send(pcm: ByteArray) {
            sent += pcm.size
        }

        override fun stop() {
            stopped = true
        }

        override fun opened(): Boolean = started

        override fun streamedMs(): Long = 1_500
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
        var gate: CompletableDeferred<Unit>? = null
        var refuse: Throwable? = null
        val streams = CopyOnWriteArrayList<FakeStream>()
        val mics = CopyOnWriteArrayList<FakeMic>()
        var reads: (ShortArray) -> Int = {
            Thread.sleep(5)
            it.size
        }
        var beforeMic: () -> Unit = {}
        var noMic = false
        val reports = CopyOnWriteArrayList<UsageReport>()

        override suspend fun token(language: String?): SttTokenResponse {
            tokens += language
            gate?.await()
            refuse?.let { throw it }
            return SttTokenResponse(
                provider = "assemblyai",
                mode = "cloud",
                grants = listOf(Grant("me", "websocket", protocol = "assemblyai_v3", wsUrl = "wss://stt.example/x"))
            )
        }

        override fun stream(grant: Grant, onEvent: (SttEvent) -> Unit): PracticeMic.Stream = FakeStream().also {
            it.events = onEvent
            streams += it
        }

        override fun microphone(): PracticeMic.Microphone? {
            beforeMic()
            if (noMic) return null
            return FakeMic(reads).also { mics += it }
        }

        override fun report(usage: UsageReport) {
            reports += usage
        }

        // Stopping runs here, at once.
        override fun background(work: () -> Unit) = work()
    }

    private val parts = Parts()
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
}
