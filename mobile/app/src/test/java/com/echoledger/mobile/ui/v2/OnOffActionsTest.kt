package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.graphics.vector.VectorGroup
import androidx.compose.ui.graphics.vector.VectorPath
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTouchInput
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.library.ActionIconKey
import com.echoledger.mobile.ui.v2.library.ExportFormat
import com.echoledger.mobile.ui.v2.library.OrganiseChoices
import com.echoledger.mobile.ui.v2.library.ReadChoices
import com.echoledger.mobile.ui.v2.library.RecordingMenuActions
import com.echoledger.mobile.ui.v2.library.RecordingMenuContent
import com.echoledger.mobile.ui.v2.library.SelectionBar
import com.echoledger.mobile.ui.v2.library.SwipeRow
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** PIN-01 on the phone: an on/off action names what a tap does, and its undo side shows the slashed icon. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class OnOffActionsTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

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
        // The crossed-out icon is the icon itself, cut away along the slash (one clipped group holding all of it), and the
        // slash drawn over it.
        val pairs = listOf(
            EchoIcons.Pin to EchoIcons.Unpin,
            EchoIcons.Important to EchoIcons.NotImportant,
            EchoIcons.Keep to EchoIcons.KeepOff
        )
        for ((icon, crossed) in pairs) {
            assertEquals(crossed.name, 2, crossed.root.size)
            val cut = crossed.root[0] as VectorGroup
            assertEquals(crossed.name, icon.root.size, cut.size)
            assertTrue(crossed.name, cut.clipPathData.isNotEmpty())
            assertTrue(crossed.name, crossed.root[1] is VectorPath)
        }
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
        lineDraws("Mark as read", EchoIcons.Read)
    }

    @Test
    fun `in Urdu a pinned recording says پن ہٹائیں with the crossed-out pin`() {
        menu(item(on = true), EchoLanguage.Urdu)
        lineDraws("پن ہٹائیں", EchoIcons.Unpin)
        lineDraws("اب اہم نہیں", EchoIcons.NotImportant)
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
        lineDraws("Mark as read", EchoIcons.Read)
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

    /** A row swiped toward its end shows what the swipe does: Pin with the pin, or Unpin with the crossed-out pin. */
    private fun swipeShows(pinned: Boolean, words: String, icon: ImageVector) {
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                SwipeRow(pinned = pinned, enabled = true, onPin = {}, onDelete = {}) {
                    androidx.compose.material3.Text("A call", Modifier.fillMaxWidth().height(EchoTokens.Space.s64))
                }
            }
        }
        // Part of the way, held: the row's back shows, nothing is done yet.
        compose.onNodeWithText("A call").performTouchInput {
            down(centerLeft + Offset(width * 0.1f, 0f))
            moveBy(Offset(width * 0.25f, 0f))
        }
        compose.waitForIdle()
        compose.onNodeWithText(words).assertExists()
        compose.onNode(SemanticsMatcher.expectValue(ActionIconKey, icon.name)).assertExists()
    }

    @Test
    fun `a pinned rows swipe offers Unpin with the crossed-out pin`() = swipeShows(pinned = true, "Unpin", EchoIcons.Unpin)

    @Test
    fun `a plain rows swipe offers Pin with the pin`() = swipeShows(pinned = false, "Pin", EchoIcons.Pin)

    /**
     * A swipe's words are never cut off: held a little, the row's back shows only its icon at the edge the row leaves
     * (the words there but hidden); once the row has moved far enough for all of them, they show. Both sides.
     */
    @Test
    fun `a swipe shows its words only once all of them fit`() {
        // Each side gets a fresh row, so the first swipe's settling can't carry into the second.
        var side by mutableStateOf(false)
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                key(side) {
                    SwipeRow(pinned = false, enabled = true, onPin = {}, onDelete = {}) {
                        androidx.compose.material3.Text("A call", Modifier.fillMaxWidth().height(EchoTokens.Space.s64))
                    }
                }
            }
        }
        val hidden = SemanticsMatcher.keyIsDefined(SemanticsProperties.HideFromAccessibility)
        for ((toEnd, words, icon) in listOf(Triple(false, "Move to Trash", EchoIcons.Delete), Triple(true, "Pin", EchoIcons.Pin))) {
            side = toEnd
            compose.waitForIdle()
            val way = if (toEnd) 1f else -1f
            compose.onNodeWithText("A call").performTouchInput {
                down(if (toEnd) centerLeft + Offset(width * 0.05f, 0f) else centerRight - Offset(width * 0.05f, 0f))
                moveBy(Offset(way * width * 0.08f, 0f))
            }
            compose.waitForIdle()
            compose.onNode(SemanticsMatcher.expectValue(ActionIconKey, icon.name)).assertExists()
            compose.onNode(hasText(words) and hidden).assertExists()
            compose.onNodeWithText("A call").performTouchInput { moveBy(Offset(way * width * 0.6f, 0f)) }
            compose.waitForIdle()
            compose.onNode(hasText(words) and !hidden).assertExists()
            compose.onNodeWithText("A call").performTouchInput { up() }
            compose.waitForIdle()
        }
    }
}
