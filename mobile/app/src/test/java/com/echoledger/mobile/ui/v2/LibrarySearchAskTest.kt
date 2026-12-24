package com.echoledger.mobile.ui.v2

import android.content.res.Configuration
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.R
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.ask.V2AskScreen
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.LibraryExtras
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.util.Locale
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Search's "Ask about “…”", as the computer's search has it (bugs/PARITY.md section 3): after the titles, the words
 * typed open Ask with them written in, also when nothing matches; none where Ask is off.
 */
class LibrarySearchAskTest : ScreenTest() {
    private val asked = mutableListOf<String>()

    private fun seed(language: EchoLanguage = EchoLanguage.English, askOn: Boolean = true) {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/search", FakeServer.json(200, """{"data":[],"next_page":null}"""))
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01JA", title = "Bilal Traders"))))
        )
        runBlocking { app.graph.library.refresh() }
        show {
            EchoV2Theme(darkTheme = false, language = language) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2LibraryScreen(
                        vm,
                        initials = "AS",
                        onOpen = {},
                        onTrash = {},
                        onAccount = {},
                        onOpenAt = { _, _ -> },
                        extras = LibraryExtras(onAsk = if (askOn) { words -> asked += words } else null)
                    )
                }
            }
        }
        pumpUntil("the library") { compose.onAllNodesWithText("Bilal Traders", substring = true).fetchSemanticsNodes().isNotEmpty() }
    }

    private fun search(words: String, label: String = "Search recordings") {
        compose.onNodeWithContentDescription(label).performClick()
        compose.onAllNodes(hasSetTextAction()).onFirst().performTextInput(words)
    }

    @Test
    fun searchOffersToAskAboutTheWordsAndOpensAskWithThem() {
        seed()
        search("Bilal")
        pumpUntil("Ask about") { compose.onAllNodes(hasText("Ask about", substring = true)).fetchSemanticsNodes().isNotEmpty() }
        compose.onAllNodes(hasText("Ask about", substring = true) and hasClickAction()).onFirst().performClick()
        assertEquals(listOf("Bilal"), asked)
    }

    @Test
    fun wordsThatMatchNothingCanStillBeAsked() {
        seed()
        search("cartons of basmati")
        pumpUntil("Ask about") { compose.onAllNodes(hasText("cartons of basmati", substring = true)).fetchSemanticsNodes().size > 1 }
        compose.onAllNodes(hasText("Ask about", substring = true) and hasClickAction()).onFirst().performClick()
        assertEquals(listOf("cartons of basmati"), asked)
    }

    @Test
    fun oneLetterOrAskOffOffersNothing() {
        seed(askOn = false)
        search("Bilal")
        pumpUntil("the search") { compose.onAllNodesWithText("Titles").fetchSemanticsNodes().isNotEmpty() }
        assertTrue(compose.onAllNodes(hasText("Ask about", substring = true)).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun askAboutInUrdu() {
        val urdu = app.createConfigurationContext(Configuration(app.resources.configuration).apply { setLocale(Locale("ur")) }).resources
        seed(language = EchoLanguage.Urdu)
        search("Bilal", label = urdu.getString(R.string.v2_search_recordings))
        val words = "کے بارے میں پوچھیں"
        pumpUntil(words) { compose.onAllNodes(hasText(words, substring = true)).fetchSemanticsNodes().isNotEmpty() }
        compose.onAllNodes(hasText(words, substring = true) and hasClickAction()).onFirst().performClick()
        assertEquals(listOf("Bilal"), asked)
    }

    @Test
    fun askStartsFromTheWordsWithoutAskingYet() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        var started = 0
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2AskScreen(vm, onOpenAt = { _, _ -> }, start = "pricing for June", onStarted = { started++ })
                }
            }
        }
        pumpUntil("the question") { compose.onAllNodesWithText("pricing for June").fetchSemanticsNodes().isNotEmpty() }
        assertEquals(1, started)
        assertTrue("nothing asked yet", server.requestsTo("POST", ".*/ask").isEmpty())
    }
}
