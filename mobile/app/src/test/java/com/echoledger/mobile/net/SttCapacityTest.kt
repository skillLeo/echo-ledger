package com.echoledger.mobile.net

import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Speech starts on launch day (CA-A9, API 2.0.0-ba), as the desktop's `one_stream`: a busy provider is waited out, never
 * a failure; after a refusal and its two retries the token asks for Soniox, within 2 minutes of the refused start.
 */
class SttCapacityTest {
    private var now = 0L
    private fun plan() = SttCapacity.Plan(clock = { now })

    @Test
    fun `before the first start a busy refusal waits 2, 4, 8 and then 15 s, as long as it takes`() {
        val plan = plan()
        plan.granted("assemblyai")
        assertEquals(listOf(2_000L, 4_000L, 8_000L, 15_000L, 15_000L), List(5) { plan.refused() })
        assertTrue(plan.busy())
    }

    @Test
    fun `after a refusal and its two retries the next token asks for Soniox, only within 2 minutes of the refused start`() {
        val plan = plan()
        plan.granted("assemblyai")
        plan.refused()
        assertFalse("one refusal", plan.fallback())
        now += 2_000
        plan.granted("assemblyai")
        plan.refused()
        assertFalse("its first retry", plan.fallback())
        now += 4_000
        plan.granted("assemblyai")
        plan.refused()
        assertTrue("its second retry refused too", plan.fallback())

        now += SttCapacity.FALLBACK_WITHIN_MS + 1
        assertFalse("the server takes the ask only within 2 minutes of that start", plan.fallback())
    }

    @Test
    fun `a Soniox start counts no new window, and a busy Soniox keeps the ask while its AssemblyAI start is recent`() {
        val plan = plan()
        repeat(3) {
            plan.granted("assemblyai")
            plan.refused()
        }
        plan.granted("soniox")
        now += 10_000
        plan.refused()
        assertTrue(plan.fallback())
    }

    @Test
    fun `a stream that started clears the refusals, and a busy one then reconnects after 5, 15, 30 and 60 s`() {
        val plan = plan()
        repeat(3) {
            plan.granted("assemblyai")
            plan.refused()
        }
        plan.started()
        assertFalse(plan.busy())
        assertFalse(plan.fallback())
        assertEquals(listOf(5_000L, 15_000L, 30_000L, 60_000L, 60_000L), List(5) { plan.refused() })
    }

    @Test
    fun `how a stream ended, as the desktop reads it`() {
        assertEquals(SttCapacity.End.Busy, SttCapacity.endOf(1008, "Unauthorized Connection: Too many concurrent sessions"))
        assertEquals(SttCapacity.End.Busy, SttCapacity.endOf(null, SttCapacity.sonioxError(429, "Too many requests.")))
        assertEquals(SttCapacity.End.Busy, SttCapacity.endOf(null, SttCapacity.sonioxError(503, "Unavailable.")))
        assertEquals(SttCapacity.End.Refused, SttCapacity.endOf(null, SttCapacity.sonioxError(401, "Invalid API key.")))
        assertEquals(SttCapacity.End.Refused, SttCapacity.endOf(1008, "Insufficient funds"))
        assertEquals(SttCapacity.End.Dropped, SttCapacity.endOf(null, SttCapacity.sonioxError(408, "Request timeout.")))
        assertEquals(SttCapacity.End.Dropped, SttCapacity.endOf(3005, "Unauthorized Connection: Signature has expired"))
        assertEquals(SttCapacity.End.Dropped, SttCapacity.endOf(1000, ""))
        assertEquals(408, SttCapacity.sonioxCode(SttCapacity.sonioxError(408, "x")))
    }

    @Test
    fun `the server's queue is waited out as it says, retry_after_ms before Retry-After, between a second and a minute`() {
        fun busy(seconds: Long?, ms: Long?) = ApiException(
            429,
            "Live captions are starting. Please wait a moment.",
            "streaming_busy",
            retryAfterSeconds = seconds,
            body = buildJsonObject { ms?.let { put("retry_after_ms", JsonPrimitive(it)) } }
        )
        assertEquals(4_500L, SttCapacity.queueWaitMs(busy(5, 4_500)))
        assertEquals(5_000L, SttCapacity.queueWaitMs(busy(5, null)))
        assertEquals(2_000L, SttCapacity.queueWaitMs(busy(null, null)))
        assertEquals(1_000L, SttCapacity.queueWaitMs(busy(null, 120)))
        assertEquals(60_000L, SttCapacity.queueWaitMs(busy(600, null)))
    }
}
