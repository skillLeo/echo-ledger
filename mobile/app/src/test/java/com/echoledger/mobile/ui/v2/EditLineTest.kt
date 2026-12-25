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
import com.echoledger.mobile.ui.LocalPeopleNames
import com.echoledger.mobile.ui.ShowAs
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.V2RecordingScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * Edit line on the recording page, as the computer's Edit text (bugs/PARITY.md section 3): the line's words saved to the
 * server, then "Always write X as Y" for the project when the server offers it, else the new words for the vocabulary.
 */
@Config(shadows = [QuietMagnifier::class])
class EditLineTest : ScreenTest() {
    private val project = "01JCLIENT0000000000000000A"
    private val edit = "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}"

    private fun item() = LibraryItem(
        id = ServerFixtures.SESSION_ID,
        sourceDevice = "phone",
        sourceApp = "whatsapp",
        title = "Bilal Traders",
        client = NamedRef(project, "Acme Holdings"),
        startedAt = "2026-10-20T10:00:00+00:00",
        durationMs = 60_000,
        status = "completed",
        transcript = TranscriptSummary(finalStatus = "completed", finalTranscriptId = ServerFixtures.TRANSCRIPT_ID, finalLanguage = "en"),
        updatedAt = "2026-10-20T10:05:00+00:00"
    )

    private fun edited(words: String, learn: String = "[]"): String {
        val segments = """[
            {"channel":1,"speaker":"Me","start_ms":250,"end_ms":2600,"text":"Hello there.","words":[]},
            {"channel":2,"speaker":"Client","start_ms":12400,"end_ms":15000,"text":"$words","words":[]}
        ]"""
        return ServerFixtures.transcript(segments = segments).trimEnd().removeSuffix("}") + ""","learn":$learn}"""
    }

    private fun page(
        answer: String,
        own: Boolean = true,
        opened: String = ServerFixtures.transcript(),
        views: MockResponse? = null,
        first: String = "Hi, thanks for calling.",
        people: Boolean = false,
        rule: String = """{"replacements":[]}"""
    ) {
        runBlocking { app.pairLocally(server) }
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, opened))
        if (views != null) server.on("GET", "/api/transcripts/.+/views", views)
        val detail = ServerFixtures.sessionDetail(playbackUrl = null)
        server.on("GET", "/api/sessions/${ServerFixtures.SESSION_ID}", FakeServer.json(200, detail))
        val mine = if (own) listOf(ServerFixtures.libraryItem(ServerFixtures.SESSION_ID)) else emptyList()
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(mine)))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        server.on("PATCH", "/api/transcripts/.+", FakeServer.json(200, answer))
        server.on("POST", "/api/vocabulary/replacements", FakeServer.json(201, rule))
        server.on("POST", "/api/vocabulary/keyterms", FakeServer.json(201, """{"keyterms":["Farooq"]}"""))
        runBlocking { app.graph.library.refresh() }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts, LocalPeopleNames provides people) {
                    androidx.compose.foundation.layout.Box {
                        V2RecordingScreen(vm, item(), onBack = {})
                        EchoToastHost(toasts)
                    }
                }
            }
        }
        awaitText(first)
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

    /** The client's line's ⋮, then Edit line, its new words and Save. */
    private fun editClientLine(words: String) {
        compose.onAllNodes(hasContentDescription("Line actions") and hasClickAction())[1].performClick()
        compose.waitForIdle()
        press("Edit line")
        compose.onNode(hasSetTextAction()).performTextReplacement(words)
        press("Save")
        pumpUntil("saved") { server.requestsTo("PATCH", edit).isNotEmpty() }
        assertEquals("""{"edits":[{"index":1,"text":"$words"}]}""", server.requestsTo("PATCH", edit).single().bodyText())
    }

    @Test
    fun aSavedEditOffersTheProjectsRuleAndYesSavesIt() {
        val offer = """[{"from":"la ravel","to":"Laravel","client_id":"$project","client_name":"Acme Holdings"}]"""
        page(edited("Hi, thanks for calling about Laravel.", offer))
        editClientLine("Hi, thanks for calling about Laravel.")
        awaitText("Hi, thanks for calling about Laravel.")
        awaitText("Line saved")
        compose.mainClock.advanceTimeBy(6_000) // its time runs out, so the next toast can show
        awaitText("Always write la ravel as Laravel for Acme Holdings?")
        val words = compose.onAllNodesWithText("so transcripts get them right", substring = true).fetchSemanticsNodes()
        assertTrue("the rule's offer takes the custom words' place", words.isEmpty())
        press("Yes")
        pumpUntil("rule") { server.requestsTo("POST", "/api/vocabulary/replacements").isNotEmpty() }
        assertEquals(
            """{"from":"la ravel","to":"Laravel","match_case":false,"whole_word":true,"client_id":"$project"}""",
            server.requestsTo("POST", "/api/vocabulary/replacements").single().bodyText()
        )
        awaitText("Acme Holdings's transcripts will write “Laravel” from now on")
    }

    @Test
    fun withoutARuleTheNewWordsCanGoIntoTheProjectsVocabulary() {
        page(edited("Hi, thanks for calling Farooq."))
        editClientLine("Hi, thanks for calling Farooq.")
        awaitText("Line saved")
        compose.mainClock.advanceTimeBy(6_000) // its time runs out, so the next toast can show
        awaitText("Add to Acme Holdings's words so transcripts get them right next time:")
        press("Farooq")
        pumpUntil("term") { server.requestsTo("POST", "/api/vocabulary/keyterms").isNotEmpty() }
        val sent = server.requestsTo("POST", "/api/vocabulary/keyterms").single().bodyText()
        assertEquals("""{"term":"Farooq","client_id":"$project"}""", sent)
        awaitText("Added “Farooq” to your custom words")
    }

    private fun gone(words: String) = compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isEmpty()

    /** An edit whose offer is a rule, with md_people on; [remembered] is what the server says it did with the name. */
    private fun ruleWithPeople(remembered: String) {
        val offer = """[{"from":"Fara","to":"Farah","client_id":"$project","client_name":"Khalid"}]"""
        val answer = """{"replacements":[{"from":"Fara","to":"Farah"}],"remembered":$remembered}"""
        page(edited("Hi, this is Farah.", offer), people = true, rule = answer)
        editClientLine("Hi, this is Farah.")
        awaitText("Line saved")
        compose.mainClock.advanceTimeBy(6_000) // its time runs out, so the next toast can show
        awaitText("Remember this for Khalid? From now on “Fara” is written “Farah”.")
        assertTrue("today's words are gone", gone("Always write"))
        press("Yes")
        pumpUntil("rule") { server.requestsTo("POST", "/api/vocabulary/replacements").isNotEmpty() }
        assertEquals(
            """{"from":"Fara","to":"Farah","match_case":false,"whole_word":true,"client_id":"$project"}""",
            server.requestsTo("POST", "/api/vocabulary/replacements").single().bodyText()
        )
        assertTrue("the server puts the name on the list itself", server.requestsTo("POST", "/api/vocabulary/keyterms").isEmpty())
    }

    @Test
    fun withPeopleOnACorrectedNameIsRememberedForThePerson() {
        ruleWithPeople("\"listed\"")
        awaitText("“Farah” is remembered for Khalid")
    }

    @Test
    fun aFullWordListSaysThatALiveCallMayStillGetItWrong() {
        ruleWithPeople("\"full\"")
        awaitText("“Farah” is written from now on. The word list of Khalid is full, so a live call may still get it wrong.")
    }

    @Test
    fun withPeopleOnANewNameIsRememberedAndANumberIsNotOffered() {
        page(edited("Hi, thanks for calling Farooq in Q4."), people = true)
        editClientLine("Hi, thanks for calling Farooq in Q4.")
        awaitText("Line saved")
        compose.mainClock.advanceTimeBy(6_000)
        awaitText("Remember for Acme Holdings:")
        val numbered = compose.onAllNodes(hasText("Q4") and hasClickAction()).fetchSemanticsNodes()
        assertTrue("a word with a number is not offered", numbered.isEmpty())
        press("Remember “Farooq” for Acme Holdings")
        pumpUntil("term") { server.requestsTo("POST", "/api/vocabulary/keyterms").isNotEmpty() }
        val sent = server.requestsTo("POST", "/api/vocabulary/keyterms").single().bodyText()
        assertEquals("""{"term":"Farooq","client_id":"$project"}""", sent)
        awaitText("“Farooq” is remembered for Acme Holdings")
    }

    /** An Urdu recording opens in Roman Urdu: without this an edited line would look as if nothing had been saved. */
    @Test
    fun anEditedLineShowsAtOnceAndTheViewIsWrittenAnew() {
        fun withViews(transcript: String, status: String) =
            transcript.trimEnd().removeSuffix("}") + ""","views":{"available":["roman"],"status":"$status","default":"roman"}}"""
        fun roman(line: String?): MockResponse {
            val lines = line?.let { """["Hello ji.","$it"]""" }
            val status = if (line == null) "making" else "ready"
            return FakeServer.json(200, """{"status":"$status","available":["roman"],"roman":$lines,"english":null}""")
        }
        page(
            withViews(edited("Hi, it is four thousand."), "making"),
            opened = withViews(ServerFixtures.transcript(), "ready"),
            views = roman("Paanch hazaar."),
            first = "Paanch hazaar."
        )
        server.on("GET", "/api/transcripts/.+/views", roman(null))
        editClientLine("Hi, it is four thousand.")
        awaitText("Hi, it is four thousand.")
        assertTrue("the old view is gone", compose.onAllNodesWithText("Paanch hazaar.", substring = true).fetchSemanticsNodes().isEmpty())
        server.on("GET", "/api/transcripts/.+/views", roman("Chaar hazaar."))
        // The page waits from its first answer on, which comes on a thread of its own: every look lets that much time pass.
        pumpUntil("the view of the new words") {
            compose.mainClock.advanceTimeBy(ShowAs.POLL_MS + 100)
            compose.onAllNodesWithText("Chaar hazaar.", substring = true).fetchSemanticsNodes().isNotEmpty()
        }
    }

    @Test
    fun aRefusedSaveKeepsTheSheetAndTheWordsUntilTheyAreSaved() {
        val words = "Hi, thanks for calling again."
        page(edited(words))
        val gate = server.hold()
        server.on("PATCH", "/api/transcripts/.+") {
            gate.await()
            FakeServer.json(503, """{"message":"Try again."}""")
        }
        compose.onAllNodes(hasContentDescription("Line actions") and hasClickAction())[1].performClick()
        compose.waitForIdle()
        press("Edit line")
        compose.onNode(hasSetTextAction()).performTextReplacement(words)
        press("Save")
        // While it saves: the words stay in the sheet and Save waits.
        compose.onNode(hasText(words)).assertIsNotEnabled()
        assertTrue(compose.onAllNodes(hasText("Save") and hasClickAction()).fetchSemanticsNodes().isEmpty())
        gate.open()
        awaitText("The line could not be saved.")
        compose.onNode(hasText(words)).assertIsEnabled()

        server.on("PATCH", "/api/transcripts/.+", FakeServer.json(200, edited(words)))
        press("Save")
        awaitText("Line saved")
        assertTrue("the sheet closes once saved", compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().isEmpty())
        val sent = """{"edits":[{"index":1,"text":"$words"}]}"""
        assertEquals(listOf(sent, sent), server.requestsTo("PATCH", edit).map { it.bodyText() })
    }

    @Test
    fun aRecordingThatIsNotThePersonsOwnHasNoEditLine() {
        page(edited("unused"), own = false)
        compose.onAllNodes(hasContentDescription("Line actions") and hasClickAction())[1].performClick()
        compose.waitForIdle()
        awaitText("Copy line")
        assertTrue(compose.onAllNodesWithText("Edit line").fetchSemanticsNodes().isEmpty())
    }
}
