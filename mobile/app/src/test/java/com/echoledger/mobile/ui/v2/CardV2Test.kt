package com.echoledger.mobile.ui.v2

import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CardV2
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.V2AssistCardV2
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/**
 * Call Assistant's card v2 on the phone (CA-A2, V23-10), the desktop's AssistCardV2: the chips the relay takes and Help me
 * now, the whole answer with its key words tinted and never bracketed, everything else in ⋯, and no interview reminder
 * (D9).
 */
class CardV2Test : ScreenTest() {
    private fun answered(rewrites: List<String>?, text: String, meetingType: MeetingType? = null) = AssistCard.reduce(
        listOf(
            AssistMessage.Ready("s1", LiveMode.Balanced, emptyList(), false, meetingType, rewrites = rewrites, keyWords = true),
            AssistMessage.Turn("t1", other = true, text = "Can you hold the rate at 4,200?", final = true),
            AssistMessage.SuggestionStart(
                "g1",
                "t1",
                SuggestionKind.Answer,
                speculative = false,
                replaces = null,
                mode = LiveMode.Balanced,
                draft = false
            ),
            AssistMessage.Token("g1", text),
            AssistMessage.SuggestionEnd("g1", EndStatus.Done)
        )
    )

    @Test
    fun `key words lose their marks and are tinted, every line of the answer is kept`() {
        assertEquals(listOf("Yes, " to false, "4,200" to true, " holds." to false), CardV2.keyParts("Yes, ⟦4,200⟧ holds."))
        assertEquals(listOf("An " to false, "older" to true, " relay" to false), CardV2.keyParts("An **older** relay"))
        assertEquals(listOf("still ⟦stre" to false).map { it.first.replace("⟦", "") to false }, CardV2.keyParts("still ⟦stre"))
        val lines = CardV2.answerLines("First.\nSecond.\n- a point\nSay next: then this\nUrdu: یہ")
        assertEquals(
            listOf(CardV2.LineKind.Said, CardV2.LineKind.Said, CardV2.LineKind.Bullet, CardV2.LineKind.Next, CardV2.LineKind.Language),
            lines.map {
                it.kind
            }
        )
        assertEquals("Yes, 4,200 holds.\nThen this.", CardV2.plainAnswer("Yes, ⟦4,200⟧ holds.\n\n  Then **this**."))
    }

    @Test
    fun `the chips are the rewrites the relay takes, and Go deeper only when listed`() {
        assertEquals(
            CardV2.Chips(shorter = true, detailed = true, deeper = true),
            CardV2.chipsShown(listOf("shorter", "detailed", "deeper"), false)
        )
        assertEquals(CardV2.Chips(shorter = true, detailed = false, deeper = false), CardV2.chipsShown(listOf("shorter"), true))
        assertEquals(
            "an older relay",
            CardV2.Chips(shorter = true, detailed = true, deeper = false),
            CardV2.chipsShown(null, controls = true)
        )
        assertEquals(com.echoledger.mobile.R.string.cv2_model_standard, CardV2.modelWords("claude-sonnet-5-5"))
        assertNull(CardV2.modelWords(null))
    }

    @Test
    fun `the card shows the whole answer, its chips and Help me now, and sends what is pressed`() {
        val sent = mutableListOf<SendKind>()
        val state =
            answered(
                listOf("shorter", "detailed", "deeper"),
                "Yes, ⟦4,200⟧ holds for sixty cartons.\nDelivery by Thursday.",
                MeetingType.Interview
            )
        show { V2AssistCardV2(state, {}, { sent += it }, {}, {}, {}) }
        compose.onNodeWithText("Yes, 4,200 holds for sixty cartons.").assertExists()
        compose.onNodeWithText("Delivery by Thursday.").assertExists()
        compose.onAllNodesWithText("⟦", substring = true).assertCountEquals(0)
        compose.onNodeWithText("Can you hold the rate at 4,200?").assertExists()
        compose.onNodeWithText("Go deeper").assertIsEnabled().performClick()
        compose.onNodeWithText("Help me now").performClick()
        assertEquals(listOf(SendKind.Deeper, SendKind.HelpNow), sent)
        // D9: no interview reminder on the card.
        compose.onAllNodesWithText("Some interviews don't allow AI help", substring = true).assertCountEquals(0)
        compose.onAllNodesWithText("Humanize").assertCountEquals(0)
    }

    @Test
    fun `without Go deeper in the relay's list there is no Go deeper, and the chips wait for an answer`() {
        val waiting = AssistCard.reduce(
            listOf(AssistMessage.Ready("s1", LiveMode.Balanced, emptyList(), false, null, rewrites = listOf("shorter", "detailed")))
        )
        show { V2AssistCardV2(waiting, {}, {}, {}, {}, {}) }
        compose.onAllNodesWithText("Go deeper").assertCountEquals(0)
        compose.onNodeWithText("Shorter").assertIsNotEnabled()
        compose.onNodeWithText("Help me now").assertIsEnabled()
        compose.onNodeWithText("Suggestions appear here when they ask you something.").assertExists()
    }

    @Test
    fun `everything else is in the menu, new answer, style, explain, copy answer and the recording notice`() {
        val sent = mutableListOf<SendKind>()
        val hints = mutableListOf<HintLevel>()
        val copied = mutableListOf<String>()
        val state = answered(listOf("shorter"), "Yes, ⟦4,200⟧ holds.")
        show { V2AssistCardV2(state, {}, { sent += it }, {}, { copied += it }, { hints += it }) }
        compose.onNodeWithContentDescription("More").performClick()
        listOf("New answer", "Style ›", "Explain the question in ›", "Copy answer", "Copy recording notice").forEach {
            compose.onNodeWithText(it).assertExists()
        }
        compose.onNodeWithText("Copy answer").performClick()
        assertEquals(listOf("Yes, 4,200 holds."), copied)
        compose.onNodeWithContentDescription("More").performClick()
        compose.onNodeWithText("Style ›").performClick()
        compose.onNodeWithText("Key words only").performClick()
        assertEquals(listOf(HintLevel.Keywords), hints)
        compose.onNodeWithContentDescription("More").performClick()
        compose.onNodeWithText("Explain the question in ›").performClick()
        compose.onNodeWithText("Roman Urdu").performClick()
        assertEquals(listOf(SendKind.TranslateRomanUrdu), sent)
    }

    @Test
    fun `a mono recording says how to get an answer`() {
        val state = AssistCard.reduce(
            listOf(AssistMessage.Ready("s1", LiveMode.Balanced, emptyList(), false, null))
        ).copy(autoPaused = true)
        show { V2AssistCardV2(state, {}, {}, {}, {}, {}) }
        compose.onNodeWithText("Automatic answers need both sides of the call. Press Help me now.").assertExists()
    }
}
