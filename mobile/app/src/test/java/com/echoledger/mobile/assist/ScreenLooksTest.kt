package com.echoledger.mobile.assist

import android.graphics.Bitmap
import android.graphics.Color
import com.echoledger.mobile.ui.v2.assist.AssistAdapter
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.ScreenRequest
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.ThinkingLevel
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.test.StandardTestDispatcher
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.runCurrent
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Screen help's looks on the phone (V23-28): on only when turned on for this call; a picture only on a press, through
 * Android's dialog; a test page, a private app's black picture and a secret in the question stop it; the first picture
 * of each call (and after a new share) asks first, its OK only for this call; the chips ask again about the last request
 * for five minutes, a question alone too; Keep only into the running recording.
 */
@OptIn(ExperimentalCoroutinesApi::class)
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class ScreenLooksTest {
    private class Session : AssistAdapter {
        val sent = mutableListOf<ScreenRequest>()
        override val messages: Flow<AssistMessage> = emptyFlow()
        override val meetingType: MeetingType? = null
        override val screenHelp: Boolean = true
        override fun screenHelp(request: ScreenRequest): Boolean = sent.add(request)
        override suspend fun snapshot(): List<AssistMessage> = emptyList()
        override fun send(kind: SendKind) = Unit
        override fun setHintLevel(level: HintLevel) = Unit
        override fun setThinking(level: ThinkingLevel) = Unit
        override fun feedback(suggestionId: String, used: Boolean) = Unit
        override fun reportShown(suggestionId: String, renderMs: Long) = Unit
        override fun end() = Unit
    }

    private val dispatcher = StandardTestDispatcher()
    private val scope = TestScope(dispatcher)
    private var now = 1_000_000L
    private val captures = mutableListOf<Boolean>()
    private var captureWorks = true
    private val kept = mutableListOf<Pair<ScreenLooks.Kept, String>>()
    private var live: String? = "rec-1"

    private val looks = ScreenLooks(
        capture = { closer -> captureWorks.also { if (it) captures += closer } },
        keeper = { look, id -> kept.add(look to id) },
        liveRecording = { live },
        clock = { now },
        scope = scope,
        io = dispatcher
    )

    private fun screen(color: Int = Color.rgb(240, 240, 236), width: Int = 540, height: Int = 1200): Bitmap {
        val pixels = IntArray(width * height) { i -> if ((i / width) % 24 in 8..10 && (i % width) in 40..400) Color.BLACK else color }
        return Bitmap.createBitmap(pixels, width, height, Bitmap.Config.ARGB_8888)
    }

    private fun onFor(session: Session = Session()): Session {
        looks.follow(session)
        looks.setOn(true)
        return session
    }

    /** A press with [question], and the picture Android gave. */
    private fun press(question: String = "", picture: Bitmap = screen(), closer: Boolean = false) {
        if (closer) looks.lookCloser() else looks.look(question)
        looks.captured(picture, "rec-1", 12_000)
        looks.shotEnded(taken = true, cancelled = false)
    }

    @Test
    fun `nothing is looked at while screen help is off, and a new call starts off`() {
        val session = Session()
        looks.follow(session)
        looks.look("What is this?")
        assertTrue(captures.isEmpty())
        looks.setOn(true)
        assertTrue(looks.state.value.on)
        looks.follow(Session())
        assertFalse("each call starts with screen help off", looks.state.value.on)
    }

    @Test
    fun `the first picture of a call asks first, its OK lasts for this call only`() {
        val session = onFor()
        press("What does this query do?")
        assertEquals(listOf(false), captures)
        assertEquals(ScreenLooks.Ask.Unread, looks.state.value.ask)
        assertTrue("nothing goes before the answer", session.sent.isEmpty())
        looks.sendAnyway()
        assertEquals(1, session.sent.size)
        val sent = session.sent.single()
        assertEquals("What does this query do?", sent.question)
        assertNotNull(sent.frame)
        assertEquals(1200 * 540, sent.frame!!.width * sent.frame!!.height)
        assertFalse(sent.deeper)
        // The next look in the same call goes at once.
        press("And this one?")
        assertNull(looks.state.value.ask)
        assertEquals(2, session.sent.size)
        // A new call asks again.
        val next = onFor(Session())
        press()
        assertEquals(ScreenLooks.Ask.Unread, looks.state.value.ask)
        assertTrue(next.sent.isEmpty())
    }

    @Test
    fun `a new screen share asks again, our own picture's moment does not`() {
        val session = onFor()
        press()
        looks.sendAnyway()
        // Our own look: the windows go and come back, and the share state with them.
        looks.sharing(true)
        press()
        assertNull("the picture's own moment is no new share", looks.state.value.ask)
        assertEquals(2, session.sent.size)
        looks.sharing(false)
        now += ScreenLooks.SHARE_QUIET_MS
        looks.sharing(true)
        press()
        assertEquals(ScreenLooks.Ask.Unread, looks.state.value.ask)
    }

    @Test
    fun `don't send forgets the picture, and a secret in the question asks before anything goes`() {
        val session = onFor()
        press()
        looks.dropLook()
        assertNull(looks.state.value.ask)
        assertTrue(session.sent.isEmpty())
        assertNull("nothing was sent, so nothing is kept", looks.state.value.looked)

        val key = listOf("sk", "live").joinToString("_") + "_" + "0123456789abcdefghij"
        looks.ask("Why is STRIPE_SECRET=$key failing?")
        assertEquals(ScreenLooks.Ask.Secret, looks.state.value.ask)
        assertTrue(session.sent.isEmpty())
        looks.sendAnyway()
        assertEquals(1, session.sent.size)
        assertNull("a question alone has no picture", session.sent.single().frame)

        // With a picture, the question's OK is not the picture's: it asks about that too.
        press("password=hunter2!")
        assertEquals(ScreenLooks.Ask.Secret, looks.state.value.ask)
        looks.sendAnyway()
        assertEquals(ScreenLooks.Ask.Unread, looks.state.value.ask)
        looks.sendAnyway()
        assertEquals(2, session.sent.size)
    }

    @Test
    fun `a test page named in the question is refused before Android is asked, a private app after`() {
        val session = onFor()
        looks.look("Explain this on www.hackerrank.com/test/7")
        assertTrue(captures.isEmpty())
        assertEquals(ScreenLooks.Line.TestPage, looks.state.value.line)
        looks.ask("I'm in Respondus LockDown Browser")
        assertEquals(ScreenLooks.Line.TestPage, looks.state.value.line)

        // A private app's window: all black in Android's picture.
        press(picture = screen(Color.BLACK))
        assertEquals(ScreenLooks.Line.PrivateApp, looks.state.value.line)
        assertNull(looks.state.value.ask)
        assertFalse(looks.state.value.capturing)
        assertTrue(session.sent.isEmpty())
    }

    @Test
    fun `cancel in Android's dialog says nothing, a failure says so, one press at a time`() {
        onFor()
        looks.look("")
        assertTrue(looks.state.value.capturing)
        looks.look("")
        assertEquals("a second press waits", ScreenLooks.Line.Busy, looks.state.value.line)
        assertEquals(1, captures.size)
        looks.shotEnded(taken = false, cancelled = true)
        assertFalse(looks.state.value.capturing)
        assertEquals(1, looks.state.value.lineSerial)
        looks.look("")
        looks.shotEnded(taken = false, cancelled = false)
        assertEquals(ScreenLooks.Line.CaptureFailed, looks.state.value.line)
        captureWorks = false
        looks.look("")
        assertEquals(ScreenLooks.Line.CaptureFailed, looks.state.value.line)
        assertFalse(looks.state.value.capturing)
    }

    @Test
    fun `the chips ask again about the same picture for five minutes, Go deeper too`() {
        val session = onFor()
        press("Why does it fail?")
        looks.sendAnyway()
        val picture = session.sent.single().frame
        looks.again(ScreenHelp.Again.Shorter, "h1")
        val shorter = session.sent.last()
        assertEquals(ScreenHelp.againQuestion("Why does it fail?", ScreenHelp.Again.Shorter), shorter.question)
        assertTrue("the same picture, never a new one", shorter.frame === picture)
        assertEquals("h1", shorter.rewriteOf)
        assertEquals(ScreenHelp.Again.Shorter, shorter.again)
        assertEquals(listOf(false), captures)
        looks.again(ScreenHelp.Again.Deeper, "h2")
        val deeper = session.sent.last()
        assertTrue(deeper.deeper)
        assertNull("Go deeper is a new answer, not a rewrite", deeper.rewriteOf)
        assertEquals("Why does it fail?", deeper.question)

        scope.advanceTimeBy(ScreenHelp.KEEP_LAST_FOR_MS + 1)
        scope.runCurrent()
        assertFalse(looks.state.value.canAgain)
        assertNull(looks.state.value.looked)
        val before = session.sent.size
        looks.again(ScreenHelp.Again.Shorter, "h3")
        assertEquals("gone after five minutes", before, session.sent.size)
    }

    @Test
    fun `chips work on a question asked without a picture`() {
        val session = onFor()
        looks.ask("Write a SQL join for orders and users")
        assertEquals("no picture: nothing to ask about first", 1, session.sent.size)
        assertTrue(looks.state.value.canAgain)
        assertNull("no look line without a picture", looks.state.value.looked)
        looks.again(ScreenHelp.Again.Urdu, "h1")
        val urdu = session.sent.last()
        assertNull(urdu.frame)
        assertTrue(urdu.question.startsWith("Write a SQL join for orders and users\n\n"))
        assertTrue(urdu.question.contains("simple Urdu"))
    }

    @Test
    fun `look closer is a new, larger picture with the last question`() {
        val session = onFor()
        press("What is this error?")
        looks.sendAnyway()
        press(closer = true, picture = screen(width = 1080, height = 2400))
        assertEquals(listOf(false, true), captures)
        val closer = session.sent.last()
        assertEquals("What is this error?", closer.question)
        assertEquals(1080, closer.frame!!.width)
    }

    @Test
    fun `keep stores the picture only with the recording still running`() {
        val session = onFor()
        press()
        looks.sendAnyway()
        assertTrue(looks.state.value.looked!!.canKeep)
        assertFalse(looks.state.value.looked!!.kept)
        looks.keep()
        scope.runCurrent()
        assertEquals("rec-1", kept.single().second)
        assertEquals(12_000L, kept.single().first.offsetMs)
        assertTrue(looks.state.value.looked!!.kept)
        looks.keep()
        scope.runCurrent()
        assertEquals("kept once", 1, kept.size)

        press()
        live = "rec-2"
        looks.keep()
        scope.runCurrent()
        assertEquals("never into another recording", 1, kept.size)
        assertFalse(looks.state.value.looked!!.canKeep)
        assertEquals(2, session.sent.size)
    }

    @Test
    fun `turning it off forgets the last look at once`() {
        onFor()
        press()
        looks.sendAnyway()
        assertNotNull(looks.state.value.looked)
        looks.setOn(false)
        assertNull(looks.state.value.looked)
        assertFalse(looks.state.value.canAgain)
    }
}
