package com.echoledger.mobile.recording

import java.io.File
import java.io.InputStream
import java.io.RandomAccessFile

/**
 * The Ogg file a recording is written to, read when nobody closed it (pure, unit-tested). Android's writer puts every
 * 20 ms of sound into a page of its own and writes it at once, and a page carries its length, a checksum and how much
 * sound came up to it. So a recording whose app was closed is whole up to its last full page, and a player needs nothing
 * more: only a page cut in the middle (or room a phone set aside before its power went) is taken off the end.
 */
object OggPages {
    /** What a file holds: whole pages up to [bytes], [soundMs] of sound on [channels] tracks. */
    data class Whole(val bytes: Long, val channels: Int, val soundMs: Long)

    /** Reads [file] page by page; null when there is nothing a player could read (no Opus header, or no page after it). */
    fun whole(file: File): Whole? {
        if (!file.isFile) return null
        var channels = 0
        var end = 0L
        var samples = -1L
        file.inputStream().use { input ->
            val window = Window(input)
            while (window.has(HEADER)) {
                val size = window.pageSize()
                if (size == null) {
                    // Not a page, or one that is not whole: the next one is looked for (a full phone can leave a gap).
                    window.skip(1)
                    continue
                }
                val head = window.opusChannels(size)
                if (head != null) {
                    channels = head
                } else if (channels > 0) {
                    window.position()?.let { samples = maxOf(samples, it) }
                }
                window.skip(size)
                end = window.start
            }
        }
        if (channels == 0 || samples < 0) return null
        return Whole(end, channels, samples / SAMPLES_PER_MS)
    }

    /** [whole], with whatever follows the last whole page cut off the file. Its time stays: that is when the sound ended. */
    fun trim(file: File): Whole? = whole(file)?.also { whole ->
        if (whole.bytes < file.length()) {
            val ended = file.lastModified()
            RandomAccessFile(file, "rw").use { it.setLength(whole.bytes) }
            file.setLastModified(ended)
        }
    }

    /** The checksum of a page whose own checksum field reads as zero (Ogg's CRC-32: 0x04c11db7, from the top bit). */
    internal fun checksum(bytes: ByteArray, from: Int, size: Int): Int {
        var crc = 0
        for (i in 0 until size) {
            val value = if (i in CHECKSUM until CHECKSUM + 4) 0 else bytes[from + i].toInt() and 0xff
            crc = (crc shl 8) xor TABLE[((crc ushr 24) and 0xff) xor value]
        }
        return crc
    }

    /** The part of the file being looked at: always room for one whole page. */
    private class Window(private val input: InputStream) {
        private val bytes = ByteArray(4 * MAX_PAGE)
        private var from = 0
        private var to = 0

        /** Where the window begins in the file. */
        var start = 0L
            private set

        fun has(count: Int): Boolean {
            if (to - from >= count) return true
            bytes.copyInto(bytes, 0, from, to)
            to -= from
            from = 0
            while (to < count) {
                val read = input.read(bytes, to, bytes.size - to)
                if (read < 0) return false
                to += read
            }
            return true
        }

        fun skip(count: Int) {
            from += count
            start += count
        }

        /** The length of the page that begins here, when it is one, whole and undamaged. */
        fun pageSize(): Int? {
            if (CAPTURE.indices.any { bytes[from + it] != CAPTURE[it] }) return null
            val table = HEADER + u8(SEGMENTS)
            if (!has(table)) return null
            val size = table + (HEADER until table).sumOf { u8(it) }
            if (!has(size)) return null
            val stored = (0 until 4).fold(0) { sum, i -> sum or (u8(CHECKSUM + i) shl (8 * i)) }
            return size.takeIf { checksum(bytes, from, size) == stored }
        }

        /** The tracks an Opus header page names; null for any other page. */
        fun opusChannels(size: Int): Int? {
            val body = HEADER + u8(SEGMENTS)
            if (size < body + OPUS_CHANNELS + 1 || OPUS_HEAD.indices.any { bytes[from + body + it] != OPUS_HEAD[it] }) return null
            return u8(body + OPUS_CHANNELS).takeIf { it > 0 }
        }

        /** The samples (48 kHz) up to this page's end; null when no packet ends in it. */
        fun position(): Long? = (0 until 8).fold(0L) { sum, i -> sum or (u8(POSITION + i).toLong() shl (8 * i)) }.takeIf { it >= 0 }

        private fun u8(at: Int): Int = bytes[from + at].toInt() and 0xff
    }

    private val CAPTURE = "OggS".toByteArray(Charsets.US_ASCII)
    private val OPUS_HEAD = "OpusHead".toByteArray(Charsets.US_ASCII)
    private const val POSITION = 6
    private const val CHECKSUM = 22
    private const val SEGMENTS = 26
    private const val HEADER = 27
    private const val OPUS_CHANNELS = 9
    private const val MAX_PAGE = HEADER + 255 + 255 * 255

    /** Opus in Ogg always counts at 48 kHz. */
    private const val SAMPLES_PER_MS = 48

    private val TABLE = IntArray(256) { index ->
        var r = index shl 24
        repeat(8) { r = if (r < 0) (r shl 1) xor 0x04c11db7 else r shl 1 }
        r
    }
}
