package com.echoledger.mobile.madad.after

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.madad.people.PeopleTheme
import com.echoledger.mobile.madad.people.says
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastState
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.util.AppClock
import java.io.IOException
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/** "What now?", "Check" and "Send" under the finger: what our user reads, what goes out, and what never does. */
class AfterPlaceTest : ScreenTest() {
    private val after = FakeAfter()
    private val door = FakeDoor()
    private val choice = FakeAsks()
    private val went = mutableListOf<String>()

    @Before
    fun at() = AppClock.fix(AfterSample.NOW, AfterSample.ZONE)

    @After
    fun away() = AppClock.reset()

    /** They listen to the recording, as the app does it: another page stands where this one was. */
    private var listening by mutableStateOf(false)

    private fun open() = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            CompositionLocalProvider(LocalEchoToasts provides EchoToastState()) {
                val stays = rememberAfterKept("s1")
                if (listening) return@CompositionLocalProvider
                PeopleTheme("en") {
                    val around = AfterAround(
                        { after },
                        door,
                        onBack = { went += "back" },
                        onHear = { id, at -> went += "hear $id $at" },
                        onKeep = { went += "keep $it" },
                        asks = choice,
                        kept = stays
                    )
                    CallAfter("s1", around) { went += "answer $it" }
                }
            }
        }
    }

    private fun button(text: String) = says(text, whole = true) and hasClickAction()

    private fun there(matcher: SemanticsMatcher) = compose.onAllNodes(matcher).fetchSemanticsNodes().isNotEmpty()

    private fun sees(text: String) = there(says(text))

    private fun wait(text: String) = pumpUntil(text) { sees(text) }

    private fun tap(text: String) {
        pumpUntil("a button: $text") { there(button(text)) }
        compose.onAllNodes(button(text))[0].performClick()
        compose.waitForIdle()
    }

    private fun check() {
        open()
        tap("Check and send")
        wait("Check it once")
    }

    @Test
    fun `from the notice it is two more presses to WhatsApp`() {
        open()
        wait("What now?")
        assertTrue("the best way is marked", sees("Better"))
        assertTrue(sees("40 boxes") && sees("3,200 SAR"))
        assertTrue("it says that nothing went out", sees("Nothing goes until you send it."))

        tap("Check and send")
        wait("Check it once")
        assertTrue("the whole message is read before it goes", sees("It says:"))
        assertTrue("nothing left the app yet", after.pressed.isEmpty() && door.opened.isEmpty())

        tap("Open WhatsApp")
        pumpUntil("WhatsApp") { door.opened.isNotEmpty() }
        assertEquals(listOf("whatsapp https://wa.me/966500004711?text=hello"), door.opened)
        assertEquals(listOf("next", "send"), after.pressed.map { it.first })
        assertEquals("the page that was read", after.call.check?.seen, after.last("next").text("seen"))
        assertEquals("the lock is on unless our user turns it off", "true", after.last("send").text("locks"))
        assertEquals("whatsapp", after.last("send").text("how"))
        assertTrue("a message of theirs is only named when they wrote one", "message" !in after.last("send"))
    }

    @Test
    fun `with one side recorded nothing is marked and each line needs a tick`() {
        after.call = AfterSample.call("one-side")
        open()
        wait("What now?")
        assertFalse("no way is better", sees("Better"))
        assertTrue(sees("Only one side was recorded."))
        assertFalse("no number stands there before our user looked", sees("3,200"))

        tap("Check and send")
        wait("Check it once")
        val ticks = compose.onAllNodes(isToggleable())
        assertEquals(3, ticks.fetchSemanticsNodes().size)
        for (n in 0..2) ticks[n].assertIsOff()
        assertFalse("nothing can go out", there(button("Open WhatsApp")))

        val sheet = checkNotNull(after.call.check)
        val first = sheet.groups.first().rows.first()
        after.afterChange = { ready(after.call, it.text("id")) }
        ticks[0].performClick()
        pumpUntil("the tick") { after.pressed.isNotEmpty() }
        assertEquals("yes", after.last("change").text("do"))
        assertEquals(first.id, after.last("change").text("id"))
        assertEquals("the tick is for what stood there", first.tick?.with?.text("is"), after.last("change").text("is"))
        assertFalse("two lines still wait", there(button("Open WhatsApp")))
        for (n in 1..2) {
            compose.waitForIdle()
            compose.onAllNodes(isToggleable())[n].performClick()
            pumpUntil("tick $n") { after.count("change") == n + 1 }
        }
        pumpUntil("it can go out") { there(button("Open WhatsApp")) }
    }

    @Test
    fun `something free stands there with its name alone until our user presses that it is in the price`() {
        after.call = AfterSample.call("gift")
        val row = checkNotNull(after.call.check).groups.flatMap { it.rows }.first { it.says == "Fitting" }
        val said = listOf("“The fitting is free too.”", "“But I have to ask my boss.”")
        assertEquals("what was said is for our user alone", said, row.onlyYou)
        assertFalse("not a word of it in what goes out", said.any { it.trim('“', '”') in checkNotNull(after.call.check?.send).message })
        after.afterChange = { AfterSample.call("gift-in-price") }
        check()
        assertTrue("both sentences stand there for our user", sees("The fitting is free too.") && sees("But I have to ask my boss."))
        val boxes = compose.onAllNodes(hasContentDescription("Only you")).fetchSemanticsNodes()
        assertEquals("beside the name and over what was said about each of the three", 4, boxes.size)
        assertFalse("nobody but our user says it", there(says("in the price", whole = true)))
        assertTrue("it can go out as it is", there(button("Open WhatsApp")))

        val buttons = compose.onAllNodes(button("It is in the price"))
        assertEquals(3, buttons.fetchSemanticsNodes().size)
        buttons[1].performClick()
        pumpUntil("the press") { after.pressed.isNotEmpty() }
        assertEquals("in_price", after.last("change").text("do"))
        assertEquals(row.id, after.last("change").text("id"))
        assertEquals("the press is for what stood there", row.gift?.with?.text("is"), after.last("change").text("is"))
        pumpUntil("the way back") { there(button("Undo")) }
        assertTrue("and it stands there in our user's words", there(says("in the price", whole = true)))
        assertTrue("our user still sees what was said", sees("But I have to ask my boss."))
    }

    /** The page after the tick of [id]; with the last one it can go out. */
    private fun ready(page: CallPage, id: String): CallPage {
        val sheet = checkNotNull(page.check)
        val groups = sheet.groups.map { group ->
            group.copy(rows = group.rows.map { if (it.id == id) it.copy(ready = true, tick = null, held = "") else it })
        }
        val all = groups.flatMap { it.rows }.all { it.ready }
        val whole = AfterSample.call("ready").check
        val question = if (all) null else sheet.question
        val seen = if (all) whole?.seen else null
        return page.copy(check = sheet.copy(groups = groups, question = question, seen = seen, send = whole?.send))
    }

    @Test
    fun `listening to the recording loses nothing of what they typed`() {
        check()
        val field = compose.onAllNodes(hasSetTextAction())[0]
        field.performTextClearance()
        field.performTextInput("Please look at this")
        compose.waitForIdle()
        listening = true
        compose.waitForIdle()
        assertFalse("another page is open", sees("Check it once"))
        listening = false
        wait("Check it once")
        assertTrue(there(hasText("Please look at this")))
        tap("Open WhatsApp")
        pumpUntil("WhatsApp") { door.opened.isNotEmpty() }
        assertEquals("Please look at this", after.last("send").text("message"))
    }

    @Test
    fun `a question stands alone and nothing goes out before its answer`() {
        after.call = AfterSample.call("question")
        check()
        assertTrue(sees("Which money did you mean?") && sees("1 of 2"))
        assertFalse(there(button("Open WhatsApp")) || there(button("Send the PDF")))
        after.afterChange = { AfterSample.call("ready") }
        tap("3,200 AED")
        pumpUntil("the page without a question") { there(button("Open WhatsApp")) }
        assertEquals("pick", after.last("change").text("do"))
        assertEquals("1", after.last("change").text("n"))
    }

    @Test
    fun `the last four digits are asked for and go out with the next press`() {
        val asks = "Type the last 4 digits of their phone."
        after.fails["send"] = ApiException(422, asks, "last4_needed")
        check()
        tap("Open WhatsApp")
        wait(asks)
        assertTrue(door.opened.isEmpty())
        val fields = compose.onAllNodes(hasSetTextAction())
        fields[fields.fetchSemanticsNodes().size - 1].performTextInput("47 11 9")
        compose.waitForIdle()
        tap("Open WhatsApp")
        pumpUntil("WhatsApp") { door.opened.isNotEmpty() }
        assertEquals("4711", after.last("send").text("last4"))
        val stamps = after.pressed.filter { it.first == "send" }.map { it.second.text("press") }
        assertEquals("the same press is one link", stamps[0], stamps[1])
    }

    @Test
    fun `without a word nothing goes, and an own text goes as it was typed`() {
        check()
        val field = compose.onAllNodes(hasSetTextAction())[0]
        field.performTextClearance()
        compose.waitForIdle()
        compose.onNode(button("Open WhatsApp")).assertIsNotEnabled()
        field.performTextInput("Please look at this")
        compose.waitForIdle()
        assertFalse("what it meant before is not said any more", sees("It says:"))
        tap("Open WhatsApp")
        pumpUntil("WhatsApp") { door.opened.isNotEmpty() }
        assertEquals("Please look at this", after.last("send").text("message"))
    }

    @Test
    fun `another message than the one that was read does not go out`() {
        after.send = after.send.copy(message = "Something else now")
        check()
        tap("Open WhatsApp")
        // What stands in a field is no text of the page.
        pumpUntil("the new message") { there(hasText("Something else now")) }
        assertTrue(door.opened.isEmpty())
        assertEquals(0, after.count("send"))
        tap("Open WhatsApp")
        pumpUntil("WhatsApp") { door.opened.isNotEmpty() }
    }

    @Test
    fun `only a copy is the PDF and asks nobody for an answer`() {
        open()
        tap("Only send a copy")
        wait("No answer is needed")
        assertFalse(there(button("Open WhatsApp")))
        tap("Send the PDF")
        pumpUntil("the share sheet") { door.opened.isNotEmpty() }
        assertEquals(listOf("paper page.pdf"), door.opened)
        assertEquals("no link was made", 0, after.count("send"))
    }

    @Test
    fun `without WhatsApp the share sheet is first`() {
        door.hasWhatsApp = false
        check()
        assertFalse(there(button("Open WhatsApp")))
        tap("Another app")
        pumpUntil("the share sheet") { door.opened.isNotEmpty() }
        assertEquals("link", after.last("send").text("how"))
        assertTrue(door.opened.single().startsWith("share hello"))
    }

    @Test
    fun `what nobody has looked at yet stands there in its own words, and the page says so`() {
        val note = "Madad heard this. You have not checked all of it yet."
        after.call = AfterSample.call("ready").copy(
            state = "none",
            check = null,
            heard = listOf(Told(value = "“The website is five thousand riyals”")),
            heardNote = note
        )
        open()
        wait("What now?")
        assertTrue(sees("“The website is five thousand riyals”") && sees(note))
        assertFalse("a quote is no open question", sees(after.call.words.say("has_question")))
    }

    @Test
    fun `keep it for me sends nothing and says no more`() {
        after.call = AfterSample.call("keep")
        open()
        wait("What now?")
        assertFalse(sees("Better"))
        assertTrue("why it is marked", sees(after.call.because))
        tap("Keep it for me")
        assertEquals(listOf("keep s1"), went)
        assertTrue(after.pressed.isEmpty())
    }

    @Test
    fun `our user says which voice is theirs`() {
        after.call = AfterSample.call("who")
        open()
        wait("Which voice is yours?")
        after.call = AfterSample.call("making")
        tap("This is me")
        wait("Madad is reading your call")
        assertEquals("A", after.last("want").text("voice"))
        after.call = AfterSample.call("ready")
        pumpUntil("Check opens by itself, because they asked for it") {
            compose.mainClock.advanceTimeBy(1_000)
            sees("Check it once")
        }
        assertTrue(door.opened.isEmpty())
    }

    @Test
    fun `it says when nothing opened, and when the line broke`() {
        door.opens = false
        check()
        tap("Send the PDF")
        wait("No app could open this, so nothing was sent.")
        after.fails["next"] = IOException("no line")
        tap("Open WhatsApp")
        wait("There is no connection right now.")
        assertFalse(sees("no line"))
    }

    @Test
    fun `a recording in no project says so`() {
        after.broken = ApiException(404, "Not found")
        open()
        wait("This page does not open here")
        assertTrue(sees("The recording is in no project"))
    }

    @Test
    fun `when it asks is chosen here`() {
        open()
        wait("What now?")
        tap("Ask me after a call")
        wait("Only with a price or a date")
        tap("Never")
        pumpUntil("the choice") { choice.asks == Asks.Never }
    }

    @Test
    fun `a page that went out shows the way to its answer`() {
        after.call = AfterSample.call("sent")
        open()
        wait("This page is sent.")
        assertFalse(there(button("Check and send")))
        tap("See the answer")
        assertEquals(listOf("answer ${after.call.page}"), went)
    }

    @Test
    fun `a line can be heard where it was said`() {
        check()
        compose.onAllNodes(says("Hear it at 2:31") and hasClickAction())[0].performClick()
        compose.waitForIdle()
        assertEquals(listOf("hear s1 151000"), went)
        assertNotEquals(0, after.reads)
    }
}
