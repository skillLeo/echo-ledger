package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The row menu's rows (owner, 24 Dec 2026; plans/ROW_MENU.md §6, flag row_menu_v2): a row shows its state by the time
 * (unread, pin, star, up to three label dots then "+1"), not as buttons, and says it the same way; no ⋮ of its own.
 */
class RowStateTest : ScreenTest() {
    private fun seed(rowMenu: Boolean) {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        val marked = ServerFixtures.libraryItem("01JA", title = "Bilal Traders").replace(
            "\"updated_at\"",
            "\"pinned\":true,\"important\":true,\"labels\":[\"Clients\",\"Home\",\"Pay\",\"Family\"],\"updated_at\""
        )
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(marked))))
        runBlocking { app.graph.library.refresh() }
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + (UiFlags.ROW_MENU_V2 to rowMenu)) }
        pumpUntil("the flag") { vm.settings.value.uiFlags[UiFlags.ROW_MENU_V2] == rowMenu }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {}, onOpenAt = { _, _ -> })
                }
            }
        }
        pumpUntil("the library") { compose.onAllNodesWithText("Bilal Traders", substring = true).fetchSemanticsNodes().isNotEmpty() }
    }

    private fun state(): String? = compose.onAllNodes(hasText("Bilal Traders", substring = true)).fetchSemanticsNodes()
        .firstNotNullOfOrNull { it.config.getOrNull(SemanticsProperties.StateDescription) }

    private fun hasMenuButton() = compose.onAllNodes(hasContentDescription("Options for Bilal Traders")).fetchSemanticsNodes().isNotEmpty()

    @Test
    fun withTheFlagOnTheRowShowsAndSaysItsStateAndHasNoMenuButton() {
        seed(rowMenu = true)
        // Under the Pinned header the pin is the header's to say; the row says the rest, three labels and "+1".
        val said = state().orEmpty()
        assertTrue(said, said.endsWith("Important Clients, Home, Pay +1"))
        assertTrue("no ⋮: a long press opens the menu", !hasMenuButton())
    }

    @Test
    fun withTheFlagOffTheRowKeepsItsMenuButtonAndOneEndMark() {
        seed(rowMenu = false)
        assertEquals("only unread, as before", null, state()?.takeIf { it.contains("Important") })
        assertTrue(hasMenuButton())
    }
}
