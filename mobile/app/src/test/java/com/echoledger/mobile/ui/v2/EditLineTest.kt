package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextReplacement
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.height
import androidx.lifecycle.viewModelScope
import com.echoledger.mobile.core.LineEdit
import com.echoledger.mobile.core.NoticeTarget
import com.echoledger.mobile.core.UnsavedLine
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.QuietMagnifier
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.LocalPeopleNames
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.ShowAs
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.TranscriptRow
import com.echoledger.mobile.ui.v2.library.V2RecordingScreen
import com.echoledger.mobile.ui.v2.library.lines
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.v2Text
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.cancel
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.MockResponse
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Edit line on the recording page, as the computer's Edit text (bugs/PARITY.md section 3): the line's words saved to the
 * server, then "Always write X as Y" for the project when the server offers it, else the new words for the vocabulary. What
 * another device has written there meanwhile is never written over: it is shown, and the typed words wait. Words that are not
 * saved are never lost while the app runs, from their first letter on, whatever the person closes or opens.
 */
@Config(shadows = [QuietMagnifier::class])
class EditLineTest : ScreenTest() {
    private val project = "01JCLIENT0000000000000000A"
    private val edit = "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}"
    private val better = "01JTRANSCRIPT00000000000B"
    private val typed = "Hi, thanks for calling Farooq."
    private val notSaved = "This line has a newer text now. What you typed wasn't saved:"

    /** The recording as the page is given it. */
    private var recording by mutableStateOf(item())

    /** False once the person has gone Back. */
    private var open by mutableStateOf(true)

    /** Opened from a row's "Ask about this recording". */
    private var toAsk by mutableStateOf(false)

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
        rule: String = """{"replacements":[]}""",
        row: String = ServerFixtures.libraryItem(ServerFixtures.SESSION_ID)
    ) {
        runBlocking { app.pairLocally(server) }
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, opened))
        if (views != null) server.on("GET", "/api/transcripts/.+/views", views)
        val detail = ServerFixtures.sessionDetail(playbackUrl = null)
        server.on("GET", "/api/sessions/${ServerFixtures.SESSION_ID}", FakeServer.json(200, detail))
        val mine = if (own) listOf(row) else emptyList()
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
                        if (open) V2RecordingScreen(vm, recording, onBack = {}, startOnAsk = toAsk)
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
        val sent = """{"edits":[{"index":1,"text":"$words","was":"Hi, thanks for calling."}]}"""
        assertEquals(sent, server.requestsTo("PATCH", edit).single().bodyText())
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

    /** [transcript] with a view in Roman Urdu that is [status], and the view itself: the client's [line], or still being written. */
    private fun withViews(transcript: String, status: String) =
        transcript.trimEnd().removeSuffix("}") + ""","views":{"available":["roman"],"status":"$status","default":"roman"}}"""

    private fun roman(line: String?): MockResponse {
        val lines = line?.let { """["Hello ji.","$it"]""" }
        val status = if (line == null) "making" else "ready"
        return FakeServer.json(200, """{"status":"$status","available":["roman"],"roman":$lines,"english":null}""")
    }

    /** An Urdu recording opens in Roman Urdu: without this an edited line would look as if nothing had been saved. */
    @Test
    fun anEditedLineShowsAtOnceAndTheViewIsWrittenAnew() {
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
        // While it saves: the words stay in the sheet, and the button says so and waits, as Discard does.
        compose.onNode(hasText(words)).assertIsNotEnabled()
        compose.onNode(hasText("Saving") and hasClickAction()).assertIsNotEnabled()
        compose.onNode(discard).assertIsNotEnabled()
        gate.open()
        awaitText("The line could not be saved.")
        compose.onNode(hasText(words)).assertIsEnabled()

        server.on("PATCH", "/api/transcripts/.+", FakeServer.json(200, edited(words)))
        press("Save")
        awaitText("Line saved")
        assertTrue("the sheet closes once saved", compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().isEmpty())
        val sent = """{"edits":[{"index":1,"text":"$words","was":"Hi, thanks for calling."}]}"""
        assertEquals(listOf(sent, sent), server.requestsTo("PATCH", edit).map { it.bodyText() })
    }

    // ---- newer words of another device ---------------------------------------------------------------------------------

    /** The server saves nothing of an edit, and sends what the recording shows [now]. */
    private fun refusedFor(now: String, code: String = "line_changed") =
        FakeServer.json(409, """{"message":"Newer.","code":"$code","index":1,"transcript":$now}""")

    /** After Improve: another transcript, with other lines. */
    private fun improved(third: String = "Hi, thank you for calling.") = ServerFixtures.transcript(
        segments = """[
            {"channel":1,"speaker":"Me","start_ms":250,"end_ms":900,"text":"Hello.","words":[]},
            {"channel":1,"speaker":"Me","start_ms":950,"end_ms":2600,"text":"Good to hear you.","words":[]},
            {"channel":2,"speaker":"Client","start_ms":12300,"end_ms":13900,"text":"$third","words":[]},
            {"channel":2,"speaker":"Client","start_ms":14000,"end_ms":15000,"text":"How are you?","words":[]}
        ]"""
    ).replace(ServerFixtures.TRANSCRIPT_ID, better)

    private fun openClientLine() {
        compose.onAllNodes(hasContentDescription("Line actions") and hasClickAction())[1].performClick()
        compose.waitForIdle()
        press("Edit line")
    }

    private fun typeAndSave(words: String) {
        openClientLine()
        compose.onNode(hasSetTextAction()).performTextReplacement(words)
        press("Save")
    }

    /** Each try as "transcript index was", in order; every one of them with [typed]. */
    private fun tries(): List<String> = server.requestsTo("PATCH", "/api/transcripts/.+").map { request ->
        val sent = ApiJson.parseToJsonElement(request.bodyText()).jsonObject["edits"]!!.jsonArray.single().jsonObject
        fun field(name: String) = sent[name]!!.jsonPrimitive.content
        assertEquals(typed, field("text"))
        listOf(request.url.encodedPath.substringAfterLast('/'), field("index"), field("was")).joinToString(" ")
    }

    /** The sheet is open with the [typed] words, says that they weren't saved, and [now] stands above them and on the page. */
    private fun assertWaitsUnder(now: String, typed: String = this.typed) {
        awaitText(notSaved)
        pumpUntil("\"$now\" in the sheet and on the page") {
            listOf(hasAnyAncestor(isDialog()), !hasAnyAncestor(isDialog())).all { place ->
                compose.onAllNodes(hasText(now) and place).fetchSemanticsNodes().isNotEmpty()
            }
        }
        compose.onNode(hasSetTextAction() and hasText(typed)).assertExists()
        compose.onNode(hasText("Try again") and hasClickAction()).assertIsEnabled()
        assertTrue("no Save beside it", compose.onAllNodes(hasText("Save") and hasClickAction()).fetchSemanticsNodes().isEmpty())
        assertTrue(gone("Line saved"))
    }

    private val sheetIsClosed get() = compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().isEmpty()

    /** Nothing lies over the page, which may have a field of its own (Ask, Find). */
    private val nothingOver get() = compose.onAllNodes(isDialog()).fetchSemanticsNodes().isEmpty()

    private val discard = hasText("Discard") and hasClickAction()

    private fun typeInTheSheet(words: String) = compose.onNode(hasSetTextAction()).performTextReplacement(words)

    private fun assertInTheSheet(words: String) = compose.onNode(hasSetTextAction() and hasText(words)).assertExists()

    private fun closeTheSheet() {
        press("Close")
        pumpUntil("the sheet to close") { sheetIsClosed }
    }

    /** What the phone says itself, whatever page is open (the shell shows it on every one). */
    private val waitsInBilalTraders = "Your changes to Bilal Traders weren't saved. Open the recording to save them."

    private fun awaitSaid(words: String) {
        pumpUntil("the phone to say something") { vm.message.value != null }
        assertEquals(words, vm.message.value)
    }

    /** A notice opens another recording in the place of this one. */
    private fun openAnotherRecording() {
        val text = "01JTRANSCRIPT00000000000C"
        val lines = """[{"channel":1,"speaker":"Me","start_ms":0,"end_ms":900,"text":"Another recording.","words":[]}]"""
        val there = ServerFixtures.transcript(segments = lines).replace(ServerFixtures.TRANSCRIPT_ID, text)
        server.on("GET", "/api/transcripts/$text", FakeServer.json(200, there))
        recording = item().copy(
            id = "01JSESSION0000000000000B",
            title = "Sample call",
            transcript = item().transcript!!.copy(finalTranscriptId = text)
        )
        awaitText("Another recording.")
    }

    /** Improve has ended, and the page has read the better transcript. */
    private fun improveEnds() {
        server.on("GET", "/api/transcripts/$better", FakeServer.json(200, improved()))
        recording = item().copy(transcript = item().transcript!!.copy(finalTranscriptId = better))
        awaitText("How are you?")
    }

    /** The page of a recording with two versions: [improved], and before it the transcript of every other test. */
    private fun pageOfTwoVersions() {
        val first = ServerFixtures.TRANSCRIPT_ID
        val both = item().transcript!!.copy(finalTranscriptId = better, alternateTranscriptId = first, alternateStatus = "completed")
        recording = item().copy(transcript = both)
        val row = ServerFixtures.libraryItem(ServerFixtures.SESSION_ID).replace(
            """"final_transcript_id":"$first"""",
            """"final_transcript_id":"$better","alternate_transcript_id":"$first","alternate_status":"completed""""
        )
        page(edited(typed), opened = improved(), first = "How are you?", row = row)
        server.on("GET", edit, FakeServer.json(200, ServerFixtures.transcript()))
    }

    @Test
    fun theNewerWordsAreShownAndTheTypedOnesWaitUntilThePersonTriesAgain() {
        page(edited(typed))
        server.on("PATCH", edit, refusedFor(edited("Hi, thanks for ringing.")))
        typeAndSave(typed)
        assertWaitsUnder("Hi, thanks for ringing.")

        // Changed once more in between: found again.
        server.on("PATCH", edit, refusedFor(edited("Hi, thanks for the call.")))
        press("Try again")
        assertWaitsUnder("Hi, thanks for the call.")

        server.on("PATCH", edit, FakeServer.json(200, edited(typed)))
        press("Try again")
        awaitText("Line saved")
        assertTrue(sheetIsClosed)
        awaitText(typed)
        val id = ServerFixtures.TRANSCRIPT_ID
        assertEquals(
            listOf("$id 1 Hi, thanks for calling.", "$id 1 Hi, thanks for ringing.", "$id 1 Hi, thanks for the call."),
            tries()
        )
    }

    @Test
    fun inARecordingImprovedMeanwhileTheTypedWordsWaitUnderTheLineOfTheSameMoment() {
        page(edited(typed))
        val reads = server.requestsTo("GET", "/api/library").size
        server.on("PATCH", edit, refusedFor(improved(), "transcript_replaced"))
        typeAndSave(typed)
        assertWaitsUnder("Hi, thank you for calling.")
        awaitText("How are you?")
        pumpUntil("the Library to hear of the other version") { server.requestsTo("GET", "/api/library").size > reads }

        server.on("PATCH", "/api/transcripts/$better", FakeServer.json(200, improved(third = typed)))
        press("Try again")
        awaitText("Line saved")
        assertEquals(listOf("${ServerFixtures.TRANSCRIPT_ID} 1 Hi, thanks for calling.", "$better 2 Hi, thank you for calling."), tries())
    }

    @Test
    fun anEditOfThePreviousVersionNeverGoesIntoIt() {
        pageOfTwoVersions()
        press("Previous")
        awaitText("Hi, thanks for calling.")
        server.on("PATCH", edit, refusedFor(improved(), "transcript_replaced"))
        typeAndSave(typed)

        assertWaitsUnder("Hi, thank you for calling.")
        awaitText("How are you?")
        compose.onNode(hasText("Current") and hasClickAction()).assertIsSelected()
        compose.waitForIdle()
        assertTrue("and the page stays there", gone("Hi, thanks for calling."))
    }

    @Test
    fun theWordsGoToTheTranscriptTheyWereTypedInWhateverThePageShowsByThen() {
        page(edited(typed))
        openClientLine()
        compose.onNode(hasSetTextAction()).performTextReplacement(typed)
        improveEnds()
        server.on("PATCH", "/api/transcripts/.+", refusedFor(improved(), "transcript_replaced"))
        press("Save")

        assertWaitsUnder("Hi, thank you for calling.")
        assertEquals(listOf("${ServerFixtures.TRANSCRIPT_ID} 1 Hi, thanks for calling."), tries())
    }

    @Test
    fun aMenuOpenedBeforeImproveEndedEditsTheLineItWasOpenedOn() {
        page(edited(typed))
        compose.onAllNodes(hasContentDescription("Line actions") and hasClickAction())[1].performClick()
        compose.waitForIdle()
        improveEnds()
        press("Edit line")
        compose.onNode(hasSetTextAction() and hasText("Hi, thanks for calling.")).performTextReplacement(typed)
        server.on("PATCH", "/api/transcripts/.+", refusedFor(improved(), "transcript_replaced"))
        press("Save")

        assertWaitsUnder("Hi, thank you for calling.")
        assertEquals(listOf("${ServerFixtures.TRANSCRIPT_ID} 1 Hi, thanks for calling."), tries())
    }

    /** A suggested fix can meet a better text as an edited line can: what the person typed in another line goes along. */
    @Test
    fun wordsThatWaitGoAlongWhenAFixMeetsABetterText() {
        val fix = ""","suggestions":[{"id":0,"index":0,"from":"Hello","to":"Hallo","reason":""}]}"""
        page(edited(typed), opened = ServerFixtures.transcript().trimEnd().removeSuffix("}") + fix)
        openClientLine()
        typeInTheSheet(typed)
        closeTheSheet()
        awaitText("Not saved yet.")
        server.on("POST", "$edit/suggestions/0", refusedFor(improved(), "transcript_replaced"))
        press("Accept")
        awaitText("How are you?")
        awaitSaid("That suggestion is no longer open.")
        assertTrue("nothing was sent", tries().isEmpty())

        press("Not saved yet.")
        assertWaitsUnder("Hi, thank you for calling.")
        server.on("PATCH", "/api/transcripts/$better", FakeServer.json(200, improved(third = typed)))
        press("Try again")
        awaitText("Line saved")
        assertEquals(listOf("$better 2 Hi, thank you for calling."), tries())
    }

    // ---- words that were never sent ------------------------------------------------------------------------------------

    /** The sheet closed without Save: they wait under their line, the person opens them again, and only Save sends them. */
    @Test
    fun wordsTypedBeforeTheFirstSaveWaitUnderTheirLine() {
        page(edited(typed))
        openClientLine()
        compose.onNode(discard).assertIsNotEnabled()
        typeInTheSheet(typed)
        closeTheSheet()
        awaitText("Not saved yet.")

        for (opens in listOf({ press("Not saved yet.") }, { openClientLine() })) {
            opens()
            assertInTheSheet(typed)
            assertTrue("nothing went wrong", gone("The line could not be saved.") && gone(notSaved))
            closeTheSheet()
        }
        // The person has closed them: they stay closed, also when the page is opened again.
        open = false
        compose.waitForIdle()
        open = true
        awaitText("Not saved yet.")
        compose.mainClock.advanceTimeBy(2_000)
        assertTrue("nothing opens by itself", nothingOver)
        assertTrue("nothing was sent", server.requestsTo("PATCH", edit).isEmpty())

        press("Not saved yet.")
        press("Save")
        awaitText("Line saved")
        assertEquals(listOf("${ServerFixtures.TRANSCRIPT_ID} 1 Hi, thanks for calling."), tries())
        pumpUntil("nothing to wait") { gone("Not saved yet.") }
    }

    /** A notice opens another recording, or the page is made anew (the phone turned, light or dark), in the middle of typing. */
    @Test
    fun whoIsInterruptedWhileTypingFindsTheSheetAsItWas() {
        page(edited(typed))
        openClientLine()
        typeInTheSheet(typed)
        val interruptions = listOf<() -> Unit>(
            {
                openAnotherRecording()
                assertTrue("never on another recording's page", sheetIsClosed)
                recording = item()
            },
            {
                open = false
                compose.waitForIdle()
                open = true
            }
        )
        for (interrupt in interruptions) {
            interrupt()
            pumpUntil("the sheet to open") { !sheetIsClosed }
            assertInTheSheet(typed)
            compose.onNode(hasText("Save") and hasClickAction()).assertIsEnabled()
        }
        assertTrue("nothing was sent", server.requestsTo("PATCH", edit).isEmpty())
    }

    /** With large letters what stands under a line takes two lines itself: between its words and the next line, over neither. */
    @Test
    @GraphicsMode(GraphicsMode.Mode.NATIVE)
    fun aMarkOfTwoLinesHasItsRoom() {
        val said = listOf("Hello there.", "Hi, thanks for calling.")
        val segments = said.mapIndexed { i, words -> SegmentDto(i + 1, "Speaker $i", i * 1_000L, i * 1_000L + 900, words) }
        val line = LineEdit(ServerFixtures.TRANSCRIPT_ID, 0, segments[0])
        val waits = UnsavedLine(1, "R1", "Sample call", line, said[0], "Hello Sana.", saving = false, failed = true, unsure = true)
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, 1.6f)) {
                    Column(Modifier.width(320.dp)) {
                        lines(segments, null, emptyMap(), v2Text, -1, 0, null, emptySet(), unsaved = mapOf(0 to waits)).forEach {
                            TranscriptRow(it, canPlay = false, onPlay = {}, onActions = {})
                        }
                    }
                }
            }
        }
        val (words, mark, next) = listOf(said[0], "What you typed may not be saved.", said[1]).map {
            compose.onNodeWithText(it, useUnmergedTree = true).getUnclippedBoundsInRoot()
        }
        assertTrue("two lines: $mark", mark.height > EchoTokens.Layout.controlTouchMin)
        assertTrue("$words, $mark, $next", words.bottom <= mark.top && mark.bottom <= next.top)
    }

    /** Emptied, or the line's own words again, or given up with Discard: the line is as if nobody had typed in it. */
    @Test
    fun aDraftThatIsTakenBackLeavesNothing() {
        page(edited(typed))
        for (nothing in listOf(" ", "\u200F", " Hi,  thanks for calling. ", "\u200EHi, thanks for calling.\u200F")) {
            openClientLine()
            typeInTheSheet(typed)
            compose.onNode(discard).assertIsEnabled()
            typeInTheSheet(nothing)
            compose.onNode(discard).assertIsNotEnabled()
            compose.onNode(hasText("Save") and hasClickAction()).assertIsNotEnabled()
            closeTheSheet()
            compose.waitForIdle()
            assertTrue("<$nothing>", gone("Not saved yet."))
        }
        // Emptied only to begin anew.
        openClientLine()
        typeInTheSheet(typed)
        typeInTheSheet("")
        typeInTheSheet("Hi, Sana.")
        closeTheSheet()
        press("Not saved yet.")
        assertInTheSheet("Hi, Sana.")

        press("Discard")
        pumpUntil("the sheet to close") { sheetIsClosed }
        pumpUntil("nothing to wait") { gone("Not saved yet.") }
        openClientLine()
        assertInTheSheet("Hi, thanks for calling.")
        assertTrue("nothing was sent", server.requestsTo("PATCH", edit).isEmpty())
    }

    /** The recording gets a better text while a line is typed in: nothing moves under the hands, only once the sheet is closed. */
    @Test
    fun aDraftGoesToTheNewerTextOnceItsSheetIsClosed() {
        page(edited(typed))
        openClientLine()
        typeInTheSheet(typed)
        improveEnds()
        compose.mainClock.advanceTimeBy(1_000)
        assertTrue("the sheet is as it was", gone(notSaved))
        assertInTheSheet(typed)
        closeTheSheet()
        press("Not saved yet.")
        assertWaitsUnder("Hi, thank you for calling.")

        server.on("PATCH", "/api/transcripts/$better", FakeServer.json(200, improved(third = typed)))
        press("Try again")
        awaitText("Line saved")
        assertEquals(listOf("$better 2 Hi, thank you for calling."), tries())
    }

    /** The person asks something, or looks for something, while a line is on its way: its sheet waits until they are back. */
    @Test
    fun aSheetOpensByItselfOnlyOverTheTranscript() {
        page(edited(typed))
        val places = listOf({ press("Ask") } to { press("Transcript") }, { press("Find in transcript") } to { press("Close find") })
        for ((goes, comesBack) in places) {
            val gate = server.hold()
            server.on("PATCH", edit) { FakeServer.json(503, """{"message":"Try again."}""").also { gate.await() } }
            typeAndSave(typed)
            closeTheSheet()
            goes()
            typeInTheSheet("Farooq")
            gate.open()
            assertStaysAwayFrom("Farooq")
            comesBack()
            assertOpensWithTheWords()
        }

        // Opened to ask: the words waited already.
        typeAndSave(typed)
        awaitText("The line could not be saved.")
        open = false
        compose.waitForIdle()
        toAsk = true
        open = true
        pumpUntil("the question's field") { !sheetIsClosed }
        typeInTheSheet("Farooq")
        assertStaysAwayFrom("Farooq")
        press("Transcript")
        assertOpensWithTheWords()
    }

    private fun assertStaysAwayFrom(whatIsTyped: String) {
        pumpUntil("the line to wait") { vm.unsavedLines.lines.value.any { it.failed } }
        compose.mainClock.advanceTimeBy(2_000)
        compose.waitForIdle()
        assertTrue("nothing over what the person types", nothingOver)
        assertInTheSheet(whatIsTyped)
    }

    private fun assertOpensWithTheWords() {
        pumpUntil("the sheet to open") { !nothingOver }
        compose.onNode(hasSetTextAction() and hasText(typed) and hasAnyAncestor(isDialog())).assertExists()
        press("Discard")
        pumpUntil("the sheet to close") { nothingOver }
    }

    // ---- words that were not saved -------------------------------------------------------------------------------------

    @Test
    fun aSheetClosedWhileItSavedComesBackWithTheTypedWords() {
        page(edited(typed))
        val gates = ArrayDeque(listOf(server.hold(), server.hold()))
        val answers = ArrayDeque(listOf("Hi, thanks for ringing.", "Hi, thanks for the call."))
        val held = gates.toList()
        server.on("PATCH", edit) { refusedFor(edited(answers.removeFirst())).also { gates.removeFirst().await() } }
        typeAndSave(typed)
        closeTheSheet()
        held[0].open()
        assertWaitsUnder("Hi, thanks for ringing.")

        // And so after the next try, also when they were closed and opened once more in between.
        closeTheSheet()
        press("The line could not be saved.")
        press("Try again")
        closeTheSheet()
        held[1].open()
        assertWaitsUnder("Hi, thanks for the call.")
    }

    @Test
    fun closingTheSheetDropsNothingAndDiscardGivesTheWordsUp() {
        page(edited(typed))
        server.on("PATCH", edit, refusedFor(edited("Hi, thanks for ringing.")))
        typeAndSave(typed)
        assertWaitsUnder("Hi, thanks for ringing.")
        val further = "Hi, thanks for calling Farooq and Sana."
        compose.onNode(hasSetTextAction()).performTextReplacement(further)
        closeTheSheet()

        // The person has seen them: the sheet stays closed, and a button under the line opens it.
        compose.mainClock.advanceTimeBy(2_000)
        assertTrue("it opens by itself only once", sheetIsClosed)
        press("The line could not be saved.")
        assertWaitsUnder("Hi, thanks for ringing.", further)

        press("Discard")
        pumpUntil("the sheet to close") { sheetIsClosed }
        assertTrue("nothing waits under the line any more", gone("The line could not be saved."))
        openClientLine()
        compose.onNode(hasSetTextAction() and hasText("Hi, thanks for ringing.")).assertExists()
        assertTrue(gone(notSaved))
        assertTrue("Save, as for any line", compose.onAllNodes(hasText("Try again")).fetchSemanticsNodes().isEmpty())
        compose.onNode(discard).assertIsNotEnabled()
    }

    /** The line's ⋮ opens the same words: no second set of them for one line. */
    @Test
    fun theLinesMenuOpensTheWordsThatWaitUntilNothingIsLeftToSave() {
        page(edited(typed))
        val cases = listOf("Hi, thanks for ringing." to "Hi, thanks  for ringing. ", "Hi, thanks for the call." to " ")
        for ((newer, nothing) in cases) {
            server.on("PATCH", edit, refusedFor(edited(newer)))
            typeAndSave(typed)
            assertWaitsUnder(newer)
            closeTheSheet()
            openClientLine()
            assertWaitsUnder(newer)

            compose.onNode(hasSetTextAction()).performTextReplacement(nothing)
            closeTheSheet()
            assertTrue("nothing is left to save in <$nothing>", gone("The line could not be saved."))
        }
    }

    @Test
    fun whenThePageWasLeftThePhoneNamesTheRecordingAndItsLineOpensWithTheTypedWords() {
        page(edited(typed))
        val gate = server.hold()
        server.on("PATCH", edit) { refusedFor(edited("Hi, thanks for ringing.")).also { gate.await() } }
        typeAndSave(typed)
        openAnotherRecording()
        gate.open()

        awaitSaid(waitsInBilalTraders)
        assertEquals(NoticeTarget.Recording(ServerFixtures.SESSION_ID), vm.messageTarget.value)
        assertTrue("never on another recording's page", sheetIsClosed)

        server.on("GET", edit, FakeServer.json(200, edited("Hi, thanks for ringing.")))
        repeat(2) {
            recording = item()
            assertWaitsUnder("Hi, thanks for ringing.")
            openAnotherRecording()
        }
    }

    @Test
    fun whenThePageWasLeftTheSaveGoesOnAndOnlyWhatFailedIsSaid() {
        page(edited(typed))
        val gates = listOf(server.hold(), server.hold())
        server.on("PATCH", edit) { FakeServer.json(200, edited(typed)).also { gates[0].await() } }
        typeAndSave(typed)
        openAnotherRecording()
        gates[0].open()
        pumpUntil("the line to be saved") { vm.unsavedLines.lines.value.isEmpty() }
        compose.waitForIdle()
        assertTrue("nothing of it on another recording's page", gone("Line saved") && gone("so transcripts get them right"))
        server.on("GET", edit, FakeServer.json(200, edited(typed)))
        recording = item()
        awaitText(typed)
        assertTrue("nothing waits", sheetIsClosed && gone("The line could not be saved."))
        assertNull(vm.message.value)

        val more = "Hi, thanks for calling Farooq and Sana."
        server.on("PATCH", edit) { FakeServer.json(503, """{"message":"Try again."}""").also { gates[1].await() } }
        typeAndSave(more)
        open = false
        compose.waitForIdle()
        gates[1].open()
        awaitSaid(waitsInBilalTraders)
        open = true
        pumpUntil("the sheet to open") { !sheetIsClosed }
        compose.onNode(hasSetTextAction() and hasText(more)).assertIsEnabled()
        awaitText("The line could not be saved.")
    }

    /** The app's screen goes for good while a line is on its way: its words wait for the next time it opens. */
    @Test
    fun whenTheAppsScreenGoesTheWordsOnTheirWayWait() {
        page(edited(typed))
        val gate = server.hold()
        server.on("PATCH", edit) { FakeServer.json(503, """{"message":"Try again."}""").also { gate.await() } }
        typeAndSave(typed)
        closeTheSheet()
        compose.onAllNodes(hasContentDescription("Line actions") and hasClickAction())[0].performClick()
        compose.waitForIdle()
        press("Edit line")
        typeInTheSheet("Hello Sana.")
        press("Save")
        open = false
        compose.waitForIdle()
        vm.viewModelScope.cancel()
        gate.open()
        pumpUntil("both to wait") { vm.unsavedLines.lines.value.none { it.saving } }
        vm = MainViewModel(app).clearedAfterTest()
        val unsure = vm.unsavedLines.lines.value.associate { it.text to it.unsure }
        assertEquals("the second one still waited its turn: it was never sent", mapOf(typed to true, "Hello Sana." to false), unsure)
        open = true

        pumpUntil("the sheet to open") { !sheetIsClosed }
        compose.onNode(hasSetTextAction() and hasText(typed)).assertIsEnabled()
        // Nobody was there to hear the answer.
        awaitText("What you typed may not be saved.")
    }

    /** Opened again while the line was still on its way, and what the page read then is the text from before. */
    @Test
    fun aPageThatIsStillReadingWhenTheLineIsSavedReadsAgain() {
        page(edited(typed))
        val patch = server.hold()
        server.on("PATCH", edit) { FakeServer.json(200, edited(typed)).also { patch.await() } }
        typeAndSave(typed)
        openAnotherRecording()
        val get = server.hold()
        val reads = server.requestsTo("GET", edit).size
        server.on("GET", edit) { FakeServer.json(200, ServerFixtures.transcript()).also { get.await() } }
        recording = item()
        pumpUntil("the page to read") { server.requestsTo("GET", edit).size > reads }
        server.on("GET", edit, FakeServer.json(200, edited(typed)))
        patch.open()
        awaitText("Line saved")
        get.open()
        awaitText(typed)
    }

    @Test
    fun wordsThatFailedAfterTheRecordingWasImprovedWaitInItsNewText() {
        page(edited(typed))
        val gate = server.hold()
        server.on("PATCH", edit) { FakeServer.json(503, """{"message":"Try again."}""").also { gate.await() } }
        typeAndSave(typed)
        closeTheSheet()
        improveEnds()
        gate.open()

        assertWaitsUnder("Hi, thank you for calling.")
        server.on("PATCH", "/api/transcripts/$better", FakeServer.json(200, improved(third = typed)))
        press("Try again")
        awaitText("Line saved")
        assertEquals(listOf("${ServerFixtures.TRANSCRIPT_ID} 1 Hi, thanks for calling.", "$better 2 Hi, thank you for calling."), tries())
    }

    /** The words are the ones of the version before: looking at that one must not take them for saved. */
    @Test
    fun whileThePreviousVersionIsLookedAtTheWordsWaitInTheCurrentOne() {
        val before = "Hi, thanks for calling."
        pageOfTwoVersions()
        val gate = server.hold()
        server.on("PATCH", "/api/transcripts/$better") {
            refusedFor(improved(third = "Hi, thank you for ringing.")).also { gate.await() }
        }
        typeAndSave(before)
        closeTheSheet()
        press("Previous")
        awaitText(before)
        gate.open()

        awaitSaid(waitsInBilalTraders)
        compose.waitForIdle()
        assertTrue("the page stays where the person looks", sheetIsClosed && gone("Hi, thank you for ringing."))
        server.on("GET", "/api/transcripts/$better", FakeServer.json(200, improved(third = "Hi, thank you for ringing.")))
        press("Current")
        assertWaitsUnder("Hi, thank you for ringing.", before)
    }

    @Test
    fun aLateSavedLineLeavesThePreviousVersionOnThePage() {
        pageOfTwoVersions()
        val gate = server.hold()
        server.on("PATCH", "/api/transcripts/$better") { FakeServer.json(200, improved(third = typed)).also { gate.await() } }
        typeAndSave(typed)
        closeTheSheet()
        press("Previous")
        awaitText("Hi, thanks for calling.")
        gate.open()
        awaitText("Line saved")
        assertTrue("the other version's line", gone("How are you?"))
    }

    /** What a saved line offers never lies over the line that is being typed in by then. */
    @Test
    fun theOffersOfALateSavedLineWaitUntilTheNextLineIsClosed() {
        page(edited(typed))
        val gate = server.hold()
        server.on("PATCH", edit) { FakeServer.json(200, edited(typed)).also { gate.await() } }
        typeAndSave(typed)
        closeTheSheet()
        compose.onAllNodes(hasContentDescription("Line actions") and hasClickAction())[0].performClick()
        compose.waitForIdle()
        press("Edit line")
        gate.open()
        awaitText("Line saved")
        compose.onNode(hasSetTextAction() and hasText("Hello there.")).assertExists()
        assertTrue("not over the open line", gone("so transcripts get them right"))
        closeTheSheet()
        awaitText("Add to Acme Holdings's words so transcripts get them right next time:")
    }

    /** Each answer brings the whole transcript: an older one that came last would show another line's old words as the saved ones. */
    @Test
    fun twoLinesAreSavedOneAfterTheOther() {
        page(edited(typed))
        val gate = server.hold()
        server.on("PATCH", edit) { FakeServer.json(200, edited(typed)).also { gate.await() } }
        typeAndSave(typed)
        closeTheSheet()
        compose.onAllNodes(hasContentDescription("Line actions") and hasClickAction())[0].performClick()
        compose.waitForIdle()
        press("Edit line")
        compose.onNode(hasSetTextAction()).performTextReplacement("Hello Sana.")
        press("Save")
        // Long enough for a request that does not wait.
        Thread.sleep(500)
        compose.waitForIdle()
        assertEquals("the first line has no answer yet", 1, server.requestsTo("PATCH", edit).size)

        server.on("PATCH", edit, FakeServer.json(200, edited(typed).replace("Hello there.", "Hello Sana.")))
        gate.open()
        pumpUntil("both to be saved") { vm.unsavedLines.lines.value.isEmpty() }
        assertEquals(2, server.requestsTo("PATCH", edit).size)
        awaitText("Hello Sana.")
        awaitText(typed)
    }

    /** No answer came: the transcript is read again, and the page shows what stands there, never the old words as the saved ones. */
    @Test
    fun afterAnAnswerThatWasLostThePageShowsWhatTheServerHas() {
        page(edited(typed))
        server.on("PATCH", edit, FakeServer.json(504, "{}"))
        server.on("GET", edit, FakeServer.json(200, edited("Hi, thanks for ringing.")))
        typeAndSave(typed)
        assertWaitsUnder("Hi, thanks for ringing.")

        // This time the words had arrived.
        server.on("GET", edit, FakeServer.json(200, edited(typed)))
        press("Try again")
        awaitText("Line saved")
        pumpUntil("the sheet to close") { sheetIsClosed }
        awaitText(typed)
        assertTrue(gone("Hi, thanks for ringing."))
    }

    /** Neither an answer nor the transcript came: the words may be saved after all, and nothing says that they are not. */
    @Test
    fun whenNobodyCanSayWhetherTheWordsAreSavedThePhoneSaysJustThat() {
        val unsure = "What you typed may not be saved."
        page(edited(typed))
        server.on("PATCH", edit, FakeServer.json(504, "{}"))
        server.on("GET", edit, FakeServer.json(503, "{}"))
        typeAndSave(typed)
        awaitText(unsure)
        assertTrue(gone("The line could not be saved."))
        closeTheSheet()
        press(unsure)
        assertInTheSheet(typed)

        // The server's own no is one, also while the transcript can't be read.
        server.on("PATCH", edit, FakeServer.json(403, """{"message":"Not yours.","code":"not_allowed"}"""))
        press("Save")
        awaitText("The line could not be saved.")
        pumpUntil("only that") { gone(unsure) }

        val gate = server.hold()
        server.on("PATCH", edit) { FakeServer.json(504, "{}").also { gate.await() } }
        press("Save")
        openAnotherRecording()
        vm.consumeMessage()
        gate.open()
        awaitSaid("Your changes to Bilal Traders may not be saved. Open the recording to check.")
        assertEquals(NoticeTarget.Recording(ServerFixtures.SESSION_ID), vm.messageTarget.value)

        // They were: the recording shows them, and nothing waits any more.
        server.on("GET", edit, FakeServer.json(200, edited(typed)))
        recording = item()
        awaitText(typed)
        pumpUntil("nothing to wait") { vm.unsavedLines.lines.value.isEmpty() }
        assertTrue(sheetIsClosed && gone(unsure))
    }

    /** The sheet, and the next line, wait for the transcript that is read after a save without an answer: only for so long. */
    @Test
    fun aServerThatSaysNothingMoreIsNotWaitedForLong() {
        page(edited(typed))
        vm.lineReadMs = 300
        val silent = server.hold()
        server.on("PATCH", edit, FakeServer.json(503, """{"message":"Try again."}"""))
        server.on("GET", edit) { FakeServer.json(200, edited(typed)).also { silent.await(seconds = 60) } }
        typeAndSave(typed)
        pumpUntil("the sheet to say what is known", 15_000) { !gone("What you typed may not be saved.") }
        compose.onNode(hasSetTextAction() and hasText(typed)).assertIsEnabled()
    }

    /** Read again with the same words: the view on the page is still theirs, and is not asked for again. */
    @Test
    fun aFailedSaveLeavesTheViewOnThePage() {
        val same = withViews(ServerFixtures.transcript(), "ready")
        page(edited(typed), opened = same, views = roman("Paanch hazaar."), first = "Paanch hazaar.")
        server.on("GET", "/api/transcripts/.+/views", roman(null))
        server.on("PATCH", edit, FakeServer.json(503, """{"message":"Try again."}"""))
        typeAndSave(typed)
        awaitText("The line could not be saved.")
        compose.waitForIdle()
        assertTrue("the view is gone", !gone("Paanch hazaar."))
    }

    /** An engine's line can be longer than an edit may be: none of it is cut off, and the phone says why it can't be saved. */
    @Test
    fun aLineLongerThanAnEditMayBeKeepsItsEnd() {
        val long = "word ".repeat(1_200) + "THE END"
        val tooLong = "Use at most 5000 characters."
        page(edited(typed), opened = edited(long), first = "Hello there.")
        openClientLine()
        compose.onNode(hasSetTextAction() and hasText(long)).assertExists()
        assertTrue("nothing is wrong with the line as it is", gone(tooLong))

        compose.onNode(hasSetTextAction()).performTextReplacement("A$long")
        awaitText(tooLong)
        assertEquals("above the words and under them", 2, compose.onAllNodes(hasText(tooLong)).fetchSemanticsNodes().size)
        compose.onNode(hasSetTextAction() and hasText("A$long")).assertExists()
        compose.onNode(hasText("Save") and hasClickAction()).assertIsNotEnabled()

        // As the server counts them: a smiley is one character.
        val fits = "a".repeat(4_999) + "\uD83D\uDE42"
        compose.onNode(hasSetTextAction()).performTextReplacement(fits)
        assertTrue(gone(tooLong))
        press("Save")
        pumpUntil("the save") { server.requestsTo("PATCH", edit).isNotEmpty() }
        val sent = ApiJson.parseToJsonElement(server.requestsTo("PATCH", edit).single().bodyText()).jsonObject["edits"]!!
        assertEquals(fits, sent.jsonArray.single().jsonObject["text"]!!.jsonPrimitive.content)
    }

    /** The server saved the words and its answer was lost: who then wants the old ones back must be able to save them. */
    @Test
    fun afterASaveThatFailedTheWordsThatStoodThereCanBeSavedToo() {
        val before = "Hi, thanks for calling."
        page(edited(typed))
        openClientLine()
        compose.onNode(hasText("Save") and hasClickAction()).assertIsNotEnabled()
        server.on("PATCH", edit, FakeServer.json(503, """{"message":"Try again."}"""))
        compose.onNode(hasSetTextAction()).performTextReplacement(typed)
        press("Save")
        awaitText("The line could not be saved.")

        server.on("PATCH", edit, refusedFor(edited(typed)))
        compose.onNode(hasSetTextAction()).performTextReplacement(before)
        press("Save")
        awaitText(notSaved)
        server.on("PATCH", edit, FakeServer.json(200, edited(before)))
        press("Try again")
        awaitText("Line saved")
        fun sent(words: String, was: String) = """{"edits":[{"index":1,"text":"$words","was":"$was"}]}"""
        assertEquals(
            listOf(sent(typed, before), sent(before, before), sent(before, typed)),
            server.requestsTo("PATCH", edit).map { it.bodyText() }
        )
    }

    @Test
    fun withoutANewerLineInTheAnswerItIsASaveThatFailed() {
        page(edited(typed))
        openClientLine()
        compose.onNode(hasSetTextAction()).performTextReplacement(typed)
        val empty = ServerFixtures.transcript(segments = "[]").replace(ServerFixtures.TRANSCRIPT_ID, better)
        val answers = listOf(
            FakeServer.json(409, """{"message":"This line has a newer text now.","code":"line_changed"}"""),
            refusedFor(empty, "transcript_replaced")
        )
        answers.forEachIndexed { i, answer ->
            server.on("PATCH", edit, answer)
            press("Save")
            pumpUntil("try ${i + 1}") { server.requestsTo("PATCH", edit).size == i + 1 }
            awaitText("The line could not be saved.")
            // The app's own words, never the server's English.
            if (i == 0) assertEquals("The line could not be saved.", vm.message.value)
            compose.onNode(hasSetTextAction() and hasText(typed)).assertIsEnabled()
            assertTrue(gone(notSaved))
        }
    }

    /** An Urdu recording opens in Roman Urdu: the newer words would not be seen there until their view is written. */
    @Test
    fun newerWordsShowAtOnceInRomanUrduToo() {
        page(
            edited(typed),
            opened = withViews(ServerFixtures.transcript(), "ready"),
            views = roman("Paanch hazaar."),
            first = "Paanch hazaar."
        )
        server.on("GET", "/api/transcripts/.+/views", roman(null))
        server.on("PATCH", edit, refusedFor(withViews(edited("Hi, it is four thousand."), "making")))
        typeAndSave(typed)

        assertWaitsUnder("Hi, it is four thousand.")
        assertTrue("the old view is gone", gone("Paanch hazaar."))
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
