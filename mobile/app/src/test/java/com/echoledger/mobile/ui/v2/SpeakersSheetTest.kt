package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextReplacement
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.QuietMagnifier
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.SpeakersSheet
import com.echoledger.mobile.ui.v2.library.V2RecordingScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.util.concurrent.atomic.AtomicBoolean
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * Speakers on the recording page, as the computer's dialog (bugs/PARITY.md section 3): every speaker named at once in
 * one sheet, an emptied field takes the name away, and a recording in a project can keep the names for its next ones.
 */
@Config(shadows = [QuietMagnifier::class])
class SpeakersSheetTest : ScreenTest() {
    private val speakers = "/api/sessions/${ServerFixtures.SESSION_ID}/speakers"

    private fun item(project: Boolean) = LibraryItem(
        id = ServerFixtures.SESSION_ID,
        sourceDevice = "phone",
        sourceApp = "whatsapp",
        title = "Bilal Traders",
        client = if (project) NamedRef("01JCLIENT0000000000000000A", "Acme Holdings") else null,
        startedAt = "2026-10-20T10:00:00+00:00",
        durationMs = 60_000,
        status = "completed",
        transcript = TranscriptSummary(finalStatus = "completed", finalTranscriptId = ServerFixtures.TRANSCRIPT_ID, finalLanguage = "en"),
        updatedAt = "2026-10-20T10:05:00+00:00"
    )

    /** [detail]: how the server answers for the recording itself, which holds the names; the transcript comes before it. */
    private fun page(project: Boolean = true, detail: ((String) -> MockResponse)? = null) {
        runBlocking { app.pairLocally(server) }
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, ServerFixtures.transcript()))
        val named = ""","speaker_names":{"Client":"Omar"}}"""
        val body = ServerFixtures.sessionDetail(playbackUrl = null).trimEnd().removeSuffix("}") + named
        server.on("GET", "/api/sessions/${ServerFixtures.SESSION_ID}") { detail?.invoke(body) ?: FakeServer.json(200, body) }
        val own = ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem(ServerFixtures.SESSION_ID)))
        server.on("GET", "/api/library", FakeServer.json(200, own))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        server.on("PUT", "/api/sessions/.+/speakers", FakeServer.json(200, """{"speaker_names":{"Me":"Sana"}}"""))
        runBlocking { app.graph.library.refresh() }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    androidx.compose.foundation.layout.Box {
                        V2RecordingScreen(vm, item(project), onBack = {})
                        EchoToastHost(toasts)
                    }
                }
            }
        }
        awaitText("Hi, thanks for calling.")
    }

    private fun awaitText(words: String) = pumpUntil("\"$words\"", 20_000) {
        compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()
    }

    private fun press(words: String) {
        val node = compose.onAllNodes((hasText(words) or hasContentDescription(words)) and hasClickAction()).onFirst()
        runCatching { node.performScrollTo() }
        node.performClick()
        compose.waitForIdle()
    }

    /** Opens Speakers and waits for the names given before, as a person does before typing. */
    private fun openSpeakers() {
        press("Speakers")
        awaitText("Omar")
    }

    /** What the one Save sent. */
    private fun saved(): String {
        pumpUntil("saved") { server.requestsTo("PUT", speakers).isNotEmpty() }
        return server.requestsTo("PUT", speakers).single().bodyText()
    }

    private fun field(label: String) = compose.onAllNodes(hasSetTextAction() and hasText(label)).onFirst()

    @Test
    fun everySpeakerIsNamedAtOnceAndKeptForTheProjectWhenAsked() {
        page()
        openSpeakers()
        awaitText("Use these names for this project's next recordings")
        field("Me").performTextReplacement("Sana")
        field("Client").performTextReplacement("")
        press("Use these names for this project's next recordings")
        press("Save")
        assertEquals("""{"names":{"Me":"Sana","Client":""},"remember_for_client":true}""", saved())
        awaitText("Speakers renamed")
        awaitText("Sana")
    }

    @Test
    fun withoutAProjectThereIsNoKeepSwitchAndNothingIsKept() {
        page(project = false)
        openSpeakers()
        awaitText("Names shown instead of the speaker labels")
        assertTrue(compose.onAllNodesWithText("Use these names", substring = true).fetchSemanticsNodes().isEmpty())
        field("Me").performTextReplacement("Sana")
        press("Save")
        assertEquals("only the name that changed", """{"names":{"Me":"Sana"}}""", saved())
    }

    @Test
    fun saveWithNothingChangedClosesAndSendsNothing() {
        page()
        openSpeakers()
        field("Client").performTextReplacement(" Omar ")
        press("Save")
        assertTrue("the sheet closes", compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().isEmpty())
        assertEquals(0, server.requestsTo("PUT", speakers).size)
        // Kept for the project, the names there are go along.
        openSpeakers()
        press("Use these names for this project's next recordings")
        press("Save")
        assertEquals("""{"names":{"Client":"Omar"},"remember_for_client":true}""", saved())
    }

    /** BW-154: while the sheet is open here, the computer renames a speaker and the page reads the names again. */
    @Test
    fun aNameChangedElsewhereWhileTheSheetIsOpenIsNotWrittenBack() {
        var names by mutableStateOf(mapOf("Client" to "Omar"))
        val sent = mutableListOf<Pair<Map<String, String>, Boolean>>()
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                SpeakersSheet(
                    listOf("Me", "Client"),
                    names,
                    unread = false,
                    inProject = true,
                    saving = false,
                    failed = false,
                    onReadAgain = {},
                    onSave = { what, keep -> sent += what to keep },
                    onDismiss = {}
                )
            }
        }
        awaitText("Omar")
        names = mapOf("Client" to "Omar Khan")
        compose.waitForIdle()
        press("Use these names for this project's next recordings")
        press("Save")
        field("Me").performTextReplacement("Sana")
        press("Save")
        // Kept for the project: the names there are now; then only the one typed here.
        assertEquals(listOf(mapOf("Client" to "Omar Khan") to true, mapOf("Me" to "Sana") to true), sent)
    }

    private fun nothingToFillInOrSave() {
        assertTrue("a field", compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().isEmpty())
        assertTrue("Save", compose.onAllNodes(hasText("Save") and hasClickAction()).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun openedBeforeTheNamesArriveTheSheetWaitsForThemAndSaveTakesNoneAway() {
        val gate = server.hold()
        page(project = false) { body ->
            gate.await()
            FakeServer.json(200, body)
        }
        press("Speakers")
        awaitText("Names shown instead of the speaker labels")
        nothingToFillInOrSave()
        gate.open()
        awaitText("Omar")
        field("Me").performTextReplacement("Sana")
        press("Save")
        assertEquals("Omar stays", """{"names":{"Me":"Sana"}}""", saved())
    }

    @Test
    fun namesThatCouldNotBeReadAreSaidSoAndReadAgain() {
        val down = AtomicBoolean(true)
        val busy = FakeServer.json(503, """{"message":"Try again."}""")
        page(project = false) { body -> if (down.get()) busy else FakeServer.json(200, body) }
        press("Speakers")
        awaitText("The names couldn't be loaded.")
        nothingToFillInOrSave()
        down.set(false)
        press("Try again")
        awaitText("Omar")
        field("Me").performTextReplacement("Sana")
        press("Save")
        assertEquals("Omar stays", """{"names":{"Me":"Sana"}}""", saved())
    }

    @Test
    fun aRefusedSaveKeepsTheSheetAndTheNamesUntilTheyAreSaved() {
        page()
        val gate = server.hold()
        server.on("PUT", "/api/sessions/.+/speakers") {
            gate.await()
            FakeServer.json(503, """{"message":"Try again."}""")
        }
        openSpeakers()
        field("Me").performTextReplacement("Sana Qureshi")
        press("Save")
        // While they save: the names stay in the sheet and Save waits.
        compose.onNode(hasText("Sana Qureshi")).assertIsNotEnabled()
        assertTrue(compose.onAllNodes(hasText("Save") and hasClickAction()).fetchSemanticsNodes().isEmpty())
        gate.open()
        awaitText("The names weren't saved. Try again.")
        compose.onNode(hasText("Sana Qureshi")).assertIsEnabled()

        server.on("PUT", "/api/sessions/.+/speakers", FakeServer.json(200, """{"speaker_names":{"Me":"Sana Qureshi","Client":"Omar"}}"""))
        press("Save")
        awaitText("Speakers renamed")
        assertTrue("the sheet closes once saved", compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().isEmpty())
        val sent = """{"names":{"Me":"Sana Qureshi"}}"""
        assertEquals(listOf(sent, sent), server.requestsTo("PUT", speakers).map { it.bodyText() })
    }
}
