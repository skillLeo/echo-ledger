package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.size
import androidx.compose.material3.Text
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.getBoundsInRoot
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.R
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoBottomBar
import com.echoledger.mobile.ui.v2.shell.BottomBar
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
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
 * The person's bottom bar in the app (2.0.0-cg, behind `sidebar_custom`): Record in the middle in Urdu too, Activity's
 * number on its tab or on More's dots (never twice, red when something failed), More's sheet closing when a page opens
 * over the main screens, the first tab when Library is off the bar, and More's dots over a classic main screen.
 */
class BottomBarShellTest : ScreenTest() {
    private val v2 = mapOf("ui_v2.shell" to true, "ui_v2.library" to true, "ui_v2.live" to true, "ui_v2.ask" to true)
    private val classic = ClassicScreens(
        home = { Text("Classic activity") },
        library = { Text("Classic library") },
        live = { Text("Classic live") },
        ask = { Text("Classic projects") },
        settings = { Text("Classic settings") },
        upgrade = {},
        liveEntry = { _, _ -> }
    )
    private val r get() = V2Testing.resources(EchoLanguage.English)
    private val more get() = r.getString(R.string.v2_bar_more)

    /** Paired, a Library of one, Activity with [count] needing the person ([tone] "danger": something failed). */
    private fun serve(count: Int = 0, tone: String = "accent") {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01K001")))))
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data": [], "unread_count": $count}"""))
        server.on("GET", "/api/badge", FakeServer.json(200, """{"count": $count, "label": "$count", "tone": "$tone"}"""))
        runBlocking { app.graph.library.refresh() }
        if (count > 0) {
            vm.refreshBadge()
            pumpUntil("Activity's number") { vm.badge.value?.badge?.count == count }
        }
    }

    private fun shell(flags: UiFlags) = show {
        EchoV2Shell(vm, flags, darkTheme = false, classic = classic, onSwitchToClassic = {}, language = EchoLanguage.English)
    }

    /** The account's tabs as kept here (never a blocking write: the shell's own go on the main thread too). */
    private fun tabs(vararg ids: String) {
        vm.updateSettings { it.copy(phoneTabs = ids.toList()) }
        pumpUntil("the tabs ${ids.toList()}") { vm.settings.value.phoneTabs == ids.toList() }
    }

    private fun described(text: String) = compose.onAllNodes(hasContentDescription(text)).fetchSemanticsNodes()

    /** Whether the bar's tab named [label] is lit. */
    private fun lit(label: String) = compose.onAllNodes(isSelectable() and hasText(label)).fetchSemanticsNodes().any { node ->
        node.config.getOrNull(SemanticsProperties.Selected) == true
    }

    @Test
    fun `in Urdu, right to left, Record stays in the middle with 4, 3 and 1 tabs, the first tab at the right`() {
        var count by mutableIntStateOf(4)
        val all = listOf(V2Tab.Library, V2Tab.Projects, V2Tab.Live, V2Tab.Ask)
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.Urdu) {
                val words = barWords()
                EchoBottomBar(
                    destinations = all.take(count).map { barDestination(it, words) },
                    selectedKey = V2Tab.Library.name,
                    onSelect = {},
                    centreAt = (count + 1) / 2,
                    insets = false,
                    centre = { Box(Modifier.size(EchoTokens.Space.s48).testTag("record")) }
                )
            }
        }
        for (n in listOf(4, 3, 1)) {
            count = n
            compose.waitForIdle()
            val bar = compose.onRoot().getBoundsInRoot()
            val record = compose.onNodeWithTag("record").getBoundsInRoot()
            val middle = (bar.left + bar.right) / 2
            assertTrue("$n tabs: Record at ${record.left}..${record.right}", abs(((record.left + record.right) / 2 - middle).value) < 1f)
            val first = compose.onAllNodes(isSelectable()).fetchSemanticsNodes().first { node ->
                node.config.getOrNull(SemanticsProperties.Selected) == true
            }
            val recordPx = compose.onNodeWithTag("record").fetchSemanticsNode().boundsInRoot
            assertTrue("$n tabs: Library, the first, is right of Record", first.boundsInRoot.left >= recordPx.right)
        }
    }

    @Test
    fun `Activity's number is on More's dots while Activity is off the bar, on its tab while on it, never on a bell beside it`() {
        serve(count = 3)
        shell(UiFlags(v2 + (BottomBar.FLAG to true)))
        val counted = "More, Activity, 3 need you"
        val bell = "Activity, 3 need you"
        // Library: the bell has the number, so the dots beside it don't.
        pumpUntil("the bell on Library") { described(bell).isNotEmpty() }
        assertTrue("the dots plain beside the bell", described(counted).isEmpty() && described(more).isNotEmpty())
        // Projects: no bell, the dots have it.
        compose.onNodeWithText(r.getString(R.string.v2_nav_projects)).performClick()
        pumpUntil("the dots counted on Projects") { described(counted).isNotEmpty() }
        // Activity put on the bar: the number moves onto its tab, off the dots, and Library has no bell.
        tabs("library", "activity", "ask")
        pumpUntil("Activity's tab counted") {
            compose.onAllNodes(isSelectable() and hasContentDescription(bell)).fetchSemanticsNodes().isNotEmpty()
        }
        assertTrue("the dots plain", described(counted).isEmpty())
        compose.onNode(isSelectable() and hasText(r.getString(R.string.v2_library))).performClick()
        pumpUntil("Library open") { lit(r.getString(R.string.v2_library)) }
        compose.waitForIdle()
        assertEquals(
            "one number only: the tab's (no bell on Library)",
            1,
            compose.onAllNodes(hasContentDescription(bell, substring = true)).fetchSemanticsNodes().size
        )
    }

    @Test
    fun `when something failed the dots say so, as the bell does`() {
        serve(count = 2, tone = "danger")
        shell(UiFlags(v2 + (BottomBar.FLAG to true)))
        pumpUntil("Library") { described(more).isNotEmpty() }
        compose.onNodeWithText(r.getString(R.string.v2_nav_projects)).performClick()
        pumpUntil("the dots say it failed") { described("More, Activity, 2 need you, something failed").isNotEmpty() }
    }

    @Test
    fun `More's sheet closes when a page opens over the main screens, and is gone on the way back`() {
        serve()
        var openActivity by mutableIntStateOf(0)
        show {
            EchoV2Shell(
                vm,
                UiFlags(v2 + (BottomBar.FLAG to true)),
                darkTheme = false,
                classic = classic,
                onSwitchToClassic = {},
                language = EchoLanguage.English,
                openActivity = openActivity
            )
        }
        pumpUntil("More's dots") { described(more).isNotEmpty() }
        compose.onNodeWithContentDescription(more).performClick()
        val activity = r.getString(R.string.v2_nav_activity)
        pumpUntil("More's sheet") { compose.onAllNodesWithText(activity).fetchSemanticsNodes().isNotEmpty() }
        // A notification opens Activity over the main screens.
        openActivity = 1
        val back = r.getString(R.string.v2_back)
        pumpUntil("Activity's page, with Back") { described(back).isNotEmpty() }
        compose.onNodeWithContentDescription(back).performClick()
        pumpUntil("back on the main screens") { described(more).isNotEmpty() }
        compose.waitForIdle()
        assertTrue("no sheet again", compose.onAllNodes(hasText(more)).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun `with Library off the bar the app opens on the bar's first tab`() {
        serve()
        tabs("ask", "projects")
        shell(UiFlags(v2 + (BottomBar.FLAG to true)))
        pumpUntil("Ask lit") { lit(r.getString(R.string.v2_ask)) }
        compose.onNode(isSelectable() and hasText(r.getString(R.string.v2_ask))).assertIsSelected()
    }

    @Test
    fun `a bar that changes while the app is open never moves the person to another tab`() {
        serve()
        shell(UiFlags(v2 + (BottomBar.FLAG to true)))
        pumpUntil("Library lit") { lit(r.getString(R.string.v2_library)) }
        // Library taken off the bar on another phone.
        tabs("ask", "projects")
        pumpUntil("the new bar") {
            compose.onAllNodes(isSelectable() and hasText(r.getString(R.string.v2_library))).fetchSemanticsNodes().isEmpty()
        }
        compose.waitForIdle()
        assertTrue("none lit: still on Library", !lit(r.getString(R.string.v2_ask)) && !lit(r.getString(R.string.v2_nav_projects)))
    }

    @Test
    fun `a classic main screen has More's dots with the flag, and none without`() {
        serve()
        var flags by mutableStateOf(UiFlags(mapOf("ui_v2.shell" to true, "ui_v2.library" to true, BottomBar.FLAG to true)))
        show { EchoV2Shell(vm, flags, darkTheme = false, classic = classic, onSwitchToClassic = {}, language = EchoLanguage.English) }
        pumpUntil("Library") { described(more).isNotEmpty() }
        compose.onNodeWithText(r.getString(R.string.v2_nav_projects)).performClick()
        pumpUntil("classic Projects with the dots") {
            compose.onAllNodesWithText("Classic projects").fetchSemanticsNodes().isNotEmpty() && described(more).isNotEmpty()
        }
        flags = UiFlags(mapOf("ui_v2.shell" to true, "ui_v2.library" to true))
        pumpUntil("no dots without the flag") {
            compose.onAllNodesWithText("Classic projects").fetchSemanticsNodes().isNotEmpty() && described(more).isEmpty()
        }
    }
}
