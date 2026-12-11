package com.echoledger.mobile.ui.v2

import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.library.ActionIconKey
import com.echoledger.mobile.ui.v2.library.ExportFormat
import com.echoledger.mobile.ui.v2.library.OrganiseChoices
import com.echoledger.mobile.ui.v2.library.ReadChoices
import com.echoledger.mobile.ui.v2.library.RecordingMenuActions
import com.echoledger.mobile.ui.v2.library.RecordingMenuContent
import com.echoledger.mobile.ui.v2.library.SelectionBar
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** PIN-01 on the phone: an on/off action names what a tap does, and its undo side shows the slashed icon. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class OnOffActionsTest {
    @get:Rule
    val compose = createComposeRule()

    private val actions = object : RecordingMenuActions {
        override fun rename() = Unit
        override fun move() = Unit
        override fun labels() = Unit
        override fun pin(on: Boolean) = Unit
        override fun keep(on: Boolean) = Unit
        override fun important(on: Boolean) = Unit
        override fun retranscribe() = Unit
        override fun skipSilences(on: Boolean) = Unit
        override fun export(format: ExportFormat) = Unit
        override fun delete() = Unit
    }

    private fun item(on: Boolean) = LibraryItem(
        id = "01JA",
        title = "Call",
        startedAt = "2026-10-20T10:00:00+00:00",
        updatedAt = "2026-10-20T10:00:00+00:00",
        pinned = on,
        important = on,
        keep = on,
        opened = on
    )

    private fun menu(item: LibraryItem, language: EchoLanguage = EchoLanguage.English) = compose.setContent {
        EchoV2Theme(darkTheme = false, language = language) {
            RecordingMenuContent(
                item,
                hasAudio = true,
                skipSilence = false,
                canExport = true,
                exporting = false,
                onExporting = {},
                actions = actions,
                onDone = {}
            )
        }
    }

    /** The line with [words] that can be tapped draws [icon]. */
    private fun lineDraws(words: String, icon: ImageVector) =
        compose.onNode(hasText(words) and hasClickAction()).assert(SemanticsMatcher.expectValue(ActionIconKey, icon.name))

    private fun selection(choices: OrganiseChoices, reads: ReadChoices = ReadChoices.BOTH) = compose.setContent {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            SelectionBar(
                count = 2,
                allSelected = false,
                oneTitle = null,
                folders = emptyList(),
                labels = emptyList(),
                keepHours = 48,
                onClose = {},
                onSelectAll = {},
                onAction = {},
                choices = choices,
                reads = reads
            )
        }
    }

    @Test
    fun `the undo side of each on-off action has its own crossed-out icon`() {
        assertNotEquals(EchoIcons.Pin.name, EchoIcons.Unpin.name)
        assertNotEquals(EchoIcons.Pin, EchoIcons.Unpin)
        assertNotEquals(EchoIcons.Important, EchoIcons.NotImportant)
        assertNotEquals(EchoIcons.Keep, EchoIcons.KeepOff)
        // The slash is drawn over the same icon: one more path than the icon it crosses out.
        assertEquals(EchoIcons.Pin.root.size + 1, EchoIcons.Unpin.root.size)
        // Built once: the same icon each time it is asked for.
        assertEquals(true, EchoIcons.Unpin === EchoIcons.Unpin)
    }

    @Test
    fun `a pinned, important, kept and read recording offers Unpin, Not important, Delete with plan and Mark as unread`() {
        menu(item(on = true))
        lineDraws("Unpin", EchoIcons.Unpin)
        lineDraws("Not important", EchoIcons.NotImportant)
        lineDraws("Delete with plan", EchoIcons.KeepOff)
        lineDraws("Mark as unread", EchoIcons.Unread)
        for (gone in listOf("Pin", "Mark as important", "Keep forever", "Mark as read")) {
            assertEquals(gone, 0, compose.onAllNodes(hasText(gone) and hasClickAction()).fetchSemanticsNodes().size)
        }
    }

    @Test
    fun `a plain recording offers Pin, Mark as important, Keep forever and Mark as read`() {
        menu(item(on = false))
        lineDraws("Pin", EchoIcons.Pin)
        lineDraws("Mark as important", EchoIcons.Important)
        lineDraws("Keep forever", EchoIcons.Keep)
        lineDraws("Mark as read", EchoIcons.Check)
    }

    @Test
    fun `in Urdu a pinned recording says پن ہٹائیں with the crossed-out pin`() {
        menu(item(on = true), EchoLanguage.Urdu)
        lineDraws("پن ہٹائیں", EchoIcons.Unpin)
        lineDraws("اہم نہیں", EchoIcons.NotImportant)
        lineDraws("پلان کے مطابق حذف ہونے دیں", EchoIcons.KeepOff)
    }

    @Test
    fun `a selection that is all pinned, important and kept offers only the undo side, crossed out`() {
        selection(OrganiseChoices.of(listOf(item(on = true), item(on = true).copy(id = "01JB"))))
        compose.onNodeWithContentDescription("More").performClick()
        lineDraws("Unpin", EchoIcons.Unpin)
        lineDraws("Not important", EchoIcons.NotImportant)
        lineDraws("Delete with plan", EchoIcons.KeepOff)
        for (gone in listOf("Pin", "Mark as important", "Keep forever")) {
            assertEquals(gone, 0, compose.onAllNodes(hasText(gone) and hasClickAction()).fetchSemanticsNodes().size)
        }
    }

    @Test
    fun `a mixed selection offers both sides, each with its own icon`() {
        val mixed = listOf(item(on = true), item(on = false).copy(id = "01JB"))
        selection(OrganiseChoices.of(mixed), ReadChoices.of(mixed))
        compose.onNodeWithContentDescription("More").performClick()
        lineDraws("Pin", EchoIcons.Pin)
        lineDraws("Unpin", EchoIcons.Unpin)
        lineDraws("Mark as important", EchoIcons.Important)
        lineDraws("Not important", EchoIcons.NotImportant)
        lineDraws("Keep forever", EchoIcons.Keep)
        lineDraws("Delete with plan", EchoIcons.KeepOff)
        lineDraws("Mark as read", EchoIcons.Check)
        lineDraws("Mark as unread", EchoIcons.Unread)
    }

    @Test
    fun `a selection that is all read offers only Mark as unread, and all unread only Mark as read`() {
        val read = listOf(item(on = true), item(on = true).copy(id = "01JB"))
        assertEquals(ReadChoices(read = false, unread = true), ReadChoices.of(read))
        val unread = listOf(item(on = false), item(on = false).copy(id = "01JB"))
        assertEquals(ReadChoices(read = true, unread = false), ReadChoices.of(unread))
        // An older server says nothing about opening: read, as on one recording's menu.
        assertEquals(ReadChoices(read = false, unread = true), ReadChoices.of(listOf(item(on = true).copy(opened = null))))
        selection(OrganiseChoices.ALL, ReadChoices.of(read))
        compose.onNodeWithContentDescription("More").performClick()
        lineDraws("Mark as unread", EchoIcons.Unread)
        compose.onNodeWithText("Mark as read").assertDoesNotExist()
    }
}
