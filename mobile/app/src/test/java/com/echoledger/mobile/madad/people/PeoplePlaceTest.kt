package com.echoledger.mobile.madad.people

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.isHeading
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.text.TextLayoutResult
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
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/** People & projects under the finger: open, read a proof, hear it, answer, and what a viewer and a phone without a line see. */
class PeoplePlaceTest : ScreenTest() {
    private val people = FakePeople()
    private val heard = mutableListOf<Pair<String, Long>>()
    private val went = mutableListOf<String>()
    private val toasts = EchoToastState()

    @Before
    fun at() = AppClock.fix(PeopleSample.NOW, PeopleSample.ZONE)

    @After
    fun away() = AppClock.reset()

    private fun open(viewer: Boolean = false, here: Set<String> = setOf("r1", "r2"), language: String = "en") = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            CompositionLocalProvider(
                LocalEchoToasts provides toasts,
                LocalAccountEntry provides AccountEntry("AK") {},
                LocalPeopleNames provides true
            ) {
                PeopleTheme(language) {
                    PeoplePages(
                        PeopleSample.NAMES,
                        PeopleAround(
                            people,
                            viewer,
                            hears = { it in here },
                            onHear = { id, at -> heard += id to at },
                            onProject = { went += "project $it" },
                            onAdd = { went += "add" },
                            onRest = { went += "rest" },
                            onLoose = { went += "loose" }
                        )
                    )
                }
            }
        }
    }

    private fun card(id: String) = hasTestTag(PERSON_CARD_TAG + id)

    private fun button(text: String) = says(text, whole = true) and hasClickAction()

    private fun row(text: String) = says(text) and hasClickAction()

    private fun there(matcher: SemanticsMatcher) = compose.onAllNodes(matcher).fetchSemanticsNodes().isNotEmpty()

    private fun sees(text: String) = there(says(text))

    private fun wait(text: String) = pumpUntil(text) { sees(text) }

    private fun tap(matcher: SemanticsMatcher) {
        pumpUntil("something to tap: ${matcher.description}") { there(matcher) }
        compose.onAllNodes(matcher)[0].performClick()
        compose.waitForIdle()
    }

    /** The sheet stands over the page, so its button is the last one of that name. */
    private fun inSheet(text: String) {
        val named = compose.onAllNodes(button(text))
        named[named.fetchSemanticsNodes().size - 1].performClick()
        compose.waitForIdle()
    }

    private fun james() {
        open()
        wait("Waits for your yes")
        tap(card("james"))
        wait("What counts now")
    }

    @Test
    fun `the list says who, when, what was agreed and what is to settle`() {
        open()
        wait("Waits for your yes")
        for (text in listOf("James · Harbor Foods", "Client · 3 calls · 1 document", "tomorrow")) assertTrue(text, sees(text))
        for (text in listOf("5,000 SAR plus tax", "Logo files", "2 agreed", "3 still open")) assertTrue(text, sees(text))
        assertTrue("one inside another says so", sees("in James · Harbor Foods"))
        assertTrue("nothing known is said too", sees("No call yet"))
        val stop = compose.onNode(card("james")).fetchSemanticsNode().config
        assertEquals("each card is one stop with one tap", Role.Button, stop[SemanticsProperties.Role])
        assertTrue(stop[SemanticsProperties.Text].size > 5)
    }

    @Test
    fun `filters and the search leave whom they mean`() {
        open()
        wait("Suppliers 1")
        tap(button("Suppliers 1"))
        pumpUntil("the supplier alone") { there(card("noor")) && !there(card("james")) }
        tap(button("All 3"))
        pumpUntil("everybody again") { there(card("james")) }
        compose.onNode(hasSetTextAction()).performTextInput("5000")
        pumpUntil("the price finds James") { there(card("james")) && !there(card("noor")) && !there(card("bilal")) }
        compose.onNode(hasSetTextAction()).performTextInput("9")
        wait("Nothing found")
    }

    @Test
    fun `the ways to the pages of today are there`() {
        open()
        tap(row("2 calls are in no file yet"))
        tap(row("Projects, folders and archive"))
        tap(button("Add a person or project"))
        tap(card("james"))
        tap(row("Calls, files and more"))
        assertEquals(listOf("loose", "rest", "add", "project james"), went)
    }

    @Test
    fun `a person's page has its parts in order, each with a heading`() {
        james()
        val headings = compose.onAllNodes(isHeading()).fetchSemanticsNodes()
        val parts = headings.flatMap { node -> node.config[SemanticsProperties.Text].map { it.text } } - "James · Harbor Foods"
        assertEquals(listOf("Waits for your yes", "What counts now", "Promises", "Also known"), parts)
        for (text in listOf("James said yes. Is that right?", "Both agreed", "Before: 6 pages")) assertTrue(text, sees(text))
        for (text in listOf("Late", "Promised 2 times", "3 of 4 read")) assertTrue(text, sees(text))
        assertTrue("without a proof it is not said", !sees("990"))
        assertTrue("private rules are not told of", !sees("rule"))
    }

    @Test
    @Config(qualifiers = "w360dp-h640dp-mdpi")
    fun `a person's page opens at its top, also after it had to wait for the answer`() {
        people.held["james"] = CompletableDeferred()
        open()
        tap(card("james"))
        wait("Calls, files and more")
        people.held.getValue("james").complete(Unit)
        wait("Waits for your yes")
        compose.waitForIdle()
        compose.onNode(says("3 calls") and says("1 document")).assertIsDisplayed()
    }

    @Test
    @GraphicsMode(GraphicsMode.Mode.NATIVE)
    fun `a name of two parts keeps its order where the page is read from the right`() {
        open(language = "ar")
        pumpUntil("the card") { sees("James · Harbor Foods") }
        val laid = mutableListOf<TextLayoutResult>()
        compose.onAllNodes(says("James · Harbor Foods", whole = true), useUnmergedTree = true)[0]
            .performSemanticsAction(SemanticsActions.GetTextLayoutResult) { it(laid) }
        val name = laid.single()
        val at = { part: String -> name.getBoundingBox(name.layoutInput.text.text.indexOf(part)).left }
        assertTrue("James at ${at("James")}, Harbor at ${at("Harbor")}", at("James") < at("Harbor"))
    }

    @Test
    fun `nothing of one person stands on the page of the next`() {
        people.persons = { if (it == "james") PeopleSample.person() else PeopleSample.quiet("bilal", "بلال ڈویلپر") }
        people.held["bilal"] = CompletableDeferred()
        james()
        tap(hasContentDescription("Back"))
        tap(card("bilal"))
        assertTrue("while it loads", !sees("What counts now") && !sees("5,000"))
        people.held.getValue("bilal").complete(Unit)
        wait("Madad knows nothing here yet")
        assertTrue(!sees("5,000"))
    }

    @Test
    fun `Right goes out once, and the page is read again`() {
        james()
        val before = people.asked
        val gate = CompletableDeferred<Unit>()
        people.held["james"] = gate
        tap(button("Right"))
        compose.onNode(button("Right")).assertIsNotEnabled()
        gate.complete(Unit)
        wait("Waits for your yes")
        pumpUntil("read again") { people.asked == before + 1 && toasts.current?.message == "Saved" }
        assertEquals(listOf(Triple("f2", Verdict.Right, null)), people.told)
    }

    @Test
    fun `of two readings one tap takes one, or neither, and the page is read again`() {
        people.persons = { PeopleSample.person(PeopleSample.TWO_WAYS) }
        james()
        assertTrue(sees("Two dates. Which one is right?") && sees("Not heard clearly") && sees("Okay, agreed."))
        tap(row("Hear it: "))
        assertEquals(listOf("r1" to 310_000L), heard)
        for (text in listOf("21 December", "25 December", "Neither")) {
            val before = people.asked
            tap(row(text))
            pumpUntil("read again after $text") { people.asked == before + 1 && toasts.current?.message == "Saved" }
        }
        val taps = listOf(Verdict.First, Verdict.Second, Verdict.Neither)
        assertEquals(taps.map { Triple("w1", it, null) }, people.told)
        people.persons = { PeopleSample.person() }
        tap(row("21 December"))
        pumpUntil("the question goes") { !sees("Two dates. Which one is right?") }
    }

    @Test
    fun `a viewer reads both readings and answers nothing`() {
        people.persons = { PeopleSample.person(PeopleSample.TWO_WAYS) }
        open(viewer = true)
        wait("Waits for your yes")
        tap(card("james"))
        wait("Two dates. Which one is right?")
        assertTrue(sees("21 December") && sees("25 December"))
        assertTrue(!there(row("21 December")) && !there(row("25 December")) && !there(button("Neither")))
    }

    @Test
    fun `Fix takes one value, and says in the field what is missing`() {
        james()
        people.refuses = ApiException(422, "words of the server with what was typed", "fix_needs_value")
        tap(button("Fix"))
        compose.onNode(button("Save")).assertIsNotEnabled()
        compose.onNode(hasSetTextAction()).performTextInput("maybe")
        tap(button("Save"))
        wait("Write one clear value")
        assertTrue("the server's words are not shown", !sees("words of the server"))
        people.refuses = null
        compose.onNode(hasSetTextAction()).performTextInput(" 40%")
        pumpUntil("typing takes the mark away") { !sees("Write one clear value") }
        tap(button("Save"))
        pumpUntil("the sheet goes") { !there(button("Save")) }
        assertEquals(listOf(Verdict.Fix, Verdict.Fix), people.told.map { it.second })
        assertEquals("f2", people.told.last().first)
    }

    @Test
    fun `Not important asks once more before it goes`() {
        james()
        tap(button("Not important"))
        wait("Madad will not use this any more")
        assertTrue(people.told.isEmpty())
        tap(button("Cancel"))
        assertTrue(people.told.isEmpty())
        inSheet("Not important")
        wait("Madad will not use this any more")
        inSheet("Not important")
        pumpUntil("it goes") { people.told == listOf<Triple<String, Verdict, String?>>(Triple("f2", Verdict.NotImportant, null)) }
    }

    @Test
    fun `an answer that did not arrive is said, and the sheet stays`() {
        james()
        people.refuses = IOException("no route")
        tap(button("Fix"))
        compose.onNode(hasSetTextAction()).performTextInput("40%")
        tap(button("Save"))
        wait("This was not saved. Try again.")
        assertTrue(there(button("Save")))
    }

    @Test
    fun `what changed meanwhile is read again and said`() {
        james()
        val before = people.asked
        people.refuses = ApiException(409, "changed", "fact_changed")
        tap(button("Right"))
        val said = "This changed in the meantime. Here is the newest."
        pumpUntil("the newest") { people.asked == before + 1 && toasts.current?.message == said }
    }

    @Test
    fun `a proof opens with its words and plays from its second`() {
        james()
        tap(row("Both agreed"))
        wait("Five thousand works for us.")
        tap(says("Hear it: "))
        assertEquals(listOf("r1" to 872_000L), heard)
    }

    @Test
    fun `a screen reader hears of each quote in which language it was said`() {
        james()
        fun voices(quote: String) = compose.onAllNodes(says(quote), useUnmergedTree = true).fetchSemanticsNodes()
            .flatMap { it.config.getOrElse(SemanticsProperties.Text) { emptyList() } }
            .map { text -> text.spanStyles.mapNotNull { it.item.localeList }.flatten().joinToString { it.toLanguageTag() } }
        val quotes = PeopleSample.person().topics.flatMap { it.proof }.mapNotNull { it.quote }
        val shown = quotes.associateWith(::voices).filterValues { it.isNotEmpty() }
        assertTrue("quotes on the page: $shown", shown.isNotEmpty())
        for ((quote, voices) in shown) for (voice in voices) assertEquals(quote, shownLanguage(quote), voice)
    }

    @Test
    fun `no button for a sound that is gone, not on this phone, or never was`() {
        open(here = setOf("r2"))
        wait("Waits for your yes")
        tap(card("james"))
        wait("What counts now")
        tap(row("Both agreed"))
        wait("This is not in the Library of this phone yet.")
        assertTrue(!there(says("Hear it: ")))
    }

    @Test
    fun `a sound that is gone says so, and a paper has none`() {
        james()
        tap(row("James promised"))
        wait("The sound is gone. The words stay.")
    }

    @Test
    fun `whether a person is a man or a woman is not said until our user says it, and they can take it back`() {
        open()
        tap(card("james"))
        wait("Is James a man or a woman?")
        assertTrue(sees("Not said"))
        tap(row("Is James a man or a woman?"))
        wait("Arabic and Urdu have different words for each.")
        tap(button("Woman"))
        pumpUntil("it is saved") { people.forms == mapOf("James" to "her") && toasts.current?.message == "Saved" }
        wait("Woman")
        // One toast at a time: the next one waits until this one is gone.
        toasts.current?.dismiss()
        people.refuses = IOException("no line")
        tap(row("Is James a man or a woman?"))
        tap(button("Not said"))
        pumpUntil("the toast") { toasts.current?.message == "This was not saved. Try again." }
        assertEquals(mapOf("James" to "her"), people.forms)
    }

    @Test
    fun `a server without that part shows nothing of it`() {
        people.forms = null
        open()
        tap(card("james"))
        wait("What counts now")
        assertTrue(!sees("a man or a woman"))
    }

    @Test
    fun `a viewer reads and hears, and answers nothing`() {
        open(viewer = true)
        wait("Waits for your yes")
        assertTrue(!there(button("Add a person or project")))
        tap(card("james"))
        wait("What counts now")
        for (text in listOf("Right", "Fix", "Not important")) assertTrue(text, !there(button(text)))
        tap(row("Both agreed"))
        wait("Five thousand works for us.")
        assertTrue(!there(button("Fix")))
        assertTrue(there(says("Hear it: ")))
    }

    @Test
    fun `without a line only the names are there, and nothing that was said`() {
        people.fails = IOException("no route")
        open()
        wait("You are offline. Only the names are here.")
        assertTrue(there(card("james")) && !sees("5,000"))
        tap(card("james"))
        wait("What was said and agreed is not kept on this phone")
        people.fails = null
        tap(button("Try again"))
        wait("What counts now")
    }

    @Test
    fun `a person that was deleted leaves the page empty with a way back`() {
        james()
        people.fails = ApiException(404, "gone")
        tap(button("Right"))
        wait("This is not here any more")
        assertTrue(!sees("5,000") && !sees("Calls, files and more"))
    }

    @Test
    fun `nobody yet has one thing to do`() {
        people.list = PeopleSample.list("""{"projects": []}""")
        open()
        wait("Nobody here yet")
        tap(button("Add a person or project"))
        assertEquals(listOf("add"), went)
    }
}
