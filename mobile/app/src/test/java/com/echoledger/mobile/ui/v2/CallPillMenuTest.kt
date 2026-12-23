package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.getValue
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsNotSelected
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.getBoundsInRoot
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.calls.CallChoice.Pick
import com.echoledger.mobile.overlay.PillToolbar
import com.echoledger.mobile.recording.PillEvent
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.live.PILL_DELETE_ASK_TAG
import com.echoledger.mobile.ui.v2.live.V2PillMenu
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * A call's recording pill (the call-choice plan, 2.0.5; PILL-08): its More menu starts with Transcribe this call and
 * Save audio only and ends with Stop and delete (the pill's Discard); a voice note chooses Transcribe or Save audio
 * only too; a plain recording has no choice.
 */
class CallPillMenuTest : ScreenTest() {
    private val events = mutableListOf<PillEvent>()

    @Test
    fun `a call's menu starts with its two choices and ends with Stop and delete`() {
        show { EchoV2Theme { V2PillMenu(PillState(mode = PillState.Mode.MENU, call = true, more = true), { events += it }) } }
        val transcribe = compose.onNodeWithText("Transcribe this call")
        val language = compose.onNodeWithText("Language", substring = true).getBoundsInRoot()
        val delete = compose.onNodeWithText("Stop and delete").getBoundsInRoot()
        assertTrue("first in the menu", transcribe.getBoundsInRoot().top < language.top)
        assertTrue("Stop and delete last", delete.top > language.top)
        transcribe.assertIsNotSelected()
        transcribe.performClick()
        compose.onNodeWithText("Save audio only").performClick()
        // Stop and delete asks first; only its second press deletes.
        compose.onNodeWithText("Stop and delete").performClick()
        assertEquals(2, events.size)
        compose.onNodeWithTag(PILL_DELETE_ASK_TAG).assertExists()
        compose.onNodeWithText("Stop and delete").performClick()
        assertEquals(PillEvent.Choose(Pick.TRANSCRIBE), events[0])
        assertEquals(PillEvent.Choose(Pick.AUDIO), events[1])
        assertTrue(events[2] is PillEvent.DiscardNow)
        // Stop and delete takes Discard's place, so the menu never has both.
        compose.onAllNodesWithText("Discard").assertCountEquals(0)
    }

    @Test
    fun `the call's chosen line is selected for TalkBack, in v2 and in classic`() {
        var v2 by androidx.compose.runtime.mutableStateOf(true)
        show {
            val state = PillState(mode = PillState.Mode.MENU, call = true, choice = Pick.AUDIO.wire, more = true)
            if (v2) EchoV2Theme { V2PillMenu(state, {}) } else PillToolbar(state)
        }
        listOf(true, false).forEach { look ->
            v2 = look
            compose.waitForIdle()
            compose.onNode(hasText("Save audio only") and hasClickAction(), useUnmergedTree = false).assertIsSelected()
            compose.onNode(hasText("Transcribe this call") and hasClickAction(), useUnmergedTree = false).assertIsNotSelected()
        }
    }

    @Test
    fun `a voice note chooses Transcribe or Save audio only, a plain recording has no choice`() {
        var state by androidx.compose.runtime.mutableStateOf(PillState(mode = PillState.Mode.MENU, source = "voice_note", more = true))
        show { EchoV2Theme { V2PillMenu(state, { events += it }) } }
        compose.onAllNodesWithText("Transcribe this call").assertCountEquals(0)
        compose.onNodeWithText("Transcribe").performClick()
        compose.onNodeWithText("Save audio only").performClick()
        assertEquals(listOf<PillEvent>(PillEvent.Choose(Pick.TRANSCRIBE), PillEvent.Choose(Pick.AUDIO)), events)
        state = PillState(mode = PillState.Mode.MENU, source = "other", more = true)
        compose.waitForIdle()
        listOf("Transcribe", "Save audio only").forEach { compose.onAllNodesWithText(it).assertCountEquals(0) }
        compose.onNodeWithText("Stop and delete").performClick()
        compose.onNodeWithText("Stop and delete").performClick()
        assertTrue(events.last() is PillEvent.DiscardNow)
    }

    @Test
    fun `the classic pill offers the same three choices on a call, and Stop and delete asks first`() {
        show { PillToolbar(PillState(mode = PillState.Mode.MENU, call = true), onEvent = { events += it }) }
        compose.onNodeWithText("Transcribe this call").performClick()
        compose.onNodeWithText("Save audio only").performClick()
        compose.onNodeWithText("Stop and delete").performClick()
        assertEquals(2, events.size)
        compose.onNodeWithTag(PILL_DELETE_ASK_TAG).assertExists()
        // Keep recording puts the question away and deletes nothing.
        compose.onNodeWithText("Keep recording").performClick()
        compose.onNodeWithTag(PILL_DELETE_ASK_TAG).assertDoesNotExist()
        assertEquals(2, events.size)
        compose.onNodeWithText("Stop and delete").performClick()
        compose.onNodeWithText("Stop and delete").performClick()
        assertEquals(listOf<PillEvent>(PillEvent.Choose(Pick.TRANSCRIBE), PillEvent.Choose(Pick.AUDIO)), events.take(2))
        assertTrue(events[2] is PillEvent.DiscardNow)
    }
}
