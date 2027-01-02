package com.echoledger.mobile.core

import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptDto
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The words typed in lines that are not saved yet, and what becomes of them as they are typed, sent and refused. */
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

    private fun typed(text: String, id: Long? = null) = lines.typed(id, "R1", "Sample call", line(), text)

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

    /** A keyboard for Urdu or Arabic writes marks of direction at the ends of a line that nobody sees, and the server takes them off. */
    @Test
    fun `marks that nobody sees at the ends of a line are no difference`() {
        for (mark in listOf("\u200E", "\u200F", "\u061C", "\u2060", "\uFEFF", "\u00A0", " \u200F\n")) {
            assertTrue("U+%04X".format(mark[0].code), UnsavedLines.same("${mark}سلام دنیا$mark", "سلام دنیا"))
        }
        assertFalse("inside a line they count", UnsavedLines.same("سلام\u200F دنیا", "سلام دنیا"))
        assertFalse("the server keeps this one", UnsavedLines.same("\u202Bسلام دنیا", "سلام دنیا"))

        // The answer got lost. What the recording says by now are the words that were typed.
        val sent = sent("\u200Fیہ پانچ ہیں۔\u200F")
        lines.waits(sent.id, null, failed = true)
        lines.bring("R1", transcript("first", "Hello.", "یہ پانچ ہیں۔"))
        assertEquals(emptyList<String>(), kept())
        assertNull("a mark alone says nothing", typed("\u200F"))
    }

    @Test
    fun `what is typed in words that wait is kept, and what says nothing new goes when they are closed`() {
        val sent = sent()
        assertEquals(sent.id, typed("Typed while it is on its way.", sent.id))
        assertEquals("It is five.", lines[sent.id]!!.text)
        lines.waits(sent.id, null, failed = true)

        assertEquals(sent.id, typed("It is five, he says.", sent.id))
        lines.leave(sent.id)
        assertEquals(listOf("first 1 It is five, he says."), kept())

        for (nothing in listOf(" It is  four. ", " \n")) {
            val next = sent()
            lines.waits(next.id, null, failed = true)
            assertEquals("it can be saved again until it is closed", next.id, typed(nothing, next.id))
            lines.leave(next.id)
            assertNull("\"$nothing\"", lines[next.id])
        }
        val going = sent(" It is four. ")
        lines.leave(going.id)
        assertEquals("on its way", going, lines[going.id])
    }

    @Test
    fun `words wait from their first letter on, as one draft`() {
        val id = typed("I")!!
        assertEquals(id, typed("It is five.", id))
        assertEquals(listOf("first 1 It is five."), kept())
        val draft = lines[id]!!
        assertTrue(draft.draft && !draft.saving && !draft.failed && !draft.newer)

        val sent = lines.sending("R1", "Sample call, renamed", line(), "It is five.", draft)
        assertEquals("the same words", id, sent.id)
        assertEquals("one set of words", 1, kept().size)
        assertTrue(sent.saving && !sent.draft)
        assertEquals("Sample call, renamed", sent.title)
    }

    @Test
    fun `a draft that says nothing new is gone, and what is typed then is a draft again`() {
        for (nothing in listOf("", " \n", " It is  four. ")) {
            assertNull("\"$nothing\"", typed(nothing))
            assertNull("\"$nothing\"", typed(nothing, typed("It is five.")))
            assertTrue("\"$nothing\"", kept().isEmpty())
        }
        assertTrue(lines[typed("It is six.")]!!.draft)
    }

    @Test
    fun `a draft goes to the recording's newer text, but not while it is typed in`() {
        val id = typed("It is five.")!!
        lines.bring("R1", improved, typing = id)
        assertEquals(listOf("first 1 It is five."), kept())

        lines.leave(id)
        lines.bring("R1", improved)
        assertEquals(listOf("second 1 It is five."), kept())
        assertTrue(lines[id]!!.newer && lines[id]!!.draft)

        // Words that were sent move at once: what stands there now is the reason why they were not saved.
        val refused = sent(index = 0)
        lines.waits(refused.id, null, failed = true)
        lines.bring("R1", improved, typing = refused.id)
        assertEquals("second", lines[refused.id]!!.line.transcriptId)
    }

    @Test
    fun `a sheet that the person closed stays closed until they open it or send the words again`() {
        val id = typed("It is five.")!!
        assertFalse(lines[id]!!.closed)
        lines.leave(id)
        assertTrue(lines[id]!!.closed)
        lines.open(id)
        assertFalse(lines[id]!!.closed)

        lines.leave(id)
        assertFalse(lines.sending("R1", "Sample call", line(), "It is five.", lines[id]).closed)
        // Closed while they were on their way: what became of them is news.
        lines.leave(id)
        lines.waits(id, null, failed = true)
        assertFalse(lines[id]!!.closed)
    }

    @Test
    fun `where nobody could say what became of the words, they are unsure until the next try`() {
        val sent = sent()
        lines.waits(sent.id, null, failed = true, unsure = true)
        assertTrue(lines[sent.id]!!.unsure && lines[sent.id]!!.failed)

        assertFalse(lines.sending("R1", "Sample call", line(), "It is five.", lines[sent.id]).unsure)
        lines.waits(sent.id, first, failed = true)
        assertTrue(!lines[sent.id]!!.unsure && lines[sent.id]!!.failed)
    }

    @Test
    fun `an answer after the sign-out brings nothing back`() {
        val saved = sent()
        val refused = sent(index = 0)
        lines.forget()

        assertFalse(lines.drop(saved.id))
        assertFalse(lines.waits(refused.id, first, failed = true))
        assertEquals("the sheet that is still open closes", saved.id, typed("Typed on.", saved.id))
        assertTrue(kept().isEmpty())
    }
}
