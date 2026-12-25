package com.echoledger.mobile.madad.ear

import com.echoledger.mobile.net.LiveUsage
import com.echoledger.mobile.net.StreamingCheckpoints
import com.echoledger.mobile.net.UsageQueue
import java.io.File
import java.nio.file.Files
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** What the ear's streams cost, in the reports of today's captions. */
class EarUsageTest {
    private val folder = Files.createTempDirectory("ear-usage").toFile()
    private val queue = UsageQueue(File(folder, "usage.json"))
    private val usage = ReportedUsage(
        LiveUsage(StreamingCheckpoints(File(folder, "streaming.json"), queue), ticks = null)
    ) { "s_1" }

    @After
    fun clean() {
        folder.deleteRecursively()
    }

    @Test
    fun `both streams of a ticket are one report under its grant, once they have ended`() {
        var ms = 0L
        val ended = usage.opened(ticket("g_1")) { EarUse(streams = 2, streamedMs = ms) }
        ms = 61_000
        assertTrue("not while they run", queue.all().isEmpty())
        ended()
        ended()
        val report = queue.all().single()
        assertEquals("g_1" to "s_1", report.grantId to report.sessionId)
        assertEquals("live_captions" to "soniox", report.useCase to report.provider)
        assertEquals(2 to 61_000L, report.channels to report.streamedMs)
    }

    @Test
    fun `a ticket nobody used is closed at nothing`() {
        usage.unused(ticket("g_2"))
        assertEquals("g_2" to 0L, queue.all().single().let { it.grantId to it.streamedMs })
        // On-device captions have no grant: there is nothing to close.
        usage.unused(ticket(null, mode = "local"))
        assertEquals(1, queue.all().size)
    }
}
