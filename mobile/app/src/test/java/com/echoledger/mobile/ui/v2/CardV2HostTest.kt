package com.echoledger.mobile.ui.v2

import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.assist.AssistAdapter
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CARD_V2_TAG
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.TITLE_TAG
import com.echoledger.mobile.ui.v2.assist.ThinkingLevel
import com.echoledger.mobile.ui.v2.assist.V2AssistHost
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import org.junit.Test

/** The host picks the card per session: card v2 with its flag, or for a session whose answers come marked; else the old card. */
class CardV2HostTest : ScreenTest() {
    private class Played(private val script: List<AssistMessage>) : AssistAdapter {
        override val messages: Flow<AssistMessage> = emptyFlow()
        override val meetingType: MeetingType? = null

        override suspend fun snapshot() = script

        override fun send(kind: SendKind) = Unit

        override fun setHintLevel(level: HintLevel) = Unit

        override fun setThinking(level: ThinkingLevel) = Unit

        override fun feedback(suggestionId: String, used: Boolean) = Unit

        override fun reportShown(suggestionId: String, renderMs: Long) = Unit

        override fun end() = Unit
    }

    private fun script(marked: Boolean) = listOf(
        AssistMessage.Ready("s1", LiveMode.Balanced, emptyList(), false, null, rewrites = listOf("shorter"), keyWords = marked),
        AssistMessage.SuggestionStart(
            "g1",
            null,
            SuggestionKind.Answer,
            speculative = false,
            replaces = null,
            mode = LiveMode.Balanced,
            draft = false
        ),
        AssistMessage.Token("g1", if (marked) "Yes, ⟦4,200⟧ holds." else "Yes, 4,200 holds."),
        AssistMessage.SuggestionEnd("g1", EndStatus.Done)
    )

    @Test
    fun `flag off and a plain session draw the old card`() {
        show { V2AssistHost(Played(script(marked = false)), startExpanded = true, cardV2 = false) }
        pumpUntil("the answer") { compose.onAllNodesWithText("Yes, 4,200 holds.", substring = true).fetchSemanticsNodes().isNotEmpty() }
        compose.onAllNodesWithTag(CARD_V2_TAG).assertCountEquals(0)
        compose.onAllNodesWithTag(TITLE_TAG).assertCountEquals(1)
    }

    @Test
    fun `flag on draws card v2`() {
        show { V2AssistHost(Played(script(marked = false)), startExpanded = true, cardV2 = true) }
        pumpUntil("card v2") { compose.onAllNodesWithTag(CARD_V2_TAG).fetchSemanticsNodes().isNotEmpty() }
    }

    @Test
    fun `a marked session draws card v2 with the flag off too, and never shows a mark`() {
        show { V2AssistHost(Played(script(marked = true)), startExpanded = true, cardV2 = false) }
        pumpUntil("card v2") { compose.onAllNodesWithTag(CARD_V2_TAG).fetchSemanticsNodes().isNotEmpty() }
        compose.onAllNodesWithText("⟦", substring = true).assertCountEquals(0)
    }
}
