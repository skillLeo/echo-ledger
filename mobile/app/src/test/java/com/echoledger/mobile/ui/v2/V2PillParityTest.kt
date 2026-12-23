package com.echoledger.mobile.ui.v2

import android.app.Application
import androidx.compose.foundation.layout.Column
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.recording.PillEffect
import com.echoledger.mobile.recording.PillEvent
import com.echoledger.mobile.recording.PillMachine
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.ui.v2.live.V2PillMenu
import com.echoledger.mobile.ui.v2.live.V2RecordingPill
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * The new design's recording pill does all that classic's does, through the real PillMachine (parity.csv PH-OTH-032),
 * in its one layout (PILL-08): a tap opens it; its buttons Pause and Resume, Stop (on a second tap) and Captions; its
 * More menu the language, Stop and delete with Undo, Shrink to a dot (a tap opens the pill again), Hide controls and
 * Hide EchoLedger windows. The More menu is drawn under the pill here, as its own window puts it beside the pill.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi", application = Application::class)
class V2PillParityTest {
    @get:Rule
    val compose = createComposeRule()

    private var state by mutableStateOf(PillState(elapsedMs = 134_000, language = "UR", source = "whatsapp", inCall = true, call = true))
    private val effects = mutableListOf<PillEffect>()

    @After
    fun showWindows() = ShareGuard.setHidden(false)

    private fun show() = compose.setContent {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            val send: (PillEvent) -> Unit = { e ->
                val (next, more) = PillMachine.reduce(state, e)
                state = next
                effects += more
            }
            Column {
                V2RecordingPill(state, nowMs = 1_000, title = "Omar Khan", onEvent = send)
                if (state.more && state.mode == PillState.Mode.MENU) V2PillMenu(state, send)
            }
        }
    }

    private fun press(words: String) {
        compose.onNodeWithText(words).performClick()
        compose.waitForIdle()
    }

    private fun button(name: String) {
        compose.onNodeWithContentDescription(name).performClick()
        compose.waitForIdle()
    }

    private fun openControls() {
        compose.onNodeWithContentDescription("Recording 2:14. Tap for the controls.").performClick()
        compose.waitForIdle()
        assertEquals(PillState.Mode.MENU, state.mode)
    }

    private fun more() {
        if (state.mode != PillState.Mode.MENU) openControls()
        button("More")
        assertTrue(state.more)
    }

    @Test
    fun theButtonsCaptionPauseAndStopOnTheSecondTapAndMoreChangesTheLanguage() {
        show()
        openControls()
        button("Show captions")
        assertTrue(state.captions)
        compose.onNodeWithContentDescription("Hide captions").assertExists()
        button("Pause recording")
        assertTrue(state.paused)
        compose.onNodeWithText("Paused").assertExists()
        button("Resume recording")
        assertTrue(!state.paused)
        more()
        press("Language: UR")
        button("Stop and save")
        compose.onNodeWithText("Tap again to stop").assertExists()
        assertTrue(PillEffect.Stop !in effects)
        button("Tap again to stop")
        assertEquals(
            listOf(PillEffect.ShowCaptions, PillEffect.Pause, PillEffect.Resume, PillEffect.NextLanguage, PillEffect.Stop),
            effects
        )
        assertEquals(PillState.Mode.HIDDEN, state.mode)
    }

    @Test
    fun stopAndDeleteAsksFirstThenCountsDownWithUndo() {
        show()
        more()
        // It asks first: Keep recording keeps it, and nothing is deleted.
        press("Stop and delete")
        assertTrue(!state.discarding)
        press("Keep recording")
        assertTrue(!state.discarding)
        press("Stop and delete")
        compose.onNodeWithText("Stop recording and delete it?").assertExists()
        press("Stop and delete")
        assertTrue(state.discarding)
        compose.onNodeWithText("Undo", substring = true).performClick()
        compose.waitForIdle()
        assertTrue(!state.discarding)
    }

    @Test
    fun shrinkToADotThenATapOpensTheControlsAgain() {
        show()
        more()
        press("Shrink to a dot")
        assertEquals(PillState.Mode.DOT, state.mode)
        compose.onAllNodesWithText("Hide controls").fetchSemanticsNodes().let { assertTrue(it.isEmpty()) }
        openControls()
    }

    @Test
    fun hideControlsLeavesNothingAndHideWindowsTurnsEveryWindowIntoADot() {
        show()
        more()
        press("Hide EchoLedger windows")
        assertTrue("the windows are hidden", ShareGuard.hiddenByUser.value)
        assertTrue("and their words with them", !ShareGuard.textVisible.value)
        assertEquals(PillState.Mode.PILL, state.mode)
        more()
        press("Hide controls")
        assertEquals(PillState.Mode.HIDDEN, state.mode)
        compose.onAllNodesWithText("2:14", substring = true).fetchSemanticsNodes().let { assertTrue(it.isEmpty()) }
    }
}
