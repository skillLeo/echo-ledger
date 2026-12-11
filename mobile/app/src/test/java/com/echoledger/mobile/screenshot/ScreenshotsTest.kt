package com.echoledger.mobile.screenshot

import java.nio.ByteBuffer
import java.time.ZoneId
import java.time.ZonedDateTime
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** Take a screenshot's pure parts: the file name, the row-padding copy and where a picture sits in the recording. */
class ScreenshotsTest {
    @Test
    fun `the file name is the phone's own screenshot pattern with EchoLedger at the end, in local time`() {
        val karachi = ZoneId.of("Asia/Karachi")
        val at = ZonedDateTime.of(2026, 12, 11, 14, 30, 5, 0, karachi).toInstant().toEpochMilli()

        assertEquals("Screenshot_20261211-143005_EchoLedger.png", Screenshots.fileName(at, karachi))
        assertEquals("Screenshot_20261211-093005_EchoLedger.png", Screenshots.fileName(at, ZoneId.of("UTC")))
        // Single-digit parts keep their zeros, and the hour is on the 24-hour clock.
        val morning = ZonedDateTime.of(2027, 1, 2, 3, 4, 5, 0, karachi).toInstant().toEpochMilli()
        assertEquals("Screenshot_20270102-030405_EchoLedger.png", Screenshots.fileName(morning, karachi))
    }

    /** A plane of [width] × [height] RGBA pixels whose rows are [rowStride] bytes; padding bytes are 0x7F. */
    private fun plane(width: Int, height: Int, rowStride: Int, lastRowShort: Boolean = false): Pair<ByteArray, ByteArray> {
        val size = if (lastRowShort) rowStride * (height - 1) + width * 4 else rowStride * height
        val padded = ByteArray(size) { 0x7F }
        val pixels = ByteArray(width * height * 4)
        for (y in 0 until height) {
            for (x in 0 until width * 4) {
                val v = (y * 31 + x).toByte()
                padded[y * rowStride + x] = v
                pixels[y * width * 4 + x] = v
            }
        }
        return padded to pixels
    }

    @Test
    fun `padded rows are copied without their padding`() {
        val (padded, pixels) = plane(width = 3, height = 4, rowStride = 16)

        assertArrayEquals(pixels, Screenshots.packRows(ByteBuffer.wrap(padded), 3, 4, pixelStride = 4, rowStride = 16))
    }

    @Test
    fun `rows without padding are copied as they are`() {
        val (padded, pixels) = plane(width = 5, height = 2, rowStride = 20)

        assertArrayEquals(pixels, Screenshots.packRows(ByteBuffer.wrap(padded), 5, 2, pixelStride = 4, rowStride = 20))
    }

    @Test
    fun `a last row that stops at its last pixel is enough`() {
        val (padded, pixels) = plane(width = 3, height = 3, rowStride = 24, lastRowShort = true)

        assertArrayEquals(pixels, Screenshots.packRows(ByteBuffer.wrap(padded), 3, 3, pixelStride = 4, rowStride = 24))
    }

    @Test
    fun `the copy starts where the buffer stands and leaves it there`() {
        val (padded, pixels) = plane(width = 2, height = 2, rowStride = 12)
        val buffer = ByteBuffer.allocate(padded.size + 5)
        buffer.position(5)
        buffer.put(padded)
        buffer.position(5)

        assertArrayEquals(pixels, Screenshots.packRows(buffer, 2, 2, pixelStride = 4, rowStride = 12))
        assertEquals(5, buffer.position())
    }

    @Test
    fun `a plane that is not four bytes a pixel, too short or narrower than its pixels gives nothing`() {
        val (padded, _) = plane(width = 3, height = 4, rowStride = 16)

        assertNull(Screenshots.packRows(ByteBuffer.wrap(padded), 3, 4, pixelStride = 2, rowStride = 16))
        assertNull(Screenshots.packRows(ByteBuffer.wrap(padded.copyOf(padded.size - 13)), 3, 4, pixelStride = 4, rowStride = 16))
        assertNull(Screenshots.packRows(ByteBuffer.wrap(padded), 5, 4, pixelStride = 4, rowStride = 16))
        assertNull(Screenshots.packRows(ByteBuffer.wrap(padded), 0, 4, pixelStride = 4, rowStride = 16))
    }

    @Test
    fun `a picture sits in the recording where it was asked, plus the time the dialog took`() {
        val request = Screenshots.Request("rec-1", offsetMs = 90_000, askedAtMs = 1_000_000)

        assertEquals(94_500, request.offsetAt(1_004_500))
        assertEquals("never before it was asked", 90_000, request.offsetAt(999_000))
    }

    @Test
    fun `the outcome is read back from its wire name`() {
        Screenshots.Outcome.entries.forEach { assertEquals(it, Screenshots.Outcome.of(it.wire)) }
        assertNull(Screenshots.Outcome.of("maybe"))
        assertNull(Screenshots.Outcome.of(null))
    }
}
