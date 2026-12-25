package com.echoledger.mobile.recording

import org.junit.Assert.assertEquals
import org.junit.Test

/** A call's sound for its checks, beside the recording: a fault there never reaches the recorder. */
class CaptureEarTest {
    private val sound = ShortArray(1_920)
    private var asked = 0
    private var over = 0
    private val got = mutableListOf<Long>()

    private open inner class Ear : CallEar {
        override fun put(stereo: ShortArray, recordedFrames: Long, pipedFrames: Long) {
            got += recordedFrames
        }

        override fun over() {
            over++
        }
    }

    @Test
    fun `it is asked for once, with the first sound, and told once that the capture is over`() {
        val ear = CaptureEar {
            asked++
            Ear()
        }
        assertEquals(0, asked)
        for (frames in listOf(960L, 1_920, 2_880)) ear.put(sound, frames, frames)
        ear.over()
        ear.over()
        ear.put(sound, 3_840, 3_840)
        assertEquals(listOf(960L, 1_920, 2_880), got)
        assertEquals(1 to 1, asked to over)
    }

    @Test
    fun `a capture without a sound asks for nobody, and one that nobody wants goes on`() {
        CaptureEar { Ear().also { asked++ } }.over()
        assertEquals(0 to 0, asked to over)
        val nobody = CaptureEar {
            asked++
            null
        }
        repeat(3) { nobody.put(sound, 960, 960) }
        nobody.over()
        assertEquals(1 to 0, asked to over)
    }

    @Test
    fun `a fault in it ends it, and the recorder hears nothing of it`() {
        val broken = CaptureEar {
            object : Ear() {
                override fun put(stereo: ShortArray, recordedFrames: Long, pipedFrames: Long) {
                    super.put(stereo, recordedFrames, pipedFrames)
                    throw UnsatisfiedLinkError("no library")
                }
            }
        }
        repeat(3) { broken.put(sound, 960, 960) }
        assertEquals("asked for nothing after it broke", 1, got.size)
        assertEquals("and told that it is over", 1, over)

        val never = CaptureEar {
            asked++
            error("cannot be made")
        }
        repeat(3) { never.put(sound, 960, 960) }
        never.over()
        assertEquals(1, asked)
    }
}
