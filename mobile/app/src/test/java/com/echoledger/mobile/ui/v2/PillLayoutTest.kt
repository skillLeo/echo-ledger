package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertHasClickAction
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.click
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performTouchInput
import com.echoledger.mobile.recording.PillEvent
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.live.V2PillMenu
import com.echoledger.mobile.ui.v2.live.V2RecordingPill
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * PILL-08: one pill for every recording. Small, it says the time and who and where ("Muneeb · WhatsApp", "Voice note",
 * "Recording"); open, a call has Pause, Stop, Captions, Take a screenshot and More, a recording without a call has no
 * screenshot, and a voice note only Pause, Stop and More. Its notices, the screenshot count, a button's name on a long
 * press, and the same in Urdu with only names and the time in Latin letters.
 */
class PillLayoutTest : ScreenTest() {
    private var state by mutableStateOf(PillState(elapsedMs = 100_000, source = "whatsapp", inCall = true, call = true, who = "Muneeb"))
    private var language by mutableStateOf(EchoLanguage.English)
    private val events = mutableListOf<PillEvent>()

    private fun draw() = show {
        EchoV2Theme(darkTheme = false, language = language) { V2RecordingPill(state, 0, null, { events += it }) }
    }

    private fun shown(words: String) = compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()

    /** The pill's line says [who], a dot and [where], each its own piece in its own face. */
    private fun says(who: String, where: String): Boolean = compose.onAllNodes(hasText(who) and hasText("·") and hasText(where))
        .fetchSemanticsNodes()
        .isNotEmpty()

    private fun buttons(): List<String> = BUTTONS.filter { compose.onAllNodesWithContentDescription(it).fetchSemanticsNodes().isNotEmpty() }

    @Test
    fun `the small pill says the time and who and where, and has no buttons`() {
        draw()
        assertTrue(shown("1:40"))
        assertTrue(says("Muneeb", "WhatsApp"))
        assertEquals(emptyList<String>(), buttons())
        state = PillState(elapsedMs = 2_000, source = "voice_note")
        compose.waitForIdle()
        assertTrue(shown("0:02"))
        assertTrue(shown("Voice note"))
        state = PillState(elapsedMs = 3_753_000, source = "other")
        compose.waitForIdle()
        assertTrue(shown("1:02:33"))
        assertTrue(shown("Recording"))
        state = PillState(source = "phone_call", who = "Ali", inCall = true)
        compose.waitForIdle()
        assertTrue(says("Ali", "Phone call"))
    }

    @Test
    fun `open, a call has five buttons, a recording four and a voice note three`() {
        state = state.copy(mode = PillState.Mode.MENU)
        draw()
        assertEquals(BUTTONS, buttons())
        state = PillState(mode = PillState.Mode.MENU, source = "other")
        compose.waitForIdle()
        assertEquals(listOf("Pause recording", "Stop and save", "Show captions", "More"), buttons())
        state = PillState(mode = PillState.Mode.MENU, source = "voice_note")
        compose.waitForIdle()
        assertEquals(listOf("Pause recording", "Stop and save", "More"), buttons())
    }

    @Test
    fun `the buttons say their state when paused, with captions on and the menu open`() {
        state = state.copy(mode = PillState.Mode.MENU, paused = true, captions = true, more = true)
        draw()
        compose.onNodeWithContentDescription("Resume recording").assertExists()
        compose.onNodeWithContentDescription("Hide captions").assertIsSelected()
        compose.onNodeWithContentDescription("More").assertIsSelected()
        assertTrue(shown("Paused"))
    }

    @Test
    fun `notices and the screenshot count`() {
        state = state.copy(notice = PillState.Notice.VOICE_NOTE_SAVED)
        draw()
        assertTrue(shown("Voice note saved"))
        state = state.copy(notice = PillState.Notice.SHOT_SAVED, shots = 2)
        compose.waitForIdle()
        assertTrue(shown("Screenshot saved"))
        state = state.copy(notice = null)
        compose.waitForIdle()
        compose.onNodeWithContentDescription("Screenshots taken: 2").assertExists()
        state = state.copy(notice = PillState.Notice.SHOT_FAILED)
        compose.waitForIdle()
        assertTrue(shown("Couldn't take the screenshot"))
    }

    /** A polite live region: TalkBack says it when it changes, after what it is saying. */
    private val polite = SemanticsMatcher.expectValue(SemanticsProperties.LiveRegion, LiveRegionMode.Polite)

    /**
     * TalkBack: the pill's button says the time ("Recording 1:40"); the line it shows is a node of its own, apart from
     * the time that changes every second, so it is read after the button and said, politely, when it changes.
     */
    @Test
    fun `TalkBack says the line the pill shows, and says it when it changes`() {
        val base = state
        draw()
        val button = hasContentDescription("Recording 1:40", substring = true) and hasClickAction()
        compose.onNode(button).assertHasClickAction()
        compose.onNode(button and polite).assertDoesNotExist()
        compose.onNode(hasText("Muneeb") and hasText("WhatsApp") and polite).assertExists()
        val lines = listOf(
            base.copy(paused = true) to "Paused",
            base.copy(held = true) to "On hold",
            base.copy(mode = PillState.Mode.MENU, stopArmedTicks = 0) to "Tap again to stop",
            base.copy(notice = PillState.Notice.SHOT_SAVED) to "Screenshot saved",
            base.copy(notice = PillState.Notice.VOICE_NOTE_SAVED) to "Voice note saved"
        )
        for ((shown, words) in lines) {
            state = shown
            compose.waitForIdle()
            compose.onNode(hasText(words) and polite).assertExists()
            // Never inside the button, which carries the time.
            compose.onNode(hasContentDescription("Recording 1:40", substring = true) and hasText(words)).assertDoesNotExist()
        }
        // Small, a warning shows only as its sign: the sign carries the words. Open, they are under the buttons.
        val warning = "Only your side is being recorded"
        state = base.copy(warning = warning)
        compose.waitForIdle()
        compose.onNode(hasContentDescription(warning) and polite).assertExists()
        state = base.copy(warning = warning, mode = PillState.Mode.MENU)
        compose.waitForIdle()
        compose.onNode(hasText(warning) and polite).assertExists()
        compose.onAllNodes(hasContentDescription(warning)).assertCountEquals(0)
    }

    @Test
    fun `as the menu opens, focus goes to its first line`() {
        val call = state.copy(mode = PillState.Mode.MENU, more = true)
        show { EchoV2Theme(darkTheme = false, language = language) { V2PillMenu(call, {}) } }
        compose.onNodeWithText("Transcribe this call").assertIsFocused()
    }

    @Test
    fun `a recording's menu, which has no choice, gives the focus to Language`() {
        val recording = PillState(mode = PillState.Mode.MENU, more = true)
        show { EchoV2Theme(darkTheme = false, language = language) { V2PillMenu(recording, {}) } }
        compose.onNodeWithText("Language: Auto").assertIsFocused()
    }

    @Test
    fun `a recording being deleted says Deleted, the after-call card's word, in English and Urdu`() {
        state = state.copy(discardAtMs = 5_000)
        show { EchoV2Theme(darkTheme = false, language = language) { V2RecordingPill(state, 1_000, null, {}) } }
        compose.onNodeWithText("Deleted").assertExists()
        compose.onAllNodesWithText("Discarded").assertCountEquals(0)
        language = EchoLanguage.Urdu
        compose.waitForIdle()
        val deleted = V2Testing.resources(EchoLanguage.Urdu).getString(com.echoledger.mobile.R.string.cc_done_deleted)
        assertEquals("the after-call card's Urdu word", "حذف ہو گئی", deleted)
        compose.onNodeWithText(deleted).assertExists()
    }

    @Test
    fun `a long press says the button's name for 2 s, a tap does what it says`() {
        state = state.copy(mode = PillState.Mode.MENU)
        draw()
        compose.mainClock.autoAdvance = false
        compose.onNodeWithContentDescription("Take a screenshot").performTouchInput { longClick() }
        compose.mainClock.advanceTimeBy(100)
        compose.onNodeWithText("Take a screenshot").assertExists()
        assertTrue("a long press does nothing else", events.none { it is PillEvent.CaptureScreen })
        compose.mainClock.advanceTimeBy(2_100)
        compose.mainClock.autoAdvance = true
        compose.waitForIdle()
        compose.onAllNodesWithText("Take a screenshot").assertCountEquals(0)
        assertTrue(says("Muneeb", "WhatsApp"))
        compose.onNodeWithContentDescription("Take a screenshot").performTouchInput { click() }
        compose.waitForIdle()
        assertEquals(PillEvent.CaptureScreen, events.last())
    }

    @Test
    fun `in Urdu the pill and its menu speak Urdu, with only names and the time in Latin letters`() {
        language = EchoLanguage.Urdu
        state = state.copy(mode = PillState.Mode.MENU, who = "منیب", more = true)
        show {
            EchoV2Theme(darkTheme = false, language = language) {
                androidx.compose.foundation.layout.Column {
                    V2RecordingPill(state, 0, null, { events += it })
                    V2PillMenu(state, { events += it })
                }
            }
        }
        assertTrue(says("منیب", "WhatsApp"))
        listOf("ریکارڈنگ روکیں", "بند کریں اور محفوظ کریں", "کیپشنز دکھائیں", "اسکرین شاٹ لیں", "مزید").forEach {
            compose.onNodeWithContentDescription(it).assertExists()
        }
        listOf("اس کال کو ٹرانسکرائب کریں", "صرف آڈیو محفوظ کریں", "بند کریں اور حذف کریں").forEach {
            compose.onNodeWithText(it).assertExists()
        }
        val words = compose.onAllNodes(androidx.compose.ui.test.isRoot()).fetchSemanticsNodes().flatMap { root ->
            fun walk(n: androidx.compose.ui.semantics.SemanticsNode): List<String> =
                n.config.getOrElse(androidx.compose.ui.semantics.SemanticsProperties.Text) { emptyList() }.map { it.text } +
                    n.config.getOrElse(androidx.compose.ui.semantics.SemanticsProperties.ContentDescription) { emptyList() } +
                    n.children.flatMap(::walk)
            walk(root)
        }
        val kept = Regex("WhatsApp|EchoLedger|[0-9:]+")
        val latin = words.map { kept.replace(it, "") }.filter { Regex("[A-Za-z]").containsMatchIn(it) }
        assertEquals("Latin letters left in the Urdu pill", emptyList<String>(), latin)
        state = state.copy(more = false, mode = PillState.Mode.PILL, source = "voice_note", who = null, notice = null)
        compose.waitForIdle()
        assertTrue(shown("وائس نوٹ"))
    }

    private companion object {
        val BUTTONS = listOf("Pause recording", "Stop and save", "Show captions", "Take a screenshot", "More")
    }
}
