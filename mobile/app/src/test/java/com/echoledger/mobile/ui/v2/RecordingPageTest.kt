package com.echoledger.mobile.ui.v2

import android.content.ClipboardManager
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsNotSelected
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextReplacement
import androidx.compose.ui.test.performTouchInput
import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.ImproveJobDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.TranscriptDto
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.settle
import com.echoledger.mobile.ui.ShowAs
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.ExportFormat
import com.echoledger.mobile.ui.v2.library.ImproveAnnouncer
import com.echoledger.mobile.ui.v2.library.ImproveLines
import com.echoledger.mobile.ui.v2.library.ImproveSpeech
import com.echoledger.mobile.ui.v2.library.ImproveTracker
import com.echoledger.mobile.ui.v2.library.RecordingPage
import com.echoledger.mobile.ui.v2.library.V2RecordingScreen
import com.echoledger.mobile.ui.v2.library.rememberRecordingPage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.VmMessages
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.util.AppClock
import java.time.Instant
import java.time.ZoneOffset
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.MockResponse
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * The v2 recording page's shared parts, against a scripted server: the ⋮ menu (Organise, Transcript, Export ▸, Delete
 * last), each of its actions as the request classic's page sends, the Copy split button and what it puts on the clipboard.
 */
class RecordingPageTest : ScreenTest() {
    private var backs = 0

    /** What TalkBack was told of the Improve, in order. */
    private val heard = java.util.concurrent.CopyOnWriteArrayList<String>()
    private val speech = ImproveSpeech.say

    @Before
    fun pair() {
        ImproveSpeech.say = { _, words -> heard += words }
        runBlocking { app.pairLocally(server) }
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, ServerFixtures.transcript()))
        server.on(
            "GET",
            "/api/sessions/${ServerFixtures.SESSION_ID}",
            FakeServer.json(200, ServerFixtures.sessionDetail(playbackUrl = null))
        )
        server.on("PATCH", "/api/sessions/.+", FakeServer.empty(204))
        server.on("POST", "/api/sessions/.+/retranscribe", FakeServer.json(202, "{}"))
        server.on("DELETE", "/api/sessions/.+", FakeServer.empty(204))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        server.on("POST", "/api/clients", FakeServer.json(201, """{"data":{"id":"01JCLIENT0000000000000000N","name":"Noor Traders"}}"""))
        server.on("GET", "/api/transcripts/.+/export", exportFile("transcript.txt"))
        server.on("GET", "/api/sessions/.+/pack", exportFile("pack.zip"))
    }

    @After
    fun stopListening() {
        ImproveSpeech.say = speech
        AppClock.reset()
    }

    private fun today(iso: String) = AppClock.fix(Instant.parse(iso), ZoneOffset.UTC)

    private fun exportFile(name: String) = MockResponse.Builder().code(200).addHeader("Content-Type", "application/octet-stream")
        .addHeader("Content-Disposition", "attachment; filename=\"$name\"").body("file").build()

    private fun item(pinned: Boolean = false, keep: Boolean = false) = LibraryItem(
        id = ServerFixtures.SESSION_ID,
        sourceDevice = "phone",
        sourceApp = "whatsapp",
        title = "Call with Acme",
        client = NamedRef("01JCLIENT0000000000000000A", "Acme Holdings"),
        startedAt = "2026-10-20T10:00:00+00:00",
        durationMs = 2_530_000,
        status = "completed",
        transcript = TranscriptSummary(finalStatus = "completed", finalTranscriptId = ServerFixtures.TRANSCRIPT_ID, finalLanguage = "en"),
        updatedAt = "2026-10-20T10:05:00+00:00",
        pinned = pinned,
        keep = keep,
        labels = listOf("urgent")
    )

    /** What the details say of a recording's sound, and what the page then [says] in the player's place; null: nothing. */
    private class Sound(val detail: String, val says: String?, val listKnew: Boolean = false, val own: Boolean = false) {
        val plays = "\"playback_url\":null" !in detail
    }

    /**
     * A recording somebody sent, where the server gives no address to play: the line in the player's place says why, and only
     * what is true. What the sender has in the Trash can't be restored here, and a sound that is not there is neither saved
     * nor sent on.
     */
    @Test
    fun aSentRecordingWithoutSoundSaysWhy() {
        val onlyWords = "Only the transcript of this recording was sent to you, not its audio."
        val inTrash = "Audio is in the Trash. The transcript stays."
        val forGood = "This audio was deleted for good. The transcript stays."
        val notThere = "Audio is not available (still uploading, deleted, or retention expired)."
        // The bookmark comes with the details: once it is there, so is all that they say of the sound.
        val bookmark = "\"markers\":[{\"id\":\"m1\",\"at_ms\":83000,\"tag\":\"Price\"}],"
        fun details(url: String?) = ServerFixtures.sessionDetail(url).replace("\"playback_url\"", "$bookmark\"playback_url\"")
        val kept = details(null)
        val plays = details("${server.baseUrl}/audio/S1")
        val files = kept.substring(kept.indexOf("\"recordings\""), kept.indexOf("\"transcripts\""))
        val day = "2026-10-21T10:00:00+00:00"
        val trashed = kept.replace("\"playback_url\"", "\"audio_deleted_at\":\"$day\",\"playback_url\"")
        val sounds = listOf(
            Sound(kept, onlyWords),
            Sound(trashed, inTrash),
            // The list it was opened from knew of the Trash already; then the sender has brought the sound back since.
            Sound(trashed, inTrash, listKnew = true),
            Sound(plays, null, listKnew = true),
            // The Trash was emptied: its day is still there, its file is not.
            Sound(trashed.replace(files, "\"recordings\":[],"), forGood),
            Sound(kept.replace("\"status\":\"ready\"", "\"status\":\"uploading\""), notThere),
            Sound(kept.replace(files, "\"recordings\":[],"), notThere),
            // With something to play, and on the person's own recording, nothing is said.
            Sound(plays, null),
            Sound(kept, null, own = true)
        )
        var at by mutableIntStateOf(-1)
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    sounds.getOrNull(at)?.let { sound ->
                        key(at) { V2RecordingScreen(vm, item().copy(audioDeletedAt = day.takeIf { sound.listKnew }), onBack = {}) }
                    }
                }
            }
        }
        sounds.forEachIndexed { i, sound ->
            if (sound.own) {
                val mine = ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem(ServerFixtures.SESSION_ID)))
                server.on("GET", "/api/library", FakeServer.json(200, mine))
                settle { app.graph.library.refresh() }
                pumpUntil("it in the Library") { vm.library.value.any { it.id == ServerFixtures.SESSION_ID } }
            }
            server.on("GET", "/api/sessions/${ServerFixtures.SESSION_ID}", FakeServer.json(200, sound.detail))
            compose.runOnIdle { at = i }
            compose.waitForIdle()
            pumpUntil("the details of sound $i") {
                compose.onAllNodes(hasText("Price", substring = true)).fetchSemanticsNodes().isNotEmpty()
            }
            fun shown(texts: List<String>) = texts.filter { compose.onAllNodesWithText(it).fetchSemanticsNodes().isNotEmpty() }
            assertEquals("sound $i says", listOfNotNull(sound.says), shown(listOf(onlyWords, inTrash, forGood, notThere)))
            val player = compose.onAllNodesWithContentDescription("Play").fetchSemanticsNodes()
            assertEquals("sound $i plays", sound.plays, player.isNotEmpty())
            compose.onAllNodesWithText("Restore audio").assertCountEquals(0)
            // What would play from a moment is off.
            val bookmarkChip = compose.onNode(hasContentDescription("Bookmark at 1:23"))
            if (sound.plays) bookmarkChip.assertIsEnabled() else bookmarkChip.assertIsNotEnabled()
            press("Moments")
            val moment = compose.onAllNodes(hasText("Bookmark · Price") and hasClickAction()).fetchSemanticsNodes()
            assertEquals("the moment of sound $i can be pressed", sound.plays, moment.isNotEmpty())
            press("Share")
            val givenOn = listOf("Save audio", "Text and voice")
            assertEquals("sound $i is given on", givenOn.takeIf { sound.plays }.orEmpty(), shown(givenOn))
            compose.onNodeWithText("Text only").assertExists()
        }
    }

    private val detailPath = "/api/sessions/${ServerFixtures.SESSION_ID}"

    /** Its words came and its details did not: what went wrong stands in the player's place, and Try again asks for them anew. */
    @Test
    fun aSentRecordingWhoseDetailsDidNotComeSaysWhyWithTryAgain() {
        server.on("GET", detailPath, FakeServer.json(503, "{}"))
        open()
        awaitText("Hi, thanks for calling.")
        awaitText("The server had a problem. Try again in a minute.")
        server.on("GET", detailPath, FakeServer.json(404, """{"message":"Session not found.","code":"session_not_found"}"""))
        press("Try again")
        awaitText("This recording is no longer available.")
        // While it asks the line is gone; then the details say what there is.
        val answer = server.hold()
        server.on("GET", detailPath) { FakeServer.json(200, ServerFixtures.sessionDetail(playbackUrl = null)).also { answer.await() } }
        press("Try again")
        compose.onAllNodesWithText("This recording is no longer available.").assertCountEquals(0)
        answer.open()
        awaitText("Only the transcript of this recording was sent to you, not its audio.")
        compose.onAllNodesWithText("Try again").assertCountEquals(0)
        awaitText("Hi, thanks for calling.")
    }

    /** Who is still without a connection keeps the words that stand there: Try again asks for what did not come, and for no more. */
    @Test
    fun tryAgainAsksOnlyForTheDetailsAndTheWordsStay() {
        val problem = "The server had a problem. Try again in a minute."
        server.on("GET", detailPath, FakeServer.json(503, "{}"))
        open()
        awaitText("Hi, thanks for calling.")
        awaitText(problem)
        server.on("GET", "/api/transcripts/.+", FakeServer.json(503, "{}"))
        server.requests.clear()
        press("Try again")
        pumpUntil("the details to be asked for") { server.requestsTo("GET", detailPath).isNotEmpty() }
        awaitText(problem)
        compose.onNodeWithText("Hi, thanks for calling.").assertExists()
        assertEquals("the words are there", 0, server.requestsTo("GET", "/api/transcripts/.+").size)
    }

    /** Try again keeps the words that stand there, and no others: what is ready later, or another version at that moment, is read. */
    @Test
    fun whatComesWithTryAgainOrAfterItIsReadAsEver() {
        server.on("GET", detailPath, FakeServer.json(503, "{}"))
        serveTranscript(transcriptJson(status = "processing", segments = "[]"))
        fun recording(status: String, id: String = ServerFixtures.TRANSCRIPT_ID) =
            item().let { it.copy(transcript = it.transcript!!.copy(finalStatus = status, finalTranscriptId = id)) }
        var now by mutableStateOf(recording("processing"))
        lateinit var page: RecordingPage
        show { page = rememberRecordingPage(vm, now) }
        fun answered(times: Int) = pumpUntil("answer $times about the details") {
            server.requestsTo("GET", detailPath).size == times && page.detailProblem != null
        }
        answered(1)
        compose.runOnIdle { page.retry(words = false) }
        answered(2)
        serveTranscript(ServerFixtures.transcript())
        now = recording("completed")
        pumpUntil("its words") { page.transcript?.segments?.size == 2 }

        val other = ServerFixtures.transcript().replace(ServerFixtures.TRANSCRIPT_ID, better)
        server.on("GET", "/api/transcripts/$better", FakeServer.json(200, other))
        compose.runOnIdle {
            page.retry(words = false)
            now = recording("completed", better)
        }
        pumpUntil("the other version") { page.transcript?.id == better }
    }

    /** One's own recording says nothing of it, as before; and where the words did not come either, their own error is enough. */
    @Test
    fun noSecondErrorWhereTheWordsAreMissingAndNoneOnOnesOwn() {
        val problem = "The server had a problem. Try again in a minute."
        server.on("GET", detailPath, FakeServer.json(503, "{}"))
        server.on("GET", "/api/transcripts/.+", FakeServer.json(503, "{}"))
        open()
        fun asked(times: Int) {
            pumpUntil("the details to be asked for") { server.requestsTo("GET", detailPath).size >= times }
            repeat(10) {
                Thread.sleep(30)
                compose.waitForIdle()
            }
        }
        awaitText("The transcript couldn't be loaded.")
        asked(1)
        compose.onAllNodesWithText(problem).assertCountEquals(0)
        // The words come, and it is the person's own.
        val mine = ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem(ServerFixtures.SESSION_ID)))
        server.on("GET", "/api/library", FakeServer.json(200, mine))
        settle { app.graph.library.refresh() }
        pumpUntil("it in the Library") { vm.library.value.any { it.id == ServerFixtures.SESSION_ID } }
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, ServerFixtures.transcript()))
        press("Try again")
        awaitText("Hi, thanks for calling.")
        asked(2)
        compose.onAllNodesWithText(problem).assertCountEquals(0)
    }

    @Test
    fun whatWentWrongIsSaidInUrduToo() {
        server.on("GET", detailPath, FakeServer.json(503, "{}"))
        open(language = EchoLanguage.Urdu)
        awaitText(VmMessages.localize(V2Testing.resources(EchoLanguage.Urdu), Problems.SERVER))
    }

    /** A picture offers to play from its moment only where there is a sound. */
    @Test
    fun aPictureOffersToPlayOnlyWhereThereIsASound() {
        // The server's sample, with its picture on the test server (a name that does not resolve would hold every request).
        val sample = java.io.File("../../docs/api-samples/session_screens.json").readText()
        server.on("GET", "$detailPath/screens", FakeServer.json(200, sample.replace("https://echoledger.test", server.baseUrl)))
        var again by mutableIntStateOf(0)
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    key(again) { V2RecordingScreen(vm, item(), onBack = {}) }
                }
            }
        }
        awaitText("Only the transcript of this recording was sent to you, not its audio.")
        openScreen("Screen 1 · 0:05")
        awaitText("What was said")
        compose.onAllNodesWithText("Play from here").assertCountEquals(0)
        // The sender has brought the sound back: read again, it can be played.
        compose.onNode(hasContentDescription("Back") and hasClickAction()).performClick()
        server.on("GET", detailPath, FakeServer.json(200, ServerFixtures.sessionDetail("${server.baseUrl}/audio/S1")))
        again++
        pumpUntil("the player") { compose.onAllNodesWithContentDescription("Play").fetchSemanticsNodes().isNotEmpty() }
        openScreen("Screen 1 · 0:05")
        awaitText("What was said")
        compose.onNodeWithText("Play from here").assertExists()
    }

    /** v2.1 UX-16: "Audio · 18 days left" is on the page of audio kept without a transcript (it left the row). */
    @Test
    fun audioKeptWithoutATranscriptSaysOnItsPageHowManyDaysAreLeft() {
        val expires = java.time.OffsetDateTime.now().plusDays(17).plusHours(6).toString()
        val audioOnly = ServerFixtures.libraryItem(ServerFixtures.SESSION_ID, finalStatus = null)
            .replace("\"updated_at\"", "\"expires_at\":\"$expires\",\"updated_at\"")
        server.on(
            "GET",
            "/api/sessions/${ServerFixtures.SESSION_ID}",
            FakeServer.json(200, audioOnly.trimEnd().removeSuffix("}") + ""","recordings":[],"transcripts":[],"playback_url":null}""")
        )
        open(item().copy(transcript = null, expiresAt = expires))
        awaitText("Audio · 18 days left")
    }

    private fun open(item: LibraryItem = item(), language: EchoLanguage = EchoLanguage.English) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            val toasts = rememberEchoToastState()
            CompositionLocalProvider(LocalEchoToasts provides toasts) {
                androidx.compose.foundation.layout.Box {
                    V2RecordingScreen(vm, item, onBack = { backs++ })
                    EchoToastHost(toasts)
                }
            }
        }
    }

    private fun press(words: String) {
        val node = compose.onAllNodes((hasText(words) or hasContentDescription(words)) and hasClickAction()).onFirst()
        runCatching { node.performScrollTo() }
        node.performClick()
        compose.waitForIdle()
    }

    private fun awaitText(words: String) = pumpUntil("\"$words\"", 20_000) {
        compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()
    }

    /** Opens the screen whose tile says [words], once it is there: the page asks for its screens apart from everything else. */
    private fun openScreen(words: String) {
        val tile = hasContentDescription(words, substring = true) and hasClickAction()
        pumpUntil("the picture \"$words\" on the page") { compose.onAllNodes(tile).fetchSemanticsNodes().isNotEmpty() }
        compose.onAllNodes(tile).onFirst().performScrollTo().performClick()
    }

    private fun patches() = server.requestsTo("PATCH", "/api/sessions/${ServerFixtures.SESSION_ID}").map {
        Json.parseToJsonElement(it.body!!.utf8()).jsonObject
    }

    private fun clipboard(): String? = app.getSystemService(ClipboardManager::class.java).primaryClip?.getItemAt(0)?.text?.toString()

    private fun openMenu() {
        awaitText("Hi, thanks for calling.")
        press("More")
    }

    @Test
    fun theMenuHasOrganiseTranscriptAndExportGroupsAndDeleteLast() {
        open()
        openMenu()
        val rows = listOf(
            "Organise", "Rename…", "Move to project", "Labels", "Pin", "Keep forever",
            "Transcript", "Transcribe again…", "Export", "Move to Trash…"
        )
        rows.forEach { compose.onAllNodesWithText(it).onFirst().assertExistsSafely(it) }
        // Delete is the last line of the menu.
        val tops = rows.associateWith { compose.onAllNodesWithText(it).fetchSemanticsNodes().last().boundsInRoot.top }
        assertTrue(tops.toString(), tops.getValue("Move to Trash…") >= tops.values.max())
    }

    private fun androidx.compose.ui.test.SemanticsNodeInteraction.assertExistsSafely(what: String) =
        runCatching { assertExists() }.getOrElse { throw AssertionError("missing in the menu: $what", it) }

    @Test
    fun pinKeepAndUnpinSendTheSameChangesAsClassic() {
        open()
        openMenu()
        press("Pin")
        pumpUntil("pinned") { patches().any { it["pinned"]?.jsonPrimitive?.content == "true" } }
        awaitText("Pinned")
        openMenu()
        press("Keep forever")
        pumpUntil("kept") { patches().any { it["keep"]?.jsonPrimitive?.content == "true" } }
    }

    @Test
    fun aPinnedAndKeptRecordingOffersUnpinAndDeleteWithPlan() {
        open(item(pinned = true, keep = true))
        openMenu()
        press("Unpin")
        pumpUntil("unpinned") { patches().any { it["pinned"]?.jsonPrimitive?.content == "false" } }
        openMenu()
        press("Delete with plan")
        pumpUntil("not kept") { patches().any { it["keep"]?.jsonPrimitive?.content == "false" } }
    }

    @Test
    fun renameFromTheMenuOrTheTitle() {
        open()
        openMenu()
        press("Rename…")
        compose.onNode(hasSetTextAction()).performTextReplacement("Acme pricing")
        press("Save")
        pumpUntil("renamed") { patches().any { it["title"]?.jsonPrimitive?.content == "Acme pricing" } }
        awaitText("Renamed")
        compose.onNodeWithText("Acme pricing").assertExists()
        // The title itself opens Rename too.
        press("Acme pricing")
        compose.onNode(hasSetTextAction()).assertExists()
    }

    @Test
    fun moveToAProjectOutOfOneOrIntoANewOne() {
        // The app loads the projects when it starts (the shell's sync); here the sync runs first.
        vm.refresh()
        pumpUntil("projects") { vm.clients.value.isNotEmpty() }
        open()
        openMenu()
        press("Move to project")
        press("Zed Logistics")
        pumpUntil("moved") { patches().any { it["client_id"]?.jsonPrimitive?.content == "01JCLIENT0000000000000000B" } }
        awaitText("Moved to Zed Logistics")
        openMenu()
        press("Move to project")
        press("No project")
        pumpUntil("taken out") { patches().any { it.containsKey("client_id") && it["client_id"].toString() == "null" } }
        openMenu()
        press("Move to project")
        press("New project…")
        compose.onNode(hasSetTextAction()).performTextReplacement("Noor Traders")
        press("Create")
        pumpUntil("moved to the new one") { patches().any { it["client_id"]?.jsonPrimitive?.content == "01JCLIENT0000000000000000N" } }
    }

    @Test
    fun labelsAreAddedAndRemoved() {
        open()
        openMenu()
        press("Labels")
        compose.onNode(hasSetTextAction()).performTextReplacement("pricing")
        press("Add")
        pumpUntil("added") {
            patches().any { p -> p["labels"]?.jsonArray?.map { it.jsonPrimitive.content } == listOf("urgent", "pricing") }
        }
        press("Remove label urgent")
        pumpUntil("removed") { patches().any { p -> p["labels"]?.jsonArray?.map { it.jsonPrimitive.content } == emptyList<String>() } }
    }

    @Test
    fun reTranscribeAsALanguageWarnsOnceForEnglishOnlyOnUrdu() {
        serveImprove(job("running", 35, language = "en"))
        open(item().let { it.copy(transcript = it.transcript!!.copy(finalLanguage = "ur", preview = "جی بالکل")) })
        openMenu()
        press("Transcribe again…")
        press("English only")
        pressLast("Transcribe again")
        compose.onNodeWithText("English only makes the engine translate", substring = true).assertExists()
        assertTrue(server.requestsTo("POST", "/api/sessions/.+/improve").isEmpty())
        press("Improve anyway")
        pumpUntil("asked") { server.requestsTo("POST", "/api/sessions/.+/improve").isNotEmpty() }
        assertEquals("en", improveBody()["language"]?.jsonPrimitive?.content)
        // RTX-01: no floating message; the banner over the transcript says how far it is.
        awaitText("Improving transcript… 35%")
        assertEquals(null, vm.message.value)
        compose.onAllNodesWithText("Re-transcribing", substring = true).assertCountEquals(0)
    }

    // ---- RTX-01: Improve a transcript ------------------------------------------------------------------------------

    private fun job(
        status: String,
        progress: Int,
        language: String? = "ur",
        speakers: Int? = null,
        error: String? = null,
        previous: String? = ServerFixtures.TRANSCRIPT_ID
    ) = """
        {"job":{"id":"01JIMPROVE000000000000000A","session_id":"${ServerFixtures.SESSION_ID}","status":"$status","progress":$progress,
        "language":${language?.let { "\"$it\"" } ?: "null"},"speakers":${speakers ?: "null"},"minutes":43,
        "transcript_id":"01JRUN0000000000000000000A","previous_transcript_id":${previous?.let { "\"$it\"" } ?: "null"},
        "error_code":${error?.let { "\"$it\"" } ?: "null"},"started_at":"2026-12-11T10:00:00+00:00","finished_at":null},
        "estimate_minutes":43,"speakers_supported":true}
    """.trimIndent()

    /** POST answers with [started]; GET answers with each of [then] in turn, the last one from then on. */
    private fun serveImprove(
        started: String,
        vararg then: String,
        before: String = """{"job":null,"estimate_minutes":43,"speakers_supported":true}"""
    ) {
        server.on("POST", "/api/sessions/.+/improve", FakeServer.json(202, started))
        val answers = java.util.concurrent.ConcurrentLinkedQueue(then.toList())
        var last = before
        server.on("GET", "/api/sessions/.+/improve") {
            if (server.requestsTo("POST", "/api/sessions/.+/improve").isNotEmpty()) {
                last =
                    answers.poll() ?: last.takeIf { then.isNotEmpty() } ?: started
            }
            FakeServer.json(200, last)
        }
        server.on("DELETE", "/api/sessions/.+/improve", FakeServer.json(200, job("cancelled", 35)))
    }

    private fun improveBody() =
        Json.parseToJsonElement(server.requestsTo("POST", "/api/sessions/.+/improve").last().body!!.utf8()).jsonObject

    private fun pressLast(words: String) {
        val node = compose.onAllNodes((hasText(words) or hasContentDescription(words)) and hasClickAction()).onLast()
        runCatching { node.performScrollTo() }
        node.performClick()
        compose.waitForIdle()
    }

    private fun quick() = serveTranscript(transcriptJson(""","backup_engine":true"""))

    /** The Improve's run (the job's transcript_id). */
    private val RUN = "01JRUN0000000000000000000A"

    /** The page as the shell shows it: the recording as the Library has it now, else [item]. */
    private fun openFromLibrary(item: LibraryItem = item()) = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                val library by vm.library.collectAsState()
                V2RecordingScreen(vm, library.firstOrNull { it.id == item.id } ?: item, onBack = { backs++ })
            }
        }
    }

    /**
     * From now on the Library and the server have the Improve's run as the transcript (it is done), and the one it
     * replaced as the previous version (the server's alternate_* fall back to it).
     */
    private fun serveTheRunAsTheTranscript() {
        val item = ServerFixtures.libraryItem(ServerFixtures.SESSION_ID).replace(
            """"final_transcript_id":"${ServerFixtures.TRANSCRIPT_ID}"""",
            """"final_transcript_id":"$RUN","alternate_transcript_id":"${ServerFixtures.TRANSCRIPT_ID}","alternate_status":"completed""""
        )
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(item))))
        server.on(
            "GET",
            "/api/transcripts/$RUN",
            FakeServer.json(200, transcriptJson().replace(""""id":"${ServerFixtures.TRANSCRIPT_ID}"""", """"id":"$RUN""""))
        )
    }

    /** The page's next "how far is it" read (its delay runs on the test's frame clock). */
    private fun nextPoll() = compose.mainClock.advanceTimeBy(ImproveTracker.POLL_MS + 100)

    /** The places a TalkBack swipe stops on (merged nodes) whose words or description have [words] in them. */
    private fun stopsSaying(words: String) =
        compose.onAllNodes(hasText(words, substring = true) or hasContentDescription(words, substring = true)).fetchSemanticsNodes().size

    private val STOPPED = "Stopped. Your transcript is unchanged."
    private val FAILED = "Couldn't improve the transcript. Your current transcript is safe."

    /** What TalkBack reads of each live region on the page: its own description and words and those of all inside it. */
    private fun liveRegionWords(): List<String> {
        val said = androidx.compose.ui.semantics.SemanticsProperties

        fun words(node: androidx.compose.ui.semantics.SemanticsNode): List<String> =
            node.config.getOrElse(said.ContentDescription) { emptyList() } +
                node.config.getOrElse(said.Text) { emptyList() }.map { it.text } +
                node.children.flatMap { words(it) }
        return compose.onAllNodes(androidx.compose.ui.test.SemanticsMatcher.keyIsDefined(said.LiveRegion), useUnmergedTree = true)
            .fetchSemanticsNodes()
            .map { words(it).joinToString() }
    }

    /** No live region carries the Improve's sentences: TalkBack hears them only from the announcer, once. */
    private fun assertNoLiveRegionSaysTheImprove() = liveRegionWords().forEach { words ->
        assertFalse(words, words.contains("Improving") || words.contains("transcript ready"))
    }

    /** "How far is it" reads that went out after Improve was pressed. */
    private fun pollsAfterTheStart(): Int {
        val improve = Regex("/api/sessions/.+/improve")
        return server.requests.toList()
            .dropWhile { !(it.method == "POST" && improve.matches(it.url.encodedPath)) }
            .count { it.method == "GET" && improve.matches(it.url.encodedPath) }
    }

    @Test
    fun aQuickTranscriptOffersImproveInPlainWordsWithNoBackupServiceAndNoFinalTranscriptLabel() {
        quick()
        openWithCallbacks()
        awaitText("This is a quick transcript. Make a better one?")
        compose.onAllNodesWithText("backup service", substring = true).assertCountEquals(0)
        compose.onAllNodesWithText("Final transcript").assertCountEquals(0)
        assertTrue(server.requestsTo("POST", "/api/sessions/.+/(improve|retranscribe)").isEmpty())
    }

    @Test
    fun improveOpensTheSheetInTheRecordingsOwnLanguageWithSpeakersAndThePlanMinutes() {
        quick()
        serveImprove(job("waiting", 0, speakers = 3))
        openWithCallbacks(item().copy(language = "ur"))
        awaitText("This is a quick transcript.")
        press("Improve")
        awaitText("Improve transcript")
        // The minutes come with the server's answer, which may be later than the sheet.
        awaitText("Uses about 43 min of your plan")
        // The recording's own language is chosen; Auto is the recommended other choice; never English by itself.
        compose.onNode(hasText("Urdu", substring = true) and androidx.compose.ui.test.isSelected()).assertExists()
        compose.onAllNodesWithText("Auto (recommended)").assertCountEquals(1)
        compose.onAllNodesWithText("3 or more").assertCountEquals(1)
        compose.onAllNodesWithText("Uses about 43 min of your plan").assertCountEquals(1)
        press("3 or more")
        pressLast("Improve")
        pumpUntil("asked") { server.requestsTo("POST", "/api/sessions/.+/improve").isNotEmpty() }
        assertEquals("ur", improveBody()["language"]?.jsonPrimitive?.content)
        assertEquals("3", improveBody()["speakers"]?.jsonPrimitive?.content)
        assertTrue("never the old endpoint", server.requestsTo("POST", "/api/sessions/.+/retranscribe").isEmpty())
        awaitText("Improving transcript… 0%")
    }

    @Test
    fun aRecordingOnAutoImprovesOnAuto() {
        quick()
        serveImprove(job("waiting", 0, language = null))
        openWithCallbacks(item().copy(language = null))
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        pumpUntil("asked") { server.requestsTo("POST", "/api/sessions/.+/improve").isNotEmpty() }
        assertEquals("auto", improveBody()["language"]?.jsonPrimitive?.content)
        assertEquals("auto", improveBody()["speakers"]?.jsonPrimitive?.content)
    }

    @Test
    fun whileItRunsTheBannerShowsHowFarItIsWithCancelAndNoFloatingMessage() {
        quick()
        serveImprove(job("running", 35), job("running", 60))
        openWithCallbacks()
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        awaitText("Improving transcript… 35%")
        assertEquals(null, vm.message.value)
        nextPoll()
        awaitText("Improving transcript… 60%")
        // One press at a time: the banner's Improve is gone while it runs.
        compose.onAllNodes(hasText("Improve") and hasClickAction()).assertCountEquals(0)
        press("Cancel")
        pumpUntil("cancelled") { server.requestsTo("DELETE", "/api/sessions/.+/improve").isNotEmpty() }
        awaitText("This is a quick transcript.")
    }

    @Test
    fun whenItIsDoneTheBetterTranscriptIsReadyAndVersionsSwitchBack() {
        today("2026-12-12T09:00:00Z")
        quick()
        serveImprove(job("running", 35), job("done", 100))
        server.on(
            "GET",
            "/api/sessions/.+/versions",
            FakeServer.json(
                200,
                """{"versions":[{"transcript_id":"01JRUN0000000000000000000A","current":true,"language":"ur","kept_until":null,
                "provider":"elevenlabs","provider_label":"ElevenLabs","completed_at":"2026-12-11T10:05:00+00:00"},
                {"transcript_id":"${ServerFixtures.TRANSCRIPT_ID}","current":false,"language":"en","kept_until":"2027-01-10T10:00:00+00:00",
                "provider":"deepgram","provider_label":"Deepgram","completed_at":"2026-12-10T09:00:00+00:00"}]}"""
            )
        )
        server.on("POST", "/api/sessions/.+/versions/.+/use", FakeServer.json(200, """{"versions":[]}"""))
        openFromLibrary(
            item().let {
                it.copy(
                    transcript = it.transcript!!.copy(alternateTranscriptId = "01JRUN0000000000000000000B", alternateStatus = "completed")
                )
            }
        )
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        awaitText("Improving transcript… 35%")
        serveTheRunAsTheTranscript()
        nextPoll()
        // Said over the better transcript, once the page reads it.
        awaitText("Better transcript ready")
        pumpUntil("the page reads the better transcript") { server.requestsTo("GET", "/api/transcripts/$RUN").isNotEmpty() }
        press("More")
        press("Versions")
        // The finished Improve's run says so, with the day it was made; the earlier one its language, then its day and
        // how long it is kept (the server does not say it was a quick one).
        awaitText("Improved · 11 Dec")
        awaitText("10 Dec · Kept until 10 Jan 2027")
        compose.onAllNodesWithText("Quick", substring = true).assertCountEquals(0)
        compose.onNodeWithText("English only").assertExists()
        press("Use this version")
        pumpUntil("switched back") {
            server.requestsTo("POST", "/api/sessions/.+/versions/${ServerFixtures.TRANSCRIPT_ID}/use").isNotEmpty()
        }
    }

    @Test
    fun aFailureSaysTheCurrentTranscriptIsSafeAndTryAgainStartsAgain() {
        quick()
        serveImprove(job("running", 10), job("failed", 10, error = "provider_unreachable"))
        openWithCallbacks()
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        awaitText("Improving transcript… 10%")
        nextPoll()
        awaitText("Couldn't improve the transcript. Your current transcript is safe.")
        compose.onAllNodesWithText("Tap Retry", substring = true).assertCountEquals(0)
        press("Try again")
        pumpUntil("asked again") { server.requestsTo("POST", "/api/sessions/.+/improve").size == 2 }
        assertEquals("ur", improveBody()["language"]?.jsonPrimitive?.content)
    }

    @Test
    fun theSheetShowsTheServersMinutesAndHidesWhatDoesNotApply() {
        quick()
        serveImprove(job("waiting", 0), before = """{"job":null,"estimate_minutes":null,"speakers_supported":false}""")
        openWithCallbacks()
        awaitText("This is a quick transcript.")
        press("Improve")
        awaitText("Improve transcript")
        // Nothing billed (own key, Free): no minutes line; an engine that takes no speakers hint: no Speakers, which is there
        // until the page has read the server's answer.
        pumpUntil("the server's answer on the sheet: no Speakers") {
            compose.onAllNodesWithText("3 or more").fetchSemanticsNodes().isEmpty()
        }
        compose.onAllNodesWithText("of your plan", substring = true).assertCountEquals(0)
        compose.onAllNodesWithText("3 or more").assertCountEquals(0)
        pressLast("Improve")
        pumpUntil("asked") { server.requestsTo("POST", "/api/sessions/.+/improve").isNotEmpty() }
        assertEquals("auto", improveBody()["speakers"]?.jsonPrimitive?.content)
    }

    @Test
    fun aRefusedStartSaysWhyAndKeepsTryAgain() {
        quick()
        server.on(
            "POST",
            "/api/sessions/.+/improve",
            FakeServer.json(403, """{"message":"Monthly transcription limit reached","code":"budget_exceeded"}""")
        )
        server.on(
            "GET",
            "/api/sessions/.+/improve",
            FakeServer.json(200, """{"job":null,"estimate_minutes":43,"speakers_supported":true}""")
        )
        openWithCallbacks()
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        awaitText("Couldn't improve the transcript. Your current transcript is safe.")
        awaitText("This month's transcription limit is reached.")
        press("Try again")
        pumpUntil("asked again") { server.requestsTo("POST", "/api/sessions/.+/improve").size == 2 }
        assertEquals(null, vm.message.value)
        // Each refusal is news: TalkBack hears the second one too.
        pumpUntil("heard twice") { heard.size == 2 }
        assertEquals(listOf(FAILED, FAILED), heard.toList())
    }

    @Test
    fun anotherRecordingInThePagesPlaceStartsAfresh() {
        // One recording had its Improve on the page; another opens in the same place, already improving: not said.
        val first = ImproveTracker(vm, "01JSESSIONFIRST00000000000") { null }
        val second = ImproveTracker(vm, "01JSESSIONSECOND0000000000") { null }
        second.job = ImproveJobDto(id = "01JIMPROVE000000000000000B", sessionId = second.sessionId, status = "running")
        var tracker by androidx.compose.runtime.mutableStateOf(first)
        var line by androidx.compose.runtime.mutableStateOf<ImproveLines.Line?>(ImproveLines.Line.Running(35))
        show { ImproveAnnouncer(line, tracker) }
        compose.waitForIdle()
        tracker = second
        line = null
        compose.waitForIdle()
        line = ImproveLines.Line.Running(35)
        compose.waitForIdle()
        assertEquals(emptyList<String>(), heard.toList())
    }

    @Test
    fun thePlansLimitReadsAsTheMonthlyLimit() {
        quick()
        server.on(
            "POST",
            "/api/sessions/.+/improve",
            FakeServer.json(403, """{"message":"Your plan's minutes are used up","code":"limit_reached","limit":"monthly_minutes"}""")
        )
        server.on(
            "GET",
            "/api/sessions/.+/improve",
            FakeServer.json(200, """{"job":null,"estimate_minutes":43,"speakers_supported":true}""")
        )
        openWithCallbacks()
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        awaitText("Couldn't improve the transcript. Your current transcript is safe.")
        awaitText("This month's transcription limit is reached.")
        compose.onAllNodesWithText("minutes are used up", substring = true).assertCountEquals(0)
    }

    @Test
    fun aBusyRecordingSaysAnotherChangeIsBeingMade() {
        quick()
        server.on("POST", "/api/sessions/.+/improve", FakeServer.json(409, """{"message":"Busy","code":"busy"}"""))
        server.on(
            "GET",
            "/api/sessions/.+/improve",
            FakeServer.json(200, """{"job":null,"estimate_minutes":43,"speakers_supported":true}""")
        )
        openWithCallbacks()
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        awaitText("Another change to this recording is still being made. Try again in a moment.")
    }

    @Test
    fun cancelIsHiddenWhenTheRunIsTheOnlyTranscript() {
        quick()
        serveImprove(job("running", 35, previous = null))
        openWithCallbacks()
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        awaitText("Improving transcript… 35%")
        compose.onAllNodes(hasText("Cancel") and hasClickAction()).assertCountEquals(0)
    }

    @Test
    fun aCancelThatWorksIsHeardOnceAndLeavesNothingToSwipeTo() {
        quick()
        serveImprove(job("running", 35))
        openWithCallbacks()
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        awaitText("Improving transcript… 35%")
        // The line is the only place a swipe meets its words.
        assertEquals(1, stopsSaying("Improving transcript"))
        press("Cancel")
        // The job is cancelled: the quick offer is back and TalkBack hears that it stopped, once.
        awaitText("This is a quick transcript.")
        pumpUntil("heard") { heard.lastOrNull() == STOPPED }
        assertEquals(listOf("Improving transcript…", STOPPED), heard.toList())
        assertEquals(0, stopsSaying("Stopped"))
        compose.onAllNodes(hasContentDescription("Stopped", substring = true), useUnmergedTree = true).assertCountEquals(0)
    }

    @Test
    fun aCancelThatCameFromElsewhereIsNotHeardAsStopped() {
        // Stopped on another device: the page reads it from a poll, and it was not this page's Cancel.
        quick()
        serveImprove(job("running", 35), job("cancelled", 35))
        openWithCallbacks()
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        awaitText("Improving transcript… 35%")
        nextPoll()
        // The page read the cancel: its poll went out after the start, and the quick offer is back.
        pumpUntil("a poll after the start") { pollsAfterTheStart() > 0 }
        awaitText("This is a quick transcript.")
        compose.waitForIdle()
        assertEquals(0, stopsSaying("Stopped"))
        assertEquals(listOf("Improving transcript…"), heard.toList())
    }

    @Test
    fun aCancelOverATranscriptThatIsNotQuickIsHeardToo() {
        serveTranscript(transcriptJson())
        serveImprove(job("running", 35))
        server.on("GET", "/api/sessions/.+/improve", FakeServer.json(200, job("running", 35)))
        openWithCallbacks()
        awaitText("Improving transcript… 35%")
        press("Cancel")
        pumpUntil("stopped", 20_000) { STOPPED in heard }
        compose.onAllNodesWithText("Improving transcript", substring = true).assertCountEquals(0)
        assertEquals(0, stopsSaying("Stopped"))
        // Said once: what the page showed as it opened was not said at all.
        assertEquals(listOf(STOPPED), heard.toList())
    }

    @Test
    fun aPollSentBeforeACancelDoesNotBringTheJobBack() {
        // A "how far is it" read goes out, then Cancel; the read comes back (still running) after the stop.
        server.on("POST", "/api/sessions/.+/improve", FakeServer.json(202, job("running", 35)))
        server.on("DELETE", "/api/sessions/.+/improve", FakeServer.json(200, job("cancelled", 35)))
        server.on("GET", "/api/sessions/.+/improve") {
            MockResponse.Builder().code(200).addHeader("Content-Type", "application/json").body(job("running", 40))
                .headersDelay(1_500, java.util.concurrent.TimeUnit.MILLISECONDS).build()
        }
        val tracker = ImproveTracker(vm, ServerFixtures.SESSION_ID) { null }
        runBlocking {
            tracker.start(null, null)
            val polled = launch(kotlinx.coroutines.Dispatchers.IO) { tracker.refresh() }
            pumpUntil("polled") { server.requestsTo("GET", "/api/sessions/.+/improve").isNotEmpty() }
            tracker.cancel()
            assertTrue(server.requestsTo("DELETE", "/api/sessions/.+/improve").isNotEmpty())
            polled.join()
        }
        assertEquals("cancelled", tracker.job?.status)
        assertTrue(tracker.stopped)
        assertEquals(ImproveLines.Line.Quick, tracker.line(quick = true, shownId = ServerFixtures.TRANSCRIPT_ID))
    }

    @Test
    fun aNewerJobAfterACancelIsNotTheStoppedOne() {
        server.on("POST", "/api/sessions/.+/improve", FakeServer.json(202, job("running", 35)))
        server.on("DELETE", "/api/sessions/.+/improve", FakeServer.json(200, job("cancelled", 35)))
        val tracker = ImproveTracker(vm, ServerFixtures.SESSION_ID) { null }
        runBlocking {
            tracker.start(null, null)
            tracker.cancel()
        }
        assertTrue(tracker.stopped)
        // Started again elsewhere: the server's newest job is a newer one.
        val newer = job("running", 10).replace("01JIMPROVE000000000000000A", "01JIMPROVE000000000000000B")
        server.on("GET", "/api/sessions/.+/improve", FakeServer.json(200, newer))
        runBlocking { tracker.refresh() }
        assertEquals("01JIMPROVE000000000000000B", tracker.job?.id)
        assertFalse(tracker.stopped)
        assertEquals(ImproveLines.Line.Running(10), tracker.line(quick = true, shownId = ServerFixtures.TRANSCRIPT_ID))
    }

    @Test
    fun anAnswerAskedForBeforeAStartDoesNotUndoIt() {
        // The page asks for the newest job as it opens; that answer (an older, failed one) lands after Improve started.
        val older = job("failed", 0, error = "provider_unreachable")
        val newer = job("running", 35).replace("01JIMPROVE000000000000000A", "01JIMPROVE000000000000000B")
        server.on("POST", "/api/sessions/.+/improve", FakeServer.json(202, newer))
        server.on("GET", "/api/sessions/.+/improve") {
            MockResponse.Builder().code(200).addHeader("Content-Type", "application/json").body(older)
                .headersDelay(1_500, java.util.concurrent.TimeUnit.MILLISECONDS).build()
        }
        val tracker = ImproveTracker(vm, ServerFixtures.SESSION_ID) { null }
        runBlocking {
            val asked = launch(kotlinx.coroutines.Dispatchers.IO) { tracker.refresh() }
            pumpUntil("asked") { server.requestsTo("GET", "/api/sessions/.+/improve").isNotEmpty() }
            tracker.start(null, null)
            asked.join()
        }
        assertEquals("01JIMPROVE000000000000000B", tracker.job?.id)
        assertEquals(ImproveLines.Line.Running(35), tracker.line(quick = true, shownId = ServerFixtures.TRANSCRIPT_ID))
        // Asked after the start, the server's word is taken again.
        server.on(
            "GET",
            "/api/sessions/.+/improve",
            FakeServer.json(200, newer.replace("\"running\",\"progress\":35", "\"running\",\"progress\":60"))
        )
        runBlocking { tracker.refresh() }
        assertEquals(60, tracker.job?.progress)
    }

    @Test
    fun aCancelThatFailsSaysSoAndTheJobRunsOn() {
        quick()
        serveImprove(job("running", 35))
        server.on("DELETE", "/api/sessions/.+/improve", FakeServer.json(409, """{"message":"Nothing runs","code":"not_running"}"""))
        openWithCallbacks()
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        awaitText("Improving transcript… 35%")
        press("Cancel")
        awaitText("Couldn't stop it. Try again in a moment.")
        compose.onAllNodesWithText("Improving transcript… 35%", substring = true).assertCountEquals(1)
        assertFalse(heard.contains(STOPPED))
        assertEquals(0, stopsSaying("Stopped"))
    }

    @Test
    fun talkBackHearsTheStartAndTheEndNotEachPercent() {
        quick()
        serveImprove(job("running", 35), job("running", 60), job("done", 100))
        openFromLibrary()
        awaitText("This is a quick transcript.")
        press("Improve")
        // The page's first question is answered: one still on its way would take the answer meant for the first poll (60%).
        awaitText("Uses about 43 min of your plan")
        pressLast("Improve")
        awaitText("Improving transcript… 35%")
        pumpUntil("heard") { heard.isNotEmpty() }
        assertEquals(listOf("Improving transcript…"), heard.toList())
        assertNoLiveRegionSaysTheImprove()
        nextPoll()
        awaitText("Improving transcript… 60%")
        // The percent changed; what TalkBack is told did not.
        compose.waitForIdle()
        assertEquals(listOf("Improving transcript…"), heard.toList())
        serveTheRunAsTheTranscript()
        nextPoll()
        awaitText("Better transcript ready")
        pumpUntil("heard the end") { heard.size == 2 }
        assertEquals(listOf("Improving transcript…", "Better transcript ready"), heard.toList())
        // Once said, the banner is the only place a swipe meets the sentence: it is not read twice.
        assertEquals(1, stopsSaying("Better transcript ready"))
        compose.onAllNodes(hasContentDescription("Better transcript ready", substring = true), useUnmergedTree = true)
            .assertCountEquals(0)
        assertNoLiveRegionSaysTheImprove()
    }

    @Test
    fun aBetterTranscriptIsSaidOnceAcrossThePreviousVersionAndBack() {
        quick()
        serveImprove(job("running", 35), job("done", 100))
        openFromLibrary()
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        awaitText("Improving transcript… 35%")
        serveTheRunAsTheTranscript()
        nextPoll()
        awaitText("Better transcript ready")
        pumpUntil("heard the end") { heard.size == 2 }
        // The previous version hides the line; back on the current one it shows again, and is not news.
        press("Previous")
        pumpUntil("the previous version") {
            compose.onAllNodesWithText("Better transcript ready").fetchSemanticsNodes().isEmpty()
        }
        press("Current")
        awaitText("Better transcript ready")
        compose.waitForIdle()
        assertEquals(listOf("Improving transcript…", "Better transcript ready"), heard.toList())
    }

    @Test
    fun anEndWhileAScreenIsOpenIsHeardOnce() {
        quick()
        serveImprove(job("running", 35), job("running", 35))
        // The server's sample, with its pictures on the test server (a name that does not resolve would hold every request).
        val sample = java.io.File("../../docs/api-samples/session_screens.json").readText()
        server.on("GET", "/api/sessions/.+/screens", FakeServer.json(200, sample.replace("https://echoledger.test", server.baseUrl)))
        openFromLibrary()
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        awaitText("Improving transcript… 35%")
        pumpUntil("heard the start") { heard.isNotEmpty() }
        // A screen opens over the page; the Improve ends while it is open.
        openScreen("Screen 1 · 0:05")
        pumpUntil("the screen open") {
            compose.onAllNodesWithText("Improving transcript", substring = true).fetchSemanticsNodes().isEmpty()
        }
        serveImprove(job("running", 35), job("done", 100))
        serveTheRunAsTheTranscript()
        nextPoll()
        pumpUntil("heard the end while the screen is open") { heard.size == 2 }
        compose.onNode(hasContentDescription("Back") and hasClickAction()).performClick()
        awaitText("Better transcript ready")
        compose.waitForIdle()
        assertEquals(listOf("Improving transcript…", "Better transcript ready"), heard.toList())
    }

    @Test
    fun anImproveThePageFoundRunningIsHeardWhenItEnds() {
        // Started elsewhere: the page says nothing as it opens on it, then hears the end it watched.
        serveTranscript(transcriptJson())
        val finished = java.util.concurrent.atomic.AtomicBoolean(false)
        server.on("GET", "/api/sessions/.+/improve") { FakeServer.json(200, if (finished.get()) job("done", 100) else job("running", 35)) }
        openFromLibrary()
        awaitText("Improving transcript… 35%")
        compose.waitForIdle()
        assertEquals(emptyList<String>(), heard.toList())
        serveTheRunAsTheTranscript()
        finished.set(true)
        nextPoll()
        awaitText("Better transcript ready")
        pumpUntil("heard the end") { heard.isNotEmpty() }
        compose.waitForIdle()
        assertEquals(listOf("Better transcript ready"), heard.toList())
    }

    @Test
    fun aPageOpenedOnAnImproveThatEndedSaysNothingAboutIt() {
        // Finished a minute ago, elsewhere: the banner shows it; TalkBack is not told on top of the page opening.
        serveTranscript(transcriptJson())
        val finished = job("done", 100)
            .replace(RUN, ServerFixtures.TRANSCRIPT_ID)
            .replace("\"finished_at\":null", "\"finished_at\":\"${java.time.OffsetDateTime.now().minusMinutes(1)}\"")
        server.on("GET", "/api/sessions/.+/improve", FakeServer.json(200, finished))
        openWithCallbacks()
        awaitText("Better transcript ready")
        compose.waitForIdle()
        assertEquals(emptyList<String>(), heard.toList())
        assertEquals(1, stopsSaying("Better transcript ready"))
    }

    @Test
    fun versionsOverAQuickTranscriptSaysQuickWithItsDayAndLanguage() {
        today("2027-01-05T09:00:00Z")
        quick()
        server.on(
            "GET",
            "/api/sessions/.+/improve",
            FakeServer.json(200, """{"job":null,"estimate_minutes":43,"speakers_supported":true}""")
        )
        server.on(
            "GET",
            "/api/sessions/.+/versions",
            FakeServer.json(
                200,
                """{"versions":[{"transcript_id":"${ServerFixtures.TRANSCRIPT_ID}","current":true,"language":"ur","kept_until":null,
                "provider":"deepgram","provider_label":"Deepgram","completed_at":"2026-12-11T10:05:00+00:00"},
                {"transcript_id":"01JRUN0000000000000000000B","current":false,"language":"en","kept_until":"2027-01-10T10:00:00+00:00",
                "provider":"elevenlabs","provider_label":"ElevenLabs","completed_at":"2026-12-10T09:00:00+00:00"}]}"""
            )
        )
        openWithCallbacks(
            item().let {
                it.copy(
                    transcript = it.transcript!!.copy(alternateTranscriptId = "01JRUN0000000000000000000B", alternateStatus = "completed")
                )
            }
        )
        awaitText("This is a quick transcript.")
        press("More")
        press("Versions")
        // The current one is the quick transcript the page shows: what it is and its day, then its language and Current.
        awaitText("Quick · 11 Dec 2026")
        awaitText("Urdu (with English words) · Current")
        // The earlier one the phone knows nothing about: its language, then its day and how long it is kept.
        compose.onNodeWithText("English only").assertExists()
        awaitText("10 Dec 2026 · Kept until 10 Jan")
        compose.onAllNodesWithText("10 Jan 2027", substring = true).assertCountEquals(0)
        compose.onAllNodesWithText("Improved", substring = true).assertCountEquals(0)
    }

    @Test
    fun versionsSaysWhileItLoadsWhenItCannotAndWhenASwitchFails() {
        serveTranscript(transcriptJson())
        server.on(
            "GET",
            "/api/sessions/.+/improve",
            FakeServer.json(200, """{"job":null,"estimate_minutes":43,"speakers_supported":true}""")
        )
        var asked = 0
        server.on("GET", "/api/sessions/.+/versions") {
            asked++
            if (asked == 1) {
                FakeServer.json(500, """{"message":"Server error"}""")
            } else {
                FakeServer.json(
                    200,
                    """{"versions":[{"transcript_id":"${ServerFixtures.TRANSCRIPT_ID}","current":true,"language":"ur","kept_until":null},
                    {"transcript_id":"01JRUN0000000000000000000B","current":false,"language":"ur","kept_until":null}]}"""
                )
            }
        }
        var used = 0
        server.on("POST", "/api/sessions/.+/versions/.+/use") {
            used++
            if (used == 1) {
                FakeServer.json(409, """{"message":"Busy","code":"busy"}""")
            } else {
                FakeServer.json(404, """{"message":"Not found.","code":"not_found"}""")
            }
        }
        openWithCallbacks(
            item().let {
                it.copy(
                    transcript = it.transcript!!.copy(alternateTranscriptId = "01JRUN0000000000000000000B", alternateStatus = "completed")
                )
            }
        )
        press("More")
        press("Versions")
        awaitText("Couldn't load the versions.")
        press("Try again")
        awaitText("Use this version")
        // Neither row is one the phone knows (no Improve, not a quick transcript): each reads its language only, and with
        // no date from the server, no "Kept until" with nothing after it.
        compose.onAllNodesWithText("Urdu (with English words)").assertCountEquals(2)
        compose.onAllNodesWithText("Improved", substring = true).assertCountEquals(0)
        compose.onAllNodesWithText("Quick", substring = true).assertCountEquals(0)
        compose.onAllNodesWithText("Kept until", substring = true).assertCountEquals(0)
        press("Use this version")
        // 409 busy: any other change to the recording under way (an Improve, a stop, another switch).
        awaitText("Couldn't switch to this version. Another change to this recording is still being made. Try again in a moment.")
        // A version the server no longer keeps: it says so and reads the list again.
        press("Use this version")
        awaitText("Couldn't switch to this version. That version is no longer kept.")
        pumpUntil("the list read again") { asked == 3 }
    }

    @Test
    fun improvesWordsInUrdu() {
        quick()
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.Urdu) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    V2RecordingScreen(vm, item(), onBack = {}, onCaptureTest = {}, onOpenSettings = {})
                }
            }
        }
        awaitText("یہ فوری ٹرانسکرپٹ ہے۔ بہتر ٹرانسکرپٹ بنائیں؟")
        press("بہتر بنائیں")
        awaitText("ٹرانسکرپٹ بہتر بنائیں")
        awaitText("خودکار (تجویز کردہ)")
        awaitText("3 یا زیادہ")
        // ⋯ › Re-transcribe… in Urdu, with the glossary's verb.
        assertEquals(
            "دوبارہ ٹرانسکرائب کریں…",
            V2Testing.resources(EchoLanguage.Urdu).getString(com.echoledger.mobile.R.string.v2_rec_retranscribe)
        )
    }

    @Test
    fun exportOffersEveryFormatAndAsksTheServerForIt() {
        V2Testing.freshFileProvider()
        open()
        openMenu()
        press("Export")
        listOf(
            "PDF (print)", "Word (.docx)", "Text (.txt)", "Markdown (.md)", "Subtitles (.srt)", "Web subtitles (.vtt)", "JSON (.json)",
            "Web page (.html)", "Meeting pack (PDF, with screens)", "Meeting pack (ZIP)", "For AI, with screens", "ZIP (.zip)", "PDF (.pdf)"
        ).forEach { compose.onNodeWithText(it).assertExists() }
        // For AI, with screens (AIX-01) is the desktop's sub-menu: a group with its action id.
        compose.onNode(hasTestTag("action:recording.exportForAi") and hasText("For AI, with screens")).assertExists()
        press("Word (.docx)")
        pumpUntil("export asked") { server.requestsTo("GET", "/api/transcripts/.+/export").isNotEmpty() }
        assertEquals("docx", server.requestsTo("GET", "/api/transcripts/.+/export").last().url.queryParameter("format"))
        openMenu()
        press("Export")
        press("Meeting pack (ZIP)")
        pumpUntil("pack asked") { server.requestsTo("GET", "/api/sessions/.+/pack").isNotEmpty() }
        assertEquals("zip", server.requestsTo("GET", "/api/sessions/.+/pack").last().url.queryParameter("format"))
        // For AI, with screens ▸ ZIP asks the server's one builder for its package.
        openMenu()
        press("Export")
        press("ZIP (.zip)")
        pumpUntil("export for AI asked") {
            server.requestsTo("GET", "/api/transcripts/.+/export").any { it.url.queryParameter("format") == "ai_zip" }
        }
        // Every format names the server's own one.
        assertEquals(
            listOf("html", "docx", "txt", "md", "srt", "vtt", "json", "html", "html", "zip", "ai_zip", "ai_pdf"),
            ExportFormat.entries.map { it.wire }
        )
    }

    @Test
    fun deleteAsksFirstThenGoesToTrashAndUndoWorksAfterThePageHasGone() {
        server.on("POST", "/api/sessions/.+/restore", FakeServer.empty(204))
        var open by androidx.compose.runtime.mutableStateOf(true)
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    androidx.compose.foundation.layout.Box {
                        // The host removes the page on Back, as the shell does.
                        if (open) V2RecordingScreen(vm, item(), onBack = { open = false })
                        EchoToastHost(toasts)
                    }
                }
            }
        }
        openMenu()
        press("Move to Trash…")
        compose.onNodeWithText("Move this recording to Trash?").assertExists()
        assertTrue(server.requestsTo("DELETE", "/api/sessions/.+").isEmpty())
        // The dialog's own Move to Trash (the last one on screen) confirms.
        val deletes = compose.onAllNodes(hasText("Move to Trash") and hasClickAction())
        deletes[deletes.fetchSemanticsNodes().size - 1].performClick()
        pumpUntil("deleted") { server.requestsTo("DELETE", "/api/sessions/.+").isNotEmpty() }
        assertTrue("the page has gone", !open)
        compose.onAllNodesWithText("Hi, thanks for calling.").assertCountEquals(0)
        awaitText("Undo")
        press("Undo")
        pumpUntil("restored") { server.requestsTo("POST", "/api/sessions/.+/restore").isNotEmpty() }
    }

    @Test
    fun copysMainPartCopiesTheTextWithoutTimestampsAtOnceAndSaysSo() {
        open()
        awaitText("Hi, thanks for calling.")
        press("Copy text without timestamps")
        awaitText("Copied")
        assertEquals("You: Hello there.\nClient: Hi, thanks for calling.", clipboard()?.trim()?.replace("Me:", "You:"))
        assertTrue(clipboard()!!, !clipboard()!!.contains("0:12"))
        // No menu came up: the main part acts at once.
        compose.onAllNodesWithText("Copy with timestamps").assertCountEquals(0)
        compose.onAllNodesWithText("Copy for AI").assertCountEquals(0)
    }

    @Test
    fun copyMenuPutsTextWithAndWithoutTimesAndForAiWithItsHeader() {
        open()
        awaitText("Hi, thanks for calling.")
        press("More ways to copy")
        listOf("Copy with timestamps", "Copy without timestamps", "Copy for AI").forEach {
            compose.onAllNodesWithText(it).onFirst().assertExists()
        }
        press("Copy with timestamps")
        awaitText("Copied with timestamps")
        pumpUntil("with times") { clipboard()?.contains("0:12") == true }
        compose.onAllNodesWithText("Copy for AI").assertCountEquals(0)
        press("More ways to copy")
        press("Copy without timestamps")
        pumpUntil("without times") { clipboard()?.contains("0:12") == false }
        press("More ways to copy")
        press("Copy for AI")
        pumpUntil("for AI") { clipboard()?.startsWith("Title: Call with Acme") == true }
        val forAi = clipboard()!!
        assertTrue(forAi, forAi.contains("Date: 20 Oct 2026"))
        assertTrue(forAi, forAi.contains("Language: English"))
        assertTrue(forAi, forAi.contains("Hi, thanks for calling."))
    }

    @Test
    fun inUrduCopysChevronSitsOnTheLeftOfItsMainPartAndBothHaveNames() {
        open(language = EchoLanguage.Urdu)
        awaitText("Hi, thanks for calling.")
        val main = compose.onAllNodes(hasContentDescription("متن وقت کے بغیر کاپی کریں") and hasClickAction())
            .fetchSemanticsNodes().single().boundsInRoot
        val chevron = compose.onAllNodes(hasContentDescription("کاپی کے مزید طریقے") and hasClickAction())
            .fetchSemanticsNodes().single().boundsInRoot
        assertTrue("chevron $chevron, main $main", chevron.right <= main.left + 1f)
        press("کاپی کے مزید طریقے")
        compose.onAllNodesWithText("AI کے لیے کاپی کریں").onFirst().assertExists()
    }

    /** A transcript whose Roman Urdu and English views are made. */
    private fun withViews() {
        val withViews = ServerFixtures.transcript().trimEnd().removeSuffix("}") +
            ""","views":{"available":["roman","english"],"status":"ready","default":"original"}}"""
        server.on("GET", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}", FakeServer.json(200, withViews))
        server.on(
            "GET",
            "/api/transcripts/.+/views",
            FakeServer.json(
                200,
                """{"status":"ready","available":["roman","english"],"roman":["Hello ji.","Shukriya call karne ka."],"english":null}"""
            )
        )
    }

    @Test
    fun theScriptMenuShowsRomanUrduAtOnceAndCopyFollowsIt() {
        withViews()
        open()
        awaitText("Hi, thanks for calling.")
        // One line, "Script: Original ▾"; its menu has Original and the views made for this transcript.
        press("Script: Original")
        compose.onNodeWithText("Original").assertExists()
        compose.onNodeWithText("English").assertExists()
        press("Roman Urdu")
        awaitText("Shukriya call karne ka.")
        compose.onNodeWithText("Script: Roman Urdu").assertExists()
        compose.onNodeWithText("Roman Urdu view. The transcript itself is unchanged.").assertExists()
        press("Copy text without timestamps")
        pumpUntil("copied in the view") { clipboard()?.contains("Shukriya call karne ka.") == true }
        press("Script: Roman Urdu")
        press("Original")
        awaitText("Hi, thanks for calling.")
    }

    @Test
    fun aTranslatedAmountToCheckIsMarkedOnThePageAndInTheCopy() {
        withViews()
        server.on(
            "GET",
            "/api/transcripts/.+/views",
            FakeServer.json(
                200,
                """{"status":"ready","available":["roman","english"],"roman":["Hello ji.","Shukriya."],
                   "english":["Hello.","The price is 50,000 rupees"],
                   "check":{"english":{"1":[{"kind":"amount","heard":"پندرہ ہزار روپے","shown":"50,000 rupees","at":[13,26]}]}}}"""
            )
        )
        val mark = "Check amount: \u2068پندرہ ہزار روپے\u2069"
        open()
        awaitText("Hi, thanks for calling.")
        press("Script: Original")
        press("English")
        awaitText(mark)
        press("Copy text without timestamps")
        pumpUntil("copied with the mark") { clipboard()?.contains("The price is 50,000 rupees [$mark]") == true }
        // Another view of the same recording has nothing to check.
        press("Script: English")
        press("Roman Urdu")
        awaitText("Shukriya.")
        compose.onAllNodesWithText("Check amount", substring = true).assertCountEquals(0)
    }

    @Test
    fun findCountsTheMatchingLinesAndStepsThroughThem() {
        open()
        awaitText("Hi, thanks for calling.")
        press("Find in transcript")
        compose.onNode(hasSetTextAction()).performTextReplacement("h")
        awaitText("1 of 2")
        press("Next match")
        awaitText("2 of 2")
        compose.onNode(hasSetTextAction()).performTextReplacement("zebra")
        awaitText("No matches")
        press("Close find")
        compose.onAllNodes(hasSetTextAction()).assertCountEquals(0)
    }

    @Test
    fun aLineIsCopiedFromItsLongPressMenuWithTheNameTheServerGaveTheSpeaker() {
        server.on(
            "GET",
            "/api/sessions/${ServerFixtures.SESSION_ID}",
            FakeServer.json(
                200,
                ServerFixtures.sessionDetail(playbackUrl = null).trimEnd().removeSuffix("}") + ""","speaker_names":{"Client":"Omar"}}"""
            )
        )
        open()
        awaitText("Omar")
        // UX-23: the speaker's name opens the line's menu (a long press on the words selects them).
        compose.onAllNodesWithText("Omar").onFirst().performTouchInput { longClick() }
        compose.waitForIdle()
        press("Copy line")
        pumpUntil("line copied") { clipboard() == "Omar: Hi, thanks for calling." }
        awaitText("Line copied")
    }

    /** P-145: a screen's "What was said" names a speaker as the transcript does, never "Other side" beside "Omar". */
    @Test
    fun aScreensWhatWasSaidNamesTheSpeakerAsTheTranscriptDoes() {
        server.on(
            "GET",
            "/api/sessions/${ServerFixtures.SESSION_ID}",
            FakeServer.json(
                200,
                ServerFixtures.sessionDetail(playbackUrl = null).trimEnd().removeSuffix("}") + ""","speaker_names":{"Client":"Omar"}}"""
            )
        )
        // One screen at 0:13, so both lines (0:00 Me, 0:12 Client) are said around it.
        server.on(
            "GET",
            "/api/sessions/${ServerFixtures.SESSION_ID}/screens",
            FakeServer.json(
                200,
                """{"data":[{"id":"01JS1","index":1,"at_ms":13000,"width":1600,"height":900,"description":"The rate sheet"}]}"""
            )
        )
        open(item().copy(screenCount = 1))
        awaitText("Omar")
        openScreen("The rate sheet")
        awaitText("What was said")
        // The viewer has replaced the page: every name on screen now is the viewer's.
        compose.onAllNodes(hasText("Other side")).assertCountEquals(0)
        assertTrue("the viewer names Omar", compose.onAllNodes(hasText("Omar")).fetchSemanticsNodes().isNotEmpty())
    }

    @Test
    fun theOldVersionIsOneTapAwayAfterARetranscribe() {
        server.on(
            "GET",
            "/api/transcripts/01JTRANSCRIPT0000000000OLD",
            FakeServer.json(200, ServerFixtures.transcript(text = null).replace("Hi, thanks for calling.", "The older words."))
        )
        open(
            item().let {
                it.copy(
                    transcript = it.transcript!!.copy(
                        alternateTranscriptId = "01JTRANSCRIPT0000000000OLD",
                        alternateStatus = "completed",
                        alternateLanguage = "ur"
                    )
                )
            }
        )
        awaitText("Hi, thanks for calling.")
        press("Previous (Urdu)")
        awaitText("The older words.")
        press("Current")
        awaitText("Hi, thanks for calling.")
    }

    /** Both versions open in Roman Urdu: each shows its own, never the lines of the other one. */
    @Test
    fun eachVersionShowsItsOwnRomanUrdu() {
        val old = "01JTRANSCRIPT0000000000OLD"
        for ((id, line) in listOf(ServerFixtures.TRANSCRIPT_ID to "Shukriya call karne ka.", old to "Purane alfaaz.")) {
            val json = ServerFixtures.transcript().replace(ServerFixtures.TRANSCRIPT_ID, id).trimEnd().removeSuffix("}") +
                ""","views":{"available":["roman"],"status":"ready","default":"roman"}}"""
            server.on("GET", "/api/transcripts/$id", FakeServer.json(200, json))
            val roman = """{"status":"ready","available":["roman"],"roman":["Hello ji.","$line"],"english":null}"""
            server.on("GET", "/api/transcripts/$id/views", FakeServer.json(200, roman))
        }
        val both = item().transcript!!.copy(alternateTranscriptId = old, alternateStatus = "completed", alternateLanguage = "ur")
        open(item().copy(transcript = both))
        awaitText("Shukriya call karne ka.")
        press("Previous (Urdu)")
        awaitText("Purane alfaaz.")
        compose.onAllNodesWithText("Shukriya call karne ka.").assertCountEquals(0)
        press("Current")
        awaitText("Shukriya call karne ka.")
        compose.onAllNodesWithText("Purane alfaaz.").assertCountEquals(0)
    }

    @Test
    fun aTapOnALinePlaysFromItWhenTheRecordingCanPlay() {
        val played = mutableListOf<Long>()
        val segments = Json { ignoreUnknownKeys = true }
            .decodeFromString(com.echoledger.mobile.data.TranscriptDto.serializer(), ServerFixtures.transcript()).segments
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                com.echoledger.mobile.ui.v2.library.V2RecordingContent(
                    item = item(),
                    transcript = com.echoledger.mobile.ui.v2.library.TranscriptState.Lines(segments),
                    positionMs = 0,
                    durationMs = 2_530_000,
                    playing = false,
                    speed = 1f,
                    onPlayPause = {},
                    onSeek = {},
                    onSpeed = {},
                    onShare = {},
                    onDelete = {},
                    onRetry = {},
                    onBack = {},
                    tools = com.echoledger.mobile.ui.v2.library.TranscriptTools(canPlay = true, onPlay = { played += it })
                )
            }
        }
        compose.onNodeWithText("Hi, thanks for calling.").performClick()
        assertEquals(listOf(12_400L), played)
    }

    private fun content(
        head: com.echoledger.mobile.ui.v2.library.RecordingHead = com.echoledger.mobile.ui.v2.library.RecordingHead(),
        speed: Float = 1f,
        onSpeed: (Float) -> Unit = {}
    ) = show {
        val segments = Json { ignoreUnknownKeys = true }
            .decodeFromString(com.echoledger.mobile.data.TranscriptDto.serializer(), ServerFixtures.transcript()).segments
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            com.echoledger.mobile.ui.v2.library.V2RecordingContent(
                item = item(pinned = true, keep = true),
                transcript = com.echoledger.mobile.ui.v2.library.TranscriptState.Lines(segments),
                positionMs = 0,
                durationMs = 2_530_000,
                playing = false,
                speed = speed,
                onPlayPause = {},
                onSeek = {},
                onSpeed = onSpeed,
                onShare = {},
                onDelete = {},
                onRetry = {},
                onBack = {},
                head = head
            )
        }
    }

    @Test
    fun thePlayersSpeedMenuOffersClassicsSpeedsWithTheOnePlayingTicked() {
        val speeds = mutableListOf<Float>()
        content(speed = 1.25f, onSpeed = { speeds += it })
        compose.onNode(androidx.compose.ui.test.hasContentDescription("Playback speed 1.25×")).performClick()
        compose.waitForIdle()
        val inMenu = androidx.compose.ui.test.hasAnyAncestor(androidx.compose.ui.test.isPopup())
        val shown = listOf("0.75×", "1×", "1.25×", "1.5×", "2×")
        // Classic's speeds, slowest first, and only the one playing is ticked.
        val tops = shown.map { compose.onNode(hasText(it) and hasClickAction() and inMenu).fetchSemanticsNode().boundsInRoot.top }
        assertEquals(tops.sorted(), tops)
        for (s in shown) {
            val node = compose.onNode(hasText(s) and hasClickAction() and inMenu)
            if (s == "1.25×") node.assertIsSelected() else node.assertIsNotSelected()
        }
        compose.onNode(hasText("1.5×") and hasClickAction() and inMenu).performClick()
        assertEquals(listOf(1.5f), speeds)
        assertEquals("0.75×", com.echoledger.mobile.ui.v2.library.speedLabel(0.75f))
    }

    @Test
    fun skipSilenceIsInThePlayersSpeedMenuAndTheBookmarksUnderTheTitle() {
        val skips = mutableListOf<Boolean>()
        val bookmarks = mutableListOf<Long>()
        content(
            com.echoledger.mobile.ui.v2.library.RecordingHead(
                device = "Pixel 9",
                bookmarks = listOf(com.echoledger.mobile.data.SessionMarkerDto("m1", 83_000, "Price")),
                onBookmark = { bookmarks += it },
                onSkipSilence = { skips += it }
            )
        )
        // Skip silence is in the player's 1× menu, with the speeds.
        press("Playback speed 1×")
        press("Skip silence")
        assertEquals(listOf(true), skips)
        press("Bookmark at 1:23")
        assertEquals(listOf(83_000L), bookmarks)
        compose.onNodeWithText("Pixel 9", substring = true).assertExists()
    }

    @Test
    fun detailsHaveTheDeviceDateLanguageProjectLabelsAndKeeping() {
        content(com.echoledger.mobile.ui.v2.library.RecordingHead(device = "Pixel 9"))
        press("Details")
        listOf("Device", "Pixel 9", "Length", "Recorded", "Project", "Acme Holdings", "Labels", "urgent", "Kept", "Forever", "Pinned")
            .forEach { compose.onAllNodesWithText(it).onFirst().assertExists() }
    }

    @Test
    fun detailsSayWhichRuleFiledItAndWhichEngineTranscribedIt() {
        serveTranscript(ServerFixtures.transcript(providerLabel = "Soniox"))
        server.on(
            "GET",
            "/api/clients/01JCLIENT0000000000000000A/rules",
            FakeServer.json(200, """{"data":[{"id":1,"kind":"app","value":"zoom"},{"id":2,"kind":"title","value":"acme"}]}""")
        )
        open(item().copy(filedBy = "rule"))
        awaitText("Hi, thanks for calling.")
        press("Details")
        awaitText("Rule: title contains acme")
        listOf("Filed by", "Transcribed in", "Soniox").forEach { compose.onAllNodesWithText(it).onFirst().assertExists() }
    }

    @Test
    fun detailsSayAContactFiledIt() {
        open(item().copy(filedBy = "contact"))
        awaitText("Hi, thanks for calling.")
        press("Details")
        awaitText("Contact: the caller is one of Acme Holdings's contacts")
    }

    private fun transcriptJson(extra: String = "", status: String = "completed", errorCode: String? = null, segments: String? = null) =
        ServerFixtures.transcript(status = status, errorCode = errorCode, segments = segments ?: ServerFixtures.DEFAULT_SEGMENTS)
            .trimEnd().removeSuffix("}") + extra + "}"

    private fun serveTranscript(json: String) =
        server.on("GET", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}", FakeServer.json(200, json))

    private var settingsOpened: String? = null
    private var captureTests = 0

    private fun openWithCallbacks(item: LibraryItem = item()) = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            val toasts = rememberEchoToastState()
            CompositionLocalProvider(LocalEchoToasts provides toasts) {
                V2RecordingScreen(vm, item, onBack = {
                    backs++
                }, onCaptureTest = { captureTests++ }, onOpenSettings = { settingsOpened = it })
            }
        }
    }

    @Test
    fun openingTheRecordingMarksItOpened() {
        open()
        pumpUntil("opened") { ServerFixtures.SESSION_ID in vm.settings.value.libraryOpened }
    }

    @Test
    fun aRecordingWithNoAudioSaysSoAndOffersTheCaptureTestAndDelete() {
        serveTranscript(transcriptJson(status = "failed", errorCode = "no_audio", segments = "[]"))
        openWithCallbacks()
        awaitText("Nothing was heard in this recording")
        // Nothing to play or share (classic): no player and no Share; nothing to re-transcribe either.
        compose.onAllNodes(hasContentDescription("Play")).assertCountEquals(0)
        compose.onAllNodes(hasText("Share") and hasClickAction()).assertCountEquals(0)
        press("More")
        compose.onAllNodesWithText("Transcribe again…").assertCountEquals(0)
        androidx.test.espresso.Espresso.pressBack()
        compose.waitForIdle()
        press("Run capture test")
        assertEquals(1, captureTests)
        press("Move to Trash…")
        compose.onNodeWithText("Move this recording to Trash?").assertExists()
    }

    @Test
    fun aRecordingOnItsWayShowsTheStepsAndNotifyMe() {
        server.on("GET", "/api/transcripts/.+", FakeServer.json(404, """{"message":"No query results."}"""))
        openWithCallbacks(item().let { it.copy(transcript = it.transcript!!.copy(finalStatus = "processing")) })
        awaitText("Notify me when ready")
        compose.onNode(hasContentDescription("Progress: Uploaded, Transcribing, Improve"), useUnmergedTree = true).assertExists()
        press("Notify me when ready")
        awaitText("You will get a notification when it is ready.")
    }

    @Test
    fun aFailedTranscriptSaysWhyAndRetries() {
        serveTranscript(transcriptJson(status = "failed", errorCode = "provider_timeout", segments = "[]"))
        server.on("POST", "/api/sessions/.+/retranscribe", FakeServer.empty(202))
        // Once the retry is in, the Library and the transcript say it is being transcribed again.
        val retried = { server.requestsTo("POST", "/api/sessions/.+/retranscribe").isNotEmpty() }
        server.on("GET", "/api/library") {
            val status = if (retried()) "processing" else "failed"
            FakeServer.json(
                200,
                ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem(ServerFixtures.SESSION_ID, finalStatus = status)))
            )
        }
        server.on("GET", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}") {
            val json = if (retried()) {
                transcriptJson(status = "processing", segments = "[]")
            } else {
                transcriptJson(status = "failed", errorCode = "provider_timeout", segments = "[]")
            }
            FakeServer.json(200, json)
        }
        openFromLibrary(item().let { it.copy(transcript = it.transcript!!.copy(finalStatus = "failed")) })
        awaitText("Transcription took too long and was stopped.")
        press("Retry")
        pumpUntil("retried", 20_000) { retried() }
        // The page reads it again: the failure gives way to the steps, Transcribe running.
        pumpUntil("the failure gone", 20_000) {
            compose.onAllNodesWithText("Transcription took too long", substring = true).fetchSemanticsNodes().isEmpty()
        }
        // Once it has read the transcript again (no loading in between), the steps show.
        pumpUntil("the steps", 20_000) {
            compose.onAllNodes(hasContentDescription("Progress: Uploaded, Transcribing, Improve"), useUnmergedTree = true)
                .fetchSemanticsNodes().isNotEmpty()
        }
        // The page's own steps say it started: no floating message.
        assertEquals(null, vm.message.value)
    }

    @Test
    fun aRefusedOwnKeyOpensTheKeyPageInsteadOfRetrying() {
        serveTranscript(transcriptJson(status = "failed", errorCode = "own_key_rejected", segments = "[]"))
        openWithCallbacks()
        awaitText("Groq did not accept your key.")
        press("Check your key")
        assertEquals("key", settingsOpened)
        assertTrue(server.requestsTo("POST", "/api/sessions/.+/retranscribe").isEmpty())
    }

    @Test
    fun anEmptyTranscriptSaysNoSpeechWasDetected() {
        serveTranscript(transcriptJson(segments = "[]"))
        openWithCallbacks()
        awaitText("The transcript is empty: no speech was detected.")
    }

    @Test
    fun aBackupEngineTranscriptOffersTheBestOneAndFixesCanBeAccepted() {
        serveTranscript(
            transcriptJson(
                ""","backup_engine":true,"suggestions":[{"id":7,"index":1,"from":"Akme","to":"Acme","reason":"A project name"}]"""
            )
        )
        server.on("POST", "/api/transcripts/.+/suggestions/7", FakeServer.json(200, ServerFixtures.transcript()))
        openWithCallbacks()
        serveImprove(job("waiting", 0))
        awaitText("This is a quick transcript.")
        press("Improve")
        pressLast("Improve")
        pumpUntil("a better one asked") { server.requestsTo("POST", "/api/sessions/.+/improve").isNotEmpty() }
        awaitText("Suggested fixes")
        press("Accept")
        pumpUntil("fix accepted") { server.requestsTo("POST", "/api/transcripts/.+/suggestions/7").isNotEmpty() }
    }

    // ---- a suggested fix of a version that the recording does not show any more ------------------------------------------

    private val better = "01JTRANSCRIPTBETTER00000000"

    /** The transcript [id], where the other side says [words], with one suggested fix. Each version counts its own from 0. */
    private fun withFix(id: String, words: String, from: String, to: String, more: String = ""): String = transcriptJson(
        ""","suggestions":[{"id":0,"index":1,"from":"$from","to":"$to","reason":""}]$more""",
        segments = """[{"channel":1,"speaker":"Me","start_ms":250,"end_ms":2600,"text":"How much is it?","words":[]},
            {"channel":2,"speaker":"Client","start_ms":12400,"end_ms":15000,"text":"$words","words":[]}]"""
    ).replace(ServerFixtures.TRANSCRIPT_ID, id)

    private fun before(more: String = "") = withFix(ServerFixtures.TRANSCRIPT_ID, "It is 4,000.", "4,000", "4,500", more)
    private fun now(more: String = "") = withFix(better, "It is 14,000.", "14,000", "14,500", more)

    /** The server's no: the recording shows [now] by now, and nothing was changed. */
    private fun replacedBy(now: String) =
        FakeServer.json(409, """{"message":"That suggestion is no longer open.","code":"transcript_replaced","transcript":$now}""")

    private fun fixes(id: String) = server.requestsTo("POST", "/api/transcripts/$id/suggestions/0").map { it.bodyText() }

    /** An Improve ended between the opening of the page and the press on [button]: the page still showed the version before. */
    private fun anImproveEndsBefore(button: String) {
        serveTranscript(before())
        server.on("POST", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/suggestions/0", replacedBy(now()))
        openWithCallbacks()
        awaitText("It is 4,000.")
        val reads = server.requestsTo("GET", "/api/library").size
        press(button)
        awaitText("It is 14,000.")
        compose.onAllNodesWithText("It is 4,000.").assertCountEquals(0)
        assertEquals("That suggestion is no longer open.", vm.message.value)
        awaitText("14,500")
        pumpUntil("the Library to hear of the other version") { server.requestsTo("GET", "/api/library").size > reads }
    }

    @Test
    fun aFixOfTheVersionBeforeChangesNothingAndTheNewerTextShowsWithItsOwn() {
        anImproveEndsBefore("Accept")

        // The version of now has a fix of its own, and takes it as ever.
        val fixed = now().replace("It is 14,000.", "It is 14,500.").replace(Regex(""""suggestions":\[.*?]"""), """"suggestions":[]""")
        server.on("POST", "/api/transcripts/$better/suggestions/0", FakeServer.json(200, fixed))
        press("Accept")
        awaitText("It is 14,500.")
        compose.onAllNodesWithText("Suggested fixes").assertCountEquals(0)
        val accept = """{"accept":true}"""
        assertEquals(listOf(accept) to listOf(accept), fixes(ServerFixtures.TRANSCRIPT_ID) to fixes(better))
    }

    @Test
    fun soDoesDismiss() {
        anImproveEndsBefore("Dismiss")
        assertEquals(listOf("""{"accept":false}""") to emptyList<String>(), fixes(ServerFixtures.TRANSCRIPT_ID) to fixes(better))
    }

    /** After two Improves the version on the page is deleted: the server has no fix of it and nothing to send in its place. */
    @Test
    fun aFixOfADeletedVersionBringsTheTextOfNowFromTheLibrary() {
        serveTranscript(before())
        server.on("GET", "/api/transcripts/$better", FakeServer.json(200, now()))
        val gone = FakeServer.json(404, """{"message":"That suggestion is no longer open.","code":"suggestion_not_found"}""")
        server.on("POST", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/suggestions/0", gone)
        openFromLibrary()
        awaitText("It is 4,000.")
        val row = ServerFixtures.libraryItem(ServerFixtures.SESSION_ID).replace(ServerFixtures.TRANSCRIPT_ID, better)
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(row))))
        press("Accept")
        awaitText("It is 14,000.")
        assertEquals("That suggestion is no longer open.", vm.message.value)
    }

    private fun romanOf(words: String) = """{"status":"ready","available":["roman"],"default":"roman","roman":["Kitne ka hai?","$words"]}"""

    /** Roman Urdu is what this recording opens in: the newer version shows in its own, never in that of the version before. */
    @Test
    fun theNewerTextShowsInItsOwnRomanUrdu() {
        val roman = ""","views":{"available":["roman"],"status":"ready","default":"roman"}"""
        serveTranscript(before(roman))
        server.on("GET", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/views", FakeServer.json(200, romanOf("4,000 ka hai.")))
        server.on("GET", "/api/transcripts/$better/views", FakeServer.json(200, romanOf("14,000 ka hai.")))
        server.on("POST", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/suggestions/0", replacedBy(now(roman)))
        openWithCallbacks()
        awaitText("4,000 ka hai.")
        press("Accept")
        awaitText("14,500")
        compose.onAllNodesWithText("4,000 ka hai.").assertCountEquals(0)
        awaitText("14,000 ka hai.")
    }

    /** A view costs, so none is ordered by itself: the newer version has none yet and shows as it was said. */
    @Test
    fun theNewerTextWithoutAViewShowsItsOwnWords() {
        serveTranscript(before(""","views":{"available":["roman"],"status":"ready","default":"roman"}"""))
        server.on("GET", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/views", FakeServer.json(200, romanOf("4,000 ka hai.")))
        server.on("POST", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/suggestions/0", replacedBy(now()))
        openWithCallbacks()
        awaitText("4,000 ka hai.")
        press("Accept")
        awaitText("It is 14,000.")
        compose.onAllNodesWithText("4,000 ka hai.").assertCountEquals(0)
        // Long enough for a question to go out.
        repeat(10) {
            Thread.sleep(30)
            compose.waitForIdle()
        }
        val asked = server.requests.map { it.url.encodedPath }.filter { it.endsWith("/$better/views") }
        assertEquals("nobody asks for a view of it", emptyList<String>(), asked)
    }

    @Test
    fun aFixThatIsTakenShowsInRomanUrduTooNotTheWordsBeforeIt() {
        val roman = ""","views":{"available":["roman"],"status":"ready","default":"roman"}"""
        val views = "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/views"
        serveTranscript(before(roman))
        server.on("GET", views, FakeServer.json(200, romanOf("4,000 ka hai.")))
        server.on("POST", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/suggestions/0") {
            server.on("GET", views, FakeServer.json(200, romanOf("4,500 ka hai.")))
            FakeServer.json(200, before(roman).replace("It is 4,000.", "It is 4,500."))
        }
        openWithCallbacks()
        awaitText("4,000 ka hai.")
        press("Accept")
        awaitText("4,500 ka hai.")
        compose.onAllNodesWithText("4,000 ka hai.").assertCountEquals(0)
    }

    /** Another device corrected the line meanwhile: the answer to Dismiss brings its words, and the Roman Urdu beside them is theirs. */
    @Test
    fun dismissBringsTheRomanUrduOfTheWordsItBrings() {
        val roman = ""","views":{"available":["roman"],"status":"ready","default":"roman"}"""
        val views = "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/views"
        serveTranscript(before(roman))
        server.on("GET", views, FakeServer.json(200, romanOf("4,000 ka hai.")))
        server.on("POST", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/suggestions/0") {
            server.on("GET", views, FakeServer.json(200, romanOf("4,200 ka hai.")))
            FakeServer.json(200, before(roman).replace("It is 4,000.", "It is 4,200."))
        }
        openWithCallbacks()
        awaitText("4,000 ka hai.")
        press("Dismiss")
        awaitText("4,200 ka hai.")
        compose.onAllNodesWithText("4,000 ka hai.").assertCountEquals(0)
    }

    /** A view costs: when the words change under a chosen one, the page looks whether it is made, and only a press orders it. */
    @Test
    fun aChosenViewIsNeverOrderedAgainByItself() {
        val path = "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/views"
        fun english(status: String) = FakeServer.json(
            200,
            """{"status":"$status","available":["english"],"default":"original","english":["How much?","It costs 4,000."]}"""
        )
        serveTranscript(before())
        server.on("GET", path, english("ready"))
        server.on("POST", path, english("making"))
        lateinit var page: RecordingPage
        show { page = rememberRecordingPage(vm, item()) }
        pumpUntil("the transcript") { page.transcript != null }
        compose.runOnIdle { page.chooseView(ShowAs.ENGLISH) }
        pumpUntil("the view") { page.viewKey == "english" }
        server.on("GET", path, english("none"))
        val fixed = ApiJson.decodeFromString(TranscriptDto.serializer(), before().replace("It is 4,000.", "It is 4,500."))
        compose.runOnIdle { page.takeFix(fixed.id, ApiClient.EditedLine.Saved(fixed), accepted = true) }
        pumpUntil("the look") { page.views?.status == "none" || server.requestsTo("POST", path).isNotEmpty() }
        assertEquals("nothing is ordered", 0, server.requestsTo("POST", path).size)
        assertEquals(ShowAs.ORIGINAL, page.showAs)
        compose.runOnIdle { page.chooseView(ShowAs.ENGLISH) }
        pumpUntil("the order of the press") { server.requestsTo("POST", path).size == 1 }
    }

    /** A view that was asked for before the newer version came has the words of the version before. */
    @Test
    fun aViewOfTheVersionBeforeComesTooLate() {
        serveTranscript(before())
        val answer = server.hold()
        val views = "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/views"
        server.on("GET", views) { FakeServer.json(200, romanOf("4,000 ka hai.")).also { answer.await() } }
        lateinit var page: RecordingPage
        show { page = rememberRecordingPage(vm, item()) }
        pumpUntil("the transcript") { page.transcript != null }
        val asked = CoroutineScope(Dispatchers.Main).launch { page.readViews() }
        pumpUntil("the question") { server.requestsTo("GET", views).isNotEmpty() }
        compose.runOnIdle { page.takeNewer(ApiJson.decodeFromString(TranscriptDto.serializer(), now())) }
        answer.open()
        pumpUntil("the answer") { asked.isCompleted }
        assertEquals(better to null, page.transcript?.id to page.views)
    }

    /** What waits under a line goes to the text of now: the Library's, or what the server just sent; never one only looked at. */
    @Test
    fun theVersionTheServerSendsIsTheTextOfNowBeforeTheLibraryHearsOfIt() {
        serveTranscript(before())
        lateinit var page: RecordingPage
        show { page = rememberRecordingPage(vm, item()) }
        pumpUntil("the transcript") { page.transcript != null }
        val newer = ApiJson.decodeFromString(TranscriptDto.serializer(), now())
        val older = page.transcript
        fun shows(vararg texts: TranscriptDto?) = compose.runOnIdle {
            texts.forEach(page::takeRead)
            page.isOfNow
        }
        assertTrue("the Library's own", shows())
        assertFalse("only looked at", shows(newer))
        shows(older)
        compose.runOnIdle { page.takeNewer(newer) }
        assertTrue("sent as the one of now", shows())
        assertFalse("looked at again, after another", shows(older, newer))
    }

    /** The answer comes when the page shows the better transcript already: it is not put in the place of that one. */
    @Test
    fun anAnswerAboutTheVersionBeforeNeverBringsItBack() {
        serveTranscript(before())
        server.on("GET", "/api/transcripts/$better", FakeServer.json(200, now()))
        val answer = server.hold()
        server.on("POST", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/suggestions/0") {
            FakeServer.json(200, before().replace("It is 4,000.", "It is 4,500.")).also { answer.await() }
        }
        var recording by mutableStateOf(item())
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2RecordingScreen(vm, recording, onBack = {})
                }
            }
        }
        awaitText("It is 4,000.")
        press("Accept")
        pumpUntil("the press") { fixes(ServerFixtures.TRANSCRIPT_ID).size == 1 }
        recording = item().copy(transcript = item().transcript!!.copy(finalTranscriptId = better))
        awaitText("It is 14,000.")
        answer.open()
        repeat(10) {
            Thread.sleep(30)
            compose.waitForIdle()
        }
        compose.onAllNodesWithText("It is 4,500.").assertCountEquals(0)
        awaitText("It is 14,000.")
    }

    @Test
    fun aVersionThatIsOnlyLookedAtOffersNoFixes() {
        serveTranscript(before())
        server.on("GET", "/api/transcripts/$better", FakeServer.json(200, now()))
        val first = ServerFixtures.TRANSCRIPT_ID
        val both = item().transcript!!.copy(finalTranscriptId = better, alternateTranscriptId = first, alternateStatus = "completed")
        openWithCallbacks(item().copy(transcript = both))
        awaitText("It is 14,000.")
        awaitText("Suggested fixes")
        press("Previous")
        awaitText("It is 4,000.")
        compose.onAllNodesWithText("Suggested fixes").assertCountEquals(0)
    }

    @Test
    fun summaryAndMomentsTabsSayWhatTheyHave() {
        server.on(
            "GET",
            "/api/sessions/${ServerFixtures.SESSION_ID}",
            FakeServer.json(
                200,
                ServerFixtures.sessionDetail(playbackUrl = null).trimEnd().removeSuffix("}") +
                    ""","markers":[{"id":"m1","at_ms":83000,"tag":"Price"}]}"""
            )
        )
        open()
        awaitText("Hi, thanks for calling.")
        press("Summary")
        awaitText("Write call notes")
        press("Write call notes")
        pumpUntil("notes asked") { server.requestsTo("POST", "/api/sessions/.+/notes").isNotEmpty() }
        press("Moments")
        awaitText("Bookmark · Price")
    }

    @Test
    fun writtenCallNotesCanBeWrittenAgainInTheOtherLanguage() {
        val notes = """{"data":{"id":"n1","session_id":"${ServerFixtures.SESSION_ID}","status":"completed","language":"en",""" +
            """"sections":[{"key":"asked","heading":"Asked for","items":[{"text":"Send the invoice","at_ms":1000}]}]}}"""
        server.on("GET", "/api/sessions/${ServerFixtures.SESSION_ID}/notes", FakeServer.json(200, notes))
        val asked = notes.replace("\"completed\"", "\"pending\"").replace("\"en\"", "\"roman_urdu\"")
        val gate = server.hold()
        server.on("POST", "/api/sessions/${ServerFixtures.SESSION_ID}/notes") {
            gate.await()
            FakeServer.json(200, asked)
        }
        open()
        awaitText("Hi, thanks for calling.")
        press("Summary")
        awaitText("Send the invoice")
        val again = compose.onNode(hasText("Write again in Roman Urdu") and hasClickAction()).performScrollTo()
        // Each asking is a paid job on the server: a second tap before the answer asks for nothing more.
        again.performClick()
        compose.onNode(hasText("Writing the notes") and hasClickAction()).assertIsNotEnabled().performClick()
        pumpUntil("asked again in Roman Urdu") { server.requestsTo("POST", "/api/sessions/.+/notes").isNotEmpty() }
        gate.open()
        pumpUntil("the answer took the button's place") {
            compose.onAllNodes(hasText("Writing the notes") and hasClickAction()).fetchSemanticsNodes().isEmpty()
        }
        assertTrue(server.requestsTo("POST", "/api/sessions/.+/notes").single().bodyText().contains("roman_urdu"))
    }

    @Test
    fun callNotesAreAskedForOnceHoweverOftenTheButtonsArePressed() {
        val gate = server.hold()
        server.on("POST", "/api/sessions/.+/notes") {
            gate.await()
            FakeServer.json(503, """{"message":"Try again."}""")
        }
        open()
        awaitText("Hi, thanks for calling.")
        press("Summary")
        awaitText("Write call notes")
        press("Write call notes")
        compose.onNode(hasText("Writing the notes") and hasClickAction()).assertIsNotEnabled().performClick()
        compose.onNode(hasText("In Roman Urdu") and hasClickAction()).assertIsNotEnabled().performClick()
        pumpUntil("notes asked") { server.requestsTo("POST", "/api/sessions/.+/notes").isNotEmpty() }
        gate.open()
        // Refused: both can be pressed again.
        awaitText("Write call notes")
        compose.onNode(hasText("Write call notes") and hasClickAction()).assertIsEnabled()
        compose.onNode(hasText("In Roman Urdu") and hasClickAction()).assertIsEnabled()
        assertEquals(1, server.requestsTo("POST", "/api/sessions/.+/notes").size)
    }
}
