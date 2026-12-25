package com.echoledger.mobile.readonly

import com.echoledger.mobile.recording.Pcm
import java.io.ByteArrayInputStream
import java.io.IOException
import java.io.InputStream
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class ReadOnlySoundTest {
    private val heard = mutableListOf<Pair<Int, ShortArray>>()
    private val levels = mutableListOf<Pair<Float, Float>>()
    private var gone = 0

    private fun sound(onSend: () -> Unit = {}) = ReadOnlySound(
        send = { side, pcm ->
            heard += side to Pcm.fromLittleEndianBytes(pcm)
            onSend()
        },
        level = { me, other -> levels += me to other },
        gone = { gone++ }
    ).opened()

    /** [ms] of a call: me at [me], the other side at [other], 48 kHz stereo. */
    private fun call(ms: Int, me: Short, other: Short) =
        Pcm.toLittleEndianBytes(ShortArray(Pcm.CAPTURE_RATE / 1000 * ms * 2) { if (it % 2 == 0) me else other })

    /** Gives at most [most] bytes at a read, as a pipe does. */
    private class Pipe(bytes: ByteArray, private val most: Int) : InputStream() {
        private val all = ByteArrayInputStream(bytes)

        override fun read(): Int = all.read()

        override fun read(b: ByteArray, off: Int, len: Int): Int = all.read(b, off, minOf(len, most))
    }

    @Test
    fun `each side goes to its own stream at 16 kHz, whatever pieces the pipe gives`() {
        sound().follow(Pipe(call(100, 1_000, -3_000), most = 777))
        for ((side, value) in listOf(1 to 1_000, 2 to -3_000)) {
            val samples = heard.filter { it.first == side }.flatMap { it.second.toList() }
            assertEquals("100 ms of side $side", 1_600, samples.size)
            assertTrue("side $side holds its own sound only", samples.all { it.toInt() == value })
        }
        assertEquals(5, levels.size)
        assertTrue(levels.all { (me, other) -> other > me && me > 0f })
        assertEquals("the pipe ended by itself: said once", 1, gone)
    }

    @Test
    fun `after the stop nothing more is sent, whatever is still in the pipe`() {
        lateinit var running: ReadOnlySound
        running = sound { if (heard.size == 4) running.stop() }
        running.follow(ByteArrayInputStream(call(1_000, 1_000, 1_000)))
        assertEquals("two frames of both sides", 4, heard.size)
        assertEquals("the app ended it: nothing to say", 0, gone)
    }

    @Test
    fun `a helper that dies is told once`() {
        val dead = object : InputStream() {
            override fun read(): Int = throw IOException("pipe")
        }
        sound().follow(dead)
        assertEquals(0 to 1, heard.size to gone)
    }
}
