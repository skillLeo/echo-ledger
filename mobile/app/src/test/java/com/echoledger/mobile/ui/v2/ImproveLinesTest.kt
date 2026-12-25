package com.echoledger.mobile.ui.v2

import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.ImproveAnswer
import com.echoledger.mobile.data.ImproveJobDto
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.ui.v2.library.ImproveLines
import com.echoledger.mobile.ui.v2.library.ImproveLines.Line
import com.echoledger.mobile.ui.v2.library.ImproveTracker
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** Which Improve line the recording page shows (RTX-01), case by case. */
class ImproveLinesTest {
    private val now = java.time.OffsetDateTime.parse("2026-12-11T12:00:00+00:00").toInstant().toEpochMilli()

    private fun job(
        status: String,
        progress: Int = 0,
        endedMinutesAgo: Long? = null,
        error: String? = null,
        previous: String? = "01JPREV"
    ) = ImproveJobDto(
        id = "01JIMPROVE000000000000000A",
        sessionId = "01JSESSION000000000000000A",
        status = status,
        progress = progress,
        transcriptId = "01JRUN",
        previousTranscriptId = previous,
        errorCode = error,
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
        assertEquals(Line.Failed(), ImproveLines.of(job("failed", endedMinutesAgo = 5), quick = true, watched = false, nowMs = now))
        assertEquals(Line.Failed(), ImproveLines.of(job("failed"), quick = true, watched = true, nowMs = now))
        assertEquals(Line.Quick, ImproveLines.of(job("failed", endedMinutesAgo = 3 * 24 * 60), quick = true, watched = false, nowMs = now))
    }

    @Test
    fun `better transcript ready is said only over the better transcript`() {
        val done = job("done", 100)
        assertEquals(Line.Done, ImproveLines.of(done, quick = false, watched = true, nowMs = now, shownId = "01JRUN"))
        // Use this version back to the one it replaced, the previous version, or the page not having read it yet.
        assertNull(ImproveLines.of(done, quick = true, watched = true, nowMs = now, shownId = "01JPREV"))
        assertNull(ImproveLines.of(done, quick = false, watched = true, nowMs = now, shownId = null))
    }

    @Test
    fun `a job the server names is newer only when it started later, and a refusal made here is newest`() {
        val older = job("done").copy(id = "01jimprove000000000000000a")
        val newer = job("running").copy(id = "01JIMPROVE000000000000000B")
        assertEquals(true, ImproveTracker.newer(newer, older))
        assertEquals(false, ImproveTracker.newer(older, newer))
        assertEquals(false, ImproveTracker.newer(older, older))
        assertEquals(true, ImproveTracker.newer(older, null))
        assertEquals(false, ImproveTracker.newer(newer, job("failed").copy(id = "")))
        // A refusal made here has a made-up id ("start-1"): the server's answers never replace it, nor it them.
        val refused = job("failed").copy(id = ImproveTracker.REFUSED + "1")
        assertEquals(false, ImproveTracker.newer(newer, refused))
        assertEquals(false, ImproveTracker.newer(refused, older))
    }

    @Test
    fun `cancelled goes back to the offer`() {
        assertEquals(Line.Quick, ImproveLines.of(job("cancelled", 35, endedMinutesAgo = 0), quick = true, watched = true, nowMs = now))
    }

    @Test
    fun `the run that is the only transcript cannot be cancelled`() {
        assertEquals(Line.Running(35, cancellable = false), ImproveLines.of(job("running", 35, previous = null), false, false, now))
        assertEquals(Line.Running(35, cancellable = true), ImproveLines.of(job("running", 35), false, false, now))
    }

    @Test
    fun `a failure carries its reason, and Try again is offered unless there is nothing to transcribe`() {
        assertEquals(Line.Failed("budget_exceeded"), ImproveLines.of(job("failed", error = "budget_exceeded"), true, true, now))
        assertEquals(true, ImproveLines.retryable("budget_exceeded"))
        assertEquals(true, ImproveLines.retryable(null))
        assertEquals(false, ImproveLines.retryable("no_audio"))
        assertEquals(false, ImproveLines.retryable("recording_missing"))
        assertEquals(false, ImproveLines.retryable("improved_often"))
    }

    @Test
    fun `a refusal reads as its code, a lost connection as offline, anything else as unknown`() {
        assertEquals("busy", ImproveTracker.codeOf(ApiException(409, "busy", code = "busy")))
        assertEquals(ImproveTracker.UNKNOWN, ImproveTracker.codeOf(ApiException(500, "Server Error")))
        assertEquals(ImproveTracker.OFFLINE, ImproveTracker.codeOf(java.net.ConnectException("Connection refused")))
        assertEquals(ImproveTracker.UNKNOWN, ImproveTracker.codeOf(IllegalArgumentException("bad")))
    }

    @Test
    fun `the improve answer reads an unbilled job and an engine without speakers (2_0_0-ac)`() {
        val answer = ApiJson.decodeFromString(
            ImproveAnswer.serializer(),
            """{"job":{"id":"01JIMPROVE000000000000000A","session_id":"01JSESSION000000000000000A","status":"running",
            "progress":10,"language":"ur","speakers":null,"minutes":null},"estimate_minutes":null,"speakers_supported":false}"""
        )
        assertNull(answer.job?.minutes)
        assertNull(answer.estimateMinutes)
        assertEquals(false, answer.speakersSupported)
        val bare = ApiJson.decodeFromString(ImproveAnswer.serializer(), """{"job":null}""")
        assertNull(bare.job)
        assertEquals(true, bare.speakersSupported)
    }
}
