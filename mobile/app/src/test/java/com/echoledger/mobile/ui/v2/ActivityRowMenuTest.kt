package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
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
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTouchInput
import com.echoledger.mobile.data.ActivityItemDto
import com.echoledger.mobile.data.ActivityResponse
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.activity.ActivityActions
import com.echoledger.mobile.ui.v2.activity.V2ActivityContent
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.ACTION_TAG
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Activity's rows with one menu (plans/ROW_MENU.md, flag row_menu_v2), as the computer's: a long press opens the row's
 * menu where the finger is, with Open where the row leads somewhere, Mark as read while it is unread and Try again for an
 * upload that didn't finish; a row with none of these has no menu, and without the flag a long press opens nothing.
 */
class ActivityRowMenuTest : ScreenTest() {
    private val today = LocalDate.parse("2026-11-26")
    private val marked = mutableListOf<List<String>?>()
    private var retried = 0
    private val opened = mutableListOf<String>()

    private val items = listOf(
        ActivityItemDto(
            id = "a",
            kind = "transcript_failed",
            title = "Transcription failed",
            body = "Rehman and Sons Textiles",
            sessionId = "s-a",
            at = "2026-11-26T09:00:00Z"
        ),
        ActivityItemDto(
            id = "b",
            kind = "upload_failed",
            title = "Upload failed",
            body = "Bilal Traders",
            at = "2026-11-26T08:00:00Z"
        ),
        ActivityItemDto(id = "c", kind = "device_paired", title = "Pixel 9 paired", read = true, at = "2026-11-25T09:00:00Z")
    )

    private fun showActivity(rowMenu: Boolean) {
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2ActivityContent(
                        load = { ActivityResponse(items, items.count { !it.read }) },
                        markRead = { ids ->
                            marked += ids
                            0
                        },
                        waiting = emptyList(),
                        failedUploads = emptyList(),
                        untranscribed = 0,
                        failedTranscripts = 0,
                        skipped = emptyList(),
                        missed = emptyList(),
                        actions = ActivityActions(onOpenRecording = { opened += it }, onFix = {}, onOpenUntranscribed = {}),
                        onKeep = {},
                        onDiscard = {},
                        onRetryUploads = { retried++ },
                        onRestore = {},
                        onMissedRead = {},
                        onMissedDismiss = {},
                        today = today,
                        rowMenu = rowMenu
                    )
                }
            }
        }
        pumpUntil("the rows") { has("Pixel 9 paired") && has("Upload failed") }
    }

    private fun has(text: String) = compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun longPress(title: String) {
        compose.onNodeWithText(title).performTouchInput { longClick() }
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
        .filter { it.startsWith("place.") || it.startsWith("activity.") }

    @Test
    fun aLongPressOpensTheRowsMenuWithOpenAndMarkAsRead() {
        showActivity(rowMenu = true)
        val row = compose.onNode(hasText("Transcription failed") and hasClickAction()).fetchSemanticsNode()
        assertEquals("TalkBack names the long press", "Options for Transcription failed", row.config[SemanticsActions.OnLongClick].label)
        longPress("Transcription failed")
        pumpUntil("the menu") { menuIds().isNotEmpty() }
        assertEquals(listOf("place.open", "activity.markRead"), menuIds())
        tap("activity.markRead")
        pumpUntil("marked read") { listOf("a") in marked }
        assertTrue("the menu closed", menuIds().isEmpty())
    }

    @Test
    fun openFromTheMenuOpensTheRecording() {
        showActivity(rowMenu = true)
        longPress("Transcription failed")
        pumpUntil("the menu") { menuIds().isNotEmpty() }
        tap("place.open")
        pumpUntil("opened") { opened == listOf("s-a") }
    }

    @Test
    fun anUploadThatDidNotFinishOffersTryAgain() {
        showActivity(rowMenu = true)
        longPress("Upload failed")
        pumpUntil("the menu") { menuIds().isNotEmpty() }
        assertEquals("no Open: it leads nowhere", listOf("activity.markRead", "activity.retry"), menuIds())
        tap("activity.retry")
        pumpUntil("sent again") { retried == 1 }
    }

    @Test
    fun aRowWithNothingToOfferHasNoMenu() {
        showActivity(rowMenu = true)
        longPress("Pixel 9 paired")
        assertTrue(menuIds().isEmpty())
    }

    @Test
    fun withTheFlagOffALongPressOpensNothing() {
        showActivity(rowMenu = false)
        longPress("Transcription failed")
        assertTrue(menuIds().isEmpty())
        val row = compose.onNode(hasText("Transcription failed") and hasClickAction()).fetchSemanticsNode()
        assertEquals(null, row.config.getOrNull(SemanticsActions.OnLongClick))
    }
}
