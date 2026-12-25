package com.echoledger.mobile.ui.v2

import android.content.ClipboardManager
import android.content.Intent
import androidx.compose.foundation.layout.Box
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performSemanticsAction
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.requests.V2SubmissionPage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * One submission through a request link on the phone (plans/REQUEST_MESSAGES.md R4 b, contract 2.0.0-cc): who sent it,
 * the formatted message with Copy (the plain-text copy), each part where it is now, a voice note opening as its
 * recording, a part to Trash with Undo, Move, Delete and Share as ZIP; a page that could not load says so with Retry.
 */
class SubmissionPageTest : ScreenTest() {
    private fun submission(removed: String? = null, message: Boolean = true) = """{"data":{"id":"sub1","request_link_id":"r1",
        "request_link_title":"Send me your files","client_id":null,
        "sender":{"name":"Ahmed","email":"ahmed@example.com"},
        ${if (message) MESSAGE else NO_MESSAGE},
        "message_chars":22,"counts":{"voice_notes":1,"recordings":0,"screenshots":0,"files":1},
        "parts":[{"id":"p0","kind":"message","name":"Message from Ahmed.txt"},
          {"id":"p1","kind":"voice_note","name":"Voice note 1","size_bytes":81234,"session_id":"s9"},
          {"id":"p2","kind":"file","name":"receipt.pdf","size_bytes":2048,"removed_at":${removed?.let { "\"$it\"" } ?: "null"}}],
        "created_at":"2026-12-24T10:00:00Z"}}"""

    private val opened = mutableListOf<String>()
    private var backs = 0

    private fun open(loads: Boolean = true, message: Boolean = true) {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        if (loads) {
            server.on("GET", "/api/request-submissions/sub1", FakeServer.json(200, submission(message = message)))
        } else {
            server.on("GET", "/api/request-submissions/sub1", FakeServer.json(500, """{"message":"Server error"}"""))
        }
        server.on("DELETE", "/api/request-submissions/sub1/parts/p2", FakeServer.json(200, submission(removed = "2026-12-24T11:00:00Z")))
        server.on("POST", "/api/request-submissions/sub1/parts/p2/restore", FakeServer.json(200, submission()))
        server.on("POST", "/api/request-submissions/sub1/move", FakeServer.json(200, submission()))
        server.on("DELETE", "/api/request-submissions/sub1", FakeServer.empty(204))
        server.on(
            "GET",
            "/api/request-submissions/sub1/zip",
            mockwebserver3.MockResponse.Builder().code(200)
                .addHeader("Content-Disposition", "attachment; filename=\"Ahmed 2026-12-24.zip\"").body("PK").build()
        )
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    Box {
                        V2SubmissionPage(vm, "sub1", onBack = { backs++ }, onOpenRecording = { opened += it })
                        EchoToastHost(toasts)
                    }
                }
            }
        }
        if (loads) pumpUntil("the submission") { has("receipt.pdf") }
    }

    private fun has(text: String) = compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun tap(text: String) {
        compose.onAllNodes(hasText(text) and hasClickAction()).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    private fun press(label: String) {
        compose.onAllNodes(hasContentDescription(label) and hasClickAction()).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    @Test
    fun theMessageAndItsPartsShowAndCopyTakesThePlainText() {
        open()
        assertTrue(has("Ahmed"))
        assertTrue(has("ahmed@example.com"))
        assertTrue(has("Send me your files"))
        assertTrue(has("invoices"))
        // The message's own text file is the message above, not a part again.
        assertFalse(has("Message from Ahmed.txt"))
        assertTrue(has("Voice note 1"))
        // Where each part is now: the file with the submission, the voice note in No project (the Inbox).
        assertTrue(has("With this submission"))
        assertTrue(has("Voice note · "))
        tap("Copy message")
        pumpUntil("the toast") { has("Message copied") }
        val clip = app.getSystemService(ClipboardManager::class.java).primaryClip?.getItemAt(0)?.text?.toString()
        assertEquals("Here are the invoices.", clip)
    }

    /** Only files were sent, or the message is gone: the server sends null for both texts. */
    @Test
    fun aSendWithoutAMessageShowsItsPartsAndNothingToCopy() {
        open(message = false)
        assertTrue(has("Ahmed"))
        assertTrue(has("No message"))
        assertTrue(has("Voice note 1"))
        assertFalse(has("Copy message"))
    }

    @Test
    fun aVoiceNoteOpensAsItsRecording() {
        open()
        tap("Voice note 1")
        assertEquals(listOf("s9"), opened)
    }

    @Test
    fun aPartGoesToTrashAndUndoBringsItBack() {
        open()
        press("Options for receipt.pdf")
        tap("Move to Trash")
        pumpUntil("taken out") { server.requestsTo("DELETE", "/api/request-submissions/sub1/parts/p2").isNotEmpty() }
        pumpUntil("in Trash") { has("In Trash") }
        tap("Undo")
        pumpUntil("brought back") { server.requestsTo("POST", "/api/request-submissions/sub1/parts/p2/restore").isNotEmpty() }
        pumpUntil("back with it") { has("With this submission") }
    }

    @Test
    fun theWholeSubmissionMovesToNoProject() {
        open()
        press("Move")
        tap("No project")
        pumpUntil("moved") { server.requestsTo("POST", "/api/request-submissions/sub1/move").isNotEmpty() }
        val body = Json.parseToJsonElement(server.requestsTo("POST", "/api/request-submissions/sub1/move").single().bodyText()).jsonObject
        assertEquals(JsonNull, body["client_id"])
        // The whole submission: no part list.
        assertFalse(body.containsKey("part_ids"))
        pumpUntil("said") { has("Moved") }
    }

    @Test
    fun deleteAsksThenDeletesAndGoesBack() {
        open()
        press("Delete submission")
        pumpUntil("the question") { has("Delete this submission?") }
        tap("Delete")
        // Back at once, without waiting for the toast to go.
        pumpUntil("deleted") { backs == 1 }
        assertEquals(1, server.requestsTo("DELETE", "/api/request-submissions/sub1").size)
        pumpUntil("said") { has("Submission deleted") }
    }

    @Test
    fun shareAsZipSendsTheServersZip() {
        open()
        press("Share as ZIP")
        pumpUntil("the ZIP") { server.requestsTo("GET", "/api/request-submissions/sub1/zip").isNotEmpty() }
        var chooser: Intent? = null
        pumpUntil("the share sheet") {
            chooser = chooser ?: shadowOf(app).nextStartedActivity
            chooser != null
        }
        assertEquals(Intent.ACTION_CHOOSER, chooser!!.action)
        assertEquals("Share as ZIP", chooser!!.getCharSequenceExtra(Intent.EXTRA_TITLE)?.toString())
        val send = chooser!!.getParcelableExtra(Intent.EXTRA_INTENT, Intent::class.java)!!
        assertEquals("Ahmed 2026-12-24.zip", send.clipData?.getItemAt(0)?.uri?.lastPathSegment)
    }

    @Test
    fun aPageThatCannotLoadSaysSoWithRetry() {
        open(loads = false)
        pumpUntil("the error") { has("Couldn't load Submission") }
        server.on("GET", "/api/request-submissions/sub1", FakeServer.json(200, submission()))
        tap("Retry")
        pumpUntil("loaded") { has("receipt.pdf") }
    }

    private companion object {
        const val MESSAGE =
            """"message_html":"<p>Here are the <strong>invoices</strong>.</p>","message_text":"Here are the invoices.""""
        const val NO_MESSAGE = """"message_html":null,"message_text":null"""
    }
}
