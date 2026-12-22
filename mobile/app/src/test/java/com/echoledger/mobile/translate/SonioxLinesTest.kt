package com.echoledger.mobile.translate

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Soniox's replies as caption lines (CA-A9: the fallback stream for a busy AssemblyAI), read as the desktop's
 * `SonioxLines`: settled words until `<end>`, the changing words as the line so far, `finished` the stream's last.
 */
class SonioxLinesTest {
    private fun token(text: String, final: Boolean, start: Long? = null, end: Long? = null, translation: Boolean = false) = buildString {
        append("""{"text":"$text","is_final":$final""")
        start?.let { append(""","start_ms":$it""") }
        end?.let { append(""","end_ms":$it""") }
        if (translation) append(""","translation_status":"translation"""")
        append("}")
    }

    private fun reply(vararg tokens: String, finished: Boolean = false) =
        """{"tokens":[${tokens.joinToString(",")}]${if (finished) ""","finished":true""" else ""}}"""

    @Test
    fun `settled words stay until end closes the line exactly there, the words after it start the next`() {
        val lines = SonioxLines()
        val first = lines.take(reply(token("Hello", true, 100, 400), token(" the", false)))
        assertEquals(emptyList<SonioxLines.Line>(), first.finals)
        assertEquals("Hello the", first.partial)

        val second = lines.take(reply(token(" there.", true, 420, 900), token("<end>", true), token(" How", true, 1_200, 1_400)))
        assertEquals(listOf(SonioxLines.Line("Hello there.", 100, 900)), second.finals)
        assertEquals("How", second.partial)

        val same = lines.take(reply())
        assertNull("nothing changed", same.partial)
        assertTrue(same.finals.isEmpty())
    }

    @Test
    fun `the stream's last reply closes the line so far and says it finished`() {
        val lines = SonioxLines()
        lines.take(reply(token("How", true, 1_200, 1_400), token(" are", false)))
        val last = lines.take(reply(token(" are you?", true, 1_450, 2_000), finished = true))
        assertEquals(listOf(SonioxLines.Line("How are you?", 1_200, 2_000)), last.finals)
        assertTrue(last.finished)
    }

    @Test
    fun `an error reply is its code and words, and translation tokens are never a caption's`() {
        val busy = SonioxLines().take("""{"error_code":429,"error_message":"Too many requests."}""")
        assertEquals(429, busy.errorCode)
        assertEquals("Too many requests.", busy.errorMessage)
        assertEquals(-1, SonioxLines().take("not json").errorCode)

        val lines = SonioxLines()
        val read = lines.take(reply(token("Salaam", true, 0, 300), token("Hello", true, translation = true), token("<end>", true)))
        assertEquals(listOf(SonioxLines.Line("Salaam", 0, 300)), read.finals)
    }
}
