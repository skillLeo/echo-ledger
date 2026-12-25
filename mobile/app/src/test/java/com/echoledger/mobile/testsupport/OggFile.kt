package com.echoledger.mobile.testsupport

import com.echoledger.mobile.recording.OggPages
import java.io.ByteArrayOutputStream
import java.nio.ByteBuffer
import java.nio.ByteOrder

/** An Opus recording as Android writes one: a header page, a comments page, then every 20 ms of sound a page of its own. */
object OggFile {
    /** The samples (48 kHz) in 20 ms. */
    private const val FRAME = 960

    /** The pages, one by one; page n (from 2) begins at (n - 2) x 20 ms, which is the position Android writes in it. */
    fun pages(soundMs: Long, channels: Int = 2): List<ByteArray> {
        val head = "OpusHead".toByteArray() + byteArrayOf(1, channels.toByte()) + le(312, 2) + le(48_000, 4) + le(0, 2) + byteArrayOf(0)
        val tags = "OpusTags".toByteArray() + le(7, 4) + "android".toByteArray() + le(0, 4)
        val sound = (0..soundMs / 20).map { n ->
            val packet = ByteArray(90 + (n % 170).toInt()) { (it * 7 + n).toByte() }
            page(n * FRAME, (n + 2).toInt(), packet)
        }
        return listOf(page(0, 0, head, first = true), page(0, 1, tags)) + sound
    }

    fun bytes(soundMs: Long, channels: Int = 2): ByteArray =
        ByteArrayOutputStream().apply { pages(soundMs, channels).forEach { write(it) } }.toByteArray()

    private fun page(position: Long, number: Int, packet: ByteArray, first: Boolean = false): ByteArray {
        val lacing = ByteArray(packet.size / 255 + 1) { if (it < packet.size / 255) -1 else (packet.size % 255).toByte() }
        val page = "OggS".toByteArray() + byteArrayOf(0, if (first) 2 else 0) + le(position, 8) + le(0x4c45, 4) + le(number.toLong(), 4) +
            le(0, 4) + byteArrayOf(lacing.size.toByte()) + lacing + packet
        val crc = OggPages.checksum(page, 0, page.size)
        le(crc.toLong(), 4).copyInto(page, 22)
        return page
    }

    private fun le(value: Long, size: Int): ByteArray =
        ByteBuffer.allocate(8).order(ByteOrder.LITTLE_ENDIAN).putLong(value).array().copyOf(size)

    private fun le(value: Int, size: Int): ByteArray = le(value.toLong(), size)
}
