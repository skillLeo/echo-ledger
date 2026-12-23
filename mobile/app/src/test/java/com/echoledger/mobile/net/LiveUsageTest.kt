package com.echoledger.mobile.net

import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.LiveTranslateToken
import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.data.UsageReport
import java.io.File
import java.nio.file.Files
import java.util.concurrent.Executors
import java.util.concurrent.atomic.AtomicLong
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Live streams' usage (API 2.0.0-bx): a running stream's report is checkpointed next to the usage queue, its end queues
 * the final report and drops the checkpoint in one step, and the app's next start queues what a crash left, under the
 * same report id, never twice.
 */
class LiveUsageTest {
    private val dir: File = Files.createTempDirectory("live-usage").toFile()
    private val queueFile = File(dir, "usage.json")
    private val checkpointFile = File(dir, "streaming.json")
    private var queuedTimes = 0

    @After
    fun clean() {
        dir.deleteRecursively()
    }

    private fun queue() = UsageQueue(queueFile)

    private fun checkpoints() = StreamingCheckpoints(checkpointFile, queue())

    /** A new process over the same files: nothing of the last one's runs is known. */
    private fun process() = LiveUsage(checkpoints(), queued = { queuedTimes++ }, ticks = null)

    private val streamed = AtomicLong(0)
    private var clock = 0

    private fun report(id: String, grantId: String? = GRANT) = UsageReport(
        reportId = id,
        useCase = "dictation",
        provider = "assemblyai",
        streamedMs = streamed.get(),
        channels = 1,
        endedAt = "2026-12-23T10:00:%02dZ".format(clock),
        grantId = grantId
    )

    @Test
    fun `a running stream is checkpointed at once and as it goes, under the report id its final report will have`() {
        val usage = process()
        val run = usage.start { id -> report(id) }

        val first = checkpoints().all().values.single()
        assertEquals(run.reportId, first.reportId)
        assertEquals(0L, first.streamedMs)
        assertEquals(GRANT, first.grantId)
        assertTrue("nothing is sent while it runs", queue().all().isEmpty())

        streamed.set(30_000)
        clock = 30
        run.checkpoint()
        val second = checkpoints().all()
        assertEquals("one checkpoint a stream, replaced", listOf(run.reportId), second.keys.toList())
        assertEquals(30_000L, second.getValue(run.reportId).streamedMs)
        assertEquals("2026-12-23T10:00:30Z", second.getValue(run.reportId).endedAt)
    }

    @Test
    fun `a normal end queues the final report and drops its checkpoint in one step, once`() {
        val usage = process()
        val run = usage.start { id -> report(id) }
        streamed.set(30_000)
        run.checkpoint()
        streamed.set(47_000)

        assertTrue(run.end())

        assertEquals(emptyMap<String, UsageReport>(), checkpoints().all())
        val sent = queue().all().single()
        assertEquals(run.reportId, sent.reportId)
        assertEquals(47_000L, sent.streamedMs)
        assertEquals(GRANT, sent.grantId)
        assertEquals("the worker is started", 1, queuedTimes)
        // A second end, and a checkpoint after the end (a tick that was under way), change nothing.
        assertFalse(run.end())
        run.checkpoint()
        assertEquals(emptyMap<String, UsageReport>(), checkpoints().all())
        assertEquals(1, queue().all().size)
        // The next start finds nothing to recover.
        assertEquals(emptyList<UsageReport>(), process().recover())
    }

    @Test
    fun `a run a crash ended is queued at the next start as last checkpointed, and only once`() {
        val crashed = process()
        val run = crashed.start { id -> report(id) }
        streamed.set(60_000)
        clock = 41
        run.checkpoint()
        streamed.set(75_000) // streamed after the last checkpoint: lost with the crash

        val next = process()
        val moved = next.recover()

        assertEquals(listOf(run.reportId), moved.map { it.reportId })
        val sent = queue().all().single()
        assertEquals(run.reportId, sent.reportId)
        assertEquals(60_000L, sent.streamedMs)
        assertEquals("ended when it was last saved", "2026-12-23T10:00:41Z", sent.endedAt)
        assertEquals(GRANT, sent.grantId)
        assertEquals(emptyMap<String, UsageReport>(), checkpoints().all())
        assertEquals(1, queuedTimes)
        // Started again: nothing more.
        assertEquals(emptyList<UsageReport>(), process().recover())
        assertEquals(1, queue().all().size)
    }

    @Test
    fun `the start never takes a stream of its own process that is running`() {
        val usage = process()
        val running = usage.start { id -> report(id) }

        assertEquals(emptyList<UsageReport>(), usage.recover())
        assertEquals(setOf(running.reportId), checkpoints().all().keys)
        assertEquals(setOf(running.reportId), usage.running())

        streamed.set(12_000)
        running.end()
        assertEquals(listOf(running.reportId to 12_000L), queue().all().map { it.reportId to it.streamedMs })
        assertEquals(emptySet<String>(), usage.running())
    }

    @Test
    fun `a checkpoint is never sent twice under different report ids`() {
        // The final report was queued, and the app ended before its checkpoint was dropped.
        streamed.set(20_000)
        checkpoints().save(report("rep-crash-between"))
        streamed.set(25_000)
        queue().add(report("rep-crash-between"))

        assertEquals(emptyList<UsageReport>(), process().recover())

        val queued = queue().all()
        assertEquals(listOf("rep-crash-between"), queued.map { it.reportId })
        assertEquals("the final report stays", 25_000L, queued.single().streamedMs)
        assertEquals(emptyMap<String, UsageReport>(), checkpoints().all())

        // A report queued again with its id takes the first one's place.
        queue().add(report("rep-crash-between").copy(streamedMs = 26_000))
        assertEquals(listOf(26_000L), queue().all().map { it.streamedMs })
    }

    @Test
    fun `a report no stream ran for is queued at once and takes any checkpoint of its id with it`() {
        val usage = process()
        checkpoints().save(report("rep-left"))

        usage.report(report("rep-unused").copy(streamedMs = 0))
        usage.report(report("rep-left"))

        assertEquals(listOf("rep-unused", "rep-left"), queue().all().map { it.reportId })
        assertEquals(emptyMap<String, UsageReport>(), checkpoints().all())
        assertEquals(2, queuedTimes)
    }

    @Test
    fun `while a stream runs its checkpoint is saved again every period, and none is left after its end`() {
        val ticks = Executors.newSingleThreadScheduledExecutor()
        try {
            val usage = LiveUsage(checkpoints(), ticks = ticks, everyMs = 20)
            val run = usage.start { id -> report(id) }
            streamed.set(5_000)
            val until = System.currentTimeMillis() + 5_000
            while (checkpoints().all()[run.reportId]?.streamedMs != 5_000L) {
                assertTrue("a tick saved it", System.currentTimeMillis() < until)
                Thread.sleep(10)
            }
            streamed.set(9_000)
            run.end()
            Thread.sleep(100)
            assertEquals(emptyMap<String, UsageReport>(), checkpoints().all())
            assertEquals(listOf(9_000L), queue().all().map { it.streamedMs })
        } finally {
            ticks.shutdownNow()
        }
    }

    @Test
    fun `a report names its grant only when its token had one, so an older server sees no new field`() {
        val named = ApiJson.encodeToString(UsageReport.serializer(), report("rep-named"))
        val unnamed = ApiJson.encodeToString(UsageReport.serializer(), report("rep-unnamed", grantId = null))

        assertTrue(named, named.contains("\"grant_id\":\"$GRANT\""))
        assertFalse(unnamed, unnamed.contains("grant_id"))
        // And a queue written before 2.0.0-bx reads with no grant.
        queueFile.writeText(
            """[{"report_id":"rep-old-1","use_case":"live_captions","provider":"assemblyai","streamed_ms":1,"channels":2}]"""
        )
        assertNull(queue().all().single().grantId)
    }

    @Test
    fun `a report goes only with the pairing that got its token, and one kept before accounts were kept goes with any`() {
        val a = com.echoledger.mobile.data.UsageAccount.of("https://a.example/", "01JDEVICE0000000000000000A")
        val b = com.echoledger.mobile.data.UsageAccount.of("https://a.example", "01JDEVICE0000000000000000B")
        val other = com.echoledger.mobile.data.UsageAccount.of("https://b.example", "01JDEVICE0000000000000000A")
        val mine = report("rep-a").copy(account = a)

        assertTrue(mine.goesWith(com.echoledger.mobile.data.UsageAccount.of("HTTPS://A.EXAMPLE", "01JDEVICE0000000000000000A")))
        assertFalse("another person on the same server", mine.goesWith(b))
        assertFalse("another server", mine.goesWith(other))
        assertFalse("signed out", mine.goesWith(null))
        assertTrue(report("rep-old").goesWith(b))
        assertNull("not paired", com.echoledger.mobile.data.UsageAccount.of(null, "01JDEVICE0000000000000000A"))
        // Kept with the checkpoint and with what the next start queues from it.
        val usage = process()
        val run = usage.start { id -> report(id).copy(account = a) }
        assertEquals(a, checkpoints().all().getValue(run.reportId).account)
        assertEquals(a, process().recover().single().account)
        assertEquals(a, queue().all().single().account)
    }

    @Test
    fun `both token answers give their grant, and an older server's none`() {
        val stt = ApiJson.decodeFromString(
            SttTokenResponse.serializer(),
            """{"provider":"assemblyai","mode":"cloud","grants":[],"grant_id":"$GRANT"}"""
        )
        val old = ApiJson.decodeFromString(SttTokenResponse.serializer(), """{"provider":"assemblyai","mode":"cloud","grants":[]}""")
        val translate = ApiJson.decodeFromString(
            LiveTranslateToken.serializer(),
            """{"provider":"soniox","api_key":"temp:x","expires_at":"2026-12-23T10:10:00Z","websocket_url":"wss://x",""" +
                """"model":"m","translation":{"type":"one_way","target_language":"en"},"grant_id":"$GRANT"}"""
        )

        assertEquals(GRANT, stt.grantId)
        assertNull(old.grantId)
        assertEquals(GRANT, translate.grantId)
    }

    private companion object {
        const val GRANT = "01kxsamplegrant0000000000a"
    }
}
