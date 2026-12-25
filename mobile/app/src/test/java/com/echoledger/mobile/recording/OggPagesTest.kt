package com.echoledger.mobile.recording

import com.echoledger.mobile.testsupport.OggFile
import java.io.File
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder

/** A recording nobody closed: what can be read of it, wherever it was cut. */
class OggPagesTest {
    @get:Rule val folder = TemporaryFolder()

    private lateinit var file: File

    @Before
    fun setUp() {
        file = folder.newFile("rec.ogg")
    }

    private fun read(bytes: ByteArray): OggPages.Whole? {
        file.writeBytes(bytes)
        return OggPages.whole(file)
    }

    @Test
    fun `the checksum is Ogg's`() {
        val page = "OggS".toByteArray() + ByteArray(23)
        // CRC-32 (0x04c11db7, no reflection, from 0) of these 27 bytes, reckoned bit by bit.
        var crc = 0
        page.forEach { byte ->
            for (bit in 7 downTo 0) {
                val top = (crc ushr 31) xor ((byte.toInt() ushr bit) and 1)
                crc = (crc shl 1) xor (if (top == 1) 0x04c11db7 else 0)
            }
        }
        assertEquals(crc, OggPages.checksum(page, 0, page.size))
    }

    @Test
    fun `a file closed as it should be is whole, on one track and on two`() {
        for (tracks in 1..2) {
            val bytes = OggFile.bytes(3_000, tracks)
            assertEquals(OggPages.Whole(bytes.size.toLong(), tracks, 3_000), read(bytes))
        }
    }

    @Test
    fun `cut at any byte, everything up to the last whole page is kept`() {
        val pages = OggFile.pages(200)
        val all = OggFile.bytes(200)
        var page = 0
        var ends = pages[0].size
        for (cut in 0..all.size) {
            while (page < pages.size && cut >= ends) {
                page++
                if (page < pages.size) ends += pages[page].size
            }
            val whole = read(all.copyOf(cut))
            if (page < 2) {
                assertNull("cut at $cut", whole)
            } else {
                // The header and the comments, then page by page 20 ms more.
                assertEquals("cut at $cut", (page - 3).coerceAtLeast(0) * 20L, whole!!.soundMs)
                assertEquals("cut at $cut", pages.take(page).sumOf { it.size }.toLong(), whole.bytes)
            }
        }
    }

    @Test
    fun `what follows the last whole page is cut off, and nothing else changes`() {
        val all = OggFile.bytes(5_000)
        file.writeBytes(all + OggFile.pages(20).last().copyOf(40))
        file.setLastModified(1_766_232_030_000)
        assertEquals(5_000L, OggPages.trim(file)!!.soundMs)
        assertArrayEquals(all, file.readBytes())
        assertEquals("its time is when the sound ended", 1_766_232_030_000, file.lastModified())
        // A file that is whole is left alone.
        assertEquals(5_000L, OggPages.trim(file)!!.soundMs)
        assertArrayEquals(all, file.readBytes())
    }

    /** The power went: the phone had set room aside for sound that never came. */
    @Test
    fun `empty room after the sound is cut off`() {
        val all = OggFile.bytes(2_000)
        file.writeBytes(all + ByteArray(300_000))
        assertEquals(2_000L, OggPages.trim(file)!!.soundMs)
        assertEquals(all.size.toLong(), file.length())
    }

    /** A full phone wrote nothing for a while, then went on: the sound after the gap is kept. */
    @Test
    fun `a damaged stretch in the middle loses only itself`() {
        val pages = OggFile.pages(4_000)
        val gap = pages.take(60) + listOf(pages[60].copyOf(33)) + pages.drop(90)
        val whole = read(gap.fold(ByteArray(0)) { a, b -> a + b })!!
        assertEquals(4_000L, whole.soundMs)
        assertEquals(gap.sumOf { it.size }.toLong(), whole.bytes)
    }

    @Test
    fun `a page whose sound was changed is not whole`() {
        val pages = OggFile.pages(400)
        val last = pages.last().copyOf().also { it[it.size - 1] = (it[it.size - 1] + 1).toByte() }
        assertEquals(380L, read((pages.dropLast(1) + last).fold(ByteArray(0)) { a, b -> a + b })!!.soundMs)
    }

    @Test
    fun `a file with no sound in it, or none of ours, is nothing to keep`() {
        assertNull(OggPages.whole(File(folder.root, "none.ogg")))
        assertNull(read(ByteArray(0)))
        assertNull(read("a text, not a sound".toByteArray()))
        assertNull(read(ByteArray(200_000) { (it * 31).toByte() }))
        assertNull("sound without its header", read(OggFile.pages(1_000).drop(2).fold(ByteArray(0)) { a, b -> a + b }))
    }

    @Test
    fun `three hours are read in one go`() {
        val hours = OggFile.bytes(60_000)
        file.outputStream().use { out -> repeat(180) { out.write(hours) } }
        val started = System.nanoTime()
        assertEquals(hours.size * 180L, OggPages.whole(file)!!.bytes)
        val ms = (System.nanoTime() - started) / 1_000_000
        assertEquals("read in $ms ms", true, ms < 20_000)
    }
}
