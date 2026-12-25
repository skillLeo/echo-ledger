package com.echoledger.mobile.captions

import org.junit.Assert.assertEquals
import org.junit.Test

/**
 * The calm rules one by one: first the four unit tests of the Python reference (test_caption_line.py) with the same
 * values, then what the phone relies on and those do not say.
 */
class CalmLineTest {
    private fun words(text: String): List<String> = text.split(" ")

    @Test
    fun `a final word never changes`() {
        val line = CaptionLine()
        line.update(listOf("nine", "thousand"), listOf("riyal"))
        line.update(listOf("seven", "thousand"), listOf("riyals"))
        assertEquals("nine", line.words[0].text)
    }

    @Test
    fun `a word is corrected once only`() {
        val line = CaptionLine()
        line.update(listOf("seven", "thousand"), emptyList(), done = true)
        assertEquals(listOf(Op.Correct(0, "seven", "nine")), line.correct(0, "nine"))
        assertEquals(emptyList<Op>(), line.correct(0, "seven"))
        assertEquals("nine thousand", line.text())
    }

    @Test
    fun `a line settles once, and only the words that differ change`() {
        val line = CaptionLine()
        line.update(words("we can send the design on sunday"), emptyList(), done = true)
        val changes = line.settle(words("okay we can send the design on Monday"))
        assertEquals(
            listOf(
                Op.Settle(Tag.Insert, emptyList(), listOf("okay")),
                Op.Settle(Tag.Replace, listOf("sunday"), listOf("Monday"))
            ),
            changes
        )
        assertEquals(emptyList<Op>(), line.settle(words("something else")))
        assertEquals("okay we can send the design on Monday", line.text())
    }

    @Test
    fun `pieces join into whole words, and the last word is still moving`() {
        assertEquals(
            listOf("The", "thousand") to listOf("riyal"),
            wholeWords(listOf("The" to true, " thou" to true, "sand" to true, " ri" to true, "yal" to false))
        )
        assertEquals(listOf("خمسة") to listOf("آلا"), wholeWords(listOf("خمس" to true, "ة" to true, " آلا" to true)))
    }

    @Test
    fun `a word further back changes when the engine says the new word twice in a row`() {
        val line = CaptionLine()
        line.update(emptyList(), words("we can send it"))
        assertEquals(emptyList<Op>(), line.update(emptyList(), words("he can send it")))
        assertEquals("another word starts the count again", emptyList<Op>(), line.update(emptyList(), words("she can send it")))
        assertEquals("she", line.words[0].wish)
        assertEquals(listOf(Op.Change(0, "we", "she")), line.update(emptyList(), words("she can send it")))
        assertEquals(1 to 0, line.changesBehind to line.changesAtEnd)
    }

    @Test
    fun `a finished line takes no more messages`() {
        val line = CaptionLine()
        line.update(listOf("theek", "hai"), listOf("phir"))
        assertEquals(listOf(Op.Remove(2, "phir")), line.update(listOf("theek", "hai"), emptyList(), done = true))
        assertEquals(emptyList<Op>(), line.update(listOf("other"), listOf("words")))
        assertEquals("theek hai", line.text())
    }

    @Test
    fun `the message that finishes a line makes its moving words final too`() {
        val line = CaptionLine()
        line.update(emptyList(), words("hum yeh kaam pachas hazar mein"))
        val changes = line.update(words("hum yeh"), words("kaam pachees hazar"), done = true)
        assertEquals(listOf(Op.Change(3, "pachas", "pachees"), Op.Remove(5, "mein")), changes)
        assertEquals(words("hum yeh kaam pachees hazar").map { Word(it, final = true) }, line.words)
    }

    @Test
    fun `a line that settles before its last message is finished`() {
        val line = CaptionLine()
        line.update(emptyList(), words("sab theek"))
        assertEquals(listOf(Op.Settle(Tag.Insert, emptyList(), listOf("hai"))), line.settle(words("sab theek hai")))
        assertEquals(emptyList<Op>(), line.update(words("sab theek hai phir"), emptyList(), done = true))
        assertEquals("sab theek hai", line.text())
    }

    /** The Python stops with an error past the end, and counts a negative position from the end. */
    @Test
    fun `correcting a word that is not there does nothing`() {
        val line = CaptionLine()
        line.update(listOf("seven"), emptyList(), done = true)
        assertEquals(emptyList<Op>(), line.correct(1, "nine"))
        assertEquals(emptyList<Op>(), line.correct(-1, "nine"))
        assertEquals("seven", line.text())
    }

    @Test
    fun `the words handed out stay as they were when the line goes on`() {
        val line = CaptionLine()
        line.update(emptyList(), words("sab theek"))
        val painted = line.words
        line.update(emptyList(), words("sab thek hai"))
        line.settle(words("sab theek hai"))
        line.correct(0, "ab")
        assertEquals(listOf(Word("sab"), Word("theek")), painted)
        assertEquals("ab theek hai", line.text())
    }

    @Test
    fun `a word keeps its marks when it changes, and settling clears them`() {
        val line = CaptionLine()
        line.update(emptyList(), words("SAR 5,000"))
        line.words = line.words.map { it.copy(held = true, red = true) }
        line.update(emptyList(), words("SAR 9,000 bas"))
        assertEquals(Word("9,000", held = true, red = true), line.words[1])
        assertEquals(Word("bas"), line.words[2])
        line.settle(words("SAR 9,000 bas"))
        assertEquals(words("SAR 9,000 bas").map { Word(it, final = true) }, line.words)
    }

    @Test
    fun `a space is what Python calls a space, U+0085 too and never a zero-width one`() {
        // Every character for which Python 3.15 (Unicode 17) says isspace(); none is above U+FFFF.
        val python = (0x09..0x0d) + (0x1c..0x20) + listOf(0x85, 0xa0, 0x1680) + (0x2000..0x200a) +
            listOf(0x2028, 0x2029, 0x202f, 0x205f, 0x3000)
        assertEquals(python, (0..0xffff).filter { isPySpace(it.toChar()) })
        val pieces = listOf("thou\u0085" to true, "\u0085sand" to true, " \u200bri" to true)
        assertEquals(listOf("thou", "sand") to listOf("\u200bri"), wholeWords(pieces))
    }
}
