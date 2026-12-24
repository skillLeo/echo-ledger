package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.V2RequestsPage
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Request messages on the phone (plans/REQUEST_MESSAGES.md R4 a and c, contract 2.0.0-cc, flag request_messages): a new
 * request link's message limit, voice-note limit, Name required and Email required (the contract's defaults first), a
 * link's own settings changed with PATCH, and each link's submissions on its line; without the flag, none of it.
 */
class RequestSettingsTest : ScreenTest() {
    private val link = """{"id":"r1","title":"Acme's files","client_id":null,"received":3,"submissions":2,
        "message_max_chars":20000,"voice_note_max_minutes":30,"name_required":false,"email_required":false}"""

    private fun open(messages: Boolean, startNew: Boolean = true) {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/request-links", FakeServer.json(200, """{"data":[$link]}"""))
        server.on(
            "POST",
            "/api/request-links",
            FakeServer.json(201, """{"data":{"id":"r2","url":"https://example.test/r/abc","title":"Invoices","received":0}}""")
        )
        server.on("PATCH", "/api/request-links/r1", FakeServer.json(200, """{"data":$link}"""))
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + (UiFlags.REQUEST_MESSAGES to messages)) }
        pumpUntil("the flag") { vm.settings.value.uiFlags[UiFlags.REQUEST_MESSAGES] == messages }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    Box {
                        V2RequestsPage(vm, onBack = {}, startNew = startNew)
                        EchoToastHost(toasts)
                    }
                }
            }
        }
        pumpUntil("the link") { has("Acme's files") }
    }

    private fun has(text: String) = compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun tap(text: String) {
        compose.onAllNodes(hasText(text) and hasClickAction()).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    private fun body(method: String, path: String): JsonObject =
        Json.parseToJsonElement(server.requestsTo(method, path).last().bodyText()).jsonObject

    @Test
    fun aNewLinkTakesItsMessageSettings() {
        open(messages = true)
        // The contract's defaults first.
        assertTrue(has("20,000 characters"))
        assertTrue(has("30 minutes"))
        compose.onAllNodes(hasText("Title they see")).onFirst().performTextInput("Invoices")
        tap("20,000 characters")
        tap("5,000 characters")
        tap("Name required")
        tap("Make link")
        pumpUntil("the link made") { server.requestsTo("POST", "/api/request-links").isNotEmpty() }
        val sent = body("POST", "/api/request-links")
        assertEquals("5000", sent["message_max_chars"]?.jsonPrimitive?.content)
        assertEquals("30", sent["voice_note_max_minutes"]?.jsonPrimitive?.content)
        assertEquals("true", sent["name_required"]?.jsonPrimitive?.content)
        assertEquals("false", sent["email_required"]?.jsonPrimitive?.content)
    }

    @Test
    fun aLinksOwnSettingsChangeAndItsSubmissionsShow() {
        // Without the new link's card, so its settings are the link's own.
        open(messages = true, startNew = false)
        assertTrue(has("No project · 3 files received · 2 submissions"))
        tap("Acme's files")
        pumpUntil("its settings") { has("Save") }
        tap("30 minutes")
        tap("10 minutes")
        tap("Save")
        pumpUntil("saved") { server.requestsTo("PATCH", "/api/request-links/r1").isNotEmpty() }
        val sent = body("PATCH", "/api/request-links/r1")
        assertEquals("10", sent["voice_note_max_minutes"]?.jsonPrimitive?.content)
        assertEquals("20000", sent["message_max_chars"]?.jsonPrimitive?.content)
        pumpUntil("said") { has("Settings saved") }
    }

    @Test
    fun withoutTheFlagTheLinkIsMadeAsBefore() {
        open(messages = false)
        assertFalse(has("Message limit"))
        assertFalse(has("submissions"))
        compose.onAllNodes(hasText("Title they see")).onFirst().performTextInput("Invoices")
        tap("Make link")
        pumpUntil("the link made") { server.requestsTo("POST", "/api/request-links").isNotEmpty() }
        val sent = body("POST", "/api/request-links")
        assertFalse(sent.containsKey("message_max_chars"))
        assertFalse(sent.containsKey("name_required"))
    }
}
