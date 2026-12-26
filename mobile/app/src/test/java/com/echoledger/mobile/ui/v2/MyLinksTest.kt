package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.shell.V2Route
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.V2MyLinksPage
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Shared › My links on the phone (as the desktop's): every link the person made says what it shares, who it lets in and
 * its views; a tap opens the recording or the project; Revoke asks first and ends it; a list that can't be read says so.
 */
class MyLinksTest : ScreenTest() {
    private val opened = mutableListOf<String>()

    private fun has(text: String) = compose.onAllNodes(hasText(text, substring = true)).fetchSemanticsNodes().isNotEmpty()

    private fun press(text: String) {
        compose.onAllNodes((hasText(text) or hasContentDescription(text)) and hasClickAction()).onFirst().performClick()
        compose.waitForIdle()
    }

    private fun seed(links: MockResponse) {
        runBlocking { app.pairLocally(server) }
        val library = ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("s1", title = "Payment terms")))
        server.on("GET", "/api/library", FakeServer.json(200, library))
        val projects = """{"data":[{"id":"$PROJECT","name":"Qureshi Textiles","session_count":1}]}"""
        server.on("GET", "/api/clients", FakeServer.json(200, projects))
        server.on("GET", "/api/shares", links)
        vm.refresh()
        pumpUntil("the library and the projects") { vm.library.value.isNotEmpty() && vm.clients.value.isNotEmpty() }
    }

    private fun serve(links: MockResponse) {
        seed(links)
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2MyLinksPage(
                        vm,
                        onBack = {},
                        onOpenRecording = { opened += "recording $it" },
                        onOpenProject = { opened += "project $it" }
                    )
                }
            }
        }
    }

    @Test
    fun everyLinkSaysWhatItSharesWhoItLetsInAndItsViewsAndATapOpensIt() {
        serve(FakeServer.json(200, LINKS))
        pumpUntil("the links") { has("Payment terms") }
        assertTrue(has("Anyone with the link · 3 views · downloads on"))
        assertTrue(has("Project: Qureshi Textiles"))
        assertTrue(has("Password · 1 view · no downloads"))
        // A recording this phone doesn't have, revoked: named as one, and nothing to revoke.
        assertTrue(has("A recording"))
        assertTrue(has("Revoked · 0 views"))
        assertEquals(2, compose.onAllNodes(hasText("Revoke") and hasClickAction()).fetchSemanticsNodes().size)
        press("Payment terms")
        press("Project: Qureshi Textiles")
        assertEquals(listOf("recording s1", "project $PROJECT"), opened)
    }

    @Test
    fun backFromAProjectOpenedHereComesBackHere() {
        seed(FakeServer.json(200, LINKS))
        val none = ClassicScreens(home = {}, library = {}, live = {}, ask = {}, settings = {}, upgrade = {}, liveEntry = { _, _ -> })
        val on = listOf(UiFlags.SHELL, UiFlags.LIBRARY, UiFlags.LIVE, UiFlags.ASK, UiFlags.SETTINGS, UiFlags.HOME).associateWith { true }
        show {
            EchoV2Shell(
                vm,
                UiFlags(on),
                darkTheme = false,
                classic = none,
                onSwitchToClassic = {},
                language = EchoLanguage.English,
                onRecordNow = { true },
                startRoute = V2Route.MyLinks
            )
        }
        pumpUntil("the links") { has("Anyone with the link") }
        press("Project: Qureshi Textiles")
        pumpUntil("the project") { has("Qureshi Textiles") && !has("Anyone with the link") }
        press("Back")
        pumpUntil("the links again") { has("Anyone with the link") }
    }

    @Test
    fun revokeAsksFirstThenEndsTheLink() {
        serve(FakeServer.json(200, LINKS))
        server.on("DELETE", "/api/shares/l1", FakeServer.empty(204))
        pumpUntil("the links") { has("Payment terms") }
        press("Revoke Payment terms")
        assertEquals("asked first", 0, server.requestsTo("DELETE", "/api/shares/l1").size)
        compose.onAllNodes(hasText("Revoke") and hasClickAction() and hasAnyAncestor(isDialog())).onFirst().performClick()
        pumpUntil("the link revoked") { server.requestsTo("DELETE", "/api/shares/l1").isNotEmpty() }
    }

    @Test
    fun aListThatCannotBeReadSaysSoWithRetryAndAnEmptyOneSaysHowToMakeOne() {
        serve(FakeServer.json(500, """{"message":"Server error"}"""))
        pumpUntil("the error") { has("Couldn't load My links") }
        server.on("GET", "/api/shares", FakeServer.json(200, """{"data":[]}"""))
        press("Retry")
        pumpUntil("the empty state") { has("No links yet") }
        assertTrue(has("Share a recording or a project from its page"))
    }

    private companion object {
        const val PROJECT = "01JCLIENT0000000000000000A"

        val LINKS = """{"data":[
            {"id":"l1","active":true,"kind":"session","session_id":"s1","audience":"public","view_count":3,"allow_download":true},
            {"id":"l2","active":true,"kind":"project","client_id":"$PROJECT","audience":"password","has_password":true,"view_count":1,
             "allow_download":false},
            {"id":"l3","active":false,"kind":"session","session_id":"01JGONE0000000000000000000","revoked_at":"2026-12-01T10:00:00Z",
             "view_count":0,"allow_download":false}
        ]}"""
    }
}
