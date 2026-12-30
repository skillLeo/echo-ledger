package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasAnySibling
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.text.TextLayoutResult
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.CallNotesResponse
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.NotesCard
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.SummaryPane
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Colors
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.theme.ProvideLanguage
import com.echoledger.mobile.ui.v2.workspace.V2WorkspaceScreen
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The call notes say what a call did to something agreed before: "Removed" stands over "Air freight", which without it
 * reads as if it was ordered. On a recording's page, on a project's page and on the classic one, in English and in Urdu.
 * The pictures go to docs/design/screens/phone/call-notes when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class CallNoteLinesTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/call-notes")
    private val record = System.getProperty("roborazzi.test.record") == "true"
    private val opened = mutableListOf<Long>()
    private var language by mutableStateOf(EchoLanguage.English)
    private var dark by mutableStateOf(false)

    private class Words(val added: String, val removed: String, val changed: String, val check: String)

    private val words = mapOf(
        EchoLanguage.English to Words("Added", "Removed", "Changed", "Check this"),
        EchoLanguage.Urdu to Words("اضافہ", "حذف", "ترمیم", "اسے چیک کریں")
    )

    /** A line said in Urdu, of a kind that only a newer server knows. */
    private val goods = "مال دو حصوں میں بھیجا جائے"

    /** As the server sends them: only a line under Changes has a kind. The last heading is one that this app doesn't know. */
    private val sections = """[
        {"key":"asked_for","heading":"Asked for","items":[{"text":"40,000 metres of cotton lawn","verify":false,"at_ms":65000}]},
        {"key":"changes","heading":"Changes","items":[
            {"text":"Delivery moved to the 25th","verify":false,"at_ms":31000,"kind":"modify"},
            {"text":"Insurance by the buyer","verify":true,"at_ms":42000,"kind":"add"},
            {"text":"Air freight","verify":false,"at_ms":90000,"kind":"remove"},
            {"text":"$goods","verify":false,"at_ms":95000,"kind":"replace"}]},
        {"key":"later","heading":"A heading nobody knows yet","items":[{"text":"Call the bank","verify":false,"at_ms":99000}]}]"""

    private val notes =
        """{"data":{"id":"n1","session_id":"${ServerFixtures.SESSION_ID}","status":"completed","language":"en","sections":$sections}}"""

    private fun page(content: @Composable () -> Unit) = show {
        EchoV2Theme(darkTheme = dark, language = language) {
            CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                Box(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) { content() }
            }
        }
    }

    private fun awaitNotes() = pumpUntil("the call notes") {
        compose.onAllNodesWithText("Air freight").fetchSemanticsNodes().isNotEmpty()
    }

    /** The notes on a recording's own page (Summary). */
    private fun recordingsPage() {
        runBlocking { app.pairLocally(server) }
        server.on("GET", "/api/sessions/${ServerFixtures.SESSION_ID}/notes", FakeServer.json(200, notes))
        val call = LibraryItem(
            id = ServerFixtures.SESSION_ID,
            client = NamedRef(WorkspaceFixtures.PROJECT, "Qureshi Textiles"),
            updatedAt = "2026-11-17T07:10:00+00:00"
        )
        page { SummaryPane(vm, call, ready = true, notesOnPlan = true, onPlay = { opened += it }, onPlans = {}) }
        awaitNotes()
    }

    /** The notes on a project's page (Memory & instructions). */
    private fun projectsPage() {
        WorkspaceFixtures.serve(server, vm, app)
        val decided = """[{"key":"decisions","heading":"Decisions","items":[{"text":"40% advance","verify":false,"at_ms":31000}]}]"""
        val workspace = WorkspaceFixtures.workspaceJson()
        assertTrue("the project has the notes that are replaced here", decided in workspace)
        server.on(
            "GET",
            "/api/clients/${WorkspaceFixtures.PROJECT}/workspace",
            FakeServer.json(200, workspace.replace(decided, sections))
        )
        page {
            V2WorkspaceScreen(
                vm,
                WorkspaceFixtures.PROJECT,
                onBack = {},
                onOpenProject = {},
                onOpenRecording = {},
                onOpenAt = { _, ms -> opened += ms }
            )
        }
        val tab = hasText("Memory & instructions") and hasClickAction()
        pumpUntil("the page's tabs") { compose.onAllNodes(tab).fetchSemanticsNodes().isNotEmpty() }
        compose.onAllNodes(tab).onFirst().performScrollTo().performClick()
        awaitNotes()
    }

    /** The open page changes its words in place. */
    private fun turnTo(now: EchoLanguage) {
        language = now
        compose.waitForIdle()
    }

    /** What a screen reader says on [line], in its order. */
    private fun heard(line: String): List<String> =
        compose.onNode(hasText(line) and hasClickAction()).fetchSemanticsNode().config[SemanticsProperties.Text].map { it.text }

    /** The [word] on [line]'s own row: a project's page also has a button "ترمیم" (Edit). */
    private fun beside(line: String, word: String) =
        compose.onNode(hasText(word) and hasAnySibling(hasText(line)), useUnmergedTree = true)

    private fun SemanticsNodeInteraction.colour(): Color {
        val laid = mutableListOf<TextLayoutResult>()
        performSemanticsAction(SemanticsActions.GetTextLayoutResult) { it(laid) }
        return laid.single().layoutInput.style.color
    }

    private fun everyLineSaysWhatTheCallDidToIt() {
        for ((now, say) in words) {
            turnTo(now)
            // Not under Changes: the time and the line, as before.
            assertEquals(listOf("1:05", "40,000 metres of cotton lawn"), heard("40,000 metres of cotton lawn"))
            assertEquals(listOf("1:39", "Call the bank"), heard("Call the bank"))
            assertEquals(listOf("0:31", say.changed, "Delivery moved to the 25th"), heard("Delivery moved to the 25th"))
            assertEquals(listOf("0:42", say.added, "Insurance by the buyer", say.check), heard("Insurance by the buyer"))
            assertEquals(listOf("1:30", say.removed, "Air freight"), heard("Air freight"))
            assertEquals(listOf("1:35", say.changed, goods), heard(goods))
            // Only what was taken out stands out.
            assertEquals(EchoV2Colors.Light.danger, beside("Air freight", say.removed).colour())
            assertEquals(EchoV2Colors.Light.textSecondary, beside("Insurance by the buyer", say.added).colour())
            assertEquals(EchoV2Colors.Light.textSecondary, beside("Delivery moved to the 25th", say.changed).colour())
        }
        compose.onNode(hasText("Air freight") and hasClickAction()).performSemanticsAction(SemanticsActions.OnClick)
        assertEquals("the line still opens its moment", listOf(90_000L), opened)
    }

    @Test
    fun aRecordingsPageSaysWhatTheCallDidToEachLine() {
        recordingsPage()
        everyLineSaysWhatTheCallDidToIt()
    }

    @Test
    fun aProjectsPageSaysWhatTheCallDidToEachLine() {
        projectsPage()
        everyLineSaysWhatTheCallDidToIt()
    }

    /** The server sends every heading in English. */
    private fun theHeadingsAreInUrdu() {
        turnTo(EchoLanguage.Urdu)
        for (heading in listOf("کیا مانگا گیا", "تبدیلیاں")) compose.onAllNodesWithText(heading).assertCountEquals(1)
        for (heading in listOf("Asked for", "Changes")) compose.onAllNodesWithText(heading).assertCountEquals(0)
        // One that this app doesn't know is shown as it was sent.
        compose.onAllNodesWithText("A heading nobody knows yet").assertCountEquals(1)
    }

    @Test
    fun aRecordingsPageHasTheHeadingsInUrdu() {
        recordingsPage()
        theHeadingsAreInUrdu()
    }

    @Test
    fun aProjectsPageHasTheHeadingsInUrdu() {
        projectsPage()
        theHeadingsAreInUrdu()
    }

    @Test
    fun theWordStandsOverTheSideItsLineStartsFrom() {
        fun box(node: SemanticsNodeInteraction) = node.fetchSemanticsNode().boundsInRoot
        recordingsPage()
        for ((now, say) in words) {
            turnTo(now)
            // An English line starts on the left and an Urdu one on the right, whichever language the app is in.
            val freight = box(compose.onNodeWithText("Air freight", useUnmergedTree = true))
            val removed = box(beside("Air freight", say.removed))
            assertTrue("$now: $removed over $freight", removed.bottom <= freight.top + 1)
            assertEquals("$now: the English line's left", freight.left, removed.left, 1f)
            assertTrue("$now: $removed is a word, not a row", removed.right < freight.right)
            val sent = box(compose.onNodeWithText(goods, useUnmergedTree = true))
            val changed = box(beside(goods, say.changed))
            assertTrue("$now: $changed over $sent", changed.bottom <= sent.top + 1)
            assertEquals("$now: the Urdu line's right", sent.right, changed.right, 1f)
            assertTrue("$now: $changed is a word, not a row", changed.left > sent.left)
        }
    }

    @Test
    fun theClassicPageUsesTheSameWords() {
        val note = ApiJson.decodeFromString(CallNotesResponse.serializer(), notes).data
        show { ProvideLanguage(language) { NotesCard(note, onOpenAt = { _, ms -> opened += ms }) } }
        for ((now, say) in words) {
            turnTo(now)
            for (line in listOf(
                "• 40,000 metres of cotton lawn",
                "• ${say.changed}: Delivery moved to the 25th",
                "• ${say.added}: Insurance by the buyer",
                "• ${say.removed}: Air freight",
                "• ${say.changed}: $goods",
                "• Call the bank"
            )) {
                compose.onAllNodesWithText(line).assertCountEquals(1)
            }
        }
    }

    /** The page in both languages, light and dark, with "Removed" on the screen ([scroll] brings it there). */
    private fun shoot(name: String, scroll: () -> Unit = {}) {
        for ((now, say) in words) {
            for (night in listOf(false, true)) {
                dark = night
                turnTo(now)
                scroll()
                beside("Air freight", say.removed).assertIsDisplayed()
                val picture = "$name-${if (night) "dark" else "light"}-${if (now == EchoLanguage.Urdu) "ur" else "en"}.png"
                if (record) compose.onRoot().captureRoboImage(File(out, picture).path)
            }
        }
    }

    @Test
    @Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
    fun aRecordingsPageInPictures() {
        recordingsPage()
        shoot("recording")
    }

    @Test
    @Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
    fun aProjectsPageInPictures() {
        projectsPage()
        shoot("project") { compose.onNode(hasText("Call the bank") and hasClickAction()).performScrollTo() }
    }
}
