package com.echoledger.mobile.ui.v2

import com.echoledger.mobile.data.ImproveJobDto
import com.echoledger.mobile.ui.v2.library.ImproveLines
import com.echoledger.mobile.ui.v2.library.ImproveLines.Line
import com.echoledger.mobile.ui.v2.library.improveMinutes
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** Which Improve line the recording page shows (RTX-01), case by case. */
class ImproveLinesTest {
    private val now = java.time.OffsetDateTime.parse("2026-12-11T12:00:00+00:00").toInstant().toEpochMilli()

    private fun job(status: String, progress: Int = 0, endedMinutesAgo: Long? = null) = ImproveJobDto(
        id = "01JIMPROVE000000000000000A",
        sessionId = "01JSESSION000000000000000A",
        status = status,
        progress = progress,
        finishedAt = endedMinutesAgo?.let { java.time.Instant.ofEpochMilli(now - it * 60_000).toString() }
    )

    @Test
    fun `a quick transcript offers Improve and a good one says nothing`() {
        assertEquals(Line.Quick, ImproveLines.of(null, quick = true, watched = false, nowMs = now))
        assertNull(ImproveLines.of(null, quick = false, watched = false, nowMs = now))
    }

    @Test
    fun `waiting and running show how far it is, never 100 before it is done`() {
        assertEquals(Line.Running(0), ImproveLines.of(job("waiting"), quick = true, watched = false, nowMs = now))
        assertEquals(Line.Running(35), ImproveLines.of(job("running", 35), quick = false, watched = false, nowMs = now))
        assertEquals(Line.Running(99), ImproveLines.of(job("running", 100), quick = true, watched = true, nowMs = now))
    }

    @Test
    fun `done says the better transcript is ready while the page watched it or just after`() {
        assertEquals(Line.Done, ImproveLines.of(job("done", 100, endedMinutesAgo = 120), quick = false, watched = true, nowMs = now))
        assertEquals(Line.Done, ImproveLines.of(job("done", 100, endedMinutesAgo = 2), quick = false, watched = false, nowMs = now))
        assertNull("long ago: the transcript speaks for itself", ImproveLines.of(job("done", 100, endedMinutesAgo = 60), false, false, now))
    }

    @Test
    fun `a failure is never silent, and the quick offer comes back once it is old`() {
        assertEquals(Line.Failed, ImproveLines.of(job("failed", endedMinutesAgo = 5), quick = true, watched = false, nowMs = now))
        assertEquals(Line.Failed, ImproveLines.of(job("failed"), quick = true, watched = true, nowMs = now))
        assertEquals(Line.Quick, ImproveLines.of(job("failed", endedMinutesAgo = 3 * 24 * 60), quick = true, watched = false, nowMs = now))
    }

    @Test
    fun `cancelled goes back to the offer`() {
        assertEquals(Line.Quick, ImproveLines.of(job("cancelled", 35, endedMinutesAgo = 0), quick = true, watched = true, nowMs = now))
    }

    @Test
    fun `the plan minutes are the length rounded up, at least one`() {
        assertEquals(1, improveMinutes(null))
        assertEquals(1, improveMinutes(20_000))
        assertEquals(1, improveMinutes(60_000))
        assertEquals(2, improveMinutes(60_001))
        assertEquals(24, improveMinutes(23 * 60_000L + 30_000))
    }
}
