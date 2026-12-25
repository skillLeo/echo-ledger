package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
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
import com.echoledger.mobile.ui.v2.library.V2RecordingScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * Speakers on the recording page, as the computer's dialog (bugs/PARITY.md section 3): every speaker named at once in
 * one sheet, a blank field takes the name away, and a recording in a project can keep the names for its next ones.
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

    private fun page(project: Boolean = true) {
        runBlocking { app.pairLocally(server) }
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, ServerFixtures.transcript()))
        val named = ""","speaker_names":{"Client":"Omar"}}"""
        val detail = ServerFixtures.sessionDetail(playbackUrl = null).trimEnd().removeSuffix("}") + named
        server.on("GET", "/api/sessions/${ServerFixtures.SESSION_ID}", FakeServer.json(200, detail))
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

    private fun field(label: String) = compose.onAllNodes(hasSetTextAction() and hasText(label)).onFirst()

    @Test
    fun everySpeakerIsNamedAtOnceAndKeptForTheProjectWhenAsked() {
        page()
        press("Speakers")
        awaitText("Use these names for this project's next recordings")
        field("Me").performTextReplacement("Sana")
        field("Client").performTextReplacement("")
        press("Use these names for this project's next recordings")
        press("Save")
        pumpUntil("saved") { server.requestsTo("PUT", speakers).isNotEmpty() }
        val body = server.requestsTo("PUT", speakers).single().bodyText()
        assertEquals("""{"names":{"Me":"Sana","Client":null},"remember_for_client":true}""", body)
        awaitText("Speakers renamed")
        awaitText("Sana")
    }

    @Test
    fun withoutAProjectThereIsNoKeepSwitchAndNothingIsKept() {
        page(project = false)
        press("Speakers")
        awaitText("Names shown instead of the speaker labels")
        assertTrue(compose.onAllNodesWithText("Use these names", substring = true).fetchSemanticsNodes().isEmpty())
        press("Save")
        pumpUntil("saved") { server.requestsTo("PUT", speakers).isNotEmpty() }
        assertEquals("""{"names":{"Me":null,"Client":"Omar"}}""", server.requestsTo("PUT", speakers).single().bodyText())
    }

    @Test
    fun aRefusedSaveKeepsTheSheetAndTheNamesUntilTheyAreSaved() {
        page()
        val gate = server.hold()
        server.on("PUT", "/api/sessions/.+/speakers") {
            gate.await()
            FakeServer.json(503, """{"message":"Try again."}""")
        }
        press("Speakers")
        awaitText("Names shown instead of the speaker labels")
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
        val sent = """{"names":{"Me":"Sana Qureshi","Client":"Omar"}}"""
        assertEquals(listOf(sent, sent), server.requestsTo("PUT", speakers).map { it.bodyText() })
    }
}
