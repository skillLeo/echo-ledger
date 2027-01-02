package com.echoledger.mobile.ui.v2

import android.net.Uri
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.calls.CallPictures
import com.echoledger.mobile.calls.CallShot
import com.echoledger.mobile.calls.CallShots
import com.echoledger.mobile.calls.SavedAfterClose
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ReadinessFixtures
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.peekRecording
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.ui.KeepDiscardCard
import com.echoledger.mobile.ui.LibraryScreen
import com.echoledger.mobile.ui.WaitingScreen
import com.echoledger.mobile.ui.v2.activity.ActivityActions
import com.echoledger.mobile.ui.v2.activity.V2ActivityScreen
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.CallShotsReviewFor
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.time.Instant
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * The rows of recordings that somebody else made on this phone, in both designs: the sentence in the place of their words, Keep,
 * Delete and Retry on the row itself, nothing to name, to file or to set, and the buttons for all of them leave them out.
 */
class SomebodyElsesRowsTest : ScreenTest() {
    private val sentence = "This recording may have been made with another account. You can keep it or delete it."
    private val urdu = "ہو سکتا ہے یہ ریکارڈنگ کسی اور اکاؤنٹ سے بنی ہو۔ آپ اسے رکھ سکتے ہیں یا حذف کر سکتے ہیں۔"

    private val savedAfterClose = "This recording was saved after the app closed."

    /** Zainab's call waits here and her upload failed; then somebody signs in who has two calls and a failed upload of their own. */
    @Before
    fun twoPeople() {
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        fun store(id: String, state: String, who: String) =
            app.storeRecording(id = id, state = state, callerName = who, title = "Rent of $who")
        runBlocking { app.signInLocally(server, "zainab@example.test", "1|eld_first") }
        store("hers", "pending_decision", "Zainab")
        store("hers-failed", "failed", "Zainab")
        runBlocking { app.signInLocally(server, "owner@example.test", "2|eld_second") }
        for (id in listOf("own-1", "own-2")) store(id, "pending_decision", "Sample")
        for (id in listOf("hers", "own-1")) SavedAfterClose.mark(app, id)
        store("own-failed", "failed", "Sample")
        vm.refresh()
        pumpUntil("the lists") { vm.clients.value.isNotEmpty() && vm.pending.value.size == 5 }
    }

    private fun shown(words: String) = compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().size

    private fun buttons(words: String) = compose.onAllNodes((hasText(words) or hasContentDescription(words)) and hasClickAction())

    private fun press(words: String) {
        val node = buttons(words).onFirst()
        runCatching { node.performScrollTo() }
        node.performClick()
    }

    private fun state(id: String) = app.peekRecording(id)?.state

    private fun newDesign(language: EchoLanguage = EchoLanguage.English, page: @Composable () -> Unit) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) { page() }
        }
    }

    @Composable
    private fun Activity() = V2ActivityScreen(vm, ActivityActions(onOpenRecording = {}, onFix = {}, onOpenUntranscribed = {}))

    @Test
    fun activityNamesAndFilesOnlyOnesOwnCallsAndEachIsDecidedOnItsRow() {
        newDesign { Activity() }
        pumpUntil("the rows") { shown(sentence) == 1 && shown("Rent of Sample") > 0 }
        assertEquals(0, shown("Zainab"))
        assertEquals("of one's own alone", 1, shown(savedAfterClose))
        assertEquals("a choice for each of the three", 3, buttons("Transcribe").fetchSemanticsNodes().size)
        assertEquals("a project for one's own", 2, buttons("Project").fetchSemanticsNodes().size)

        // What is theirs to name is a tap on the row; hers does nothing.
        assertEquals(0, compose.onAllNodes(hasText("WhatsApp") and hasClickAction()).fetchSemanticsNodes().size)
        assertEquals("one's own uploads alone", 1, shown("1 recording didn't finish uploading"))
        press("Retry")
        pumpUntil("sent again") { state("own-failed") != "failed" }
        press("Save all as audio only")
        pumpUntil("one's own are kept") { listOf("own-1", "own-2").all { state(it) == "queued" } }
        assertEquals("pending_decision" to "failed", state("hers") to state("hers-failed"))

        pumpUntil("hers alone") { buttons("Transcribe").fetchSemanticsNodes().size == 1 }
        assertEquals("nothing for all of them", 0, buttons("Delete all").fetchSemanticsNodes().size)
        press("Transcribe")
        pumpUntil("hers is kept") { state("hers") == "queued" }
        pumpUntil("its question to go") { buttons("Transcribe").fetchSemanticsNodes().isEmpty() }
        pumpUntil("in progress, it says the same") { shown(sentence) == 1 }
        assertEquals(0, shown("Zainab"))
        assertEquals("Zainab", app.peekRecording("hers")!!.callerName)
    }

    @Test
    fun theLibraryListsThemWithTheirSentence() {
        newDesign { V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {}) }
        pumpUntil("the rows") { shown(sentence) == 1 && shown("Rent of Sample") > 0 }
        assertEquals(0, shown("Zainab"))
        assertEquals("a tap sends it again", 1, compose.onAllNodes(hasText("WhatsApp") and hasClickAction()).fetchSemanticsNodes().size)
        compose.onNode(hasText("WhatsApp") and hasClickAction()).performClick()
        pumpUntil("sent again") { state("hers-failed") != "failed" }
    }

    @Test
    fun inUrdu() {
        newDesign(EchoLanguage.Urdu) { Activity() }
        pumpUntil("the sentence") { shown(urdu) == 1 }
    }

    @Test
    fun theOlderCardsHaveNoFieldForThem() {
        show { WaitingScreen(vm, onBack = {}) }
        pumpUntil("the cards") { shown(sentence) == 1 }
        assertEquals(0, shown("Zainab"))
        assertEquals("of one's own alone", 1, shown(savedAfterClose))
        assertEquals("a title for one's own", 2, compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().size)
        assertEquals("with its Rename", 2, buttons("Rename").fetchSemanticsNodes().size)
        assertEquals("and a project", 2, compose.onAllNodes(hasContentDescription("Project: none")).fetchSemanticsNodes().size)
        assertEquals("all three choices on each", 3, buttons("Save audio only").fetchSemanticsNodes().size)

        press("Save all as audio only")
        pumpUntil("one's own are kept") { listOf("own-1", "own-2").all { state(it) == "queued" } }
        assertEquals("pending_decision", state("hers"))
        pumpUntil("nothing for all of them") { buttons("Delete all").fetchSemanticsNodes().isEmpty() }
        press("Save audio only")
        pumpUntil("hers is kept") { state("hers") == "queued" }
        assertEquals("Rent of Zainab", app.peekRecording("hers")!!.title)
    }

    /** Words in a field stay with their own call, also when the card above it goes. */
    @Test
    fun whatIsTypedInOneCardNeverStandsInAnother() {
        show { WaitingScreen(vm, onBack = {}) }
        pumpUntil("the cards") { compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().size == 2 }
        val ids = vm.pending.value.filter { it.state == "pending_decision" && it.owner == null }.map { it.id }
        val field = compose.onAllNodes(hasSetTextAction())[0]
        field.performScrollTo()
        field.performTextInput("Typed for the first ")
        val gone = vm.decide(ids[0], keep = false)
        pumpUntil("the first card to go") { gone.isCompleted && compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().size == 1 }
        assertEquals(0, shown("Typed for the first"))
    }

    /** The account is read while the page is open: whose a call is is known one drawing before its words are there. */
    @Test
    fun aTitleThatComesBackWithItsPersonIsNotTakenAway() {
        var others by mutableStateOf(true)
        var title by mutableStateOf<String?>(null)
        val kept = mutableListOf<String?>()
        show {
            KeepDiscardCard(
                whenText = null,
                title = "WhatsApp",
                app = SourceApp.from("whatsapp"),
                language = null,
                onLanguage = {},
                onKeep = { kept += it },
                onDiscard = {},
                onSaveAudio = { kept += it },
                typedTitle = title,
                onTitle = { kept += "saved: $it" },
                someoneElses = others
            )
        }
        compose.waitForIdle()
        others = false
        compose.waitForIdle()
        title = "Rent"
        compose.waitForIdle()
        assertEquals("it is in the field", 1, compose.onAllNodes(hasSetTextAction() and hasText("Rent")).fetchSemanticsNodes().size)
        press("Transcribe")
        press("Save audio only")
        compose.mainClock.advanceTimeBy(1_000)
        assertEquals("nobody changed it", listOf<String?>(null, null), kept)

        compose.onNode(hasSetTextAction()).performTextClearance()
        press("Transcribe")
        assertEquals("emptied by hand it goes", "", kept.last())
    }

    @Test
    fun theOlderLibraryListsThemWithTheirSentence() {
        show { LibraryScreen(vm, readiness = ReadinessFixtures.READY, onReady = {}, onOpen = {}) }
        pumpUntil("the rows") { shown(sentence) == 1 && shown("Rent of Sample") > 0 }
        assertEquals(0, shown("Zainab"))
        assertTrue(shown("WhatsApp call") > 0)
    }

    /** "1 didn't upload · Retry" over the Library counts and sends one's own; the other one is retried on its own row. */
    @Test
    fun theLineOverTheLibrarySendsOnesOwnAlone() {
        // Calls that wait for a choice would stand in this line first.
        for (id in listOf("hers", "own-1", "own-2")) app.graph.recordings.delete(id)
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01JA")))))
        vm.refresh()
        pumpUntil("the list") { vm.library.value.size == 1 && vm.pending.value.size == 2 }
        val none = ClassicScreens({}, {}, {}, {}, {}, upgrade = {})
        val flags = UiFlags(mapOf("ui_v2.shell" to true, "ui_v2.library" to true))
        show { EchoV2Shell(vm, flags, darkTheme = false, classic = none, onSwitchToClassic = {}, language = EchoLanguage.English) }
        pumpUntil("the line") { shown("1 didn't upload") == 1 }
        press("Retry")
        pumpUntil("sent again") { state("own-failed") != "failed" }
        pumpUntil("the line to go") { shown("didn't upload") == 0 }
        assertEquals("failed", state("hers-failed"))
    }

    /** The after-call notice's "Add screenshots" that somebody left in the shade: their pictures open for nobody else. */
    @Test
    fun thePicturesOfACallOpenForItsOwnPersonAlone() {
        val start = Instant.parse("2026-10-24T09:00:00Z").toEpochMilli()
        CallPictures.ours = CallShots { listOf(CallShot(Uri.parse("file:///shots/1.png"), start + 3_000, 3_000)) }
        try {
            var call by mutableStateOf("hers")
            newDesign { key(call) { CallShotsReviewFor(call) {} } }
            pumpUntil("the sheet") { shown("No screenshots from this call") == 1 }
            call = "own-1"
            pumpUntil("one's own") { shown("Add 1 screenshot") == 1 }
        } finally {
            CallPictures.ours = CallShots { emptyList() }
        }
    }
}
