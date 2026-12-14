package com.echoledger.mobile.ui

import androidx.compose.foundation.layout.Row
import androidx.compose.runtime.collectAsState
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.core.ReadyChip
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.SearchHitDto
import com.echoledger.mobile.data.SearchItemDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.simulateScreenLock
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * P-031: the classic controls a finger is meant to hit take at least 48 dp each way, their drawn size unchanged: the
 * Calls: Ready chip, the After share and Record from radio rows, the caption style's chips and colour swatches, a
 * transcript search hit, the filter chip (Library, languages, the player's speed), and the radio rows of After each call,
 * When to ask, Skip calls shorter than, Undecided calls and Lock after. What is checked is what each lays out, the
 * space a touch reaches it in (as RecordingPlayerTargetsTest checks the player's speed chip).
 */
class ClassicTouchTargetsTest : ScreenTest() {
    private fun SemanticsNode.words(): String = config.getOrNull(SemanticsProperties.ContentDescription)?.joinToString()
        ?: config.getOrNull(SemanticsProperties.Text)?.joinToString { it.text } ?: "?"

    /** Every node [nodes] lays out at least 48 dp high and wide; each one short of it is named in the failure. */
    private fun allAtLeast48(what: String, nodes: List<SemanticsNode>) {
        assertTrue("$what: nothing found", nodes.isNotEmpty())
        val small = nodes.mapNotNull { node ->
            val info = node.layoutInfo
            with(info.density) {
                val w = info.width.toDp()
                val h = info.height.toDp()
                if (w < 48.dp || h < 48.dp) "\"${node.words()}\" ${w.value.toInt()}x${h.value.toInt()} dp" else null
            }
        }
        assertTrue("$what under 48 dp: $small", small.isEmpty())
    }

    @Test
    fun theCallsReadyChipIsA48dpTarget() {
        show { ReadyChipView(ReadyChip.READY, onClick = {}) }
        allAtLeast48("the Calls: Ready chip", listOf(compose.onNodeWithContentDescription(ReadyChip.READY.text).fetchSemanticsNode()))
    }

    @Test
    fun afterShareRowsAre48dp() {
        show { AfterShareSection(vm, vm.settings.collectAsState().value) }
        allAtLeast48("After share's rows", compose.onAllNodes(isSelectable()).fetchSemanticsNodes())
    }

    @Test
    fun recordFromRowsAre48dp() {
        show { CaptureHealthSection(vm, vm.settings.collectAsState().value, helperConnected = false, recording = true, onSetup = {}) }
        allAtLeast48("Record from's rows", compose.onAllNodes(isSelectable()).fetchSemanticsNodes())
    }

    @Test
    fun captionStyleChipsAndColourSwatchesAre48dpTargets() {
        show { CaptionStyleSection(vm, vm.settings.collectAsState().value) }
        allAtLeast48("the caption style's chips and swatches", compose.onAllNodes(isSelectable() or hasClickAction()).fetchSemanticsNodes())
    }

    @Test
    fun aTranscriptSearchHitIsA48dpRow() {
        val session = ApiJson.decodeFromString(LibraryItem.serializer(), ServerFixtures.libraryItem("01JA", title = "Bilal Traders"))
        val hit = SearchHitDto(transcriptId = "t1", startMs = 61_000, speaker = "Client", snippet = "the June invoice")
        show { SearchResultsSection(listOf(SearchItemDto(session, listOf(hit), 1)), onOpen = { _, _ -> }) }
        val hits = compose.onAllNodes(hasClickAction() and hasText("June invoice", substring = true)).fetchSemanticsNodes()
        allAtLeast48("a search hit", hits)
    }

    @Test
    fun filterChipsAre48dpTargets() {
        show {
            Row {
                com.echoledger.mobile.ui.design.EchoFilterChip("All", active = true, onClick = {})
                com.echoledger.mobile.ui.design.EchoFilterChip("Calls", active = false, onClick = {}, count = 0)
                com.echoledger.mobile.ui.design.EchoFilterChip("Tags", active = true, onClick = {}, count = 2)
            }
        }
        allAtLeast48("the filter chips", compose.onAllNodes(hasClickAction()).fetchSemanticsNodes())
    }

    @Test
    fun afterEachCallSkipAndUndecidedRowsAre48dp() {
        show { DecisionTimeoutSection(vm, vm.settings.collectAsState().value) }
        allAtLeast48("the call choice and skip rows", compose.onAllNodes(isSelectable()).fetchSemanticsNodes())
    }

    @Test
    fun lockAfterRowsAre48dp() {
        app.simulateScreenLock(true)
        show { AppLockSection(vm, vm.settings.collectAsState().value.copy(appLockEnabled = true)) }
        allAtLeast48("Lock after's rows", compose.onAllNodes(isSelectable()).fetchSemanticsNodes())
    }
}
