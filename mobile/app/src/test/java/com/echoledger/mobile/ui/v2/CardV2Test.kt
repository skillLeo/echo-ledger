package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelected
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTouchInput
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CARD_V2_PAUSED_TAG
import com.echoledger.mobile.ui.v2.assist.CardV2
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.V2AssistCardV2
import org.junit.Assert.assertEquals
import org.junit.Test

/**
 * Call Assistant's card v2 on the phone (CA-A2, V23-10), the desktop's AssistCardV2: the chips the relay takes and Help me
 * now, the whole answer with its key words tinted and never bracketed, everything else in ⋯, and no interview reminder
 * (D9).
 */
class CardV2Test : ScreenTest() {
    private fun answered(rewrites: List<String>?, text: String, meetingType: MeetingType? = null) = AssistCard.reduce(
        listOf(
            AssistMessage.Ready(
                "s1",
                LiveMode.Balanced,
                emptyList(),
                false,
                meetingType,
                hintLevel = HintLevel.Natural,
                rewrites = rewrites,
                keyWords = true
            ),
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
        // 1.10.1 lists no Go deeper on Free: a card that shows the upgrade line keeps it, and its press says what it needs.
        assertEquals(
            CardV2.Chips(shorter = true, detailed = true, deeper = true),
            CardV2.chipsShown(listOf("shorter", "detailed"), false, upgradeHint = true)
        )
        assertEquals(CardV2.Chips(shorter = true, detailed = true, deeper = false), CardV2.chipsShown(listOf("shorter", "detailed"), false))
        assertEquals(
            "a relay before 1.9.0-t takes no Go deeper at all",
            CardV2.Chips(shorter = true, detailed = true, deeper = false),
            CardV2.chipsShown(null, controls = true, upgradeHint = true)
        )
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
        listOf("New answer", "Style", "Explain the question in", "Copy answer", "Copy recording notice").forEach {
            compose.onNodeWithText(it).assertExists()
        }
        compose.onNodeWithText("Copy answer").performClick()
        assertEquals(listOf("Yes, 4,200 holds."), copied)
        compose.onNodeWithContentDescription("More").performClick()
        compose.onNodeWithText("Style").performClick()
        compose.onNode(hasText("Natural") and isSelected()).assertExists()
        compose.onNodeWithText("Key words only").performClick()
        assertEquals(listOf(HintLevel.Keywords), hints)
        compose.onNodeWithContentDescription("More").performClick()
        compose.onNodeWithText("Explain the question in").performClick()
        compose.onNodeWithText("Roman Urdu").performClick()
        assertEquals(listOf(SendKind.TranslateRomanUrdu), sent)
    }

    /** V23-09's lines, inside the card: every chip's on first use (until one is pressed), and the one held. */
    @Test
    fun `each chip and Help me now says what it does on first use and when held`() {
        var seen = 0
        val state = answered(listOf("shorter", "detailed", "deeper"), "Yes, ⟦4,200⟧ holds.")
        show { V2AssistCardV2(state, {}, {}, {}, {}, {}, firstUse = true, onHelpSeen = { seen++ }) }
        listOf(
            "Shorter: the same answer in fewer words.",
            "More detail: adds one example or step.",
            "Go deeper: a fuller answer from a stronger model.",
            "Help me now: an answer to the last thing they said."
        ).forEach { compose.onNodeWithText(it).assertExists() }
        compose.onNodeWithText("Go deeper").performTouchInput { longClick() }
        compose.onNodeWithText("Go deeper: a fuller answer from a stronger model.").assertExists()
        compose.onAllNodesWithText("Shorter: the same answer in fewer words.").assertCountEquals(0)
        compose.onNodeWithText("Shorter").performClick()
        assertEquals("pressed: first use is over", 1, seen)
        compose.mainClock.advanceTimeBy(5_000)
        compose.onAllNodesWithText("Help me now: an answer to the last thing they said.").assertCountEquals(0)
    }

    @Test
    fun `after the first use the lines wait for a long-press`() {
        show { V2AssistCardV2(answered(listOf("shorter"), "Yes."), {}, {}, {}, {}, {}) }
        compose.onAllNodesWithText("Shorter: the same answer in fewer words.").assertCountEquals(0)
        compose.onNodeWithText("Help me now").performTouchInput { longClick() }
        compose.onNodeWithText("Help me now: an answer to the last thing they said.").assertExists()
    }

    /** The marks never reach the old card: the session that asked for them draws card v2, and the old parser drops them. */
    @Test
    fun `a marked session never shows its marks, with the flag off too`() {
        val marked = answered(listOf("shorter"), "Yes, ⟦4,200⟧ holds.")
        assertEquals("Yes, 4,200 holds.", com.echoledger.mobile.ui.v2.assist.SuggestionText.parse("Yes, ⟦4,200⟧ holds.").first)
        show {
            com.echoledger.mobile.ui.v2.assist.V2AssistCard(marked, true, {}, {}, {})
        }
        compose.onAllNodesWithText("⟦", substring = true).assertCountEquals(0)
        compose.onNodeWithText("Yes, 4,200 holds.", substring = true).assertExists()
    }

    @Test
    fun `a mono recording says only how to get an answer, and its chips come with the first answer`() {
        var state by mutableStateOf(
            AssistCard.reduce(
                listOf(AssistMessage.Ready("s1", LiveMode.Balanced, emptyList(), false, null, rewrites = listOf("shorter", "detailed")))
            ).copy(autoPaused = true)
        )
        show { V2AssistCardV2(state, {}, {}, {}, {}, {}) }
        compose.onNodeWithTag(CARD_V2_PAUSED_TAG).assert(hasText("Press Help me now when they ask you something."))
        // Nothing says to wait for a question that won't come by itself, and no chip waits alone.
        compose.onAllNodesWithText("Listening…").assertCountEquals(0)
        compose.onAllNodesWithText("Suggestions appear here when they ask you something.").assertCountEquals(0)
        compose.onAllNodesWithText("Shorter").assertCountEquals(0)
        compose.onNodeWithText("Help me now").assertIsEnabled()
        // Help me now answered: all the chips the relay takes, and the line has said its piece.
        state = AssistCard.reduce(
            listOf(
                AssistMessage.Turn("t1", other = true, text = "When can you deliver?", final = true),
                AssistMessage.SuggestionStart(
                    "g1",
                    "t1",
                    SuggestionKind.Answer,
                    speculative = false,
                    replaces = null,
                    mode = LiveMode.Balanced,
                    draft = false
                ),
                AssistMessage.Token("g1", "By Thursday."),
                AssistMessage.SuggestionEnd("g1", EndStatus.Done)
            ),
            state
        )
        compose.onNodeWithText("Shorter").assertIsEnabled()
        compose.onNodeWithText("More detail").assertIsEnabled()
        compose.onNodeWithTag(CARD_V2_PAUSED_TAG).assertDoesNotExist()
    }
}
