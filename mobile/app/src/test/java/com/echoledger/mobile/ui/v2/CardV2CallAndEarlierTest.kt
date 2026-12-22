package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isHeading
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CARD_V2_ANSWER_TAG
import com.echoledger.mobile.ui.v2.assist.CARD_V2_EARLIER_GROUP_TAG
import com.echoledger.mobile.ui.v2.assist.CARD_V2_SESSION_TAG
import com.echoledger.mobile.ui.v2.assist.CardCall
import com.echoledger.mobile.ui.v2.assist.CardState
import com.echoledger.mobile.ui.v2.assist.CardV2
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.Suggestion
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.SuggestionStatus
import com.echoledger.mobile.ui.v2.assist.V2AssistCardV2
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/**
 * Card v2's header while a recording runs ("● 12:04 · Bilal Traders", as the desktop's timer · the call's name), and its
 * earlier answers by question: each question once, its words over its latest answer, never the question on the card.
 */
class CardV2CallAndEarlierTest : ScreenTest() {
    private val ready = AssistMessage.Ready("s1", LiveMode.Balanced, emptyList(), false, null, rewrites = listOf("shorter", "detailed"))

    private fun asked(turn: String, words: String) = AssistMessage.Turn(turn, other = true, text = words, final = true)

    private fun reply(id: String, turn: String, words: String, kind: SuggestionKind = SuggestionKind.Answer, replaces: String? = null) =
        listOf(
            AssistMessage.SuggestionStart(
                id,
                turn,
                kind,
                speculative = false,
                replaces = replaces,
                mode = LiveMode.Balanced,
                draft = false
            ),
            AssistMessage.Token(id, words),
            AssistMessage.SuggestionEnd(id, EndStatus.Done)
        )

    private fun card(state: CardState, call: () -> CardCall? = { null }) = show {
        V2AssistCardV2(state, {}, {}, {}, {}, {}, call = call)
    }

    @Test
    fun `the call's name is who it is with, else its app, else none`() {
        val app = { wire: String -> "app:$wire" }
        assertEquals("Bilal Traders", CardV2.callName("  Bilal Traders ", "whatsapp", app))
        assertEquals("app:whatsapp", CardV2.callName(null, "whatsapp", app))
        assertEquals("app:zoom", CardV2.callName(" ", "zoom", app))
        assertNull(CardV2.callName(null, null, app))
        assertNull(CardV2.callName(null, "other", app))
        assertNull(CardV2.callName(null, "voice_note", app))
        assertNull(CardV2.callName(null, "an_app_this_phone_does_not_know", app))
    }

    @Test
    fun `earlier answers keep a question's latest answer, newest first, and not the question on the card`() {
        fun s(id: String, turn: String?) = Suggestion(id, turn, SuggestionKind.Answer, null, false, id, SuggestionStatus.Done)
        // Newest first, as the card lists them: t1's rewrite is newer than its first answer.
        val older = listOf(s("g4", "t3"), s("g3", "t2"), s("g2", "t1"), s("x", null), s("g1", "t1"), s("y", null))
        assertEquals(listOf("g3", "g2", "x", "y"), CardV2.latestByTurn(older, shownTurn = "t3").map { it.id })
        assertEquals(listOf("g4", "g3", "g2", "x", "y"), CardV2.latestByTurn(older, shownTurn = null).map { it.id })
    }

    private fun session() = compose.onNodeWithTag(CARD_V2_SESSION_TAG, useUnmergedTree = true)

    @Test
    fun `while a recording runs the header says its time and who the call is with, and the time moves on its own`() {
        var at by mutableStateOf(724_000L)
        card(AssistCard.reduce(listOf(ready)), call = { CardCall(at, who = "Bilal Traders", source = "whatsapp") })
        session().assertTextEquals("12:04 · Bilal Traders").assert(isHeading())
        at = 725_000L
        session().assertTextEquals("12:05 · Bilal Traders")
    }

    @Test
    fun `with no one known the header names the call's app, and with neither the card's own name`() {
        var call by mutableStateOf<CardCall?>(CardCall(65_000, source = "whatsapp"))
        card(AssistCard.reduce(listOf(ready)), call = { call })
        session().assertTextEquals("1:05 · WhatsApp")
        call = CardCall(66_000)
        session().assertTextEquals("1:06 · Call Assistant")
        call = null
        session().assertTextEquals("Call Assistant")
    }

    @Test
    fun `nothing recording, or the call over, the header is the card's name alone`() {
        card(AssistCard.reduce(listOf(ready, AssistMessage.Ended)), call = { CardCall(724_000, who = "Bilal Traders") })
        session().assertTextEquals("Call Assistant")
        compose.onNode(hasText("Bilal Traders", substring = true), useUnmergedTree = true).assertDoesNotExist()
    }

    @Test
    fun `earlier answers show each question over its latest answer, and count the questions`() {
        val state = AssistCard.reduce(
            listOf(ready, asked("t1", "Can you hold the rate at 4,200?")) +
                reply("g1", "t1", "Yes, 4,200 holds if payment stays at 45 days.") +
                reply("g1s", "t1", "Yes, 4,200 at 45 days.", SuggestionKind.Shorter, replaces = "g1") +
                asked("t2", "When can the first lot reach Hyderabad?") +
                reply("g2", "t2", "The first thirty cartons by Thursday.") +
                asked("t3", "And the rest?") +
                reply("g3", "t3", "The rest on Monday.")
        )
        card(state)
        compose.onNodeWithText("Earlier answers (2)").performClick()
        compose.onAllNodesWithTag(CARD_V2_EARLIER_GROUP_TAG).assertCountEquals(2)
        val inEarlier = hasAnyAncestor(hasTestTag(CARD_V2_EARLIER_GROUP_TAG))
        compose.onNode(hasText("Can you hold the rate at 4,200?") and inEarlier).assertExists()
        compose.onNode(hasText("Yes, 4,200 at 45 days.") and inEarlier).assertExists()
        compose.onNode(hasText("Yes, 4,200 holds if payment stays at 45 days.")).assertDoesNotExist()
        compose.onNode(hasText("When can the first lot reach Hyderabad?") and inEarlier).assertExists()
        // The question on the card is said once, above its answer.
        compose.onNode(hasText("And the rest?") and inEarlier).assertDoesNotExist()
        compose.onNodeWithText("The rest on Monday.").assertExists()
        // The newest question first.
        val t2 = compose.onNodeWithText("When can the first lot reach Hyderabad?").fetchSemanticsNode().boundsInRoot
        val t1 = compose.onNodeWithText("Can you hold the rate at 4,200?").fetchSemanticsNode().boundsInRoot
        assert(t2.top < t1.top) { "$t2 above $t1" }
        compose.onNodeWithTag(CARD_V2_SESSION_TAG).assertExists()
    }

    @Test
    fun `opening the earlier answers under a long answer brings the first one into view, clear of the fade`() {
        val long = List(12) { "Line ${it + 1} of a long answer about the cartons, the rate and the payment." }.joinToString(" ")
        val state = AssistCard.reduce(
            listOf(ready, asked("t1", "Can you hold the rate at 4,200?")) +
                reply("g1", "t1", "Yes, 4,200 holds if payment stays at 45 days.") +
                asked("t2", "And the rest?") +
                reply("g2", "t2", long)
        )
        card(state)
        compose.onNodeWithText("Earlier answers (1)").performClick()
        compose.waitForIdle()
        val area = compose.onNodeWithTag(CARD_V2_ANSWER_TAG).fetchSemanticsNode().boundsInRoot
        val first = compose.onNodeWithTag(CARD_V2_EARLIER_GROUP_TAG).fetchSemanticsNode().boundsInRoot
        val fade = 24 * compose.density.density
        assert(first.top >= area.top && first.top + fade <= area.bottom - fade) { "$first in view in $area" }
    }

    @Test
    fun `a rewrite of the question on the card leaves no earlier answers`() {
        val state = AssistCard.reduce(
            listOf(ready, asked("t1", "Can you hold the rate at 4,200?")) +
                reply("g1", "t1", "Yes, 4,200 holds if payment stays at 45 days.") +
                reply("g1s", "t1", "Yes, 4,200 at 45 days.", SuggestionKind.Shorter, replaces = "g1")
        )
        card(state)
        compose.onNodeWithText("Yes, 4,200 at 45 days.").assertExists()
        compose.onNode(hasText("Earlier answers", substring = true)).assertDoesNotExist()
    }
}
