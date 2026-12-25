package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTouchInput
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.ACTION_TAG
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.V2WorkspaceScreen
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * A project's Recordings with one menu (plans/ROW_MENU.md, flag row_menu_v2): a long press on a recording opens the
 * Library's menu for it where the finger is (all but Select, the Library's alone), and its lines do what they do in the
 * Library; without the flag a long press opens nothing.
 */
class ProjectRowMenuTest : ScreenTest() {
    private val title = "Payment terms for the March shipment"
    private val opened = mutableListOf<String>()

    private fun open(rowMenu: Boolean) {
        WorkspaceFixtures.serve(server, vm, app)
        server.on("POST", "/api/sessions/bulk", FakeServer.json(200, """{"changed": 1}"""))
        runBlocking { app.graph.library.refresh() }
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + (UiFlags.ROW_MENU_V2 to rowMenu)) }
        pumpUntil("the flag") { vm.settings.value.uiFlags[UiFlags.ROW_MENU_V2] == rowMenu }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    Box {
                        V2WorkspaceScreen(
                            vm,
                            WorkspaceFixtures.PROJECT,
                            onBack = {},
                            onOpenProject = {},
                            onOpenRecording = { opened += it.id },
                            onOpenAt = { _, _ -> }
                        )
                        EchoToastHost(toasts, Modifier.align(Alignment.BottomCenter))
                    }
                }
            }
        }
        pumpUntil("the page") { has(title) }
    }

    private fun has(text: String) = compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun longPress() {
        compose.onNodeWithText(title).performScrollTo().performTouchInput { longClick() }
        compose.waitForIdle()
    }

    /** Taps the menu's line for [id] (actions.json's), whatever its words. */
    private fun tap(id: String) {
        compose.onAllNodes(SemanticsMatcher.expectValue(SemanticsProperties.TestTag, ACTION_TAG + id) and hasClickAction())
            .onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    /** The open menu's lines by their actions.json ids, top to bottom. */
    private fun menuIds(): List<String> = compose.onAllNodes(hasClickAction()).fetchSemanticsNodes()
        .mapNotNull { it.config.getOrNull(SemanticsProperties.TestTag)?.takeIf { t -> t.startsWith(ACTION_TAG) }?.removePrefix(ACTION_TAG) }
        .filter { it.startsWith("recording.") || it.startsWith("file.") }

    private fun bulk(op: String) = server.requestsTo("POST", "/api/sessions/bulk").any {
        it.bodyText().contains("\"$op\"") && it.bodyText().contains("s1")
    }

    @Test
    fun aLongPressOpensTheLibrarysMenuWithoutSelect() {
        open(rowMenu = true)
        val row = compose.onNode(hasText(title) and hasClickAction()).fetchSemanticsNode()
        assertEquals("TalkBack names the long press", "Options for $title", row.config[SemanticsActions.OnLongClick].label)
        longPress()
        pumpUntil("the menu") { "recording.moveToTrash" in menuIds() }
        assertEquals(
            listOf(
                "recording.open",
                "recording.pin",
                "recording.important",
                "recording.unread",
                "recording.labels",
                "recording.moveToProject",
                "file.rename",
                "file.share",
                "recording.exportAs",
                "recording.exportForAi",
                "recording.moveToTrash"
            ),
            menuIds()
        )
        tap("recording.pin")
        pumpUntil("pinned") { bulk("pin") }
        assertTrue("the menu closed", menuIds().isEmpty())
    }

    @Test
    fun moveToTrashMovesItAtOnceWithUndo() {
        open(rowMenu = true)
        longPress()
        pumpUntil("the menu") { "recording.moveToTrash" in menuIds() }
        tap("recording.moveToTrash")
        pumpUntil("the delete") { bulk("delete") }
        pumpUntil("Undo") { has("Undo") }
    }

    @Test
    fun openFromTheMenuOpensTheRecording() {
        open(rowMenu = true)
        longPress()
        pumpUntil("the menu") { "recording.moveToTrash" in menuIds() }
        tap("recording.open")
        pumpUntil("opened") { opened == listOf("s1") }
    }

    @Test
    fun withTheFlagOffALongPressOpensNothing() {
        open(rowMenu = false)
        longPress()
        assertTrue(menuIds().isEmpty())
        val row = compose.onNode(hasText(title) and hasClickAction()).fetchSemanticsNode()
        assertEquals(null, row.config.getOrNull(SemanticsActions.OnLongClick))
    }
}
