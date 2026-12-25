package com.echoledger.mobile.ui

import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.library.ImproveSpeech
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/** "Re-transcribe as <language>" on the recording screen and the switch between the newest and the previous version (v1.2). */
class RetranscribeScreenTest : ScreenTest() {
    private val previousId = "01JTRANSCRIPT00000000000B"
    private val retranscribePath = "/api/sessions/${ServerFixtures.SESSION_ID}/retranscribe"
    private val improvePath = "/api/sessions/${ServerFixtures.SESSION_ID}/improve"

    /** What TalkBack was told of the Improve, in order. */
    private val heard = java.util.concurrent.CopyOnWriteArrayList<String>()
    private val speech = ImproveSpeech.say

    @Before
    fun pair() {
        ImproveSpeech.say = { _, words -> heard += words }
        runBlocking { app.pairLocally(server) }
    }

    @After
    fun stopListening() {
        ImproveSpeech.say = speech
    }

    private fun item(alternateStatus: String? = null) = LibraryItem(
        id = ServerFixtures.SESSION_ID,
        sourceDevice = "phone",
        sourceApp = "whatsapp",
        title = "Call with Acme",
        startedAt = "2026-10-20T10:00:00+00:00",
        durationMs = 60_000,
        status = "completed",
        language = "ur",
        transcript = TranscriptSummary(
            finalStatus = "completed",
            finalTranscriptId = ServerFixtures.TRANSCRIPT_ID,
            alternateTranscriptId = alternateStatus?.let { previousId },
            alternateStatus = alternateStatus,
            alternateLanguage = alternateStatus?.let { "en" }
        ),
        updatedAt = "2026-10-20T10:05:00+00:00"
    )

    private fun line(text: String) = """[{"channel":1,"speaker":"Me","start_ms":0,"end_ms":1000,"text":"$text"}]"""

    private fun serve(retranscribe: Int = 202) {
        val newest = ServerFixtures.transcript(text = "Newest text", segments = line("Newest text"))
        val previous = ServerFixtures.transcript(
            text = "Previous text",
            segments = line("Previous text")
        ).replace(ServerFixtures.TRANSCRIPT_ID, previousId)
        server.on("GET", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}", FakeServer.json(200, newest))
        server.on("GET", "/api/transcripts/$previousId", FakeServer.json(200, previous))
        server.on(
            "GET",
            "/api/sessions/${ServerFixtures.SESSION_ID}",
            FakeServer.json(200, ServerFixtures.sessionDetail(playbackUrl = null))
        )
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        // Since RTX-01 Re-transcribe as… starts an Improve; its line above the transcript says how far it is.
        val answer = if (retranscribe == 202) {
            """{"job":{"id":"01JIMPROVE000000000000000A","session_id":"${ServerFixtures.SESSION_ID}","status":"waiting","progress":0,""" +
                """"language":"ar","speakers":null,"minutes":1,"transcript_id":"01JRUN0000000000000000000A",""" +
                """"previous_transcript_id":"${ServerFixtures.TRANSCRIPT_ID}","error_code":null,""" +
                """"started_at":"2026-12-11T10:00:00+00:00","finished_at":null}}"""
        } else {
            """{"message":"This recording cannot be re-transcribed yet.","code":"cannot_retranscribe"}"""
        }
        server.on("POST", improvePath, FakeServer.json(retranscribe, answer))
        server.on("GET", improvePath, FakeServer.json(200, """{"job":null}"""))
    }

    private fun improveBody() = server.requestsTo("POST", improvePath).single().bodyText()

    private fun awaitText(text: String) = pumpUntil("the text \"$text\"", timeoutMs = 45_000) {
        compose.waitForIdle()
        compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()
    }

    @Test
    fun `re-transcribes in the language picked and keeps the current transcript`() {
        serve()
        show { SessionScreen(vm, item(), onBack = {}) }
        awaitText("Newest text")

        compose.onNodeWithText("Re-transcribe as…").performClick()
        compose.onNodeWithText("The current transcript stays until the new one is ready.").assertExists()
        compose.onNodeWithContentDescription("Language: Urdu (with English words)").assertIsSelected()
        compose.onNodeWithContentDescription("Language: Arabic (with English words)").performClick()
        compose.onNodeWithText("Re-transcribe").performClick()

        pumpUntil("the re-transcribe request") { server.requestsTo("POST", improvePath).isNotEmpty() }
        assertEquals("""{"language":"ar","speakers":"auto"}""", improveBody())
        // The new page's status line, never a floating message; the current transcript stays.
        awaitText("Improving transcript… 0%")
        compose.onNodeWithText("Cancel").assertExists()
        // TalkBack is told once, through the view: the line is the only place a swipe meets its words.
        pumpUntil("heard") { heard.isNotEmpty() }
        assertEquals(listOf("Improving transcript…"), heard.toList())
        compose.onAllNodesWithText("Improving transcript", substring = true).assertCountEquals(1)
        assertNull(vm.message.value)
        assertTrue(server.requestsTo("POST", retranscribePath).isEmpty())
        compose.onNodeWithText("Newest text").assertExists()
        // Only Cancel stops it: a tap on the line by the way does not.
        compose.onNodeWithText("Improving transcript… 0%", substring = true).performClick()
        compose.waitForIdle()
        // A stop would go out on the network thread: give it the time it would take.
        Thread.sleep(500)
        assertTrue(server.requestsTo("DELETE", improvePath).isEmpty())
    }

    @Test
    fun `english only on a recording with Urdu is warned about once before it runs`() {
        serve()
        val urdu = item().copy(transcript = item().transcript?.copy(finalLanguage = "ur", preview = "kya kar rahe ho"))
        show { SessionScreen(vm, urdu, onBack = {}) }
        awaitText("Newest text")

        compose.onNodeWithText("Re-transcribe as…").performClick()
        compose.onNodeWithContentDescription("Language: English only").performClick()
        // The line under the chips says what the choice does.
        compose.onNodeWithText("English only").assertExists()
        compose.onNodeWithText("Re-transcribe").performClick()
        compose.waitForIdle()
        compose.onNodeWithText(ENGLISH_ONLY_WARNING).assertExists()
        assertTrue(server.requestsTo("POST", improvePath).isEmpty())

        compose.onNodeWithText("Re-transcribe anyway").performClick()
        pumpUntil("the re-transcribe request") { server.requestsTo("POST", improvePath).isNotEmpty() }
        assertEquals("""{"language":"en","speakers":"auto"}""", improveBody())
    }

    @Test
    fun `Auto sends auto and a refusal is reported`() {
        serve(retranscribe = 409)
        show { SessionScreen(vm, item(), onBack = {}) }
        awaitText("Newest text")

        compose.onNodeWithText("Re-transcribe as…").performClick()
        compose.onNodeWithContentDescription("Language: Auto (English / Urdu / Arabic)").performClick()
        compose.onNodeWithText("Re-transcribe").performClick()

        pumpUntil("the re-transcribe request") { server.requestsTo("POST", improvePath).isNotEmpty() }
        assertEquals("""{"language":"auto","speakers":"auto"}""", improveBody())
        // The refusal reads as the new page's failure line, with Try again; the transcript stays.
        awaitText("Couldn't improve the transcript. Your current transcript is safe.")
        // And why, in the phone's words for the server's code (cannot_retranscribe).
        awaitText("This recording can't be improved yet.")
        compose.onNodeWithText("Try again").assertExists()
        compose.onNodeWithText("Newest text").assertExists()
    }

    @Test
    fun `a start over the day's three says when it goes on, with no Try again`() {
        serve()
        server.on("POST", improvePath, FakeServer.json(409, """{"message":"x","code":"improved_often"}"""))
        show { SessionScreen(vm, item(), onBack = {}) }
        awaitText("Newest text")

        compose.onNodeWithText("Re-transcribe as…").performClick()
        compose.onNodeWithText("Re-transcribe").performClick()

        awaitText("You can improve a recording 3 times a day. Try again tomorrow.")
        compose.onNodeWithText("Try again").assertDoesNotExist()
        compose.onNodeWithText("Newest text").assertExists()
    }

    @Test
    fun `switches between the newest and the previous version`() {
        serve()
        show { SessionScreen(vm, item(alternateStatus = "completed"), onBack = {}) }
        awaitText("Newest text")
        compose.onNodeWithText("Current").assertIsSelected()

        compose.onNodeWithText("Previous (English)").performClick()
        awaitText("Previous text")
        compose.onNodeWithText("Previous (English)").assertIsSelected()

        compose.onNodeWithText("Current").performClick()
        awaitText("Newest text")
    }

    @Test
    fun `no version switch while the new version is still being made`() {
        serve()
        show { SessionScreen(vm, item(alternateStatus = "processing"), onBack = {}) }
        awaitText("Newest text")

        compose.onNodeWithText("Re-transcribe as…").assertExists()
        assertTrue(compose.onAllNodesWithText("Previous", substring = true).fetchSemanticsNodes().isEmpty())
    }
}
