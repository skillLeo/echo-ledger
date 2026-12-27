package com.echoledger.mobile.recording

import com.echoledger.mobile.net.SttEvent
import org.junit.Assert.assertEquals
import org.junit.Test

class SoundPlaceTest {
    private var recorded = 0L
    private val said = SttEvent.Final("Salaam", 200, 900)

    @Test
    fun `the words of a stream that began late stand where they were said`() {
        val place = SoundPlace { recorded }
        recorded = 61_020
        place.starts(20)
        recorded = 65_000
        place.starts(20)
        assertEquals(said.copy(startMs = 61_200, endMs = 61_900), place.place(said))
    }

    @Test
    fun `sound that waited goes first, and what was let go of it is no time of the engine's`() {
        val place = SoundPlace { recorded }
        place.carriedMs = 12_000
        place.letGoMs = { 2_000 }
        recorded = 20_020
        place.starts(20)
        assertEquals(said.copy(startMs = 10_200, endMs = 10_900), place.place(said))
    }

    @Test
    fun `a line without times and everything that is no line stay as they are`() {
        val place = SoundPlace { recorded }
        recorded = 5_000
        assertEquals(said.copy(startMs = null, endMs = null), place.place(said.copy(startMs = null, endMs = null)))
        assertEquals(SttEvent.Started, place.place(SttEvent.Started))
    }
}
