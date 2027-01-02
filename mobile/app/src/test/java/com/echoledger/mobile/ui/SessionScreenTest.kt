package com.echoledger.mobile.ui

import android.content.ClipboardManager
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.ProgressDto
import com.echoledger.mobile.data.RowViewsDto
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.awaitAppIdle
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.settle
import com.echoledger.mobile.util.AppClock
import com.echoledger.mobile.util.FixedClockRule
import java.time.Instant
import java.time.ZoneOffset
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.robolectric.annotation.Config

/** The transcript view for one recording: states, copy actions, navigation and deletion. Read on 17 November 2026. */
class SessionScreenTest : ScreenTest() {
    @get:Rule
    val clock = FixedClockRule()

    private var backTaps = 0

    @Before
    fun pair() {
        runBlocking { app.pairLocally(server) }
    }

    private fun item(
        title: String? = "Call with Acme",
        finalStatus: String? = "completed",
        finalId: String? = ServerFixtures.TRANSCRIPT_ID,
        liveId: String? = null,
        client: String? = "Acme Holdings"
    ) = LibraryItem(
        id = ServerFixtures.SESSION_ID,
        sourceDevice = "phone",
        sourceApp = "whatsapp",
        title = title,
        client = client?.let { NamedRef("01JCLIENT0000000000000000A", it) },
        startedAt = "2026-10-20T10:00:00+00:00",
        durationMs = 2_530_000,
        status = "completed",
        transcript = TranscriptSummary(
            finalStatus = finalStatus,
            finalTranscriptId = finalId,
            liveAvailable = liveId != null,
            liveTranscriptId = liveId,
            preview = "preview"
        ),
        updatedAt = "2026-10-20T10:05:00+00:00"
    )

    private fun serve(transcriptJson: String? = ServerFixtures.transcript(), transcriptStatus: Int = 200, delayMs: Long = 0) {
        val builder = MockResponse.Builder().code(
            transcriptStatus
        ).addHeader("Content-Type", "application/json").body(transcriptJson ?: "{}")
        if (delayMs > 0) builder.headersDelay(delayMs, TimeUnit.MILLISECONDS)
        server.on("GET", "/api/transcripts/.+", builder.build())
        server.on(
            "GET",
            "/api/sessions/${ServerFixtures.SESSION_ID}",
            FakeServer.json(200, ServerFixtures.sessionDetail(playbackUrl = null))
        )
        server.on("DELETE", "/api/sessions/${ServerFixtures.SESSION_ID}", FakeServer.empty(204))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
    }

    private var settingsOpened: String? = null

    private fun showSession(item: LibraryItem = item()) = show {
        SessionScreen(vm, item, onBack = { backTaps++ }, onOpenSettings = { settingsOpened = it })
    }

    private fun awaitText(text: String) {
        // The whole suite runs in parallel forks; a loaded machine can take longer than the default 20 s.
        pumpUntil("the text \"$text\"", timeoutMs = 45_000) {
            compose.waitForIdle()
            compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()
        }
    }

    private fun clipboardText(): String? {
        val clipboard = app.getSystemService(ClipboardManager::class.java)
        return clipboard.primaryClip?.getItemAt(0)?.text?.toString()
    }

    // ---- a suggested fix of a version that the recording does not show any more ------------------------------------------

    private val better = "01JTRANSCRIPTBETTER00000000"
    private val decide = "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/suggestions/0"

    /** The other side says [words], with one suggested fix; [roman]: the recording opens in Roman Urdu, and it is written. */
    private fun withFix(words: String, from: String, to: String, id: String = ServerFixtures.TRANSCRIPT_ID, roman: Boolean = false) =
        ServerFixtures.transcript(
            segments = """[{"channel":2,"speaker":"Client","start_ms":12400,"end_ms":15000,"text":"$words","words":[]}]"""
        ).trimEnd().removeSuffix("}").replace(ServerFixtures.TRANSCRIPT_ID, id) +
            ""","suggestions":[{"id":0,"index":0,"from":"$from","to":"$to","reason":""}]""" +
            (if (roman) ""","views":{"available":["roman"],"status":"ready","default":"roman"}}""" else "}")

    private fun before(roman: Boolean = false) = withFix("It is 4,000.", "4,000", "4,500", roman = roman)
    private fun now(roman: Boolean = false) = withFix("It is 14,000.", "14,000", "14,500", better, roman)

    private fun replacedBy(now: String) =
        FakeServer.json(409, """{"message":"That suggestion is no longer open.","code":"transcript_replaced","transcript":$now}""")

    private fun serveRoman(id: String, words: String) = server.on(
        "GET",
        "/api/transcripts/$id/views",
        FakeServer.json(200, """{"status":"ready","available":["roman"],"default":"roman","roman":["$words"]}""")
    )

    private fun accept() = compose.onNodeWithText("Accept").performScrollTo().performClick()

    private fun assertGone(words: String) = compose.onAllNodesWithText(words).assertCountEquals(0)

    @Test
    fun `a fix of the version before changes nothing, and the newer text shows with its own`() {
        serve(before())
        server.on("POST", decide, replacedBy(now()))
        showSession()
        awaitText("“4,000” → “4,500”")
        accept()
        awaitText("“14,000” → “14,500”")
        awaitText("It is 14,000.")
        assertGone("It is 4,000.")
        assertEquals("That suggestion is no longer open.", vm.message.value)
    }

    @Test
    fun `the newer text shows in its own Roman Urdu, never in that of the version before`() {
        serve(before(roman = true))
        serveRoman(ServerFixtures.TRANSCRIPT_ID, "4,000 ka hai.")
        serveRoman(better, "14,000 ka hai.")
        server.on("POST", decide, replacedBy(now(roman = true)))
        showSession()
        awaitText("4,000 ka hai.")
        accept()
        awaitText("“14,000” → “14,500”")
        assertGone("4,000 ka hai.")
        awaitText("14,000 ka hai.")
    }

    /** A view costs, so none is ordered by itself: the newer version has none yet and shows as it was said. */
    @Test
    fun `the newer text without a view shows its own words`() {
        serve(before(roman = true))
        serveRoman(ServerFixtures.TRANSCRIPT_ID, "4,000 ka hai.")
        server.on("POST", decide, replacedBy(now()))
        showSession()
        awaitText("4,000 ka hai.")
        accept()
        awaitText("It is 14,000.")
        assertGone("4,000 ka hai.")
        // Long enough for a question to go out.
        repeat(10) {
            Thread.sleep(30)
            compose.waitForIdle()
        }
        val asked = server.requests.map { it.url.encodedPath }.filter { it.endsWith("/$better/views") }
        assertEquals("nobody asks for a view of it", emptyList<String>(), asked)
    }

    @Test
    fun `a fix that is taken shows in Roman Urdu too, not the words before it`() {
        serve(before(roman = true))
        serveRoman(ServerFixtures.TRANSCRIPT_ID, "4,000 ka hai.")
        server.on("POST", decide) {
            serveRoman(ServerFixtures.TRANSCRIPT_ID, "4,500 ka hai.")
            val fixed = before(roman = true).replace("It is 4,000.", "It is 4,500.")
            FakeServer.json(200, fixed.replace(Regex(""""suggestions":\[.*?]"""), """"suggestions":[]"""))
        }
        showSession()
        awaitText("4,000 ka hai.")
        accept()
        awaitText("4,500 ka hai.")
        assertGone("4,000 ka hai.")
        assertGone("Suggested fixes")
    }

    /** A view costs: when the words change under a chosen one, the page looks whether it is made, and only a press orders it. */
    @Test
    fun `a chosen view is never ordered again by itself`() {
        val views = ""","views":{"available":["english"],"status":"ready","default":"original"}}"""
        val path = "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}/views"
        fun english(status: String) =
            FakeServer.json(200, """{"status":"$status","available":["english"],"default":"original","english":["It costs 4,000."]}""")
        serve(before().removeSuffix("}") + views)
        server.on("GET", path, english("ready"))
        server.on("POST", path, english("making"))
        server.on("POST", decide) {
            server.on("GET", path, english("none"))
            FakeServer.json(200, before().replace("It is 4,000.", "It is 4,500.").removeSuffix("}") + views)
        }
        showSession()
        awaitText("It is 4,000.")
        compose.onNodeWithText("English").performScrollTo().performClick()
        awaitText("It costs 4,000.")
        server.requests.clear()
        accept()
        awaitText("It is 4,500.")
        pumpUntil("the look") { server.requestsTo("GET", path).isNotEmpty() }
        repeat(10) {
            Thread.sleep(30)
            compose.waitForIdle()
        }
        assertEquals("nothing is ordered", 0, server.requestsTo("POST", path).size)
        assertGone("It costs 4,000.")
        compose.onNodeWithText("English").performScrollTo().performClick()
        pumpUntil("the order of the press") { server.requestsTo("POST", path).size == 1 }
    }

    @Test
    fun `an answer about the version before never brings it back`() {
        serve(before())
        server.on("GET", "/api/transcripts/$better", FakeServer.json(200, now()))
        val answer = server.hold()
        server.on("POST", decide) {
            FakeServer.json(200, before().replace("It is 4,000.", "It is 4,500.")).also { answer.await() }
        }
        var recording by mutableStateOf(item())
        show { SessionScreen(vm, recording, onBack = {}) }
        awaitText("It is 4,000.")
        accept()
        pumpUntil("the press") { server.requestsTo("POST", decide).size == 1 }
        recording = item(finalId = better)
        awaitText("It is 14,000.")
        answer.open()
        repeat(10) {
            Thread.sleep(30)
            compose.waitForIdle()
        }
        assertGone("It is 4,500.")
        awaitText("It is 14,000.")
    }

    @Test
    fun `a version that is only looked at offers no fixes and shows in its own Roman Urdu`() {
        serve(before(roman = true))
        server.on("GET", "/api/transcripts/$better", FakeServer.json(200, now(roman = true)))
        serveRoman(ServerFixtures.TRANSCRIPT_ID, "4,000 ka hai.")
        serveRoman(better, "14,000 ka hai.")
        val both = item(finalId = better).let {
            it.copy(transcript = it.transcript!!.copy(alternateTranscriptId = ServerFixtures.TRANSCRIPT_ID, alternateStatus = "completed"))
        }
        showSession(both)
        awaitText("14,000 ka hai.")
        awaitText("Suggested fixes")
        compose.onNodeWithText("Previous").performScrollTo().performClick()
        pumpUntil("the version before") { compose.onAllNodesWithText("4,000 ka hai.").fetchSemanticsNodes().isNotEmpty() }
        assertGone("14,000 ka hai.")
        assertGone("Suggested fixes")
    }

    // ---- header and transcript ---------------------------------------------------------------------------------------------

    /**
     * P-046: the bar that takes over the title once the page head scrolls away shows the title the head shows. Here the
     * title changes as the server's Roman Urdu title arrives with its view; a rename changes it the same way.
     */
    @Test
    @Config(qualifiers = "w393dp-h640dp-mdpi") // short enough for the page head to scroll away
    fun `the collapsed top bar shows the title the page head shows, after it changed`() {
        romanView("making", viewsMaking, viewsReady)
        val renamed = ServerFixtures.libraryItem(ServerFixtures.SESSION_ID, title = "Hisaab ki baat")
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(renamed))))
        val ready = item()
        showSession(ready.copy(transcript = ready.transcript?.copy(views = RowViewsDto(status = "making", default = "roman"))))
        awaitText("Converting to Roman Urdu")
        pumpUntil("the new title", timeoutMs = 45_000) {
            compose.mainClock.advanceTimeBy(1_000)
            compose.onAllNodesWithText("Hisaab ki baat").fetchSemanticsNodes().isNotEmpty()
        }

        // The page head scrolls away; the bar is now the only place with the title.
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(2)
        compose.waitForIdle()
        val pageHead = SemanticsMatcher("the page head's title (tap to Rename)") {
            it.config.getOrNull(SemanticsActions.OnClick)?.label == "Rename"
        }
        compose.onAllNodes(pageHead).assertCountEquals(0)

        compose.onAllNodesWithText("Call with Acme").assertCountEquals(0)
        compose.onNodeWithText("Hisaab ki baat").assertExists()
    }

    /** As on the new page: in the player's place of a recording somebody sent, why there is nothing to play. */
    @Test
    fun `a recording somebody sent says why it has no sound, one's own says nothing`() {
        serve()
        val words = listOf(
            "Only the transcript of this recording was sent to you, not its audio.",
            "Audio is in the Trash. The transcript stays.",
            "This audio was deleted for good. The transcript stays.",
            "Audio is not available (still uploading, deleted, or retention expired)."
        )
        // The bookmark comes with the details: once it is there, so is all that they say of the sound.
        val bookmark = "\"markers\":[{\"id\":\"m1\",\"at_ms\":83000,\"tag\":\"Price\"}],"
        fun details(url: String?) = ServerFixtures.sessionDetail(url).replace("\"playback_url\"", "$bookmark\"playback_url\"")
        val kept = details(null)
        val files = kept.substring(kept.indexOf("\"recordings\""), kept.indexOf("\"transcripts\""))
        val trashed = kept.replace("\"playback_url\"", "\"audio_deleted_at\":\"2026-10-21T10:00:00+00:00\",\"playback_url\"")
        val sounds = listOf(
            kept to words[0],
            trashed to words[1],
            trashed.replace(files, "\"recordings\":[],") to words[2],
            kept.replace("\"status\":\"ready\"", "\"status\":\"uploading\"") to words[3],
            details("${server.baseUrl}/audio/S1") to null,
            // The last one is the person's own.
            kept to null
        )
        var at by mutableIntStateOf(-1)
        show { if (at >= 0) key(at) { SessionScreen(vm, item(), onBack = {}) } }
        sounds.forEachIndexed { i, (detail, says) ->
            if (i == sounds.lastIndex) {
                val mine = ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem(ServerFixtures.SESSION_ID)))
                server.on("GET", "/api/library", FakeServer.json(200, mine))
                settle { app.graph.library.refresh() }
                pumpUntil("it in the Library") { vm.library.value.any { it.id == ServerFixtures.SESSION_ID } }
            }
            server.on("GET", "/api/sessions/${ServerFixtures.SESSION_ID}", FakeServer.json(200, detail))
            compose.runOnIdle { at = i }
            compose.waitForIdle()
            awaitText("1:23 Price")
            val said = words.filter { compose.onAllNodesWithText(it).fetchSemanticsNodes().isNotEmpty() }
            assertEquals("sound $i says", listOfNotNull(says), said)
            // A bookmark plays from its moment: without a sound it is off.
            val bookmarkChip = compose.onNodeWithText("1:23 Price")
            if ("\"playback_url\":null" in detail) bookmarkChip.assertIsNotEnabled() else bookmarkChip.assertIsEnabled()
        }
    }

    @Test
    fun `words that are ready only after Retry are read as ever`() {
        val detail = "/api/sessions/${ServerFixtures.SESSION_ID}"
        serve(ServerFixtures.transcript(status = "processing", segments = "[]", text = null))
        server.on("GET", detail, FakeServer.json(503, "{}"))
        var recording by mutableStateOf(item(finalStatus = "processing"))
        show { SessionScreen(vm, recording, onBack = {}) }
        awaitText("The server had a problem. Try again in a minute.")
        server.on("GET", detail, FakeServer.json(200, ServerFixtures.sessionDetail(playbackUrl = null)))
        compose.onNodeWithText("Retry").performClick()
        awaitText("Only the transcript of this recording was sent to you, not its audio.")
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, ServerFixtures.transcript()))
        recording = item()
        awaitText("Hi, thanks for calling.")
    }

    @Test
    fun `a sent recording whose details did not come says why, with Retry`() {
        serve(transcriptStatus = 503, transcriptJson = "{}")
        val detail = "/api/sessions/${ServerFixtures.SESSION_ID}"
        val problem = "The server had a problem. Try again in a minute."
        server.on("GET", detail, FakeServer.json(503, "{}"))
        showSession()
        // Nothing came at all: one error, with one Retry.
        awaitText("Couldn't load the transcript")
        pumpUntil("the details to be asked for") { server.requestsTo("GET", detail).isNotEmpty() }
        repeat(10) {
            Thread.sleep(30)
            compose.waitForIdle()
        }
        compose.onAllNodesWithText(problem).assertCountEquals(0)
        // Its words come, and the details still do not.
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, ServerFixtures.transcript()))
        compose.onNodeWithText("Retry").performClick()
        awaitText("Hi, thanks for calling.")
        awaitText(problem)
        // Still without a connection: the words stay, and only the details are asked for.
        server.on("GET", "/api/transcripts/.+", FakeServer.json(503, "{}"))
        server.requests.clear()
        compose.onNodeWithText("Retry").performClick()
        pumpUntil("the details to be asked for") { server.requestsTo("GET", detail).isNotEmpty() }
        awaitText(problem)
        compose.onNodeWithText("Hi, thanks for calling.").assertExists()
        assertEquals("the words are there", 0, server.requestsTo("GET", "/api/transcripts/.+").size)
        server.on("GET", detail, FakeServer.json(200, ServerFixtures.sessionDetail(playbackUrl = null)))
        compose.onNodeWithText("Retry").performClick()
        awaitText("Only the transcript of this recording was sent to you, not its audio.")
        compose.onAllNodesWithText("Retry").assertCountEquals(0)
    }

    @Test
    fun `call notes are offered on a project's recording only when the plan has AI notes`() {
        serve()
        val notes = "/api/sessions/${ServerFixtures.SESSION_ID}/notes"
        server.on("GET", notes, FakeServer.json(404, """{"code":"notes_not_found","message":"No notes yet."}"""))
        showSession()
        awaitText("Write call notes")

        runBlocking { app.graph.settings.update { it.copy(plan = it.plan.copy(aiNotes = false)) } }
        pumpUntil("the call notes to go") {
            compose.waitForIdle()
            compose.onAllNodesWithText("Write call notes").fetchSemanticsNodes().isEmpty()
        }
        compose.onAllNodesWithText("Call notes").assertCountEquals(0)
        compose.onNodeWithText("Copy text").assertExists()
    }

    @Test
    fun `the header shows title when who and how long`() {
        serve()
        showSession()

        compose.onNodeWithText("Call with Acme").assertIsDisplayed()
        compose.onNodeWithText("Oct 20 · 10:00 AM · 42:10 · Acme Holdings").assertIsDisplayed()
        compose.onNodeWithText("WhatsApp").assertIsDisplayed()
        compose.onNodeWithText("Phone").assertIsDisplayed()
    }

    @Test
    fun `a recording without a title is shown as Untitled`() {
        serve()
        showSession(item(title = null, client = null))

        compose.onNodeWithText("Untitled").assertIsDisplayed()
        compose.onNodeWithText("Oct 20 · 10:00 AM · 42:10").assertIsDisplayed()
    }

    @Test
    fun `read in another year the header says the year of the call`() {
        AppClock.fix(Instant.parse("2027-01-02T09:00:00Z"), ZoneOffset.UTC)
        serve()
        showSession()

        compose.onNodeWithText("Oct 20 2026 · 10:00 AM · 42:10 · Acme Holdings").assertIsDisplayed()
    }

    @Test
    fun `the final transcript lists each segment with its time speaker and text`() {
        serve()
        showSession()
        awaitText("Hello there.")

        compose.onNodeWithTag(TRANSCRIPT_TAG).assertIsDisplayed()
        // RTX-01: a finished transcript needs no label, as on the new page.
        compose.onAllNodesWithText("Final transcript").assertCountEquals(0)
        compose.onAllNodesWithText("AssemblyAI", substring = true).assertCountEquals(0)
        compose.onNodeWithText("Hello there.").assertIsDisplayed()
        compose.onNodeWithText("Hi, thanks for calling.").assertIsDisplayed()
        compose.onAllNodesWithText("You", substring = false).assertCountEquals(1)
        compose.onAllNodesWithText("Client", substring = false).assertCountEquals(1)
        compose.onAllNodesWithText("0:00", substring = false).assertCountEquals(1)
        compose.onAllNodesWithText("0:12", substring = false).assertCountEquals(1)
        assertTrue(server.requestsTo("GET", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}").isNotEmpty())
    }

    @Test
    fun `a live transcript is labelled as captions pending the final one`() {
        serve(ServerFixtures.transcript(kind = "live"))
        showSession(item(finalStatus = null, finalId = null, liveId = ServerFixtures.TRANSCRIPT_ID))
        awaitText("Hello there.")

        compose.onNodeWithText("Live captions (final pending)").assertIsDisplayed()
        assertEquals(1, server.requestsTo("GET", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}").size)
    }

    @Test
    fun `the final transcript is preferred over live captions when both exist`() {
        serve()
        showSession(item(liveId = "01JLIVE000000000000000000A"))
        awaitText("Hello there.")

        assertTrue(server.requestsTo("GET", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}").isNotEmpty())
        assertTrue(server.requestsTo("GET", "/api/transcripts/01JLIVE000000000000000000A").isEmpty())
    }

    @Test
    fun `segment rows cannot seek while there is no playable recording`() {
        serve()
        showSession()
        awaitText("Hello there.")

        // A line still offers Copy and Share on a long-press, but nothing to play.
        compose.onNodeWithText("Hi, thanks for calling.").performClick()
        compose.onNodeWithText("Hi, thanks for calling.").performTouchInput { longClick() }
        compose.onNodeWithText("Copy line").assertExists()
        compose.onAllNodesWithText("Play from here").assertCountEquals(0)
    }

    @Test
    fun `long transcripts and unicode text render`() {
        val segments = (0 until 60).joinToString(",") {
            """{"channel":${1 + it % 2},"speaker":"${if (it % 2 == 0) "Me" else "Client"}","start_ms":${it * 4000},"end_ms":${it * 4000 + 3000},"text":"Line $it café 你好"}"""
        }
        serve(ServerFixtures.transcript(segments = "[$segments]"))
        showSession()
        awaitText("Line 0")

        compose.onNodeWithText("Line 0 café 你好").assertIsDisplayed()
    }

    // ---- states without a transcript ---------------------------------------------------------------------------------------

    @Test
    fun `while the transcript is loading a placeholder is shown`() {
        serve(delayMs = 1_500)
        showSession()

        compose.onNodeWithText("Loading transcript…").assertIsDisplayed()
        awaitText("Hello there.")
        compose.onNodeWithText("Loading transcript…").assertDoesNotExist()
    }

    @Test
    fun `a recording that never got a transcript says so`() {
        serve()
        showSession(item(finalStatus = null, finalId = null))
        awaitText("No transcript for this recording.")

        assertTrue("no transcript request without an id", server.requestsTo("GET", "/api/transcripts/.+").isEmpty())
    }

    @Test
    fun `a transcript still being produced says it is not ready yet`() {
        serve(transcriptStatus = 404, transcriptJson = """{"message":"No query results."}""")
        showSession(item(finalStatus = "processing"))

        // Since v1.6 (P5.4): the three steps, the running one named.
        awaitText("Transcribing")
        compose.onNodeWithText("Uploaded").assertIsDisplayed()
        compose.onNodeWithText("Improve").assertIsDisplayed()
    }

    @Test
    fun `a long recording made in parts says which part is being transcribed`() {
        serve(transcriptStatus = 404, transcriptJson = """{"message":"No query results."}""")
        val inParts = item(finalStatus = "processing")
        showSession(inParts.copy(transcript = inParts.transcript?.copy(finalProgress = ProgressDto(done = 2, total = 5))))

        awaitText("Transcribing · part 3 of 5")
    }

    @Test
    fun `an on-device transcript that is not back yet is shown as being transcribed`() {
        serve(transcriptStatus = 404, transcriptJson = """{"message":"No query results."}""")
        showSession(item(finalStatus = "awaiting_device"))

        awaitText("Transcribing")
    }

    @Test
    fun `Notify me when ready asks for one notice about this recording`() {
        serve(transcriptStatus = 404, transcriptJson = """{"message":"No query results."}""")
        showSession(item(finalStatus = "processing"))
        awaitText("Notify me when ready")

        compose.onNodeWithText("Notify me when ready").performClick()

        awaitText("You will get a notification when it is ready.")
        val work = androidx.work.WorkManager.getInstance(app).getWorkInfosForUniqueWork("ready-watch:${ServerFixtures.SESSION_ID}").get()
        assertEquals(1, work.size)
    }

    @Test
    fun `the page follows a recording being transcribed and shows it when it is ready`() {
        serve(transcriptStatus = 404, transcriptJson = """{"message":"No query results."}""")
        val shown = androidx.compose.runtime.mutableStateOf(item(finalStatus = "processing"))
        show { SessionScreen(vm, shown.value, onBack = {}) }
        awaitText("Transcribing")

        // The Library row (refreshed by the page) says it is done: the page loads the transcript by itself.
        serve()
        shown.value = item()

        awaitText("Hi, thanks for calling.")
        compose.onAllNodesWithText("Notify me when ready").assertCountEquals(0)
    }

    @Test
    fun `a readable transcript shows Converting to Roman Urdu with its percent while the views are made`() {
        serve()
        val ready = item()
        val views = RowViewsDto(status = "making", default = "roman", progress = mapOf("roman" to ProgressDto(done = 3, total = 5)))
        showSession(ready.copy(transcript = ready.transcript?.copy(views = views)))

        awaitText("Converting to Roman Urdu… 60%")
        compose.onAllNodesWithText("Notify me when ready").assertCountEquals(0)
    }

    private val viewsMaking =
        """{"status":"making","available":["roman","english"],"default":"roman","progress":{"roman":{"done":1,"total":2}}}"""
    private val viewsReady =
        """{"status":"ready","available":["roman","english"],"default":"roman","roman":["Hello ji.","Shukriya call karne ka."],"english":null}"""

    /** U19: a transcript whose default view is Roman Urdu ([status]); the views answer [answers] in turn, the last one after. */
    private fun romanView(status: String, vararg answers: String) {
        serve(
            ServerFixtures.transcript().trimEnd().removeSuffix("}") +
                ""","views":{"available":["roman","english"],"status":"$status","default":"roman"}}"""
        )
        var asked = 0
        server.on("GET", "/api/transcripts/.+/views") { FakeServer.json(200, answers[minOf(asked++, answers.size - 1)]) }
        server.on("POST", "/api/transcripts/.+/views", FakeServer.json(202, viewsMaking))
    }

    @Test
    fun `an Urdu transcript says it is converting, then shows and copies Roman Urdu once it is ready`() {
        romanView("making", viewsMaking, viewsReady)
        val ready = item()
        showSession(ready.copy(transcript = ready.transcript?.copy(views = RowViewsDto(status = "making", default = "roman"))))
        awaitText("Converting to Roman Urdu")
        // The original words can be read meanwhile.
        awaitText("Hi, thanks for calling.")
        // The page asks again every 5 s (the test clock moves a second at a time) and swaps the lines once it is ready.
        pumpUntil("the Roman Urdu lines", timeoutMs = 45_000) {
            compose.mainClock.advanceTimeBy(1_000)
            compose.onAllNodesWithText("Shukriya call karne ka.").fetchSemanticsNodes().isNotEmpty()
        }
        compose.onAllNodesWithText("Hi, thanks for calling.").assertCountEquals(0)
        compose.onAllNodesWithText("Converting to Roman Urdu", substring = true).assertCountEquals(0)
        compose.onNodeWithText("Copy text").performClick()
        pumpUntil("the clipboard") { clipboardText()?.contains("Shukriya call karne ka.") == true }
    }

    @Test
    fun `a Roman Urdu view that could not be made says so and Try again asks for it again`() {
        romanView("failed", """{"status":"failed","available":["roman","english"],"default":"roman","error":"x"}""", viewsMaking)
        val ready = item()
        showSession(ready.copy(transcript = ready.transcript?.copy(views = RowViewsDto(status = "failed", default = "roman"))))
        awaitText("Couldn't convert to Roman Urdu.")
        awaitText("Hi, thanks for calling.")
        assertTrue(server.requestsTo("POST", "/api/transcripts/.+/views").isEmpty())
        compose.onNodeWithText("Try again").performClick()
        pumpUntil("asked again") { server.requestsTo("POST", "/api/transcripts/.+/views").isNotEmpty() }
    }

    @Test
    fun `a failed transcription whose details cannot be fetched still says it failed`() {
        serve(transcriptStatus = 500, transcriptJson = """{"message":"Server Error"}""")
        showSession(item(finalStatus = "failed"))

        awaitText("Transcription failed.")
    }

    @Test
    fun `a failed transcript says why in the phone's own words for its error, never the engine's`() {
        // An older server's text names the engine (contract 1.8.1-a: the phone shows its own words per error_code).
        serve(
            ServerFixtures.transcript(
                status = "failed",
                error = "Groq Whisper large-v3 rejected the audio: invalid_request_error",
                errorCode = "provider_rejected",
                segments = "[]",
                text = null
            )
        )
        showSession(item(finalStatus = "failed"))
        awaitText("Transcription failed")

        compose.onNodeWithText("The transcription service could not transcribe this recording.", substring = true).assertIsDisplayed()
        compose.onAllNodesWithText("Groq", substring = true).assertCountEquals(0)
        compose.onAllNodesWithText("Copy text").assertCountEquals(0)
    }

    @Test
    fun `a transcript made by the backup engine offers the best one without naming either engine`() {
        serve(ServerFixtures.transcript(backupEngine = true, providerLabel = "Groq Whisper large-v3"))
        showSession(item())
        awaitText("This is a quick transcript. Make a better one?")
        compose.onAllNodesWithText("backup service", substring = true).assertCountEquals(0)
        compose.onAllNodesWithText("Groq", substring = true).assertCountEquals(0)
        compose.onAllNodesWithText("AssemblyAI", substring = true).assertCountEquals(0)
    }

    @Test
    fun `a refused own key says so and opens the key page, with no Retry (P-076)`() {
        serve(
            ServerFixtures.transcript(status = "failed", errorCode = "own_key_rejected", error = "rejected", segments = "[]", text = null)
        )
        showSession(item(finalStatus = "failed"))

        awaitText("Groq did not accept your key. Check it in Transcription key, then try again.")
        compose.onAllNodesWithText("Retry").assertCountEquals(0)
        compose.onNodeWithText("Check your key").performClick()
        compose.waitForIdle()
        assertEquals("key", settingsOpened)
        assertTrue(server.requestsTo("POST", "/api/sessions/.+/retranscribe").isEmpty())
    }

    @Test
    fun `once a key is saved after the refusal, the banner offers Retry so "then try again" can be done`() {
        runBlocking { app.graph.settings.update { it.copy(ownKeySavedAt = "2026-10-20T11:00:00Z") } }
        server.on("POST", "/api/sessions/.+/retranscribe", FakeServer.empty(202))
        serve(
            ServerFixtures.transcript(status = "failed", errorCode = "own_key_rejected", error = "rejected", segments = "[]", text = null)
        )
        showSession(item(finalStatus = "failed"))

        awaitText("Groq did not accept your key. Check it in Transcription key, then try again.")
        compose.onAllNodesWithText("Check your key").assertCountEquals(0)
        compose.onNodeWithText("Retry").performClick()
        pumpUntil("the retry") { server.requestsTo("POST", "/api/sessions/.+/retranscribe").isNotEmpty() }
        assertNull(settingsOpened)
    }

    @Test
    fun `a failed transcript's Retry reads the recording again, so the steps show instead of the failure`() {
        serve(ServerFixtures.transcript(status = "failed", errorCode = "provider_timeout", error = "x", segments = "[]", text = null))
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
        server.on("GET", "/api/transcripts/.+") {
            val json = if (retried()) {
                ServerFixtures.transcript(status = "processing", segments = "[]", text = null)
            } else {
                ServerFixtures.transcript(status = "failed", errorCode = "provider_timeout", error = "x", segments = "[]", text = null)
            }
            FakeServer.json(200, json)
        }
        val failed = item(finalStatus = "failed")
        show {
            // As MainActivity does: the recording as the Library has it now.
            val library by vm.library.collectAsState()
            SessionScreen(vm, library.firstOrNull { it.id == failed.id } ?: failed, onBack = { backTaps++ })
        }

        awaitText("Transcription took too long")
        compose.onNodeWithText("Retry").performClick()
        pumpUntil("the retry") { retried() }
        pumpUntil("the failure gone", timeoutMs = 45_000) {
            compose.waitForIdle()
            compose.onAllNodesWithText("Transcription failed", substring = true).fetchSemanticsNodes().isEmpty()
        }
        awaitText("Transcribing")
        compose.onNodeWithText("Uploaded").assertIsDisplayed()
        assertNull(vm.message.value)
    }

    @Test
    fun `a key saved before the refusal is not a new one`() {
        assertFalse(KeyRetry.newerKey("2026-10-20T10:00:00Z", "2026-10-20T10:05:00+00:00"))
        assertTrue(KeyRetry.newerKey("2026-10-20T10:06:00Z", "2026-10-20T10:05:00+00:00"))
        assertFalse("none saved on this phone", KeyRetry.newerKey(null, "2026-10-20T10:05:00+00:00"))
    }

    @Test
    fun `audio the server does not have reads as such and offers no retry (1_8_1-b)`() {
        serve(ServerFixtures.transcript(status = "failed", errorCode = "recording_missing", error = "x", segments = "[]", text = null))
        showSession(item(finalStatus = "failed"))

        awaitText("The audio did not fully reach the server, or it is no longer stored.")
        compose.onAllNodesWithText("Retry").assertCountEquals(0)
    }

    @Test
    fun `the no-audio card's Delete asks first, like the menu's (P-007)`() {
        serve(ServerFixtures.transcript(status = "failed", errorCode = "no_audio", error = "x", segments = "[]", text = null))
        server.on("DELETE", "/api/sessions/.+", FakeServer.empty(204))
        showSession(item(finalStatus = "failed"))
        awaitText("Nothing was heard in this recording")

        compose.onNodeWithText("Delete").performClick()
        awaitText("Delete this recording on every device?")
        compose.onNode(hasText("Cancel") and hasAnyAncestor(isDialog())).performClick()
        awaitAppIdle()
        assertTrue("Cancel deletes nothing", server.requestsTo("DELETE", "/api/sessions/.+").isEmpty())
        assertEquals(0, backTaps)

        compose.onNodeWithText("Delete").performClick()
        compose.onNode(hasText("Delete") and hasAnyAncestor(isDialog())).performClick()
        pumpUntil("the delete") { server.requestsTo("DELETE", "/api/sessions/.+").isNotEmpty() }
    }

    @Test
    fun `a failed transcript without a known error says so plainly`() {
        serve(ServerFixtures.transcript(status = "failed", error = "Whisper said no", segments = "[]", text = null))
        showSession(item(finalStatus = "failed"))

        awaitText("The transcript could not be made. Tap Retry.")
        compose.onAllNodesWithText("Whisper", substring = true).assertCountEquals(0)
    }

    @Test
    fun `a transcript with no speech says it is empty`() {
        serve(ServerFixtures.transcript(segments = "[]", text = ""))
        showSession()

        awaitText("The transcript is empty: no speech was detected.")
        compose.onAllNodesWithText("Copy text").assertCountEquals(0)
    }

    // ---- copy actions -------------------------------------------------------------------------------------------------------

    @Test
    fun `Copy text puts the speaker lines on the clipboard and confirms`() {
        serve()
        showSession()
        awaitText("Hello there.")

        compose.onNodeWithText("Copy text").performClick()
        pumpUntil("the clipboard") { vm.message.value != null }

        assertEquals("Me: Hello there.\nClient: Hi, thanks for calling.", clipboardText())
        assertEquals("Copied", vm.message.value)
    }

    @Test
    fun `Copy with timestamps adds the time before each line and confirms`() {
        serve()
        showSession()
        awaitText("Hello there.")

        compose.onNodeWithText("Copy with timestamps").performClick()
        pumpUntil("the clipboard") { vm.message.value != null }

        assertEquals("[0:00] Me: Hello there.\n[0:12] Client: Hi, thanks for calling.", clipboardText())
        assertEquals("Copied with timestamps", vm.message.value)
    }

    @Test
    fun `copying leaves any earlier clipboard content replaced rather than appended`() {
        serve()
        showSession()
        awaitText("Hello there.")

        compose.onNodeWithText("Copy text").performClick()
        pumpUntil("first copy") { vm.message.value != null }
        vm.consumeMessage()
        compose.onNodeWithText("Copy with timestamps").performClick()
        pumpUntil("second copy") { vm.message.value != null }

        assertEquals("[0:00] Me: Hello there.\n[0:12] Client: Hi, thanks for calling.", clipboardText())
        assertNotNull(app.getSystemService(ClipboardManager::class.java).primaryClipDescription)
    }

    // ---- find and line actions ------------------------------------------------------------------------------------------------

    @Test
    fun `Find in transcript counts the matching lines and steps through them`() {
        serve()
        showSession()
        awaitText("Hello there.")

        compose.onNodeWithContentDescription("Find in transcript").performClick()
        compose.onNodeWithContentDescription("Find in transcript").performTextInput("THANKS")
        awaitText("1 of 1")
        compose.onNodeWithContentDescription("Find in transcript").performTextClearance()
        compose.onNodeWithContentDescription("Find in transcript").performTextInput("zebra")
        awaitText("No matches")

        compose.onNodeWithContentDescription("Close find").performClick()
        compose.onAllNodesWithText("No matches").assertCountEquals(0)
    }

    @Test
    fun `long-pressing a line offers to copy it with the speaker`() {
        serve()
        showSession()
        awaitText("Hello there.")

        compose.onNodeWithText("Hi, thanks for calling.").performTouchInput { longClick() }
        compose.onNodeWithText("Copy line").performClick()

        compose.waitForIdle()
        assertEquals("Client: Hi, thanks for calling.", clipboardText())
        compose.onNodeWithText("Share line").assertDoesNotExist()
    }

    @Test
    fun `the matcher ignores case and accents and skips blank queries`() {
        val lines = listOf("Meeting kab hai?", "Café at noon", "nothing")
        assertEquals(listOf(0), TranscriptFind.matches(lines, "MEETING"))
        assertEquals(listOf(1), TranscriptFind.matches(lines, "cafe"))
        assertEquals(emptyList<Int>(), TranscriptFind.matches(lines, "   "))
        assertEquals("2 of 3", TranscriptFind.counter(1, 3))
    }

    // ---- navigation and deletion ----------------------------------------------------------------------------------------------

    @Test
    fun `Back returns to the library`() {
        serve()
        showSession()

        compose.onNodeWithContentDescription("Back").performClick()

        assertEquals(1, backTaps)
    }

    @Test
    fun `Delete removes the session on the server and returns to the library`() {
        serve()
        showSession()

        compose.onNodeWithContentDescription("More").performClick()
        compose.onNodeWithText("Delete").performClick()
        compose.waitForIdle()
        assertEquals(
            "nothing is deleted before the user confirms",
            0,
            server.requestsTo("DELETE", "/api/sessions/${ServerFixtures.SESSION_ID}").size
        )
        compose.onNodeWithText(
            "Delete this recording on every device? You can restore it from Trash for 7 days."
        ).assertExists()
        compose.onNodeWithText("Delete").performClick()
        pumpUntil("the delete request") { server.requestsTo("DELETE", "/api/sessions/${ServerFixtures.SESSION_ID}").isNotEmpty() }

        assertEquals(1, backTaps)
        assertEquals(1, server.requestsTo("DELETE", "/api/sessions/${ServerFixtures.SESSION_ID}").size)
    }

    @Test
    fun `Delete's confirm says the server's Trash time`() {
        vm.updateSettings { it.copy(trashKeepHours = 24) }
        pumpUntil("the server's Trash time") { vm.settings.value.trashKeepHours == 24 }
        serve()
        showSession()

        compose.onNodeWithContentDescription("More").performClick()
        compose.onNodeWithText("Delete").performClick()
        compose.onNodeWithText(
            "Delete this recording on every device? You can restore it from Trash for 1 day."
        ).assertExists()
        compose.onAllNodesWithText("48 hours", substring = true).assertCountEquals(0)
    }
}
