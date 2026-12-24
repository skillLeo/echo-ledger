package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntSize
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.ACTION_TAG
import com.echoledger.mobile.ui.v2.library.RowMenuPlacement
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The row menu (owner, 24 Dec 2026; plans/ROW_MENU.md, flag row_menu_v2): where it opens, its lines in the computer's
 * order, and what a long press on a Library row does with the flag on and off.
 */
class RowPopupMenuTest : ScreenTest() {
    private val window = IntSize(1080, 2000)
    private val menu = IntSize(600, 900)
    private val margin = 21

    private fun place(x: Int, y: Int, rtl: Boolean = false) = RowMenuPlacement.place(IntOffset(x, y), menu, window, margin, rtl)

    @Test
    fun itOpensAtThePressAndFlipsToStayInsideTheWindow() {
        // Room below and to the right: at the press.
        assertEquals(IntOffset(100, 200), place(100, 200))
        // Near the bottom: above the press. Near the right edge: to its left.
        assertEquals(IntOffset(100, 1800 - 900), place(100, 1800))
        assertEquals(IntOffset(1000 - 600, 200), place(1000, 200))
        // Right to left: to the left of the press, and to its right near the left edge.
        assertEquals(IntOffset(800 - 600, 200), place(800, 200, rtl = true))
        assertEquals(IntOffset(100, 200), place(100, 200, rtl = true))
        // Never closer than the margin to an edge, even when neither side has room.
        val wide = RowMenuPlacement.place(IntOffset(500, 100), IntSize(1070, 300), window, margin, rtl = false)
        assertEquals(margin, wide.x)
        val tall = RowMenuPlacement.place(IntOffset(500, 1000), IntSize(600, 2400), window, margin, rtl = false)
        assertEquals(margin, tall.y)
        assertEquals(IntOffset(margin, margin), place(0, 0))
    }

    private fun seed(rowMenu: Boolean) {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(
                200,
                ServerFixtures.libraryPage(
                    listOf(
                        ServerFixtures.libraryItem("01JA", title = "Bilal Traders", preview = "New rate for 40 cartons of basmati"),
                        ServerFixtures.libraryItem("01JB", title = "Rehman and Sons Textiles", sourceApp = "phone_call")
                    )
                )
            )
        )
        server.on("POST", "/api/sessions/bulk", FakeServer.json(200, """{"changed": 1}"""))
        runBlocking { app.graph.library.refresh() }
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + (UiFlags.ROW_MENU_V2 to rowMenu)) }
        pumpUntil("the flag") { vm.settings.value.uiFlags[UiFlags.ROW_MENU_V2] == rowMenu }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    androidx.compose.foundation.layout.Box {
                        V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {}, onOpenAt = { _, _ -> })
                        EchoToastHost(toasts, androidx.compose.ui.Modifier.align(androidx.compose.ui.Alignment.BottomCenter))
                    }
                }
            }
        }
        pumpUntil("the library") { has("Bilal Traders") }
    }

    private fun has(text: String) = compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun longPress(title: String) {
        compose.onNodeWithText(title, substring = true).performTouchInput { longClick() }
        compose.waitForIdle()
    }

    private fun tap(text: String) {
        compose.onAllNodes(hasText(text) and hasClickAction()).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    /** The menu's lines by their actions.json ids, top to bottom. */
    private fun menuIds(): List<String> = compose.onAllNodes(hasClickAction()).fetchSemanticsNodes()
        .mapNotNull { it.config.getOrNull(SemanticsProperties.TestTag)?.takeIf { t -> t.startsWith(ACTION_TAG) }?.removePrefix(ACTION_TAG) }
        .filter { it.startsWith("recording.") || it.startsWith("file.") }

    /**
     * The menu is open while its Move to Trash line is: by the line's id, as every Library row has the same words behind
     * its swipe.
     */
    private fun menuOpen() = "recording.moveToTrash" in menuIds()

    @Test
    fun withTheFlagOnALongPressOpensTheMenuInTheComputersOrder() {
        seed(rowMenu = true)
        longPress("Bilal Traders")
        pumpUntil("the menu") { menuOpen() }
        assertFalse("a long press no longer starts choosing", has("1 selected"))
        assertEquals(
            listOf(
                "recording.open",
                "recording.pin",
                "recording.important",
                "recording.unread",
                "recording.labels",
                "recording.moveToProject",
                "recording.select",
                "file.rename",
                "file.share",
                "recording.exportAs",
                "recording.exportForAi",
                "recording.moveToTrash"
            ),
            menuIds()
        )
        // A sub-menu takes the menu's place, and comes back.
        tap("Export")
        pumpUntil("the formats") { !menuOpen() && has("Subtitles (.srt)") }
        // Its first line is the way back, under the sub-menu's name.
        tap("Export")
        pumpUntil("the menu again") { menuOpen() }
    }

    @Test
    fun selectStartsChoosingWithThatRow() {
        seed(rowMenu = true)
        longPress("Rehman and Sons Textiles")
        pumpUntil("the menu") { menuOpen() }
        tap("Select")
        pumpUntil("choosing") { has("1 selected") }
        assertFalse("the menu closed", has("For AI, with screens"))
    }

    @Test
    fun moveToTrashMovesItAtOnceWithUndo() {
        seed(rowMenu = true)
        longPress("Rehman and Sons Textiles")
        pumpUntil("the menu") { menuOpen() }
        tap("Move to Trash")
        pumpUntil("the delete") { server.requestsTo("POST", "/api/sessions/bulk").any { it.bodyText().contains("\"delete\"") } }
        assertTrue(server.requestsTo("POST", "/api/sessions/bulk").last().bodyText().contains("01JB"))
        assertFalse("nothing asked first", has("Delete this recording?"))
    }

    @Test
    fun whileChoosingTheBarOffersExportBesideMoveLabelsAndTrash() {
        seed(rowMenu = true)
        longPress("Bilal Traders")
        pumpUntil("the menu") { menuOpen() }
        tap("Select")
        pumpUntil("choosing") { has("1 selected") }
        compose.onAllNodes(hasContentDescription("Export") and hasClickAction()).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        pumpUntil("its formats") { has("Subtitles (.srt)") }
    }

    @Test
    fun withTheFlagOffTheBarKeepsExportInItsMenu() {
        seed(rowMenu = false)
        longPress("Bilal Traders")
        pumpUntil("choosing") { has("1 selected") }
        assertTrue(compose.onAllNodes(hasContentDescription("Export") and hasClickAction()).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun withTheFlagOffALongPressStillStartsChoosing() {
        seed(rowMenu = false)
        longPress("Bilal Traders")
        pumpUntil("choosing") { has("1 selected") }
        assertFalse("no row menu", has("For AI, with screens"))
    }
}
