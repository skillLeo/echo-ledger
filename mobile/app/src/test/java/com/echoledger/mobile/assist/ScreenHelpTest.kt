package com.echoledger.mobile.assist

import android.graphics.Bitmap
import android.graphics.Color
import com.echoledger.mobile.testsupport.EndsTheApp
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Screen help's pure parts on the phone (V23-28, the desktop's V23-17 and V23-18 rules): the picture's size and JPEG
 * within the relay's limits, a private app's black picture, test and exam pages named in the question, asking again
 * about the last look, the recording notice's addition, and the Code view's lines.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class ScreenHelpTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    @Test
    fun `a phone's tall screen goes out at most 1600 high, Look closer at its own size, never larger`() {
        assertEquals(720 to 1600, ScreenHelp.sendSize(1080, 2400, closer = false))
        assertEquals(1080 to 2400, ScreenHelp.sendSize(1080, 2400, closer = true))
        // Turned on its side: its width decides.
        assertEquals(1280 to 576, ScreenHelp.sendSize(2400, 1080, closer = false))
        assertEquals(1920 to 864, ScreenHelp.sendSize(2400, 1080, closer = true))
        // A larger phone's Look closer stays within its caps too.
        assertEquals(1350 to 2400, ScreenHelp.sendSize(1440, 2560, closer = true))
        assertEquals(400 to 300, ScreenHelp.sendSize(400, 300, closer = false))
    }

    /** A screen of coloured blocks with lines of "text" on it, as a page with words compresses. */
    private fun busy(width: Int, height: Int): Bitmap {
        val random = java.util.Random(7)
        val blocks =
            IntArray((width / 24 + 1) * (height / 24 + 1)) { Color.rgb(random.nextInt(256), random.nextInt(256), random.nextInt(256)) }
        val pixels = IntArray(width * height) { i ->
            val x = i % width
            val y = i / width
            if (y % 20 in 6..8 && (x / 7) % 3 != 0) Color.BLACK else blocks[(y / 24) * (width / 24 + 1) + x / 24]
        }
        return Bitmap.createBitmap(pixels, width, height, Bitmap.Config.ARGB_8888)
    }

    @Test
    fun `the picture goes as a base64 JPEG at the look's size, within the relay's limit`() {
        val screen = busy(1080, 2400)
        val sent = ScreenHelp.encode(screen, closer = false)
        assertNotNull(sent)
        sent!!
        assertEquals(720, sent.width)
        assertEquals(1600, sent.height)
        assertTrue(sent.data.length <= ScreenHelp.MAX_IMAGE)
        assertFalse("one line, no wrapping", sent.data.contains('\n'))
        val bytes = java.util.Base64.getDecoder().decode(sent.data)
        assertEquals(0xFF.toByte(), bytes[0])
        assertEquals(0xD8.toByte(), bytes[1])
        assertTrue(bytes.contentEquals(sent.jpeg))
        assertFalse("the picture itself never shows in a log", sent.toString().contains(sent.data.take(16)))
    }

    @Test
    fun `a picture too large at quality 80 goes with less quality, then smaller, else not at all`() {
        val screen = busy(1080, 2400)
        val first = ScreenHelp.encode(screen, closer = false)!!
        // A limit just under the first try: the next step of the ladder fits.
        val smaller = ScreenHelp.encode(screen, closer = false, maxChars = first.data.length - 1)
        assertNotNull(smaller)
        assertTrue(smaller!!.data.length < first.data.length)
        assertNull(ScreenHelp.encode(screen, closer = false, maxChars = 100))
    }

    private fun frame(width: Int, height: Int, paint: (x: Int, y: Int) -> Int) = IntArray(width * height) { paint(it % width, it / width) }

    @Test
    fun `a private app's black picture is told apart from a dark screen with words on it`() {
        val w = 108
        val h = 240
        val black = Color.BLACK
        assertTrue(ScreenHelp.looksPrivate(frame(w, h) { _, _ -> black }, w, h))
        // The status bar and the navigation bar are drawn over it: still the private window.
        val bars = frame(w, h) { _, y -> if (y < h / 20 || y > h - h / 20) Color.WHITE else black }
        assertTrue(ScreenHelp.looksPrivate(bars, w, h))
        // A dark editor: lines of text on a near-black page.
        val editor = frame(w, h) { x, y -> if (y % 12 in 3..5 && x in 8..80) Color.rgb(200, 200, 180) else Color.rgb(20, 20, 24) }
        assertFalse(ScreenHelp.looksPrivate(editor, w, h))
        val text = frame(w, h) { x, y -> if (y % 16 == 0 && x in 10..60) Color.WHITE else black }
        assertFalse(ScreenHelp.looksPrivate(text, w, h))
        assertFalse(ScreenHelp.looksPrivate(frame(w, h) { _, _ -> Color.WHITE }, w, h))
        assertFalse("too short to say", ScreenHelp.looksPrivate(IntArray(3), w, h))
    }

    @Test
    fun `a question about a test or exam page is refused, the site's name alone is not`() {
        assertTrue(ScreenHelp.atTest("Explain this question on www.hackerrank.com/tests/abc"))
        assertTrue(ScreenHelp.atTest("what does codility.com want here"))
        assertTrue(ScreenHelp.atTest("leetcode.com/assessment/7 is open"))
        assertTrue(ScreenHelp.atTest("Respondus LockDown Browser is on, help"))
        assertTrue(ScreenHelp.atTest("I'm in Safe Exam Browser"))
        assertTrue(ScreenHelp.atTest("proctorio says"))
        assertFalse(ScreenHelp.atTest("Explain this HackerRank style puzzle"))
        assertFalse(ScreenHelp.atTest("leetcode.com/problems/two-sum"))
        assertFalse(ScreenHelp.atTest("myhackerrank.com.example"))
        assertFalse(ScreenHelp.atTest("lockdown of the browser cache"))
        assertFalse(ScreenHelp.atTest(""))
    }

    @Test
    fun `asking again keeps the question and adds what the chip asks, Go deeper asks the same`() {
        val asked = "Why does this query time out?"
        assertEquals(
            "$asked\n\nSay that again in one or two short sentences. Keep the same facts.",
            ScreenHelp.againQuestion(asked, ScreenHelp.Again.Shorter)
        )
        assertTrue(ScreenHelp.againQuestion(asked, ScreenHelp.Again.Detailed).endsWith("four to six spoken sentences with one example."))
        assertTrue(ScreenHelp.againQuestion(asked, ScreenHelp.Again.Urdu).contains("simple Urdu"))
        assertEquals(asked, ScreenHelp.againQuestion(asked, ScreenHelp.Again.Deeper))
        // A look without a question: the chip's words alone.
        assertEquals(ScreenHelp.Again.Shorter.ask, ScreenHelp.againQuestion("", ScreenHelp.Again.Shorter))
        assertEquals(ScreenHelp.MAX_QUESTION, ScreenHelp.againQuestion("x".repeat(5_000), ScreenHelp.Again.Shorter).length)
    }

    @Test
    fun `the recording notice says what screen help reads only while it is on`() {
        val base = "Just so you know: I record this call and use an AI assistant that takes notes. Is that okay with you?"
        assertEquals(base, ScreenHelp.consentLine(base, on = false))
        assertEquals(
            "Just so you know: I record this call and use an AI assistant that takes notes, " +
                "and can read what's shared on screen when I ask. Is that okay with you?",
            ScreenHelp.consentLine(base, on = true)
        )
        assertEquals(
            "I record this call. (and can read what's shared on screen when I ask)",
            ScreenHelp.consentLine("I record this call.", true)
        )
    }

    @Test
    fun `code that changes data says so, a comment about it does not`() {
        assertTrue(ScreenHelp.changesData("UPDATE users SET phone = NULL;"))
        assertTrue(ScreenHelp.changesData("db.drop table"))
        assertTrue(ScreenHelp.changesData("ALTER TABLE orders ADD note text;"))
        assertFalse(ScreenHelp.changesData("-- delete later\nSELECT * FROM orders;"))
        assertFalse(ScreenHelp.changesData("// update the list\nconst rows = list();"))
        assertFalse(ScreenHelp.changesData("SELECT updated_at FROM orders;"))
    }

    @Test
    fun `a code block shows 14 lines until Show all, and Copy drops the key words' marks`() {
        val code = (1..20).joinToString("\n") { "line $it" } + "\n"
        val (shown, total) = ScreenHelp.codeLines(code, all = false)
        assertEquals(20, total)
        assertEquals(14, shown.lines().size)
        assertEquals("line 14", shown.lines().last())
        assertEquals(20, ScreenHelp.codeLines(code, all = true).first.lines().size)
        assertEquals("Add a phone rule to the validation.", ScreenHelp.stripMarks("Add a ⟦phone⟧ rule to the ⟦validation⟧."))
    }
}
