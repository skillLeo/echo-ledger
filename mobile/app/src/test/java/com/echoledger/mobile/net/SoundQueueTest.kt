package com.echoledger.mobile.net

import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Test

/** The sound that waits for a speech engine: every byte once and in order, however its pieces and frames are cut. */
class SoundQueueTest {
    private val queue = SoundQueue()

    private fun bytes(range: IntRange) = ByteArray(range.count()) { (range.first + it).toByte() }

    @Test
    fun `frames of another length than the pieces come out in order, each byte once`() {
        val said = bytes(0..99)
        said.toList().chunked(7).forEach { queue.add(it.toByteArray()) }
        assertEquals(100, queue.size)
        val left = mutableListOf<Byte>()
        while (queue.size >= 16) {
            val frame = queue.oldest(16)
            assertArrayEquals("it stays until it has left", frame, queue.oldest(16))
            queue.drop(16)
            left += frame.toList()
        }
        assertEquals(4, queue.size)
        assertArrayEquals(said, (left + queue.takeAll().toList()).toByteArray())
        assertEquals(0, queue.size)
    }

    @Test
    fun `what an earlier stream had not sent goes before the rest of a piece that is half gone`() {
        queue.add(bytes(10..19))
        queue.drop(4)
        queue.addBefore(bytes(0..2))
        assertArrayEquals(bytes(0..2) + bytes(14..19), queue.takeAll())
    }

    @Test
    fun `too much of it loses the oldest, and nothing is ever asked for that is not there`() {
        repeat(5) { queue.add(bytes(it * 10..it * 10 + 9)) }
        queue.drop(25)
        assertArrayEquals(bytes(25..49), queue.oldest(1_000))
        queue.drop(1_000)
        assertEquals(0, queue.size)
        queue.add(ByteArray(0))
        queue.addBefore(ByteArray(0))
        assertEquals(0, queue.takeAll().size)
    }

    @Test
    fun `a minute that waits leaves while four more are said`() {
        val piece = { n: Int -> ByteArray(640) { (n shr if (it % 2 == 0) 0 else 8).toByte() } }
        repeat(3_000) { queue.add(piece(it)) }
        for (n in 3_000 until 15_000) {
            queue.add(piece(n))
            assertArrayEquals(piece(n - 3_000), queue.oldest(640))
            queue.drop(640)
        }
        assertEquals(3_000 * 640, queue.size)
    }
}
