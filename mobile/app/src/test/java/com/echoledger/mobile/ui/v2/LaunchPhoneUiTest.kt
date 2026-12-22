package com.echoledger.mobile.ui.v2

import android.view.WindowManager
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.core.AiFeedback
import com.echoledger.mobile.core.RecordingNotice
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.AskAnswerDto
import com.echoledger.mobile.overlay.AssistCardWindow
import com.echoledger.mobile.overlay.ReminderBannerContent
import com.echoledger.mobile.overlay.StartBannerContent
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.ask.AskState
import com.echoledger.mobile.ui.v2.ask.V2AskContent
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.V2AssistCard
import com.echoledger.mobile.ui.v2.components.AnswerVerdict
import com.echoledger.mobile.ui.v2.components.FEEDBACK_TAG
import com.echoledger.mobile.ui.v2.components.REPORT_TAG
import com.echoledger.mobile.ui.v2.live.COACH_TAG
import com.echoledger.mobile.ui.v2.live.LiveEntry
import com.echoledger.mobile.ui.v2.live.NOTICE_TAG
import com.echoledger.mobile.ui.v2.live.RecordingNoticeAsk
import com.echoledger.mobile.ui.v2.live.V2LiveTab
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The launch's phone screens: 👍, 👎 and Report this answer under Ask's answers and on the Live Assist card (Google
 * Play's rule for AI-made content), the coach card and the recording notice on Live, and "Tell them you're recording"
 * as a call recording starts.
 */
class LaunchPhoneUiTest : ScreenTest() {
    private val sent = mutableListOf<AnswerVerdict>()
    private var arrives = AiFeedback.Outcome.Sent

    /** While set, a send waits for it (a thumb on its way). */
    private var gate: kotlinx.coroutines.CompletableDeferred<Unit>? = null

    private fun ask(answer: AskAnswerDto = AskAnswerDto("Bilal agreed to 4,200 cartons by Thursday.")) = show {
        EchoV2Theme(darkTheme = false) {
            V2AskContent(
                projects = emptyList(),
                selectedId = "",
                onSelect = {},
                question = "What did Bilal agree to?",
                onQuestion = {},
                state = AskState.Answer(answer),
                onAsk = {},
                onOpenAt = { _, _ -> },
                everywhere = true,
                onFeedback = { _, verdict ->
                    sent += verdict
                    gate?.await()
                    arrives
                }
            )
        }
    }

    private val selected = SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "Chosen")

    @Test
    fun `a thumb on Ask's answer is sent once, shows as chosen and says thanks`() {
        ask()
        compose.onNodeWithContentDescription("Good answer").performClick()
        pumpUntil("thanks") { compose.onAllNodes(hasText("Thanks for telling us.")).fetchSemanticsNodes().isNotEmpty() }
        assertEquals(listOf(AnswerVerdict(rating = AiFeedback.Rating.Up)), sent)
        compose.onNodeWithContentDescription("Good answer").assert(selected)
        // The same thumb again sends nothing more; the other one changes it.
        compose.onNodeWithContentDescription("Good answer").performClick()
        compose.onNodeWithContentDescription("Bad answer").performClick()
        pumpUntil("down") { sent.size == 2 }
        assertEquals(AiFeedback.Rating.Down, sent.last().rating)
    }

    @Test
    fun `a thumb that didn't arrive is taken back and says so`() {
        arrives = AiFeedback.Outcome.Offline
        ask()
        compose.onNodeWithContentDescription("Bad answer").performClick()
        pumpUntil("failed") {
            compose.onAllNodes(hasText("Couldn't send. Check the connection and try again.")).fetchSemanticsNodes().isNotEmpty()
        }
        compose.onNodeWithContentDescription("Bad answer").assert(SemanticsMatcher.keyNotDefined(SemanticsProperties.StateDescription))
    }

    @Test
    fun `Report this answer asks why, takes an optional note and is sent without leaving the screen`() {
        ask()
        compose.onNode(hasText("Report") and hasClickAction()).performClick()
        compose.onNodeWithTag(REPORT_TAG).assertExists()
        compose.onNodeWithText("Report this answer").assertExists()
        compose.onNodeWithText("We get this answer and your note, and keep them for 90 days.").assertExists()
        // Send waits for a reason.
        compose.onNode(hasText("Send report") and hasClickAction()).assertIsNotEnabled()
        listOf("Wrong", "Harmful", "Offensive", "Other").forEach { compose.onNodeWithText(it).assertExists() }
        compose.onNodeWithText("Harmful").performClick()
        compose.onNode(hasSetTextAction() and hasAnyAncestor(hasTestTag(REPORT_TAG))).performTextInput("It told me to skip the contract.")
        compose.onNode(hasText("Send report") and hasClickAction()).assertIsEnabled().performClick()
        pumpUntil("reported") { compose.onAllNodes(hasText("Thanks. We'll look at this answer.")).fetchSemanticsNodes().isNotEmpty() }
        assertEquals(listOf(AnswerVerdict(reason = AiFeedback.Reason.Harmful, note = "It told me to skip the contract.")), sent)
        compose.onNodeWithTag(REPORT_TAG).assertDoesNotExist()
        assertTrue(
            "reported once: no second Report",
            compose.onAllNodes(hasText("Report") and hasClickAction()).fetchSemanticsNodes().isEmpty()
        )
    }

    @Test
    fun `a report that didn't arrive stays open with what was written`() {
        arrives = AiFeedback.Outcome.Offline
        ask()
        compose.onNode(hasText("Report") and hasClickAction()).performClick()
        compose.onNodeWithText("Wrong").performClick()
        compose.onNode(hasSetTextAction() and hasAnyAncestor(hasTestTag(REPORT_TAG))).performTextInput("Wrong date")
        compose.onNode(hasText("Send report") and hasClickAction()).performClick()
        pumpUntil("failed") {
            compose.onAllNodes(hasText("Couldn't send. Check the connection and try again.")).fetchSemanticsNodes().isNotEmpty()
        }
        compose.onNodeWithTag(REPORT_TAG).assertExists()
        compose.onNodeWithText("Wrong date").assertExists()
        // Cancel closes it.
        compose.onNode(hasText("Cancel") and hasClickAction()).performClick()
        compose.onNodeWithTag(REPORT_TAG).assertDoesNotExist()
    }

    @Test
    fun `Ask without feedback wired shows no thumbs`() {
        show {
            EchoV2Theme(darkTheme = false) {
                V2AskContent(emptyList(), "", {}, "q", {}, AskState.Answer(AskAnswerDto("A")), {}, { _, _ -> }, everywhere = true)
            }
        }
        compose.onNodeWithTag(FEEDBACK_TAG).assertDoesNotExist()
    }

    private val ready = AssistMessage.Ready("01JS", LiveMode.Balanced, listOf(LiveMode.Balanced), resumed = false, meetingType = null)

    private fun start(id: String) = AssistMessage.SuggestionStart(id, null, SuggestionKind.Answer, false, null, LiveMode.Balanced, false)

    @Test
    fun `the Live Assist card offers thumbs and Report under a finished suggestion only, and keeps a report on its suggestion`() {
        var state by mutableStateOf(AssistCard.reduce(listOf(ready, start("s-1"), AssistMessage.Token("s-1", "Yes, 4,200 holds."))))
        val reports = mutableListOf<AiFeedback.Report>()
        val keyboard = mutableListOf<Boolean>()
        show {
            EchoV2Theme(darkTheme = true) {
                V2AssistCard(state, true, {}, {}, {}, onFeedback = {
                    reports += it
                    AiFeedback.Outcome.Sent
                }, onReporting = { keyboard += it })
            }
        }
        // Still being written: nothing to rate yet.
        compose.onNodeWithTag(FEEDBACK_TAG).assertDoesNotExist()
        state = AssistCard.reduce(state, AssistMessage.SuggestionEnd("s-1", EndStatus.Done))
        compose.onNodeWithTag(FEEDBACK_TAG).assertExists()
        compose.onNode(hasText("Report") and hasClickAction()).performClick()
        pumpUntil("the report takes the keyboard") { keyboard.lastOrNull() == true }
        // A newer suggestion takes the card; the open report stays about the one it was opened on.
        state = AssistCard.reduce(
            listOf(start("s-2"), AssistMessage.Token("s-2", "Ask for Thursday."), AssistMessage.SuggestionEnd("s-2", EndStatus.Done)),
            state
        )
        compose.onNodeWithTag(REPORT_TAG).assertExists()
        compose.onNodeWithText("Offensive").performClick()
        compose.onNode(hasText("Send report") and hasClickAction()).performClick()
        pumpUntil("sent") { reports.isNotEmpty() }
        val report = reports.single()
        assertEquals(AiFeedback.Surface.LiveAssist, report.surface)
        assertEquals(AiFeedback.Reason.Offensive, report.reason)
        assertEquals("Yes, 4,200 holds.", report.excerpt)
        pumpUntil("closed") { keyboard.last() == false }
    }

    @Test
    fun `the card's window takes the keyboard only while a report is open`() {
        val usual = com.echoledger.mobile.overlay.FloatingWindow.ASSIST_CARD.flags
        assertTrue(usual and WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE != 0)
        val open = AssistCardWindow.keyboardFlags(usual, on = true)
        assertEquals(0, open and WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE)
        assertTrue("touches outside still reach the call", open and WindowManager.LayoutParams.FLAG_NOT_TOUCH_MODAL != 0)
        assertTrue("and the card hears them, to close the report", open and WindowManager.LayoutParams.FLAG_WATCH_OUTSIDE_TOUCH != 0)
        assertEquals("closed, it no longer watches", 0, usual and WindowManager.LayoutParams.FLAG_WATCH_OUTSIDE_TOUCH)
        assertEquals(usual, AssistCardWindow.keyboardFlags(open, on = false))
    }

    @Test
    fun `Live leads with the coach card while Live Assist is on, and asks the recording notice once`() {
        var assist by mutableStateOf(false)
        val opened = mutableListOf<LiveEntry>()
        val answers = mutableListOf<Boolean>()
        show {
            EchoV2Theme(darkTheme = false) {
                V2LiveTab(
                    liveAssist = assist,
                    liveTranslate = true,
                    onOpen = { opened += it },
                    notice = RecordingNoticeAsk { answers += it }
                )
            }
        }
        compose.onNodeWithTag(COACH_TAG).assertDoesNotExist()
        assist = true
        compose.onNodeWithTag(COACH_TAG).assertExists()
        compose.onNodeWithText("Interview or important meeting coming up?").assertExists()
        compose.onNode(hasText("Get help on this call") and hasClickAction()).performClick()
        assertEquals(listOf(LiveEntry.LiveAssist), opened)

        // The desktop's words, and one main button on the tab.
        compose.onNodeWithText(
            "Get ready for an interview or a client call. Get help while you talk, on a private card hidden from screen share."
        ).assertExists()
        compose.onAllNodes(hasText("Get help on this call") and hasClickAction()).assertCountEquals(1)

        // The recording notice is one switch with one line, on by default; turning it answers, and it stays on the tab.
        compose.onNodeWithTag(NOTICE_TAG).assertExists()
        compose.onNodeWithText("A short reminder as each call recording starts.", substring = true).assertExists()
        compose.onNode(hasText("Remind me to tell them") and isToggleable()).assertIsOn().performClick()
        compose.onNodeWithTag(NOTICE_TAG).assertExists()
        compose.onNode(hasText("Remind me to tell them") and isToggleable()).assertIsOff().performClick()
        assertEquals(listOf(false, true), answers)
        compose.onAllNodesWithText("I'll handle it myself").assertCountEquals(0)
    }

    @Test
    fun `the recording notice reminds by default, is asked once, and never doubles the start banner`() {
        val d = AppSettings()
        assertEquals(RecordingNotice.REMIND, RecordingNotice.of(d))
        assertTrue(RecordingNotice.reminds(d))
        assertTrue(RecordingNotice.asks(d, canRecordCalls = true))
        assertFalse("a build that records no calls never asks", RecordingNotice.asks(d, canRecordCalls = false))
        val handled = RecordingNotice.answer(d, remind = false)
        assertFalse(RecordingNotice.reminds(handled))
        assertFalse(RecordingNotice.asks(handled, canRecordCalls = true))
        assertTrue(RecordingNotice.reminds(RecordingNotice.answer(handled, remind = true)))
        assertTrue("an unknown value reads as the default", RecordingNotice.reminds(d.copy(recordingNotice = "always_send")))

        assertTrue(RecordingNotice.due(d, fromCall = true, connected = true, reminded = false, startBannerDue = false))
        assertFalse("while it rings", RecordingNotice.due(d, fromCall = true, connected = false, reminded = false, startBannerDue = false))
        assertFalse(
            "a recording by hand",
            RecordingNotice.due(d, fromCall = false, connected = true, reminded = false, startBannerDue = false)
        )
        assertFalse("once per call", RecordingNotice.due(d, fromCall = true, connected = true, reminded = true, startBannerDue = false))
        assertFalse(
            "the start banner says it",
            RecordingNotice.due(d, fromCall = true, connected = true, reminded = false, startBannerDue = true)
        )
        assertFalse(RecordingNotice.due(handled, fromCall = true, connected = true, reminded = false, startBannerDue = false))
    }

    @Test
    fun `the start banner and the reminder banner say Tell them you're recording`() {
        var remind by mutableStateOf(false)
        show {
            EchoV2Theme(darkTheme = false) {
                androidx.compose.foundation.layout.Column {
                    StartBannerContent(onDontRecord = {}, remind = remind)
                    if (remind) ReminderBannerContent()
                }
            }
        }
        assertTrue(compose.onAllNodes(hasText("Tell them you're recording")).fetchSemanticsNodes().isEmpty())
        remind = true
        compose.waitForIdle()
        assertEquals(2, compose.onAllNodes(hasText("Tell them you're recording")).fetchSemanticsNodes().size)
        compose.onNode(hasText("Don't record") and hasClickAction()).assertExists()
        assertTrue(compose.onAllNodes(hasTestTag(FEEDBACK_TAG)).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun `a refused send says plainly it wasn't sent, without blaming the connection`() {
        arrives = AiFeedback.Outcome.Failed
        ask()
        compose.onNodeWithContentDescription("Good answer").performClick()
        pumpUntil("not sent") { compose.onAllNodes(hasText("Couldn't send. Try again later.")).fetchSemanticsNodes().isNotEmpty() }
        assertTrue(compose.onAllNodes(hasText("Check the connection", substring = true)).fetchSemanticsNodes().isEmpty())
        compose.onNode(hasText("Report") and hasClickAction()).performClick()
        compose.onNodeWithText("Other").performClick()
        compose.onNode(hasText("Send report") and hasClickAction()).performClick()
        pumpUntil("report not sent") {
            compose.onAllNodes(hasText("Couldn't send. Try again later.") and hasAnyAncestor(hasTestTag(REPORT_TAG)))
                .fetchSemanticsNodes().isNotEmpty()
        }
    }

    @Test
    fun `thumb taps while one is on its way are ignored, so the screen shows what was sent`() {
        val wait = kotlinx.coroutines.CompletableDeferred<Unit>()
        gate = wait
        ask()
        compose.onNodeWithContentDescription("Good answer").performClick()
        compose.onNodeWithContentDescription("Bad answer").performClick()
        compose.onNodeWithContentDescription("Bad answer").performClick()
        compose.waitForIdle()
        assertEquals(listOf(AnswerVerdict(rating = AiFeedback.Rating.Up)), sent)
        compose.onNodeWithContentDescription("Good answer").assert(selected)
        wait.complete(Unit)
        pumpUntil("thanks") { compose.onAllNodes(hasText("Thanks for telling us.")).fetchSemanticsNodes().isNotEmpty() }
        // Now the other thumb goes.
        compose.onNodeWithContentDescription("Bad answer").performClick()
        pumpUntil("down") { sent.size == 2 }
        assertEquals(AiFeedback.Rating.Down, sent.last().rating)
    }

    @Test
    fun `screen readers hear Report this answer on the short button, and the answer alone is announced`() {
        ask()
        compose.onNode(hasText("Report") and hasClickAction()).assert(hasContentDescription("Report this answer"))
        // The answer's text is the live region; the thumbs and Report are not inside it.
        val live = SemanticsMatcher.keyIsDefined(SemanticsProperties.LiveRegion)
        compose.onNode(hasText("Bilal agreed to 4,200 cartons by Thursday.") and live).assertExists()
        assertTrue(compose.onAllNodes(hasTestTag(FEEDBACK_TAG) and hasAnyAncestor(live)).fetchSemanticsNodes().isEmpty())
        assertTrue(compose.onAllNodes(hasContentDescription("Good answer") and hasAnyAncestor(live)).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun `Back or the card losing focus closes an open report on the card`() {
        val state = AssistCard.reduce(
            listOf(ready, start("s-1"), AssistMessage.Token("s-1", "Yes, 4,200 holds."), AssistMessage.SuggestionEnd("s-1", EndStatus.Done))
        )
        var closes by mutableStateOf(0)
        val keyboard = mutableListOf<Boolean>()
        show {
            EchoV2Theme(darkTheme = true) {
                V2AssistCard(state, true, {
                }, {}, {}, onFeedback = { AiFeedback.Outcome.Sent }, onReporting = { keyboard += it }, closeReport = closes)
            }
        }
        compose.onNodeWithTag(REPORT_TAG).assertDoesNotExist()
        compose.onNode(hasText("Report") and hasClickAction()).performClick()
        compose.onNodeWithTag(REPORT_TAG).assertExists()
        closes++
        compose.waitForIdle()
        compose.onNodeWithTag(REPORT_TAG).assertDoesNotExist()
        pumpUntil("keyboard given back") { keyboard.lastOrNull() == false }
        // It opens again as before.
        compose.onNode(hasText("Report") and hasClickAction()).performClick()
        compose.onNodeWithTag(REPORT_TAG).assertExists()
    }

    @Test
    fun `the card window's root turns Back and focus loss into closing the report, only while one is open`() {
        var closed = 0
        val root = com.echoledger.mobile.overlay.ReportKeys(app) { closed++ }
        fun back(action: Int) = android.view.KeyEvent(action, android.view.KeyEvent.KEYCODE_BACK)
        assertFalse("no report: Back is not taken", root.dispatchKeyEvent(back(android.view.KeyEvent.ACTION_UP)))
        root.onWindowFocusChanged(false)
        assertEquals(0, closed)
        root.reportOpen = true
        assertTrue(root.dispatchKeyEvent(back(android.view.KeyEvent.ACTION_DOWN)))
        assertEquals("closes on release", 0, closed)
        assertTrue(root.dispatchKeyEvent(back(android.view.KeyEvent.ACTION_UP)))
        assertEquals(1, closed)
        // Losing focus closes it only after the window had it (the report gave it the keyboard).
        root.onWindowFocusChanged(false)
        assertEquals(1, closed)
        root.onWindowFocusChanged(true)
        root.onWindowFocusChanged(false)
        assertEquals(2, closed)
        root.reportOpen = false
        root.onWindowFocusChanged(true)
        root.onWindowFocusChanged(false)
        assertEquals(2, closed)
    }

    @Test
    fun `a tap on the call app below the card closes an open report, though the card keeps the focus`() {
        var closed = 0
        val root = com.echoledger.mobile.overlay.ReportKeys(app) { closed++ }

        // Android zeroes an outside touch's position when it lands in another app's window.
        fun outside() = android.view.MotionEvent.obtain(0L, 0L, android.view.MotionEvent.ACTION_OUTSIDE, 0f, 0f, 0)
        root.dispatchTouchEvent(outside())
        assertEquals("no report open: nothing to close", 0, closed)
        root.reportOpen = true
        root.onWindowFocusChanged(true)
        assertTrue(root.dispatchTouchEvent(outside()))
        assertEquals("closed by the touch, with no focus change", 1, closed)
        // A touch on the card itself is the card's.
        val inside = android.view.MotionEvent.obtain(0L, 0L, android.view.MotionEvent.ACTION_DOWN, 10f, 10f, 0)
        root.dispatchTouchEvent(inside)
        assertEquals(1, closed)
    }

    @Test
    fun `a close that comes while the report is sending is kept, and gives the keyboard back when the send fails`() {
        val state = AssistCard.reduce(
            listOf(ready, start("s-1"), AssistMessage.Token("s-1", "Yes, 4,200 holds."), AssistMessage.SuggestionEnd("s-1", EndStatus.Done))
        )
        val wait = kotlinx.coroutines.CompletableDeferred<AiFeedback.Outcome>()
        var closes by mutableStateOf(0)
        val keyboard = mutableListOf<Boolean>()
        show {
            EchoV2Theme(darkTheme = true) {
                V2AssistCard(state, true, {}, {}, {}, onFeedback = { wait.await() }, onReporting = { keyboard += it }, closeReport = closes)
            }
        }
        compose.onNode(hasText("Report") and hasClickAction()).performClick()
        compose.onNodeWithText("Wrong").performClick()
        compose.onNode(hasText("Send report") and hasClickAction()).performClick()
        compose.waitForIdle()
        closes++
        compose.waitForIdle()
        compose.onNodeWithTag(REPORT_TAG).assertExists()
        assertEquals("still sending: the keyboard stays", true, keyboard.last())
        wait.complete(AiFeedback.Outcome.Offline)
        pumpUntil("closed after the send") { compose.onAllNodes(hasTestTag(REPORT_TAG)).fetchSemanticsNodes().isEmpty() }
        pumpUntil("keyboard given back") { keyboard.last() == false }
    }

    @Test
    fun `the recording notice says what its switch does`() {
        show {
            EchoV2Theme(darkTheme = false) {
                V2LiveTab(liveAssist = false, liveTranslate = true, onOpen = {}, notice = RecordingNoticeAsk { })
            }
        }
        // One switch row, as the desktop: what it does under its name, and no second answer to explain.
        compose.onNodeWithText("A short reminder as each call recording starts.", substring = true).assertExists()
        compose.onAllNodesWithText("No reminder", substring = true).assertCountEquals(0)
    }
}
