package com.echoledger.mobile.ui.v2

import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.assist.AssistAdapter
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CARD_V2_TAG
import com.echoledger.mobile.ui.v2.assist.CardState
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
import org.junit.Assert.assertEquals
import org.junit.Test

/** The host picks the card per session: card v2 with its flag, or for a session whose answers come marked; else the old card. */
class CardV2HostTest : ScreenTest() {
    private class Played(private val script: List<AssistMessage>, override val messages: Flow<AssistMessage> = emptyFlow()) :
        AssistAdapter {
        override val meetingType: MeetingType? = null

        /** The card's own steps kept for a card opened later. */
        val local = mutableListOf<AssistMessage>()

        override suspend fun snapshot() = script + local

        override fun recordLocal(message: AssistMessage) {
            local += message
        }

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

    /**
     * The plan's line goes 8 s after it came, timed by the host: also while the card is small, and in captions-only,
     * where the minutes line comes just before it. The step is kept in the session's history for a card opened later.
     */
    @Test
    fun `the plan's line goes its time after it came, and a card opened later replays that`() {
        val live = kotlinx.coroutines.flow.MutableSharedFlow<AssistMessage>(extraBufferCapacity = 8)
        val adapter = Played(script(marked = true), live)
        show { V2AssistHost(adapter, startExpanded = true, cardV2 = true) }
        pumpUntil("card v2") { compose.onAllNodesWithTag(CARD_V2_TAG).fetchSemanticsNodes().isNotEmpty() }
        compose.mainClock.autoAdvance = false
        live.tryEmit(AssistMessage.Notice("live_minutes_used"))
        live.tryEmit(AssistMessage.ModeChanged(LiveMode.CaptionsOnly, com.echoledger.mobile.ui.v2.assist.ModeReason.AssistTime))
        compose.mainClock.advanceTimeBy(100)
        val line = "Your Call Assistant minutes for this month are used. Your recording keeps going."
        val note = "This month's Call Assistant hours are used. Call Assistant is paused; captions keep running."
        compose.onAllNodesWithText(line).assertCountEquals(1)
        compose.onAllNodesWithText(note).assertCountEquals(0)
        compose.mainClock.advanceTimeBy(7_000)
        compose.onAllNodesWithText(line).assertCountEquals(1)
        compose.mainClock.advanceTimeBy(1_500)
        compose.onAllNodesWithText(line).assertCountEquals(0)
        compose.onAllNodesWithText(note).assertCountEquals(1)
        compose.mainClock.autoAdvance = true
        assertEquals(listOf<AssistMessage>(AssistMessage.HintSeen), adapter.local)
    }

    @Test
    fun `a line that came while the card was small is gone when it opens late`() {
        val live = kotlinx.coroutines.flow.MutableSharedFlow<AssistMessage>(extraBufferCapacity = 8)
        val adapter = Played(script(marked = true), live)
        show { V2AssistHost(adapter, startExpanded = false, cardV2 = true) }
        compose.waitForIdle()
        compose.mainClock.autoAdvance = false
        live.tryEmit(AssistMessage.UpgradeHint("tier_locked", "standard", null))
        compose.mainClock.advanceTimeBy(8_500)
        compose.mainClock.autoAdvance = true
        assertEquals(listOf<AssistMessage>(AssistMessage.HintSeen), adapter.local)
    }

    /** Show is the card's own step: it goes into the history, so a card opened again shows the same answer. */
    @Test
    fun `show is kept for a card opened again`() {
        val reading = script(marked = true)
        val asked = reading + listOf(
            AssistMessage.NewQuestion("g2", null),
            AssistMessage.SuggestionStart("g2", null, SuggestionKind.Answer, false, null, LiveMode.Balanced, false),
            AssistMessage.Token("g2", "Thursday, to the godown."),
            AssistMessage.SuggestionEnd("g2", EndStatus.Done)
        )
        val adapter = Played(asked)
        show { V2AssistHost(adapter, startExpanded = true, cardV2 = true) }
        pumpUntil("the bar") { compose.onAllNodesWithText("Show").fetchSemanticsNodes().isNotEmpty() }
        compose.onAllNodesWithText("Thursday", substring = true).assertCountEquals(0)
        compose.onNode(androidx.compose.ui.test.hasText("Show")).performClick()
        compose.onAllNodesWithText("Thursday, to the godown.").assertCountEquals(1)
        assertEquals(listOf<AssistMessage>(AssistMessage.ShowWaiting), adapter.local)
        // A card made again from the history shows the same.
        val again = AssistCard.reduce(kotlinx.coroutines.runBlocking { adapter.snapshot() }, CardState(cardV2 = true))
        assertEquals("g2", again.shownId)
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
