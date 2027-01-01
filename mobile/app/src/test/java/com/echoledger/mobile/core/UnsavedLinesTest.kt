package com.echoledger.mobile.core

import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptDto
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The words typed in lines that are not saved yet, and what becomes of them as the server answers and the recording changes. */
class UnsavedLinesTest {
    private val lines = UnsavedLines()

    /** Each line of it is a second long. */
    private fun transcript(id: String, vararg said: String) = TranscriptDto(
        id = id,
        kind = "final",
        provider = "assemblyai",
        status = "completed",
        segments = said.mapIndexed { i, words -> SegmentDto(1, "Me", i * 1_000L, i * 1_000L + 1_000, words) }
    )

    private val first = transcript("first", "Hello.", "It is four.")
    private val improved = transcript("second", "Hello there.", "It's four.", "Yes.")

    private fun line(index: Int = 1) = LineEdit("first", index, first.segments[index])

    private fun sent(text: String = "It is five.", recording: String = "R1", index: Int = 1) =
        lines.sending(recording, "Sample call", line(index), text)

    /** What waits, or is on its way: where, and its words. */
    private fun kept() = lines.lines.value.map { "${it.line.transcriptId} ${it.line.index} ${it.text}" }

    @Test
    fun `a try that failed leaves the words in their line`() {
        val sent = sent()
        assertTrue(lines.waits(sent.id, null, failed = true))

        val waits = lines[sent.id]!!
        assertEquals(line(), waits.line)
        assertTrue(waits.failed && !waits.saving && !waits.newer)
    }

    @Test
    fun `newer words in the line are shown, and are the reason`() {
        val sent = sent()
        lines.waits(sent.id, transcript("first", "Hello.", "It is six."), failed = false)

        val waits = lines[sent.id]!!
        assertEquals("It is six.", waits.line.segment.text)
        assertTrue(waits.newer && !waits.failed)
        // The next try goes over the words that stood there then; what stood there at the beginning is still known.
        val again = lines.sending("R1", "Sample call", waits.line, "It is five.", waits)
        assertEquals(sent.id to "It is four.", again.id to again.began)
        assertTrue(again.saving)
        assertEquals("one set of words", 1, kept().size)
    }

    @Test
    fun `in another version with the same words there is nothing newer to show, so it failed`() {
        val sent = sent()
        lines.waits(sent.id, transcript("second", "Hello.", "It is  four."), failed = false)

        assertEquals("second", lines[sent.id]!!.line.transcriptId)
        assertTrue(lines[sent.id]!!.failed)
    }

    @Test
    fun `what waits goes to the line of the same moment in the recording's newer text`() {
        val waits = sent()
        lines.waits(waits.id, null, failed = true)
        val other = sent("Another.", recording = "R2")
        lines.waits(other.id, null, failed = true)
        sent("On its way.", index = 0)

        lines.bring("R1", improved)
        assertEquals(listOf("second 1 It is five.", "first 1 Another.", "first 0 On its way."), kept())
        assertTrue("its words are others there", lines[waits.id]!!.newer)

        lines.bring("R1", transcript("third"))
        assertEquals("no line to go to", "second 1 It is five.", kept().first())
    }

    @Test
    fun `words that stand in the line by now were saved after all`() {
        val waits = sent()
        lines.waits(waits.id, null, failed = true)

        lines.bring("R1", transcript("first", "Hello.", "It is\n five. "))

        assertNull(lines[waits.id])
    }

    @Test
    fun `what is typed in words that wait is kept, and what says nothing new goes when they are closed`() {
        val sent = sent()
        lines.type(sent.id, "Typed while it is on its way.")
        assertEquals("It is five.", lines[sent.id]!!.text)
        lines.waits(sent.id, null, failed = true)

        lines.type(sent.id, "It is five, he says.")
        lines.leave(sent.id)
        assertEquals(listOf("first 1 It is five, he says."), kept())

        for (nothing in listOf(" It is  four. ", " \n")) {
            val next = sent()
            lines.waits(next.id, null, failed = true)
            lines.type(next.id, nothing)
            lines.leave(next.id)
            assertNull("\"$nothing\"", lines[next.id])
        }
        val going = sent(" It is four. ")
        lines.leave(going.id)
        assertEquals("on its way", going, lines[going.id])
    }

    @Test
    fun `an answer after the sign-out brings nothing back`() {
        val saved = sent()
        val refused = sent(index = 0)
        lines.forget()

        assertFalse(lines.drop(saved.id))
        assertFalse(lines.waits(refused.id, first, failed = true))
        assertTrue(kept().isEmpty())
    }
}
