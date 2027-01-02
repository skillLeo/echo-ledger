package com.echoledger.mobile.assist

import android.graphics.Bitmap
import android.graphics.Color
import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.ui.v2.assist.AssistAdapter
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.ScreenRequest
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.ThinkingLevel
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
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
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Screen help's looks on the phone (V23-28): on only when turned on for this call; a picture only on a press, through
 * Android's dialog; a test page, a private app's black picture and a secret in the question stop it; the first picture
 * of each call asks first, and again once its OK is ten minutes old; the call's end turns it off; the chips ask again
 * about the last request for five minutes, a question alone too; Keep only into the running recording.
 */
@OptIn(ExperimentalCoroutinesApi::class)
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class ScreenLooksTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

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

    /** Each press's number, as Android's dialog was asked for it. */
    private val presses = mutableListOf<Int>()
    private var captureWorks = true
    private val kept = mutableListOf<Pair<ScreenLooks.Kept, String>>()
    private var live: String? = "rec-1"

    private val looks = ScreenLooks(
        capture = { closer, number ->
            captureWorks.also {
                if (it) {
                    captures += closer
                    presses += number
                }
            }
        },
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
    fun `an OK lasts ten minutes from when it was given, then the next picture asks again`() {
        val session = onFor()
        press()
        looks.sendAnyway()
        now += ScreenLooks.UNREAD_OK_MS
        press()
        assertNull("ten minutes on, the OK still holds", looks.state.value.ask)
        assertEquals(2, session.sent.size)
        now += 1
        press("And now?")
        assertEquals(ScreenLooks.Ask.Unread, looks.state.value.ask)
        assertEquals("nothing goes before the answer", 2, session.sent.size)
        looks.sendAnyway()
        assertEquals("And now?", session.sent.last().question)
        // The new OK counts from when it was given.
        now += ScreenLooks.UNREAD_OK_MS - 1
        press()
        assertNull(looks.state.value.ask)
        assertEquals(4, session.sent.size)
        // A question alone has no picture to ask about, however long it has been.
        now += ScreenLooks.UNREAD_OK_MS * 3
        looks.ask("Which file is it in?")
        assertNull(looks.state.value.ask)
        assertEquals(5, session.sent.size)
    }

    /**
     * The call ends while Android's dialog is up (AssistHub.active moves away from the session followed): screen help
     * goes off at once, the picture that comes after is never used, and it can't be turned on for the ended call.
     */
    @Test
    fun `the call ending while Android's dialog is up turns screen help off, and the picture is never used`() {
        val active = MutableStateFlow<AssistAdapter?>(null)
        val call =
            ScreenLooks(capture = { closer, _ -> captures.add(closer) }, clock = { now }, scope = scope, io = dispatcher, active = active)
        val session = Session()
        active.value = session
        call.follow(session)
        call.setOn(true)
        scope.runCurrent()
        call.look("What is this?")
        assertTrue(call.state.value.capturing)

        active.value = null
        scope.runCurrent()
        assertFalse(call.state.value.on)
        assertFalse(call.state.value.capturing)
        assertFalse("nothing waits for the picture", call.captured(screen(), "rec-1", 1_000))
        call.shotEnded(taken = true, cancelled = false)
        assertNull(call.state.value.ask)
        assertNull(call.state.value.line)
        assertTrue(session.sent.isEmpty())
        call.setOn(true)
        assertFalse("an ended call's screen help stays off", call.state.value.on)
        call.ask("Still there?")
        assertTrue(session.sent.isEmpty())

        // Another session taking over from the one followed does the same.
        val next = Session()
        active.value = next
        call.follow(next)
        call.setOn(true)
        scope.runCurrent()
        assertTrue(call.state.value.on)
        active.value = Session()
        scope.runCurrent()
        assertFalse(call.state.value.on)
    }

    /** A picture made ready while its press was cancelled and a new press made: used for neither. */
    @Test
    fun `a picture is used only for the press it was taken for`() {
        val session = onFor()
        press()
        looks.sendAnyway()
        looks.look("The first one?")
        looks.beforeUse = {
            looks.beforeUse = null
            looks.shotEnded(taken = false, cancelled = true)
            looks.look("The second one?")
        }
        assertFalse(looks.captured(screen(), "rec-1", 1_000))
        assertEquals("the first press's picture never went", 1, session.sent.size)
        assertTrue("the second press still waits for its own picture", looks.state.value.capturing)
        assertTrue(looks.captured(screen(), "rec-1", 2_000))
        assertEquals("The second one?", session.sent.last().question)
        assertEquals(2, session.sent.size)
        assertFalse(looks.state.value.capturing)
    }

    /**
     * A dialog left open past the recording's 60 s timeout, then accepted after a new press: its picture, and its end,
     * carry its own press's number, so neither is the new press's.
     */
    @Test
    fun `a dialog accepted after its timeout and a new press is never the new press's picture`() {
        val session = onFor()
        press()
        looks.sendAnyway()
        looks.look("The first one?")
        val first = presses.last()
        // The 60 s timeout: the windows come back and the press is over.
        looks.shotEnded(taken = false, cancelled = true, press = first)
        looks.look("The second one?")
        val second = presses.last()
        assertTrue(second != first)

        // The first dialog is accepted now.
        assertFalse(looks.captured(screen(), "rec-1", 1_000, press = first))
        looks.shotEnded(taken = true, cancelled = false, press = first)
        assertEquals("the first press's picture never went", 1, session.sent.size)
        assertTrue("the second press still waits for its own picture", looks.state.value.capturing)
        assertNull(looks.state.value.line)

        assertTrue(looks.captured(screen(), "rec-1", 2_000, press = second))
        assertEquals("The second one?", session.sent.last().question)
        assertFalse(looks.state.value.capturing)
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
