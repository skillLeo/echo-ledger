package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.getValue
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsNotSelected
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTouchInput
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CARD_V2_CHIP_HELP_TAG
import com.echoledger.mobile.ui.v2.assist.CARD_V2_CONSENT_TAG
import com.echoledger.mobile.ui.v2.assist.CARD_V2_PLAN_TAG
import com.echoledger.mobile.ui.v2.assist.CARD_V2_SAID_TAG
import com.echoledger.mobile.ui.v2.assist.CARD_V2_TYPE_TAG
import com.echoledger.mobile.ui.v2.assist.CARD_V2_WAITING_TAG
import com.echoledger.mobile.ui.v2.assist.CardState
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.V2AssistCardV2
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Card v2's part 2 (V23-10): a one-click start's kind of call, the plan's line from its codes (a Go deeper on Free says
 * what it needs), "New question" and "Better answer ready" with Show, TalkBack saying each finished answer once, and a
 * chip waiting for an answer that still says what it does when held.
 */
class CardV2PartTwoTest : ScreenTest() {
    private val ready = AssistMessage.Ready(
        "s1",
        LiveMode.Balanced,
        emptyList(),
        false,
        null,
        rewrites = listOf("shorter", "detailed", "deeper"),
        keyWords = true
    )

    private fun start(id: String, turn: String?) = AssistMessage.SuggestionStart(
        id,
        turn,
        SuggestionKind.Answer,
        speculative = false,
        replaces = null,
        mode = LiveMode.Balanced,
        draft = false
    )

    private fun answer(id: String, turn: String, text: String) = listOf(
        start(id, turn),
        AssistMessage.Token(id, text),
        AssistMessage.SuggestionEnd(id, EndStatus.Done)
    )

    private val question = AssistMessage.Turn("t1", other = true, text = "Can you hold the rate at 4,200?", final = true)

    private fun answered(from: CardState = CardState(), first: AssistMessage.Ready = ready) =
        AssistCard.reduce(listOf(first, question) + answer("g1", "t1", "Yes, ⟦4,200⟧ holds if payment stays at 45 days."), from)

    private fun card(
        state: CardState,
        sent: MutableList<SendKind> = mutableListOf(),
        picked: MutableList<MeetingType> = mutableListOf(),
        copied: IntArray = IntArray(1),
        shown: IntArray = IntArray(1),
        seen: IntArray = IntArray(1),
        plans: IntArray = IntArray(1)
    ) = show {
        V2AssistCardV2(
            state,
            {},
            { sent += it },
            { copied[0]++ },
            {},
            {},
            onMeetingType = { picked += it },
            onShowWaiting = { shown[0]++ },
            onHintSeen = { seen[0]++ },
            onSeePlans = { plans[0]++ }
        )
    }

    private val polite = SemanticsMatcher.expectValue(SemanticsProperties.LiveRegion, LiveRegionMode.Polite)

    @Test
    fun `a one-click start asks the kind of call with the last one selected, and Interview has no line`() {
        val picked = mutableListOf<MeetingType>()
        val state = AssistCard.reduce(listOf(ready, AssistMessage.MeetingChosen(MeetingType.Interview)), CardState(oneClick = true))
        card(state, picked = picked)
        compose.onNodeWithText("Type of call").assertExists()
        // The owner's D4 names, in the Assistant page's order.
        compose.onNodeWithText("Job interview").assertIsSelected()
        compose.onNodeWithText("Client or boss meeting").assertIsNotSelected()
        val client = compose.onNodeWithText("Client or boss meeting").fetchSemanticsNode().boundsInRoot
        val interview = compose.onNodeWithText("Job interview").fetchSemanticsNode().boundsInRoot
        assertTrue("$client before $interview", client.left < interview.left)
        // D9: no interview reminder, and the notice to say is for a client.
        compose.onAllNodesWithText("interview", substring = true, ignoreCase = true).assertCountEquals(1)
        compose.onAllNodesWithTag(CARD_V2_CONSENT_TAG).assertCountEquals(0)
        compose.onNodeWithText("Client or boss meeting").performClick()
        assertEquals(listOf(MeetingType.ExistingClient), picked)
    }

    /** TalkBack hears "Type of call" once: the group of choices has no second name of its own. */
    @Test
    fun `the kind of call is named once for talkback`() {
        card(AssistCard.reduce(listOf(ready), CardState(oneClick = true)))
        val named = compose.onAllNodes(SemanticsMatcher.keyIsDefined(SemanticsProperties.ContentDescription), useUnmergedTree = true)
            .fetchSemanticsNodes()
            .filter { node -> node.config.getOrNull(SemanticsProperties.ContentDescription).orEmpty().any { "Type of call" in it } }
        assertEquals(emptyList<Any>(), named.map { it.config })
        compose.onAllNodesWithText("Type of call", useUnmergedTree = true).assertCountEquals(1)
    }

    /** The question goes with the first answer, and the chips under it stay where they were (its room is kept). */
    @Test
    fun `the chips keep their place when the kind of call goes`() {
        var state by androidx.compose.runtime.mutableStateOf(
            AssistCard.reduce(listOf(ready, AssistMessage.MeetingChosen(MeetingType.ExistingClient)), CardState(oneClick = true))
        )
        show { V2AssistCardV2(state, {}, {}, {}, {}, {}) }
        val before = compose.onNodeWithTag(com.echoledger.mobile.ui.v2.assist.CARD_V2_HELP_TAG).fetchSemanticsNode().boundsInRoot.top
        state = AssistCard.reduce(state, listOf(question) + answer("g1", "t1", "Yes."))
        compose.waitForIdle()
        compose.onAllNodesWithTag(CARD_V2_TYPE_TAG).assertCountEquals(0)
        val after = compose.onNodeWithTag(com.echoledger.mobile.ui.v2.assist.CARD_V2_HELP_TAG).fetchSemanticsNode().boundsInRoot.top
        assertEquals(before, after, 0.5f)
        // An answer that leaves the card never brings the question back.
        state = AssistCard.reduce(state, AssistMessage.Skip("g1", "t1"))
        compose.waitForIdle()
        compose.onAllNodesWithTag(CARD_V2_TYPE_TAG).assertCountEquals(0)
    }

    @Test
    fun `client meeting brings the recording notice to say, with Copy`() {
        val copied = IntArray(1)
        val state = AssistCard.reduce(listOf(ready, AssistMessage.MeetingChosen(MeetingType.ExistingClient)), CardState(oneClick = true))
        card(state, copied = copied)
        compose.onNodeWithText("Client or boss meeting").assertIsSelected()
        compose.onNodeWithText("Say this before you start:").assertExists()
        compose.onNodeWithTag(CARD_V2_CONSENT_TAG).assertExists()
        compose.onNodeWithText("Copy").performClick()
        assertEquals(1, copied[0])
    }

    @Test
    fun `the question goes with the first answer, and the menu keeps it`() {
        val picked = mutableListOf<MeetingType>()
        val state = answered(CardState(oneClick = true, meetingType = MeetingType.Interview))
        card(state, picked = picked)
        compose.onAllNodesWithTag(CARD_V2_TYPE_TAG).assertCountEquals(0)
        compose.onNodeWithContentDescription("More").performClick()
        compose.onNodeWithText("Type of call").performClick()
        compose.onNodeWithText("Job interview").assertIsSelected()
        compose.onNodeWithText("Client or boss meeting").performClick()
        assertEquals(listOf(MeetingType.ExistingClient), picked)
    }

    @Test
    fun `a start from a prep never asks`() {
        card(AssistCard.reduce(listOf(ready), CardState(meetingType = MeetingType.Boss)))
        compose.onAllNodesWithTag(CARD_V2_TYPE_TAG).assertCountEquals(0)
        compose.onAllNodesWithText("Type of call").assertCountEquals(0)
    }

    /**
     * Free presses Go deeper: the relay refuses with `upgrade_hint` and the card says what it needs, with See plans and
     * Keep fast answers (CA-A10, 7.8), which puts it away. Its time is the host's ([CardV2HostTest]).
     */
    @Test
    fun `go deeper on free shows the upgrade line with see plans and keep fast answers, in the quiet colour`() {
        val sent = mutableListOf<SendKind>()
        val seen = IntArray(1)
        val plans = IntArray(1)
        var state by androidx.compose.runtime.mutableStateOf(answered())
        show {
            V2AssistCardV2(
                state,
                {},
                { sent += it },
                {},
                {},
                {},
                onHintSeen = {
                    seen[0]++
                    state = AssistCard.reduce(state, AssistMessage.HintSeen)
                },
                onSeePlans = { plans[0]++ }
            )
        }
        compose.onNodeWithText("Go deeper").performClick()
        assertEquals(listOf(SendKind.Deeper), sent)
        compose.mainClock.autoAdvance = false
        state = AssistCard.reduce(state, AssistMessage.UpgradeHint("tier_locked", "standard", null))
        androidx.compose.runtime.snapshots.Snapshot.sendApplyNotifications()
        compose.mainClock.advanceTimeByFrame()
        val line = "Go deeper uses the Standard model, which comes with Pro."
        compose.onNodeWithText(line).assertExists()
        // A line, never a problem or a warning, and TalkBack says it as it comes.
        assertNull(state.problem)
        compose.onNodeWithTag(CARD_V2_PLAN_TAG).assert(polite)
        compose.onNodeWithText("See plans").performClick()
        assertEquals(1, plans[0])
        // The chips are open again for the answer on the card.
        compose.onNodeWithText("Shorter").assert(SemanticsMatcher.keyNotDefined(SemanticsProperties.Disabled))
        // The card alone never times it out (the host does, from when it came).
        compose.mainClock.advanceTimeBy(9_000)
        compose.onNodeWithText(line).assertExists()
        assertEquals(0, seen[0])
        compose.mainClock.autoAdvance = true
        compose.onNodeWithText("Keep fast answers").performClick()
        assertEquals(1, seen[0])
        compose.onAllNodesWithText(line).assertCountEquals(0)
    }

    /**
     * A relay of 1.10.1 lists no Go deeper on Free; the card shows the upgrade line itself (it declared so), so Go deeper
     * stays, and its press brings only the line: nothing starts, nothing on the card changes but the line.
     */
    @Test
    fun `on free go deeper stays and its press brings only the plan's line`() {
        val sent = mutableListOf<SendKind>()
        val free = ready.copy(rewrites = listOf("shorter", "detailed"), upgradeHint = true)
        var state by androidx.compose.runtime.mutableStateOf(answered(first = free))
        show { V2AssistCardV2(state, {}, { sent += it }, {}, {}, {}) }
        val before = state.suggestions
        val open = SemanticsMatcher.keyNotDefined(SemanticsProperties.Disabled)
        // The clock stands still from the tap to the line, so only the relay's answer can open the chips again (the
        // card's own wait for it lets them go after CardV2.REWRITE_WAIT_MS).
        compose.mainClock.autoAdvance = false
        val tapped = compose.mainClock.currentTime
        compose.onNodeWithText("Go deeper").performClick()
        assertEquals(listOf(SendKind.Deeper), sent)
        compose.mainClock.advanceTimeByFrame()
        compose.onNodeWithText("Go deeper").assertIsNotEnabled()
        state = AssistCard.reduce(state, AssistMessage.UpgradeHint("tier_locked", "standard", null))
        androidx.compose.runtime.snapshots.Snapshot.sendApplyNotifications()
        compose.mainClock.advanceTimeByFrame()
        compose.onNodeWithText("Go deeper uses the Standard model, which comes with Pro.").assertExists()
        compose.onNodeWithText("See plans").assertExists()
        compose.onNodeWithText("Keep fast answers").assertExists()
        assertEquals("nothing started", before, state.suggestions)
        assertNull(state.problem)
        // Open again at once: the line was the relay's answer.
        compose.onNodeWithText("Go deeper").assert(open)
        compose.onNodeWithText("Shorter").assert(open)
        assertTrue(
            "still inside the card's wait",
            compose.mainClock.currentTime - tapped < com.echoledger.mobile.ui.v2.assist.CardV2.REWRITE_WAIT_MS
        )
        compose.mainClock.autoAdvance = true

        // A card that doesn't show the line itself has no Go deeper the relay doesn't list.
        state = answered(first = free.copy(upgradeHint = false))
        compose.waitForIdle()
        compose.onAllNodesWithText("Go deeper").assertCountEquals(0)
    }

    @Test
    @org.robolectric.annotation.Config(qualifiers = "ur-ldrtl-w411dp-h2400dp-mdpi")
    fun `on free in urdu the plan's line is the urdu one`() {
        val free = ready.copy(rewrites = listOf("shorter", "detailed"), upgradeHint = true)
        var state by androidx.compose.runtime.mutableStateOf(answered(first = free))
        val sent = mutableListOf<SendKind>()
        show { V2AssistCardV2(state, {}, { sent += it }, {}, {}, {}) }
        compose.onNodeWithText(app.getString(com.echoledger.mobile.R.string.cv2_go_deeper)).performClick()
        assertEquals(listOf(SendKind.Deeper), sent)
        state = AssistCard.reduce(state, AssistMessage.UpgradeHint("tier_locked", "standard", null))
        compose.waitForIdle()
        val line = app.getString(com.echoledger.mobile.R.string.cv2_hint_standard_locked)
        assertTrue(line, line.contains("پرو"))
        compose.onNodeWithText(line).assertExists()
        compose.onNodeWithText(app.getString(com.echoledger.mobile.R.string.cv2_see_plans)).assertExists()
    }

    @Test
    fun `the best model's line says what it needs, in the owner's words`() {
        card(AssistCard.reduce(answered(), AssistMessage.UpgradeHint("tier_locked", "best", null)))
        compose.onNodeWithText("Go deeper uses the Best model, which comes with Business.").assertExists()
        compose.onNodeWithText("See plans").assertExists()
        compose.onNodeWithText("Keep fast answers").assertExists()
        // Only Go deeper's upgrade line offers it: a used-up month or saving hours doesn't.
        listOf(AssistMessage.UpgradeHint("deeper_used_up", "standard", null), AssistMessage.Notice("budget_light")).forEach {
            assertTrue(!com.echoledger.mobile.ui.v2.assist.HintCodes.keepFast(AssistCard.reduce(answered(), it).hint!!))
        }
    }

    /** Go deeper used up, for the month or for this call (the relay says the same for both): "for now", in the owner's words. */
    @Test
    fun `go deeper used up says it is for now and fast answers continue`() {
        card(AssistCard.reduce(answered(), AssistMessage.UpgradeHint("deeper_used_up", "standard", null)))
        compose.onNodeWithText("Go deeper is used up for now. Fast answers continue.").assertExists()
        compose.onNodeWithText("See plans").assertExists()
    }

    @Test
    @org.robolectric.annotation.Config(qualifiers = "ur-ldrtl-w411dp-h2400dp-mdpi")
    fun `go deeper used up in urdu is for now too`() {
        card(AssistCard.reduce(answered(), AssistMessage.UpgradeHint("deeper_used_up", "standard", null)))
        compose.onNodeWithText("گہرائی میں فی الحال ختم ہو گیا ہے۔ تیز جوابات جاری رہیں گے۔").assertExists()
    }

    /**
     * The minutes line comes just before captions only (the relay sends it first): it shows there too, and is the card's
     * reason; the captions-only note waits until it goes.
     */
    @Test
    fun `the minutes line shows in captions only, then the note says why`() {
        val minutes = AssistCard.reduce(
            answered(),
            listOf(
                AssistMessage.Notice("live_minutes_used"),
                AssistMessage.ModeChanged(LiveMode.CaptionsOnly, com.echoledger.mobile.ui.v2.assist.ModeReason.AssistTime)
            )
        )
        var state by androidx.compose.runtime.mutableStateOf(minutes)
        val plans = IntArray(1)
        show { V2AssistCardV2(state, {}, {}, {}, {}, {}, onSeePlans = { plans[0]++ }) }
        compose.onNodeWithText("Your Call Assistant minutes for this month are used. Your recording keeps going.").assertExists()
        compose.onNodeWithTag(CARD_V2_PLAN_TAG).assert(polite)
        compose.onNodeWithText("See plans").performClick()
        assertEquals(1, plans[0])
        val note = "This month's Call Assistant hours are used. Call Assistant is paused; captions keep running."
        compose.onAllNodesWithText(note).assertCountEquals(0)
        state = AssistCard.reduce(state, AssistMessage.HintSeen)
        compose.waitForIdle()
        compose.onAllNodesWithTag(CARD_V2_PLAN_TAG).assertCountEquals(0)
        compose.onNodeWithText(note).assertExists()
    }

    @Test
    fun `saving hours is a line without see plans, and the mode's own note stays away`() {
        val state = AssistCard.reduce(
            answered(),
            AssistMessage.Notice("budget_light")
        ).copy(modeChange = LiveMode.Fast to com.echoledger.mobile.ui.v2.assist.ModeReason.Budget)
        card(state)
        compose.onNodeWithText("Using fast answers to save your hours this month.").assertExists()
        compose.onAllNodesWithText("See plans").assertCountEquals(0)
        compose.onAllNodesWithText("Switched to", substring = true).assertCountEquals(0)
    }

    @Test
    fun `an unknown code shows nothing`() {
        card(AssistCard.reduce(answered(), AssistMessage.UpgradeHint("something_new", null, null)))
        compose.onAllNodesWithTag(CARD_V2_PLAN_TAG).assertCountEquals(0)
    }

    @Test
    fun `a better answer is offered with show, never swapped in`() {
        val shown = IntArray(1)
        val state = AssistCard.reduce(answered(), AssistMessage.BetterReady("g2", "g1", "Yes, ⟦4,200⟧ holds for sixty cartons."))
        card(state, shown = shown)
        compose.onNodeWithText("Better answer ready").assertExists()
        compose.onNodeWithText("Yes, 4,200 holds if payment stays at 45 days.").assertExists()
        compose.onAllNodesWithText("sixty", substring = true).assertCountEquals(0)
        compose.onNodeWithText("Better answer ready").assert(polite)
        compose.onNodeWithText("Show").performClick()
        assertEquals(1, shown[0])
    }

    @Test
    fun `a new question waits under the chips with its words, marks gone, until show`() {
        val waiting = AssistCard.reduce(
            listOf(
                AssistMessage.Turn("t2", other = true, text = "And the ⟦delivery⟧ date?", final = true),
                AssistMessage.NewQuestion("g2", "t2"),
                start("g2", "t2"),
                AssistMessage.Token("g2", "Thursday, to the Hyderabad godown.")
            ),
            answered()
        )
        var state by androidx.compose.runtime.mutableStateOf(waiting)
        show { V2AssistCardV2(state, {}, {}, {}, {}, {}, onShowWaiting = { state = AssistCard.reduce(state, AssistMessage.ShowWaiting) }) }
        compose.onNodeWithText("New question: And the delivery date?").assertExists()
        compose.onNodeWithText("Yes, 4,200 holds if payment stays at 45 days.").assertExists()
        compose.onAllNodesWithText("Thursday", substring = true).assertCountEquals(0)
        compose.onNodeWithText("Show").performClick()
        compose.onNodeWithText("Thursday, to the Hyderabad godown.").assertExists()
        compose.onAllNodesWithTag(CARD_V2_WAITING_TAG).assertCountEquals(0)
    }

    /**
     * TalkBack says a finished answer once ("New answer: …"), never each word as it comes; focus on the answer reads the
     * answer alone, and a card opened on a finished answer doesn't say it again.
     */
    @Test
    fun `talkback hears the new answer once it is finished, never word by word`() {
        val heard = mutableListOf<String>()
        val speech = com.echoledger.mobile.ui.v2.assist.CardV2Speech.say
        com.echoledger.mobile.ui.v2.assist.CardV2Speech.say = { _, words -> heard += words }
        try {
            var state by androidx.compose.runtime.mutableStateOf(
                AssistCard.reduce(listOf(ready, question, start("g1", "t1"), AssistMessage.Token("g1", "Yes, ⟦4,200⟧ holds")))
            )
            show { V2AssistCardV2(state, {}, {}, {}, {}, {}) }
            assertEquals("nothing while it is written", emptyList<String>(), heard)
            state =
                AssistCard.reduce(
                    state,
                    listOf(AssistMessage.Token("g1", " for sixty."), AssistMessage.SuggestionEnd("g1", EndStatus.Done))
                )
            compose.waitForIdle()
            assertEquals(listOf("New answer: Yes, 4,200 holds for sixty."), heard)
            val done = compose.onNodeWithTag(CARD_V2_SAID_TAG).fetchSemanticsNode().config
            assertNull("focus reads the answer alone", done.getOrNull(SemanticsProperties.ContentDescription))
            assertNull(done.getOrNull(SemanticsProperties.LiveRegion))
            compose.onNodeWithTag(CARD_V2_SAID_TAG).assert(hasText("Yes, 4,200 holds for sixty."))
            // The same answer again (the card drawn again for a line) is not said twice.
            state = AssistCard.reduce(state, AssistMessage.Notice("budget_light"))
            compose.waitForIdle()
            assertEquals(1, heard.size)
        } finally {
            com.echoledger.mobile.ui.v2.assist.CardV2Speech.say = speech
        }
    }

    @Test
    fun `a card opened on a finished answer does not say it again`() {
        val heard = mutableListOf<String>()
        val speech = com.echoledger.mobile.ui.v2.assist.CardV2Speech.say
        com.echoledger.mobile.ui.v2.assist.CardV2Speech.say = { _, words -> heard += words }
        try {
            card(answered())
            compose.waitForIdle()
            assertEquals(emptyList<String>(), heard)
        } finally {
            com.echoledger.mobile.ui.v2.assist.CardV2Speech.say = speech
        }
    }

    @Test
    fun `no live region on the card but its lines`() {
        card(answered())
        // Nothing else on the card is a live region but its lines (the chips' and the plan's, empty here).
        val live = compose.onAllNodes(SemanticsMatcher.keyIsDefined(SemanticsProperties.LiveRegion), useUnmergedTree = true)
            .fetchSemanticsNodes()
        assertTrue(live.none { hasText("Can you hold", substring = true).matches(it) })
        assertTrue(live.none { hasText("holds if payment", substring = true).matches(it) })
    }

    @Test
    fun `a chip waiting for an answer says what it does when held, and its press does nothing`() {
        val sent = mutableListOf<SendKind>()
        val writing = AssistCard.reduce(listOf(ready, question, start("g1", "t1"), AssistMessage.Token("g1", "Yes,")))
        card(writing, sent = sent)
        compose.onNodeWithText("Go deeper").assertIsNotEnabled()
        compose.onNodeWithText("Go deeper").performClick()
        assertEquals(emptyList<SendKind>(), sent)
        compose.onNodeWithText("Go deeper").performTouchInput { longClick() }
        compose.onNodeWithText("Go deeper: a fuller answer from a stronger model.").assertExists()
        compose.onNodeWithTag(CARD_V2_CHIP_HELP_TAG).assert(polite)
    }

    @Test
    fun `the help lines and the bars sit under the chips, so nothing above them moves`() {
        val state = AssistCard.reduce(answered(), AssistMessage.BetterReady("g2", "g1", "Yes."))
        card(state)
        val chips = compose.onNodeWithText("Shorter").fetchSemanticsNode().boundsInRoot
        val bar = compose.onNodeWithTag(CARD_V2_WAITING_TAG).fetchSemanticsNode().boundsInRoot
        assertTrue("$bar under $chips", bar.top >= chips.bottom)
        compose.onNode(hasText("Better answer ready") and hasAnyAncestor(androidx.compose.ui.test.hasTestTag(CARD_V2_WAITING_TAG)))
            .assertExists()
    }

    private fun AssistCard.reduce(state: CardState, messages: List<AssistMessage>) = reduce(messages, state)
}
