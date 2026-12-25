package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Column
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.R
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoBottomBar
import com.echoledger.mobile.ui.v2.components.EchoDestination
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.BottomBarChoices
import com.echoledger.mobile.ui.v2.settings.V2SettingsScreen
import com.echoledger.mobile.ui.v2.shell.BarCount
import com.echoledger.mobile.ui.v2.shell.BottomBar
import com.echoledger.mobile.ui.v2.shell.BottomBarMoreRows
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.shell.V2Tab
import com.echoledger.mobile.ui.v2.shell.barDestination
import com.echoledger.mobile.ui.v2.shell.barWords
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Settings › Bottom bar and the bar's More (2.0.0-cg, behind `sidebar_custom`): taking a tab off, putting one on (never
 * past four), TalkBack's Move up and Move down with each row's place, Reset to default after its question, More's rows
 * with Activity's number and Edit bottom bar, the bar with More after its tabs, the row in Appearance only with the flag,
 * and the same in Urdu.
 */
class BottomBarScreenTest : ScreenTest() {
    private var tabs by mutableStateOf(BottomBar.DEFAULT)
    private val chosen = mutableListOf<List<String>>()

    private fun words(language: EchoLanguage = EchoLanguage.English) = V2Testing.resources(language)

    /** Settings › Bottom bar's content, each choice kept in [chosen] and drawn again. */
    @Composable
    private fun choices() = Column {
        BottomBarChoices(tabs) {
            chosen += it
            tabs = it
        }
    }

    private fun page(language: EchoLanguage = EchoLanguage.English, content: @Composable () -> Unit = { choices() }) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) { content() }
        }
    }

    /** The custom actions of the row that says [description] (they sit on the row itself). */
    private fun actionsAt(description: String): List<androidx.compose.ui.semantics.CustomAccessibilityAction> {
        val node = compose.onNode(hasContentDescription(description)).fetchSemanticsNode()
        return generateSequence(node) { it.parent }.firstNotNullOfOrNull { it.config.getOrNull(SemanticsActions.CustomActions) }.orEmpty()
    }

    private fun actionsOf(description: String): List<String> = actionsAt(description).map { it.label }

    private fun runAction(description: String, label: String) {
        val action = actionsAt(description).first { it.label == label }
        compose.runOnIdle { action.action() }
        compose.waitForIdle()
    }

    @Test
    fun `a full bar - Activity waits under More, a tab comes off, and then Activity goes on`() {
        page()
        val r = words()
        compose.onNodeWithText(r.getString(R.string.v2_bar_full)).assertExists()
        compose.onNodeWithContentDescription(r.getString(R.string.v2_bar_add, "Activity")).assertIsNotEnabled()
        compose.onNodeWithText(r.getString(R.string.v2_bar_reset)).assertIsNotEnabled()
        compose.onNodeWithContentDescription(r.getString(R.string.v2_bar_remove, "Ask")).performClick()
        compose.waitForIdle()
        assertEquals(listOf(listOf("library", "projects", "live")), chosen)
        compose.onNodeWithContentDescription(r.getString(R.string.v2_bar_add, "Activity")).assertIsEnabled().performClick()
        compose.waitForIdle()
        assertEquals(listOf("library", "projects", "live", "activity"), chosen.last())
        compose.onNodeWithText(r.getString(R.string.v2_bar_reset)).assertIsEnabled()
    }

    @Test
    fun `each row says its place and offers Move up, Move down and Take off, never moving past the ends`() {
        page()
        val r = words()
        val moveUp = r.getString(R.string.v2_lf_move_up)
        val moveDown = r.getString(R.string.v2_lf_move_down)
        val first = r.getString(R.string.v2_bar_place, "Library", 1, 4)
        assertEquals(listOf(moveDown, r.getString(R.string.v2_bar_remove, "Library")), actionsOf(first))
        val last = r.getString(R.string.v2_bar_place, "Ask", 4, 4)
        assertEquals(listOf(moveUp, r.getString(R.string.v2_bar_remove, "Ask")), actionsOf(last))
        runAction(first, moveDown)
        assertEquals(listOf("projects", "library", "live", "ask"), chosen.last())
        compose.onNode(hasContentDescription(r.getString(R.string.v2_bar_place, "Library", 2, 4))).assertExists()
        runAction(r.getString(R.string.v2_bar_place, "Ask", 4, 4), moveUp)
        assertEquals(listOf("projects", "library", "ask", "live"), chosen.last())
        // Under More: read as under More, with no actions of its own.
        compose.onNode(hasContentDescription(r.getString(R.string.v2_bar_in_more, "Activity"))).assertExists()
    }

    @Test
    fun `the last tab stays, and Reset asks before putting today's four back`() {
        tabs = listOf("ask")
        page()
        val r = words()
        compose.onNodeWithContentDescription(r.getString(R.string.v2_bar_remove, "Ask")).assertIsNotEnabled()
        val only = r.getString(R.string.v2_bar_place, "Ask", 1, 1)
        assertEquals("one tab: nothing to move or take off", emptyList<String>(), actionsOf(only))
        compose.onNodeWithText(r.getString(R.string.v2_bar_reset)).performClick()
        compose.onNodeWithText(r.getString(R.string.v2_bar_reset_text)).assertExists()
        assertTrue("nothing before the answer", chosen.isEmpty())
        compose.onNodeWithText(r.getString(R.string.v2_bar_reset_confirm)).performClick()
        compose.waitForIdle()
        assertEquals(listOf(BottomBar.DEFAULT), chosen)
    }

    @Test
    fun `the preview reads the bar as it will be, Record in the middle and More last`() {
        tabs = listOf("ask", "activity", "library")
        page()
        val r = words()
        val read = r.getString(R.string.v2_bar_preview, "Ask, Activity, Record, Library, More")
        compose.onNode(hasContentDescription(read)).assertExists()
    }

    @Test
    fun `More lists the other tabs with Activity's number, then Edit bottom bar`() {
        val opened = mutableListOf<V2Tab>()
        var edited = 0
        page {
            Column {
                BottomBarMoreRows(
                    listOf(V2Tab.Library, V2Tab.Activity),
                    barWords(),
                    BarCount(6, "Activity, 6 need you"),
                    onOpen = { opened += it },
                    onEdit = { edited++ }
                )
            }
        }
        val r = words()
        compose.onNodeWithText("Library").performClick()
        compose.onNode(hasText("Activity") and hasContentDescription("Activity, 6 need you", substring = true)).assertExists()
        compose.onNodeWithText("Activity").performClick()
        compose.onNodeWithText(r.getString(R.string.v2_bar_edit)).performClick()
        compose.waitForIdle()
        assertEquals(listOf(V2Tab.Library, V2Tab.Activity), opened)
        assertEquals(1, edited)
    }

    @Test
    fun `the bar puts More after its tabs, lit while a page from More is open, with the number it carries`() {
        page {
            val words = barWords()
            EchoBottomBar(
                destinations = listOf(V2Tab.Ask, V2Tab.Projects).map { barDestination(it, words) } +
                    EchoDestination(BottomBar.MORE, "More", EchoIcons.MoreTabs, badge = 3, badgeName = "More, Activity, 3 need you"),
                selectedKey = BottomBar.MORE,
                onSelect = {},
                centreAt = 1,
                insets = false
            )
        }
        compose.onNode(hasContentDescription("More, Activity, 3 need you")).assertIsSelected()
        val tabsInOrder = compose.onAllNodes(androidx.compose.ui.test.isSelectable()).fetchSemanticsNodes().map { node ->
            node.config.getOrNull(SemanticsProperties.ContentDescription)?.firstOrNull()
                ?: node.config.getOrNull(SemanticsProperties.Text)?.firstOrNull()?.text
                ?: node.children.firstNotNullOfOrNull { c -> c.config.getOrNull(SemanticsProperties.Text)?.firstOrNull()?.text }
        }
        assertEquals(listOf("Ask", "Projects", "More, Activity, 3 need you"), tabsInOrder)
    }

    @Test
    fun `Appearance has the Bottom bar row only with the flag, and it opens the page`() {
        var flags by mutableStateOf(UiFlags(mapOf(BottomBar.FLAG to true)))
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    androidx.compose.runtime.key(flags) {
                        V2SettingsScreen(vm, flags, {}, {}, { _, _ -> }, { _, _ -> }, onBack = {}, initialPage = "appearance")
                    }
                }
            }
        }
        val r = words()
        val title = r.getString(R.string.v2_bar_title)
        pumpUntil("the Bottom bar row") { compose.onAllNodes(hasText(title)).fetchSemanticsNodes().isNotEmpty() }
        compose.onNode(hasText("Library, Projects", substring = true)).assertExists()
        compose.onNodeWithText(title).performClick()
        pumpUntil("the page") { compose.onAllNodes(hasText(r.getString(R.string.v2_bar_on))).fetchSemanticsNodes().isNotEmpty() }
        flags = UiFlags.Off
        compose.waitForIdle()
        val language = r.getString(R.string.v2_set_item_appearance_language)
        pumpUntil("Appearance again") { compose.onAllNodes(hasText(language)).fetchSemanticsNodes().isNotEmpty() }
        assertTrue("no row without the flag", compose.onAllNodes(hasText(title)).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun `in Urdu the page speaks Urdu, places included`() {
        page(EchoLanguage.Urdu)
        val r = words(EchoLanguage.Urdu)
        compose.onNodeWithText(r.getString(R.string.v2_bar_on)).assertExists()
        compose.onNodeWithText(r.getString(R.string.v2_bar_under_more)).assertExists()
        val library = r.getString(R.string.v2_library)
        compose.onNode(hasContentDescription(r.getString(R.string.v2_bar_place, library, 1, 4))).assertExists()
        assertTrue("Urdu words", r.getString(R.string.v2_bar_title).any { it in '\u0600'..'\u06FF' })
    }
}
