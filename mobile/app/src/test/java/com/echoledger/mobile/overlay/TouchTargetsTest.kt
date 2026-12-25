package com.echoledger.mobile.overlay

import androidx.compose.foundation.layout.Column
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertHeightIsEqualTo
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.calls.CallChoice
import com.echoledger.mobile.recording.PillEvent
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.live.CallCardScreen
import com.echoledger.mobile.ui.v2.live.CallChoiceCard
import com.echoledger.mobile.ui.v2.live.V2PillMenu
import com.echoledger.mobile.ui.v2.live.V2RecordingPill
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Every button of the floating windows is a 48 dp target (the recording controls were 44 dp, the after-call card's
 * buttons 40 dp and its Undo about 36 dp), and Discard sits last, away from Stop.
 */
class TouchTargetsTest : ScreenTest() {
    private fun SemanticsNode.dp(px: Float): Float = px / layoutInfo.density.density

    /** Every clickable node on screen is at least 48 × 48 dp. */
    private fun assertAllButtonsAtLeast48(where: String) {
        val nodes = compose.onAllNodes(hasClickAction()).fetchSemanticsNodes()
        assertTrue("$where has buttons", nodes.isNotEmpty())
        for (node in nodes) {
            val w = node.dp(node.size.width.toFloat())
            val h = node.dp(node.size.height.toFloat())
            assertTrue("$where: a button is ${w}x$h dp: ${node.config}", w >= 47.5f && h >= 47.5f)
        }
    }

    @Test
    fun `the classic toolbar's buttons are 48 dp`() {
        show { PillToolbar(PillState(mode = PillState.Mode.MENU, elapsedMs = 134_000)) }
        assertAllButtonsAtLeast48("toolbar")
    }

    /** A small phone, or a larger display size: no button is squeezed, the last ones stand under the others. */
    @Test
    @Config(qualifiers = "w320dp-h640dp")
    fun `the classic toolbar's buttons are 48 dp on a screen narrower than their row`() {
        show { PillToolbar(PillState(mode = PillState.Mode.MENU, elapsedMs = 134_000)) }
        assertAllButtonsAtLeast48("toolbar")
        val stop = compose.onNodeWithContentDescription("Stop").fetchSemanticsNode().boundsInRoot
        val delete = compose.onNodeWithContentDescription("Stop and delete").fetchSemanticsNode().boundsInRoot
        assertTrue("under Stop's row", delete.top >= stop.bottom - 0.5f)
    }

    /** A long line of words goes on in the next line: the toolbar stays as wide as its buttons. Words as wide as on a phone. */
    @Test
    @GraphicsMode(GraphicsMode.Mode.NATIVE)
    @Config(qualifiers = "w800dp-h1280dp")
    fun `a long warning does not make the classic toolbar wider than its buttons`() {
        val warning = "Storage is almost full: this recording stops by itself in about 12 minutes, free some space to go on"
        show { PillToolbar(PillState(mode = PillState.Mode.MENU, elapsedMs = 134_000, warning = warning)) }
        val captions = compose.onNodeWithContentDescription("Show captions").fetchSemanticsNode().boundsInRoot
        val delete = compose.onNodeWithContentDescription("Stop and delete").fetchSemanticsNode().boundsInRoot
        val words = compose.onNodeWithText(warning).fetchSemanticsNode().boundsInRoot
        assertEquals("one row", captions.top, delete.top, 0.5f)
        assertEquals("seven buttons side by side", 7 * 48 * compose.density.density, delete.right - captions.left, 2f)
        assertTrue("the words stay over the buttons: $words", words.left >= captions.left && words.right <= delete.right + 0.5f)
    }

    @Test
    fun `the classic toolbar's call choices are 48 dp`() {
        show { PillToolbar(PillState(mode = PillState.Mode.MENU, elapsedMs = 134_000, call = true, choice = "audio")) }
        assertAllButtonsAtLeast48("call toolbar")
    }

    @Test
    fun `Stop and delete is the toolbar's last button, three buttons away from Stop, and asks in the same words`() {
        val events = mutableListOf<PillEvent>()
        show { PillToolbar(PillState(mode = PillState.Mode.MENU, elapsedMs = 134_000), onEvent = { events += it }) }
        fun box(name: String) = compose.onNodeWithContentDescription(name).fetchSemanticsNode().boundsInRoot
        val discard = box("Stop and delete")
        val stop = box("Stop")
        for (other in listOf("Show captions", "Pause", "Stop", "Shrink to a dot", "Hide controls (keeps recording)", HIDE_WINDOWS)) {
            assertTrue("Discard comes after $other", discard.left >= box(other).right - 0.5f)
        }
        val node = compose.onNodeWithContentDescription("Stop and delete").fetchSemanticsNode()
        assertTrue("three 48 dp buttons between Stop and Discard", node.dp(discard.left - stop.right) >= 3 * 48f - 0.5f)
        // It asks first: Stop and delete deletes, Keep recording doesn't.
        compose.onNodeWithContentDescription("Stop and delete").performClick()
        assertTrue(events.isEmpty())
        compose.onNodeWithText("Stop and delete").performClick()
        assertTrue(events.single() is PillEvent.DiscardNow)
    }

    /** P-032 on a call: Stop and delete is not next to Stop, but the toolbar's last line, under the buttons past a gap. */
    @Test
    fun `a call's Stop and delete is the toolbar's last line, apart from Stop`() {
        val events = mutableListOf<PillEvent>()
        show { PillToolbar(PillState(mode = PillState.Mode.MENU, elapsedMs = 134_000, call = true), onEvent = { events += it }) }
        val stop = compose.onNodeWithContentDescription("Stop").fetchSemanticsNode()
        val delete = compose.onNodeWithText("Stop and delete").fetchSemanticsNode()
        val buttons = listOf("Show captions", "Pause", "Stop", "Shrink to a dot", "Hide controls (keeps recording)", HIDE_WINDOWS)
            .map { compose.onNodeWithContentDescription(it).fetchSemanticsNode().boundsInRoot }
        val choices = listOf("Transcribe this call", "Save audio only").map { compose.onNodeWithText(it).fetchSemanticsNode().boundsInRoot }
        for (other in buttons + choices) {
            assertTrue("Stop and delete is under everything else: $other", delete.boundsInRoot.top >= other.bottom - 0.5f)
        }
        assertTrue(
            "a gap of at least ${STOP_DELETE_GAP.value} dp between Stop and it",
            stop.dp(delete.boundsInRoot.top - stop.boundsInRoot.bottom) >= STOP_DELETE_GAP.value - 0.5f
        )
        compose.onNodeWithText("Stop and delete").performClick()
        assertTrue("it asks first", events.isEmpty())
        compose.onNodeWithText("Stop and delete").performClick()
        assertTrue(events.single() is PillEvent.DiscardNow)
    }

    @Test
    fun `the collapsed classic pill and its Undo are 48 dp high`() {
        val events = mutableListOf<PillEvent>()
        val now = System.currentTimeMillis()
        show {
            Column {
                PillView(PillState(elapsedMs = 134_000))
                PillView(PillState(elapsedMs = 134_000, discardAtMs = now + 5_000), onEvent = { events += it })
            }
        }
        compose.onAllNodesWithContentDescription("Tap for the controls", substring = true, useUnmergedTree = true)
            .assertCountEquals(2)
            .apply { (0..1).forEach { get(it).assertHeightIsEqualTo(48.dp) } }
        compose.onNodeWithText("Undo", substring = true).assertHeightIsEqualTo(48.dp).performClick()
        assertEquals(listOf<PillEvent>(PillEvent.Undo), events)
    }

    @Test
    fun `the pill's buttons and menu lines are 48 dp`() {
        val state = PillState(mode = PillState.Mode.MENU, elapsedMs = 134_000, source = "whatsapp", inCall = true, call = true)
        show {
            EchoV2Theme {
                Column {
                    V2RecordingPill(state, nowMs = 0, title = "Omar Khan", onEvent = {})
                    V2PillMenu(state.copy(more = true), {})
                }
            }
        }
        assertAllButtonsAtLeast48("pill and its menu")
    }

    @Test
    fun `the after-call card's buttons are 48 dp, Undo too`() {
        val screens = listOf(
            CallCardScreen.Ask("Omar Khan", 44_000, "whatsapp"),
            CallCardScreen.Ask("Omar Khan", 44_000, "whatsapp", always = CallChoice.Pick.TRANSCRIBE),
            CallCardScreen.Done(CallChoice.Pick.AUDIO),
            CallCardScreen.Done(CallChoice.Pick.DELETE),
            CallCardScreen.Grouped(2)
        )
        var shown by mutableStateOf<CallCardScreen>(screens.first())
        show { EchoV2Theme { CallChoiceCard(shown, {}, {}, {}, {}, still = true) } }
        for (screen in screens) {
            shown = screen
            compose.waitForIdle()
            assertAllButtonsAtLeast48("card $screen")
            if (screen is CallCardScreen.Done) compose.onNodeWithText("Undo").assertHeightIsAtLeast(48.dp)
        }
    }
}
