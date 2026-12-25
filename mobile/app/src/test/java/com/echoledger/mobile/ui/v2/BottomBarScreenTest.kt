package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.ScrollState
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.click
import androidx.compose.ui.test.getBoundsInRoot
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.swipeUp
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.R
import com.echoledger.mobile.core.SettingsIndex
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoBottomBar
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.BottomBarChoices
import com.echoledger.mobile.ui.v2.settings.SettingsSearch
import com.echoledger.mobile.ui.v2.settings.V2SettingsRoot
import com.echoledger.mobile.ui.v2.settings.V2SettingsScreen
import com.echoledger.mobile.ui.v2.shell.AccountButton
import com.echoledger.mobile.ui.v2.shell.AccountEntry
import com.echoledger.mobile.ui.v2.shell.BarCount
import com.echoledger.mobile.ui.v2.shell.BottomBar
import com.echoledger.mobile.ui.v2.shell.BottomBarMoreRows
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
import com.echoledger.mobile.ui.v2.shell.LocalAccountEntry
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.LocalMoreEntry
import com.echoledger.mobile.ui.v2.shell.MoreEntry
import com.echoledger.mobile.ui.v2.shell.ProfileState
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.shell.V2Tab
import com.echoledger.mobile.ui.v2.shell.barDestination
import com.echoledger.mobile.ui.v2.shell.barWords
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlin.math.abs
import kotlinx.coroutines.runBlocking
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
    fun `the preview reads the bar as it will be, Record in the middle`() {
        tabs = listOf("ask", "activity", "library")
        page()
        val r = words()
        val read = r.getString(R.string.v2_bar_preview, "Ask, Activity, Record, Library")
        compose.onNode(hasContentDescription(read)).assertExists()
    }

    @Test
    fun `a swipe that starts on the preview scrolls the page, and a tap on it does nothing`() {
        val scroll = ScrollState(0)
        page { Column(Modifier.height(EchoTokens.Space.s64 * 4).verticalScroll(scroll)) { choices() } }
        val read = words().getString(R.string.v2_bar_preview, "Library, Projects, Record, Assistant, Ask")
        compose.onNode(hasContentDescription(read)).performTouchInput { click() }
        compose.waitForIdle()
        assertEquals("a tap moves nothing", 0, scroll.value)
        assertTrue("a tap chooses nothing", chosen.isEmpty())
        compose.onNode(hasContentDescription(read)).performTouchInput { swipeUp() }
        compose.waitForIdle()
        assertTrue("scrolled to ${scroll.value}", scroll.value > 0)
        assertTrue("a swipe chooses nothing", chosen.isEmpty())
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
    fun `Record is always in the middle - 4, 3, 2 or 1 tabs, in their order, Activity read with its number`() {
        var count by mutableStateOf(4)
        val all = listOf(V2Tab.Ask, V2Tab.Activity, V2Tab.Projects, V2Tab.Library)
        page {
            val words = barWords()
            EchoBottomBar(
                destinations = all.take(count).map { t ->
                    barDestination(t, words).let { if (t == V2Tab.Activity) it.copy(badge = 3, badgeName = "Activity, 3 need you") else it }
                },
                selectedKey = V2Tab.Ask.name,
                onSelect = {},
                centreAt = (count + 1) / 2,
                insets = false,
                centre = { Box(Modifier.size(EchoTokens.Space.s48).testTag("record")) }
            )
        }
        val lone = mutableListOf<Float>()
        for (n in listOf(4, 3, 2, 1)) {
            count = n
            compose.waitForIdle()
            val bar = compose.onRoot().getBoundsInRoot()
            val record = compose.onNodeWithTag("record").getBoundsInRoot()
            val middle = (bar.left + bar.right) / 2
            val off = abs(((record.left + record.right) / 2 - middle).value)
            // Within a dp: the tabs' widths are whole pixels.
            assertTrue("$n tabs: Record at ${record.left}..${record.right}, middle $middle", off < 1f)
            val tabsInOrder = compose.onAllNodes(androidx.compose.ui.test.isSelectable()).fetchSemanticsNodes().map { node ->
                node.config.getOrNull(SemanticsProperties.ContentDescription)?.firstOrNull()
                    ?: node.config.getOrNull(SemanticsProperties.Text)?.firstOrNull()?.text
            }
            assertEquals(listOf("Ask", "Activity, 3 need you", "Projects", "Library").take(n), tabsInOrder)
            // A tab alone in its half sits in its middle, the same with 3 tabs (the second half's) as with 1 (the first's).
            val nodes = compose.onAllNodes(androidx.compose.ui.test.isSelectable()).fetchSemanticsNodes()
            val root = compose.onRoot().fetchSemanticsNode().boundsInRoot
            if (n == 3) lone += root.right - nodes.last().boundsInRoot.center.x
            if (n == 1) lone += nodes.first().boundsInRoot.center.x - root.left
        }
        assertTrue("a lone tab's place from its edge: $lone", abs(lone[0] - lone[1]) < 2f)
        compose.onNodeWithText("Ask").assertIsSelected()
    }

    @Test
    fun `at 200 percent every label of the bar has one size, Assistant's too`() {
        show {
            val base = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(base.density, fontScale = 2f)) {
                EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                    val words = barWords()
                    EchoBottomBar(
                        destinations = V2Tab.Bar.map { barDestination(it, words) },
                        selectedKey = V2Tab.Library.name,
                        onSelect = {},
                        insets = false,
                        centre = { Box(Modifier.size(EchoTokens.Space.s48)) }
                    )
                }
            }
        }
        val sizes = listOf("Library", "Projects", "Assistant", "Ask").map { label ->
            val layouts = mutableListOf<androidx.compose.ui.text.TextLayoutResult>()
            val node = compose.onNodeWithText(label, useUnmergedTree = true).fetchSemanticsNode()
            node.config[SemanticsActions.GetTextLayoutResult].action!!(layouts)
            label to layouts.single().layoutInput.style.fontSize
        }
        assertEquals("one size: $sizes", 1, sizes.map { it.second }.distinct().size)
    }

    @Test
    fun `More's dots - Activity's number on them unless the bell beside them has it, nothing without More, before the avatar`() {
        var opened = 0
        var counted by mutableStateOf(true)
        var entry by mutableStateOf<MoreEntry?>(MoreEntry(3, "More, Activity, 3 need you") { opened++ })
        page {
            CompositionLocalProvider(LocalMoreEntry provides entry, LocalAccountEntry provides AccountEntry("TS", "Test") {}) {
                Row { AccountButton(counted) }
            }
        }
        compose.onNodeWithContentDescription("More, Activity, 3 need you").performClick()
        compose.waitForIdle()
        assertEquals(1, opened)
        val dots = compose.onNodeWithContentDescription("More, Activity, 3 need you").getBoundsInRoot()
        val avatar = compose.onNodeWithContentDescription(words().getString(R.string.v2_account_named, "Test")).getBoundsInRoot()
        assertTrue("the dots before the avatar", dots.right <= avatar.left)
        counted = false
        compose.waitForIdle()
        compose.onNodeWithContentDescription("More").assertExists()
        assertEquals(0, compose.onAllNodes(hasContentDescription("3 need you", substring = true)).fetchSemanticsNodes().size)
        entry = null
        compose.waitForIdle()
        assertEquals(0, compose.onAllNodes(hasContentDescription("More")).fetchSemanticsNodes().size)
        compose.onNodeWithContentDescription(words().getString(R.string.v2_account_named, "Test")).assertExists()
    }

    @Test
    fun `in the app the flag puts More's dots on the main screens, opening the tabs not on the bar, and none without it`() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01K001")))))
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data": [], "unread_count": 0}"""))
        runBlocking { app.graph.library.refresh() }
        val v2 = mapOf("ui_v2.shell" to true, "ui_v2.library" to true, "ui_v2.live" to true, "ui_v2.ask" to true)
        var flags by mutableStateOf(UiFlags(v2 + (BottomBar.FLAG to true)))
        val classic = ClassicScreens(
            home = { Text("Classic activity") },
            library = { Text("Classic library") },
            live = { Text("Classic live") },
            ask = { Text("Classic projects") },
            settings = { Text("Classic settings") },
            upgrade = {},
            liveEntry = { _, _ -> }
        )
        show { EchoV2Shell(vm, flags, darkTheme = false, classic = classic, onSwitchToClassic = {}, language = EchoLanguage.English) }
        val r = words()
        val more = r.getString(R.string.v2_bar_more)
        pumpUntil("More's dots") { compose.onAllNodes(hasContentDescription(more)).fetchSemanticsNodes().isNotEmpty() }
        compose.onNodeWithText(r.getString(R.string.v2_nav_projects)).performClick()
        pumpUntil("the dots on Projects too") {
            compose.onAllNodes(hasContentDescription(more)).fetchSemanticsNodes().isNotEmpty()
        }
        compose.onNodeWithContentDescription(more).performClick()
        // The sheet, titled More, lists Activity (not on today's bar); Edit bottom bar comes with the new Settings only.
        val activity = r.getString(R.string.v2_nav_activity)
        pumpUntil("More's sheet") {
            compose.onAllNodesWithText(more).fetchSemanticsNodes().isNotEmpty() &&
                compose.onAllNodesWithText(activity).fetchSemanticsNodes().isNotEmpty()
        }
        compose.onNodeWithText(activity).performClick()
        pumpUntil("Activity open, the sheet gone") {
            compose.onAllNodesWithText(more).fetchSemanticsNodes().isEmpty() &&
                compose.onAllNodesWithText(r.getString(R.string.v2_act_title)).fetchSemanticsNodes().isNotEmpty()
        }
        flags = UiFlags(v2)
        pumpUntil("no dots without the flag") {
            compose.onAllNodes(hasContentDescription(more)).fetchSemanticsNodes().isEmpty()
        }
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

    @Test
    fun `a dropped row stays where it was let go while the bar's own order is still on its way`() {
        // The bar's own order, as the account keeps it: it changes only when the test says so, well after the drop.
        var kept by mutableStateOf(BottomBar.DEFAULT)
        page { Column { BottomBarChoices(kept) { chosen += it } } }
        val r = words()
        fun row(name: String, place: Int) = compose.onNode(hasContentDescription(r.getString(R.string.v2_bar_place, name, place, 4)))
        row("Library", 1).performTouchInput {
            // Library's handle, at the row's start, two rows down (past the touch slop).
            down(Offset((EchoTokens.Space.s4 + EchoTokens.Layout.controlTouchMin / 2).toPx(), centerY))
            val distance = 2.25f * height + viewConfiguration.touchSlop
            repeat(10) { moveBy(Offset(0f, distance / 10)) }
            // A moment held there, as a finger does, so the rows have made room before the drop.
            advanceEventTime(100)
            up()
        }
        compose.waitForIdle()
        val moved = listOf("projects", "live", "library", "ask")
        assertEquals(listOf(moved), chosen)
        // Before the bar's order changes: the rows already in the new order, none back in its old place.
        val stillFirst = hasContentDescription(r.getString(R.string.v2_bar_place, "Library", 1, 4))
        assertTrue("Library no longer first", compose.onAllNodes(stillFirst).fetchSemanticsNodes().isEmpty())
        val projects = row("Projects", 1).getBoundsInRoot().top
        val library = row("Library", 3).getBoundsInRoot().top
        val ask = row("Ask", 4).getBoundsInRoot().top
        assertTrue("Projects, then Library, then Ask: $projects, $library, $ask", projects < library && library < ask)
        // The bar's order comes back the same: nothing moves and nothing is chosen again.
        kept = moved
        compose.waitForIdle()
        assertEquals(library, row("Library", 3).getBoundsInRoot().top)
        assertEquals(listOf(moved), chosen)
    }

    @Test
    fun `Settings search finds Bottom bar in Appearance only with the flag, and its result opens Appearance at the row`() {
        val en = words()
        val ur = words(EchoLanguage.Urdu)
        val on = UiFlags(mapOf(BottomBar.FLAG to true))
        val id = "appearance.bottom_bar"
        assertEquals(BottomBar.FLAG, SettingsIndex.flagged[id])
        for (word in listOf("bottom", "tabs", "navigation", "reorder")) {
            assertTrue(word, SettingsSearch.search(en, word, isOn = on::isOn).any { it.item.id == id })
            assertTrue("$word without the flag", SettingsSearch.search(en, word).none { it.item.id == id })
            assertTrue("$word with the flag off", SettingsSearch.search(en, word, isOn = UiFlags.Off::isOn).none { it.item.id == id })
        }
        assertEquals("Appearance", SettingsSearch.search(en, "tabs", isOn = on::isOn).first { it.item.id == id }.path)
        // In Urdu by the page's own title; never on the classic screens, which have no such row.
        val urdu = ur.getString(R.string.v2_bar_title)
        assertTrue(SettingsSearch.search(ur, urdu, isOn = on::isOn).any { it.item.id == id && it.title == urdu })
        assertTrue(SettingsIndex.search("bottom bar").none { it.item.id == id })
        var flags by mutableStateOf(UiFlags.Off)
        var opened: Pair<String, String?>? = null
        page {
            V2SettingsRoot(AppSettings(), ProfileState.Loading, true, {}, {}, { p, h -> opened = p to h }, {}, {}, flags = flags)
        }
        val title = en.getString(R.string.v2_bar_title)
        compose.onNodeWithText(en.getString(R.string.v2_set_search_settings)).performTextInput("tabs")
        compose.waitForIdle()
        assertTrue("no result without the flag", compose.onAllNodesWithText(title).fetchSemanticsNodes().isEmpty())
        flags = on
        compose.waitForIdle()
        compose.onNodeWithText(title).performClick()
        compose.waitForIdle()
        assertEquals("appearance" to id, opened)
    }
}
