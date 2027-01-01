package com.echoledger.mobile.ui.v2

import com.echoledger.mobile.core.LineEdit
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptDto
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** Where the typed words of a line go when the recording shows something else by the time they are saved. */
class LineEditTest {
    private fun line(from: Long, to: Long, text: String = "$from") = SegmentDto(1, "Me", from, to, text)

    private fun transcript(id: String, vararg lines: SegmentDto) =
        TranscriptDto(id = id, kind = "final", provider = "assemblyai", status = "completed", segments = lines.toList())

    private val edit = LineEdit("first", 1, line(4_000, 6_000, "as it was"))

    @Test
    fun `in the same version they stay at their line, which says something else now`() {
        val now = transcript("first", line(0, 3_000), line(4_000, 6_000, "newer"))

        assertEquals(LineEdit("first", 1, line(4_000, 6_000, "newer"), moment = 5_000.0), edit.on(now))
        assertNull("a line that is not there", edit.on(transcript("first", line(0, 3_000))))
    }

    @Test
    fun `in another version they go to the last line that starts at or before the middle of theirs`() {
        fun there(vararg starts: Long) = edit.on(transcript("second", *starts.map { line(it, it + 500) }.toTypedArray()))

        assertEquals(LineEdit("second", 2, line(4_900, 5_400), moment = 5_000.0), there(0, 3_000, 4_900, 5_100))
        assertEquals("the middle itself counts", 1, there(0, 5_000, 5_001)?.index)
        assertEquals("all of them later: the first", 0, there(7_000, 8_000)?.index)
        assertEquals("all of them earlier: the last", 1, there(0, 1_000)?.index)
        assertNull("no line at all", there())
    }

    @Test
    fun `however many versions come, the moment stays the one of the line they were typed in`() {
        val second = edit.on(transcript("second", line(4_900, 5_700)))!!

        assertEquals(0, second.on(transcript("third", line(4_000, 5_000), line(5_100, 6_000)))?.index)
    }
}
