package com.echoledger.mobile.madad.people

import android.net.Uri
import android.view.Window
import android.view.WindowManager
import androidx.activity.compose.LocalActivity
import androidx.activity.compose.LocalActivityResultRegistryOwner
import androidx.activity.result.ActivityResultRegistry
import androidx.activity.result.ActivityResultRegistryOwner
import androidx.activity.result.contract.ActivityResultContract
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.isHeading
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import androidx.core.app.ActivityOptionsCompat
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.LocalPeopleNames
import com.echoledger.mobile.ui.v2.components.EchoToastState
import com.echoledger.mobile.ui.v2.shell.AccountEntry
import com.echoledger.mobile.ui.v2.shell.LocalAccountEntry
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.util.AppClock
import java.io.IOException
import kotlinx.coroutines.CompletableDeferred
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/** "Teach Madad" under the finger: the way in, the three steps, what costs money, a private rule, and a phone without a line. */
class TeachPlaceTest : ScreenTest() {
    private val people = FakePeople()
    private val teach = FakeTeach()
    private val toasts = EchoToastState()
    private var window: Window? = null

    /** The phone's own picker: it gives back [picked] at once. */
    private class Files(var picked: List<Uri> = emptyList()) : ActivityResultRegistryOwner {
        var asked = 0

        override val activityResultRegistry: ActivityResultRegistry = object : ActivityResultRegistry() {
            override fun <I : Any?, O : Any?> onLaunch(
                requestCode: Int,
                contract: ActivityResultContract<I, O>,
                input: I,
                options: ActivityOptionsCompat?
            ) {
                asked++
                dispatchResult(requestCode, picked)
            }
        }
    }

    private val files = Files()

    @Before
    fun at() = AppClock.fix(PeopleSample.NOW, PeopleSample.ZONE)

    @After
    fun away() = AppClock.reset()

    /** [windowKnown] false: nobody can say whether the window is left out of screen shares. */
    private fun open(viewer: Boolean = false, source: TeachSource? = teach, language: String = "en", windowKnown: Boolean = true) = show {
        val activity = LocalActivity.current
        window = activity?.window
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            CompositionLocalProvider(
                LocalEchoToasts provides toasts,
                LocalAccountEntry provides AccountEntry("AK") {},
                LocalPeopleNames provides true,
                LocalActivityResultRegistryOwner provides files,
                LocalActivity provides activity.takeIf { windowKnown }
            ) {
                PeopleTheme(language) { PeoplePages(PeopleSample.NAMES, PeopleAround(people, viewer, teach = source)) }
            }
        }
    }

    private fun button(text: String) = says(text, whole = true) and hasClickAction()

    private fun there(matcher: SemanticsMatcher) = compose.onAllNodes(matcher).fetchSemanticsNodes().isNotEmpty()

    private fun sees(text: String) = there(says(text))

    private fun wait(text: String) = pumpUntil(text) { sees(text) }

    private fun tap(matcher: SemanticsMatcher) {
        pumpUntil("something to tap: ${matcher.description}") { there(matcher) }
        compose.onAllNodes(matcher)[0].performClick()
        compose.waitForIdle()
    }

    private fun card(id: String) = hasTestTag(PERSON_CARD_TAG + id)

    private fun field(label: String) = hasSetTextAction() and says(label)

    private fun teachJames() {
        tap(card("james"))
        tap(button("Teach Madad"))
        wait("Teach Madad about James")
        wait("Do it once.")
    }

    private fun said(message: String) = pumpUntil(message) { message in toasts.current?.message.orEmpty() }

    @Test
    fun `the way in is on a person's page, and a viewer has none`() {
        open(viewer = true)
        tap(card("james"))
        wait("What counts now")
        assertFalse(sees("Teach Madad"))
    }

    @Test
    fun `without a place to teach there is no way in`() {
        open(source = null)
        tap(card("james"))
        wait("What counts now")
        assertFalse(sees("Teach Madad"))
    }

    @Test
    fun `where nothing is known yet the empty page leads to it`() {
        people.persons = { PeopleSample.quiet("james", "James · Harbor Foods") }
        teach.sources = SourcesAnswer()
        open()
        teachJames()
        wait("Add something first.")
        assertFalse("nothing was read, so nothing is ready", sees("Madad is ready"))
        tap(hasContentDescription("Back"))
        wait("Madad knows nothing here yet")
    }

    @Test
    fun `the three steps stand one under the other, each with a heading`() {
        open()
        teachJames()
        wait("WhatsApp chat with James")
        val headings = compose.onAllNodes(isHeading()).fetchSemanticsNodes()
        val steps = headings.flatMap { node -> node.config[SemanticsProperties.Text].map { it.text } }.filter {
            it in
                setOf("Add", "Check", "Try")
        }
        assertEquals(listOf("Add", "Check", "Try"), steps)
        for (text in listOf("3 pages", "Pasted text", "31 min", "Voice note")) assertTrue(text, sees(text))
        for (text in listOf("Could not read", "Reading", "Madad is reading")) assertTrue(text, sees(text))
        assertTrue("a call without a name is a call", there(says("Call", whole = true)))
        assertTrue("the fact that waits stands in Check", there(button("Right")))
    }

    @Test
    fun `it looks again by itself while something is read, and says when it is ready`() {
        open()
        teachJames()
        wait("Madad is reading")
        val before = people.asked
        teach.sources = TeachSample.sources(TeachSample.ALL_READ)
        compose.mainClock.advanceTimeBy(OldCallsNow.LOOK_MS + 100)
        wait("Madad is ready for James")
        assertEquals(before + 1, people.asked)
        compose.mainClock.advanceTimeBy(10 * OldCallsNow.LOOK_LATER_MS)
        compose.waitForIdle()
        assertEquals("then nothing asks any more", before + 1, people.asked)
    }

    @Test
    fun `a pasted text is sent once, and the sheet goes`() {
        open()
        teachJames()
        tap(button("Paste text"))
        compose.onNode(button("Add")).assertIsNotEnabled()
        compose.onNode(field("Your text")).performTextInput("James: 4,000 is fine.")
        tap(button("Add"))
        pumpUntil("the sheet goes") { !there(field("Your text")) }
        assertEquals(listOf("text james: James: 4,000 is fine."), teach.told)
        said("Saved")
    }

    @Test
    fun `a text that was not taken stays in its field, with the reason`() {
        open()
        teachJames()
        tap(button("Paste text"))
        teach.refuses = IOException("no route")
        compose.onNode(field("Your text")).performTextInput("James: 4,000 is fine.")
        tap(button("Add"))
        wait("You are offline. This was not saved.")
        assertTrue(there(field("Your text") and hasEditable("James: 4,000 is fine.")))
    }

    private fun hasEditable(text: String) = SemanticsMatcher("holds \"$text\"") {
        SemanticsProperties.EditableText in it.config && it.config[SemanticsProperties.EditableText].text == text
    }

    @Test
    fun `every picked file is sent, and the one that is refused is named`() {
        files.picked = listOf("Plan.pdf", "Film.mp4", "Chat.txt").map { Uri.parse("content://docs.test/$it") }
        teach.refusedFiles["Film.mp4"] = WhyNot.WrongFile
        open()
        teachJames()
        tap(button("Upload files"))
        pumpUntil("all three") { teach.told.size == 3 }
        assertEquals(listOf("file james: Plan.pdf", "file james: Film.mp4", "file james: Chat.txt"), teach.told)
        said("Only PDF, Word (.docx), text and Markdown files can be added.")
        assertTrue("Film.mp4" in toasts.current!!.message)
    }

    @Test
    fun `a picker that is closed without a file sends nothing`() {
        open()
        teachJames()
        tap(button("Upload files"))
        pumpUntil("the picker") { files.asked == 1 }
        assertTrue(teach.told.isEmpty())
        assertTrue(there(button("Upload files")))
    }

    @Test
    fun `earlier calls have their price first, and the button sends what stands on it`() {
        teach.calls = TeachSample.calls()
        open()
        teachJames()
        wait("14 earlier calls are not read yet")
        for (text in listOf("190 min · $2.98", "The newest ones first.")) assertTrue(text, sees(text))
        for (text in listOf("$2.60 left this month", "1 uploaded recording is left out")) assertTrue(text, sees(text))
        teach.next = TeachSample.calls(TeachSample.GOING)
        tap(button("Read 12 calls for $2.54"))
        wait("4 read, 8 waiting")
        assertEquals(listOf("read james: 12 for 2.54"), teach.told)
        teach.next = TeachSample.calls()
        tap(button("Stop"))
        wait("Stopped. What was read stays.")
        assertEquals("stop james", teach.told.last())
    }

    @Test
    fun `a dearer sum is shown first, and paid only with a yes of its own`() {
        teach.calls = TeachSample.calls()
        open()
        teachJames()
        wait("Read 12 calls for $2.54")
        teach.refuses = ApiException(409, "x", "price_changed")
        teach.calls = TeachSample.calls(TeachSample.DEARER)
        tap(button("Read 12 calls for $2.54"))
        wait("The price changed, so nothing was read.")
        assertEquals(1, teach.told.size)
        teach.refuses = null
        teach.next = TeachSample.calls(TeachSample.GOING)
        tap(button("Read 12 calls for $2.90"))
        wait("4 read, 8 waiting")
        assertEquals("read james: 12 for 2.9", teach.told.last())
    }

    @Test
    fun `after a lost answer nothing is offered until it is known what was paid`() {
        teach.calls = TeachSample.calls()
        open()
        teachJames()
        wait("Read 12 calls for $2.54")
        teach.refuses = IOException("reset")
        teach.looksFail = IOException("reset")
        tap(button("Read 12 calls for $2.54"))
        wait("No answer came back.")
        compose.onNode(button("Read 12 calls for $2.54")).assertIsNotEnabled()
        assertEquals(1, teach.told.size)
    }

    @Test
    fun `my voice is chosen for the sum that stands on it`() {
        teach.calls = TeachSample.calls(TeachSample.ASKS)
        open()
        teachJames()
        wait("Which one is you?")
        assertEquals(2, compose.onAllNodes(says("This is me · read again for $0.21") and hasClickAction()).fetchSemanticsNodes().size)
        teach.next = TeachSample.calls(TeachSample.DONE)
        tap(says("I can send the draft on Sunday.") and hasClickAction())
        pumpUntil("the question goes") { !sees("Which one is you?") }
        assertEquals(listOf("voice james: r7 1 for 0.21"), teach.told)
    }

    @Test
    fun `an answer to a fact goes out once, and then all is checked`() {
        settles()
        teach.sources = TeachSample.sources(TeachSample.ALL_READ)
        open()
        teachJames()
        assertFalse(sees("All checked"))
        tap(button("Right"))
        wait("All checked")
        assertEquals(Triple("f2", Verdict.Right, null), people.told.single())
        assertFalse(sees("Add something first."))
    }

    /** Once our user has answered, no fact waits any more. */
    private fun settles() {
        people.persons = { if (people.told.isEmpty()) PeopleSample.person() else PeopleSample.quiet("james", "James · Harbor Foods") }
    }

    private fun say(words: String) {
        compose.onNode(field("What could James say?")).performTextInput(words)
        tap(button("Try"))
    }

    @Test
    fun `a sentence shows what the call would show`() {
        open()
        teachJames()
        compose.onNode(button("Try")).assertIsNotEnabled()
        say("The website is 4,000 riyals.")
        wait("Careful: the price changed")
        for (text in listOf("5,000 SAR", "4,000 SAR", "Five thousand works for us.")) assertTrue(text, sees(text))
        assertEquals(listOf("try james: The website is 4,000 riyals."), teach.told)
    }

    @Test
    fun `what was just confirmed counts in the answer that stands there`() {
        settles()
        open()
        teachJames()
        say("Fifty percent first.")
        wait("Careful: the price changed")
        teach.answer = { TeachSample.tried(TeachSample.QUIET) }
        tap(button("Right"))
        wait("Nothing to fix")
        assertEquals(List(2) { "try james: Fifty percent first." }, teach.told)
    }

    @Test
    fun `quiet, nobody could look, and no line are three different answers`() {
        teach.answer = { TeachSample.tried(TeachSample.QUIET) }
        open()
        teachJames()
        say("Good morning.")
        wait("Madad stays quiet. “Good morning.” needs no check.")
        teach.answer = { Tried("not_checked") }
        tap(button("Try"))
        wait("Madad could not look at it just now.")
        assertFalse(sees("Nothing to fix"))
        teach.answer = { Tried("off") }
        tap(button("Try"))
        wait("This kind of warning is turned off for now.")
        assertFalse(sees("Nothing to fix"))
        teach.refuses = IOException("no route")
        tap(button("Try"))
        wait("You are offline")
    }

    private fun kept() = (window!!.attributes.flags and WindowManager.LayoutParams.FLAG_SECURE) != 0

    @Test
    fun `a private rule stands behind one press, and its words only in a window that no share shows`() {
        teach.answer = { TeachSample.tried(TeachSample.RULE) }
        open()
        teachJames()
        say("4,000 is all we have.")
        wait("Private rule")
        assertFalse(kept())
        assertFalse(sees("4,500") || sees("your rule"))
        tap(button("Show"))
        wait("This is against your rule")
        assertTrue(kept())
        assertTrue(sees("4,500"))
        teach.answer = { TeachSample.tried(TeachSample.QUIET) }
        tap(button("Try"))
        wait("Nothing to fix")
        assertFalse("it is let go with the rule", kept())
    }

    @Test
    fun `where nobody can say that the window is left out the rule's words are not written`() {
        teach.answer = { TeachSample.tried(TeachSample.RULE) }
        open(windowKnown = false)
        teachJames()
        say("4,000 is all we have.")
        tap(button("Show"))
        wait("Check your rule")
        compose.waitForIdle()
        assertFalse(sees("4,500") || sees("against your rule"))
    }

    @Test
    fun `an account without the checks has no Try, and one without the sources no paste`() {
        teach.tries = false
        teach.sources = null
        open()
        teachJames()
        wait("Calls and files")
        assertFalse(sees("What could James say?"))
        assertFalse(sees("Paste text"))
        assertTrue(there(button("Upload files")))
        assertFalse("nobody knows whether all is read", sees("Madad is ready") || sees("Madad is reading"))
    }

    @Test
    fun `without a line it says so, and Try again brings the page`() {
        open()
        tap(card("james"))
        wait("What counts now")
        people.fails = IOException("no route")
        tap(button("Teach Madad"))
        wait("You are offline")
        assertFalse(there(button("Upload files")))
        people.fails = null
        tap(button("Try again"))
        wait("Do it once.")
    }

    @Test
    fun `while the answer is on its way nothing is claimed`() {
        open()
        tap(card("james"))
        wait("What counts now")
        people.held["james"] = CompletableDeferred()
        tap(button("Teach Madad"))
        assertFalse(sees("Add something first.") || sees("All checked") || there(button("Upload files")))
        people.held.getValue("james").complete(Unit)
        wait("Do it once.")
    }

    @Test
    fun `nothing of one person stands on the page of the next`() {
        people.persons = { if (it == "james") PeopleSample.person() else PeopleSample.quiet("bilal", "بلال ڈویلپر") }
        teach.answer = { TeachSample.tried(TeachSample.QUIET) }
        open()
        teachJames()
        say("Good morning.")
        wait("Nothing to fix")
        tap(hasContentDescription("Back"))
        wait("What counts now")
        tap(hasContentDescription("Back"))
        teach.sources = SourcesAnswer()
        tap(card("bilal"))
        tap(button("Teach Madad"))
        wait("Add something first.")
        assertFalse(sees("Good morning.") || sees("Nothing to fix") || sees("WhatsApp chat with James"))
    }

    @Test
    fun `everything that can be pressed is large enough for a finger`() {
        teach.calls = TeachSample.calls(TeachSample.OFFER.replace("\"questions\": []", QUESTION))
        teach.sources = SourcesAnswer(List(9) { SourceRow("s$it", "File $it", "document", state = SourceRow.READ) }, SourcesAnswer.Meta(9))
        open()
        teachJames()
        wait("Which one is you?")
        assertTrue(there(button("Show all 9")))
        val small = compose.onAllNodes(hasClickAction()).fetchSemanticsNodes()
            .filter { it.size.width < FINGER || it.size.height < FINGER }
            .map { "${it.config.getOrNull(SemanticsProperties.Text)} ${it.size}" }
        assertEquals(emptyList<String>(), small)
    }

    private companion object {
        /** 48 dp on a screen with one pixel for each. */
        const val FINGER = 48

        val QUESTION = "\"questions\": " + TeachSample.ASKS.substringAfter("\"questions\": ").dropLast(2)
    }
}
