package com.echoledger.mobile.translate

import com.echoledger.mobile.data.LiveTranslateToken
import com.echoledger.mobile.data.LiveTranslation
import com.echoledger.mobile.net.StreamingCheckpoints
import com.echoledger.mobile.net.UsageQueue
import com.echoledger.mobile.testsupport.AppTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Live Translate's usage on the phone (API 2.0.0-bx): a stream's report is checkpointed under its key's grant while it
 * is open, its end queues the final report in the checkpoint's place, and a key no stream used is queued at 0 ms under
 * its own grant. The service and the Test translate preview both report here.
 */
class TranslateUsageReportsTest : AppTest() {
    private fun key(grantId: String) = LiveTranslateToken(
        provider = "soniox",
        apiKey = "temp:abc",
        expiresAt = "2099-01-01T00:00:00Z",
        websocketUrl = "wss://example.test/transcribe-websocket",
        model = "stt-rt-v6",
        translation = LiveTranslation("one_way", "en"),
        grantId = grantId
    )

    @Test
    fun `a stream is checkpointed under its key's grant, then reported in the checkpoint's place, and an unused key at 0 ms`() {
        var mode = TranslateMode.GAME
        val reports = TranslateUsageReports(app) { mode }

        val stream = reports.opened(key("grant-k1")) { 0L }
        val running = StreamingCheckpoints.of(app).all().values.single()
        assertEquals(listOf("grant-k1", "game_translate", "soniox"), listOf(running.grantId, running.useCase, running.provider))
        assertTrue(running.reportId.startsWith("lt-"))
        assertTrue("nothing queued while it runs", UsageQueue.of(app).all().isEmpty())

        stream.closed(42_000)
        mode = TranslateMode.WATCH
        reports.unused(key("grant-k2"))

        val queued = UsageQueue.of(app).all()
        assertEquals(listOf(running.reportId to 42_000L, queued[1].reportId to 0L), queued.map { it.reportId to it.streamedMs })
        assertEquals(listOf("grant-k1", "grant-k2"), queued.map { it.grantId })
        assertEquals(listOf("game_translate", "watch_translate"), queued.map { it.useCase })
        assertTrue("no checkpoint left", StreamingCheckpoints.of(app).all().isEmpty())
        assertEquals("the month's own Live Translate time counts the stream", 42_000L, TranslateUsage(app).ms(TranslateMode.GAME))
    }
}
