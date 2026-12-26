package com.echoledger.mobile.ui.v2

import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.AssistMessage.Error
import com.echoledger.mobile.ui.v2.assist.AssistMessage.Ready
import com.echoledger.mobile.ui.v2.assist.AssistMessage.Skip
import com.echoledger.mobile.ui.v2.assist.AssistMessage.SuggestionEnd
import com.echoledger.mobile.ui.v2.assist.AssistMessage.SuggestionStart
import com.echoledger.mobile.ui.v2.assist.AssistMessage.Token
import com.echoledger.mobile.ui.v2.assist.AssistProblem
import com.echoledger.mobile.ui.v2.assist.CardState
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.FirstWords
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.ModeReason
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.SuggestionStatus
import com.echoledger.mobile.ui.v2.assist.SuggestionText
import com.echoledger.mobile.ui.v2.assist.ThinkingInfo
import com.echoledger.mobile.ui.v2.assist.ThinkingLevel
import java.io.File
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.boolean
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The phone's Live Assist card against contract 1.9.0-n, message by message. */
class AssistCardTest {
    private val ready =
        Ready("01JSESSION", LiveMode.Balanced, listOf(LiveMode.Balanced, LiveMode.Fast), resumed = false, meetingType = MeetingType.Boss)

    private fun start(id: String, kind: SuggestionKind = SuggestionKind.Answer, replaces: String? = null, turn: String? = "t-1") =
        SuggestionStart(id, turn, kind, speculative = false, replaces = replaces, mode = LiveMode.Balanced, draft = false)

    private fun play(vararg m: AssistMessage, from: CardState = CardState()) = AssistCard.reduce(m.toList(), from)

    @Test
    fun aSuggestionStreamsTokenByTokenWithItsKind() {
        val s = play(ready, start("s-1", SuggestionKind.HelpNow), Token("s-1", "Yes, **4,200** "), Token("s-1", "holds."))
        assertEquals("Yes, **4,200** holds.", s.shown?.text)
        assertEquals(SuggestionKind.HelpNow, s.shown?.kind)
        assertEquals(SuggestionStatus.Streaming, s.shown?.status)
        assertTrue(s.ready)
    }

    @Test
    fun supersededIsClearedAtOnceBeforeItsReplacementsFirstToken() {
        val s = play(ready, start("s-1"), Token("s-1", "I promise delivery tomorrow"), SuggestionEnd("s-1", EndStatus.Superseded))
        assertEquals("", s.suggestions.single().text)
        assertFalse(s.ready)
        val next = play(start("s-2", replaces = "s-1"), from = s)
        assertEquals("s-2", next.shownId)
        assertEquals("", next.shown?.text)
    }

    @Test
    fun aReplacedSuggestionStaysUntilItsReplacementsFirstToken() {
        val s =
            play(
                ready,
                start("s-1"),
                Token("s-1", "Draft"),
                SuggestionEnd("s-1", EndStatus.Done),
                start("s-2", SuggestionKind.Upgrade, replaces = "s-1")
            )
        // Never blank in between: the draft is still on the card.
        assertEquals("s-1", s.shownId)
        assertEquals("Draft", s.shown?.text)
        assertTrue(s.ready)
        // An upgrade comes as one token with the whole text; that token moves the card. The draft keeps its own text
        // (it ended done; only its own end could change it).
        val first = play(Token("s-2", "Yes, it holds for sixty."), from = s)
        assertEquals("s-2", first.shownId)
        assertEquals(SuggestionStatus.Done, first.suggestions.first { it.id == "s-1" }.status)
        assertEquals("Draft", first.suggestions.first { it.id == "s-1" }.text)
        val upgraded = play(SuggestionEnd("s-2", EndStatus.Done), from = first)
        assertEquals("Yes, it holds for sixty.", upgraded.shown?.text)
        // If the upgrade were then cancelled, the replaced draft does not come back.
        val cancelled = play(start("s-3", turn = "t-2"), SuggestionEnd("s-3", EndStatus.Cancelled), from = upgraded)
        assertEquals("s-2", cancelled.shownId)
    }

    @Test
    fun aReplacedSuggestionsOwnSupersededEndTakesItOffFirst() {
        val s =
            play(
                ready,
                start("s-1"),
                Token("s-1", "I promise delivery tomorrow"),
                start("s-2", replaces = "s-1"),
                SuggestionEnd("s-1", EndStatus.Superseded)
            )
        // Its end came before the replacement's first token: cleared at once, and the replacement takes the card.
        assertEquals("s-2", s.shownId)
        assertEquals("", s.suggestions.first { it.id == "s-1" }.text)
        assertEquals(SuggestionStatus.Streaming, s.shown?.status)
        assertEquals("Delivery by Thursday", play(Token("s-2", "Delivery by Thursday"), from = s).shown?.text)
    }

    @Test
    fun aReplacementThatFailsBeforeItsFirstTokenLeavesTheReplacedOneOnTheCard() {
        val s =
            play(
                ready,
                start("s-1"),
                Token("s-1", "Draft"),
                SuggestionEnd("s-1", EndStatus.Done),
                start("s-2", SuggestionKind.Upgrade, replaces = "s-1"),
                AssistMessage.Error("provider_timeout", "", retry = true, suggestionId = "s-2", fatal = false)
            )
        assertEquals("s-1", s.shownId)
        assertEquals("Draft", s.shown?.text)
    }

    @Test
    fun cancelledPutsBackWhatTheCardShowedBefore() {
        val s =
            play(
                ready,
                start("s-1"),
                Token("s-1", "First answer"),
                SuggestionEnd("s-1", EndStatus.Done),
                start("s-2", turn = "t-2"),
                SuggestionEnd("s-2", EndStatus.Cancelled)
            )
        assertEquals("s-1", s.shownId)
        assertEquals("First answer", s.shown?.text)
    }

    @Test
    fun skipEndsTheSuggestionItNames() {
        val s = play(ready, start("s-1"), Skip("s-1", "t-1"))
        assertEquals(SuggestionStatus.Skipped, s.suggestions.single().status)
        assertNull(s.shownId)
        assertTrue(s.skipped)
        assertFalse(s.ready)
    }

    @Test
    fun aResumedReadyClearsOnlyASuggestionStillStreaming() {
        val before =
            play(
                ready,
                start("s-1"),
                Token("s-1", "Done one"),
                SuggestionEnd("s-1", EndStatus.Done),
                start("s-2", turn = "t-2"),
                Token("s-2", "Half an ans")
            )
        val s = play(ready.copy(resumed = true), from = before)
        assertEquals("", s.suggestions.first { it.id == "s-2" }.text)
        assertEquals(SuggestionStatus.Cancelled, s.suggestions.first { it.id == "s-2" }.status)
        // It was on the card: the card is clear until the next suggestion.
        assertNull(s.shownId)
        assertFalse(s.ready)
        assertEquals("s-3", play(start("s-3", turn = "t-3"), from = s).shownId)
        // Not resumed: nothing is cleared.
        assertEquals("Half an ans", play(ready, from = before).shown?.text)
    }

    /** HTTP mode (1.9.0-q): a dropped stream lets go only what it was writing, as a resumed ready would. */
    @Test
    fun aDroppedStreamClearsOnlyTheSuggestionItWasWriting() {
        val two = play(ready, start("s-1"), Token("s-1", "First"), start("s-2", turn = "t-2"), Token("s-2", "Sec"))
        val lost = play(AssistMessage.Lost(setOf("s-2")), from = two)
        val s2 = lost.suggestions.first { it.id == "s-2" }
        assertEquals(SuggestionStatus.Cancelled, s2.status)
        assertEquals("", s2.text)
        assertNull(lost.shownId)
        assertEquals("First", lost.suggestions.first { it.id == "s-1" }.text)
        assertEquals(SuggestionStatus.Streaming, lost.suggestions.first { it.id == "s-1" }.status)
        // A finished suggestion is not let go.
        val done = play(ready, start("s-1"), Token("s-1", "Done."), SuggestionEnd("s-1", EndStatus.Done))
        assertEquals(done, play(AssistMessage.Lost(setOf("s-1")), from = done))
    }

    @Test
    fun aFinishedSuggestionAndNoReplyNeededStayAcrossAResumedReady() {
        val done = play(ready, start("s-1"), Token("s-1", "Delivery by Thursday."), SuggestionEnd("s-1", EndStatus.Done))
        val resumed = play(ready.copy(resumed = true), from = done)
        assertEquals("s-1", resumed.shownId)
        assertEquals("Delivery by Thursday.", resumed.shown?.text)
        assertEquals(SuggestionStatus.Done, resumed.shown?.status)
        assertTrue(resumed.ready)
        val skipped = play(ready, start("s-1"), Skip("s-1", "t-1"), ready.copy(resumed = true))
        assertTrue(skipped.skipped)
    }

    /** The same sequences the desktop card's tests run (docs/v2/assist-card-sequences.json): the two can't drift. */
    @Test
    fun theSharedSequencesGiveTheSameCardAsOnTheDesktop() {
        val file =
            File(
                File(System.getProperty("screenshots.dir") ?: "../../docs/design/screens").parentFile!!.parentFile,
                "v2/assist-card-sequences.json"
            )
        val all = Json.parseToJsonElement(file.readText()).jsonObject
        assertTrue(all["sequences"]!!.jsonArray.size >= 16)
        // Since V23-10 part 2 the phone also plays the prepared answer, the opening and better_ready (pack 2.1).
        val prep = all["prep_sequences"]!!.jsonArray
        assertTrue(prep.size >= 3)
        for (sequence in all["sequences"]!!.jsonArray + prep) {
            val name = sequence.jsonObject["name"]!!.jsonPrimitive.content
            var state = CardState()
            sequence.jsonObject["steps"]!!.jsonArray.forEachIndexed { i, step ->
                state = AssistCard.reduce(state, wire(step.jsonObject["message"]!!.jsonObject))
                val expect = step.jsonObject["expect"]!!.jsonObject
                val at = "$name, step ${i + 1}"
                assertEquals(at, expect["shown_id"]!!.jsonPrimitive.contentOrNull, state.shownId)
                assertEquals(at, expect["text"]!!.jsonPrimitive.content, state.shown?.text.orEmpty())
                assertEquals(at, expect["status"]!!.jsonPrimitive.contentOrNull, state.shown?.status?.name?.lowercase())
                assertEquals(at, expect["skipped"]!!.jsonPrimitive.boolean, state.skipped)
                // Suggestions checked by id, on the card or not.
                expect["also"]?.jsonArray?.forEach { one ->
                    val id = one.jsonObject["id"]!!.jsonPrimitive.content
                    val found = state.suggestions.firstOrNull { it.id == id }
                    assertEquals("$at, $id", one.jsonObject["text"]!!.jsonPrimitive.content, found?.text)
                    assertEquals("$at, $id", one.jsonObject["status"]!!.jsonPrimitive.content, found?.status?.name?.lowercase())
                }
            }
        }
    }

    /** A relay message as it comes over the wire (what the core parses), for the shared sequences. */
    private fun wire(m: JsonObject): AssistMessage {
        fun str(key: String) = m[key]?.jsonPrimitive?.contentOrNull
        fun bool(key: String) = m[key]?.jsonPrimitive?.booleanOrNull ?: false
        val camel = { w: String -> w.split('_').joinToString("") { it.replaceFirstChar(Char::uppercase) } }
        return when (str("type")) {
            "ready" -> Ready(
                str("session_id")!!,
                LiveMode.from(str("mode")),
                m["allowed_modes"]!!.jsonArray.map { LiveMode.from(it.jsonPrimitive.content) },
                resumed = bool("resumed"),
                meetingType = null
            )

            "suggestion_start" -> SuggestionStart(
                str("suggestion_id")!!,
                str("turn_id"),
                // A kind this card has no button for (prepared, opening) is an answer, as the core reads it.
                SuggestionKind.entries.firstOrNull { it.name == camel(str("kind")!!) } ?: SuggestionKind.Answer,
                speculative = bool("speculative"),
                replaces = str("replaces"),
                mode = LiveMode.from(str("mode")),
                draft = bool("draft")
            )

            "token" -> Token(str("suggestion_id")!!, str("text")!!)

            "suggestion_end" -> SuggestionEnd(str("suggestion_id")!!, EndStatus.valueOf(camel(str("status")!!)))

            "skip" -> Skip(str("suggestion_id"), str("turn_id"))

            "error" -> Error(str("code")!!, str("message").orEmpty(), bool("retry"), str("suggestion_id"), bool("fatal"))

            "better_ready" -> AssistMessage.BetterReady(str("suggestion_id")!!, str("for_suggestion")!!, str("text")!!)

            "new_question" -> AssistMessage.NewQuestion(str("suggestion_id")!!, str("turn_id"))

            "upgrade_hint" -> AssistMessage.UpgradeHint(str("code")!!, str("tier"), str("feature"))

            "notice" -> AssistMessage.Notice(str("code")!!)

            else -> error("No such message in the sequences: ${str("type")}")
        }
    }

    @Test
    fun aFailedSuggestionIsClearedAndEachErrorCodeHasItsSentence() {
        val failed = play(ready, start("s-1"), Token("s-1", "Partly"), Error("provider_timeout", "x", true, "s-1", false))
        assertEquals(SuggestionStatus.Failed, failed.shown?.status)
        assertEquals("", failed.shown?.text)
        assertEquals(AssistProblem.Slow, failed.problem)
        val codes = mapOf(
            "provider_unavailable" to AssistProblem.Slow,
            "model_declined" to AssistProblem.Declined,
            "turned_off" to AssistProblem.Paused,
            "nothing_to_rewrite" to AssistProblem.NothingToRewrite,
            "documents_too_large" to AssistProblem.DocumentsTooLarge,
            "rate_limited" to AssistProblem.TooFast,
            "bad_message" to AssistProblem.BadMessage,
            "relay_busy" to AssistProblem.Busy,
            "practice_busy" to AssistProblem.Busy,
            "wrong_session" to AssistProblem.Session,
            "token_invalid" to AssistProblem.Session
        )
        for ((code, problem) in codes) assertEquals(code, problem, AssistCard.problemOf(code, retry = false, fatal = false))
        // token_expired mid-session waits for a reconnect; a newer ready clears the note.
        val expired = play(ready, Error("token_expired", "x", retry = true, suggestionId = null, fatal = true))
        assertEquals(AssistProblem.Reconnecting, expired.problem)
        assertNull(play(ready.copy(resumed = true), from = expired).problem)
    }

    @Test
    fun providerNotConfiguredShowsTheRelaysFixedMessage() {
        val s = play(ready, Error("provider_not_configured", "Live Assist isn't available yet on this server.", false, null, false))
        assertEquals(AssistProblem.NotSetUp, s.problem)
        assertEquals("Live Assist isn't available yet on this server.", s.problemText)
    }

    @Test
    fun budgetExhaustedHasTwoSentencesAndAHeldQuestionNone() {
        assertEquals(
            AssistProblem.BudgetOff,
            play(ready, Error("budget_exhausted", "x", retry = false, suggestionId = null, fatal = false)).problem
        )
        assertEquals(
            AssistProblem.BudgetWait,
            play(ready, Error("budget_exhausted", "x", retry = true, suggestionId = null, fatal = false)).problem
        )
        // A question the gate holds sends nothing: the card has no problem and nothing streaming.
        val held = play(ready, AssistMessage.Turn("t-1", other = true, text = "What about the second invoice?", final = true))
        assertNull(held.problem)
        assertNull(held.shown)
    }

    @Test
    fun modeChangesKeepTheirReasonUnlessAskedFor() {
        val s = play(ready, AssistMessage.ModeChanged(LiveMode.Fast, ModeReason.Budget))
        assertEquals(LiveMode.Fast to ModeReason.Budget, s.modeChange)
        assertNull(play(AssistMessage.ModeChanged(LiveMode.Deep, ModeReason.Requested), from = s).modeChange)
        assertTrue(play(AssistMessage.ModeChanged(LiveMode.CaptionsOnly, ModeReason.Budget), from = s).captionsOnly)
    }

    @Test
    fun practiceShowsItsQuestionNumberAndItsEnd() {
        val s = play(ready, AssistMessage.PracticeQuestion("pq-3", "q-3", 3, 8, "Tell me about a deadline you missed."))
        assertEquals(3 to 8, s.practice)
        assertEquals("Tell me about a deadline you missed.", s.turns["q-3"])
        assertEquals(8, play(AssistMessage.PracticeDone(8), from = s).practiceDone)
        // A question that can't be written fails twice with retry, then the next practice_next gets practice_done.
        val failing =
            play(
                Error("practice_busy", "x", true, null, false),
                Error("practice_busy", "x", true, null, false),
                AssistMessage.PracticeDone(3),
                from = s
            )
        assertEquals(3, failing.practiceDone)
    }

    @Test
    fun theThinkingLevelAndItsWaitsComeFromTheRelayAndAChoiceShowsAtOnce() {
        val info = ThinkingInfo(ThinkingLevel.Less, "claude-haiku-5-5", FirstWords(380, 1_500, 12_000, measured = true))
        val older = play(ready)
        assertFalse("a relay before 1.9.0-s: no answer controls", older.controls)
        assertNull(older.waits)
        val s = play(ready.copy(thinking = info, hintLevel = HintLevel.Natural))
        assertTrue(s.controls)
        assertEquals(ThinkingLevel.Less, s.thinking)
        assertEquals(HintLevel.Natural, s.style)
        // Picked on the card: shown at once, before the relay says it.
        val chosen = play(AssistMessage.Choice(HintLevel.Natural, ThinkingLevel.More), from = s)
        assertEquals(ThinkingLevel.More, chosen.thinking)
        val told = play(AssistMessage.Thinking(ThinkingInfo(ThinkingLevel.Medium, "m", FirstWords(400, 1_600, 3_100, true))), from = chosen)
        assertEquals(ThinkingLevel.Medium, told.thinking)
        assertEquals(3_100L, told.waits?.more)
        assertEquals(
            "a level this app doesn't know changes nothing",
            ThinkingLevel.Medium,
            play(AssistMessage.Thinking(info.copy(level = null)), from = told).thinking
        )
        // An older relay after a restart: the controls go, and the natural style shows as what it gets, Full answer.
        val back = play(ready, from = told)
        assertFalse(back.controls)
        assertEquals(HintLevel.Full, back.style)
    }

    @Test
    fun theStyleTurnsInOrderAndHumanizeAnswersOnlyWithTheControls() {
        val turns = generateSequence(HintLevel.Keywords) { it.next(controls = true) }.take(5).toList()
        assertEquals(listOf(HintLevel.Keywords, HintLevel.Outline, HintLevel.Full, HintLevel.Natural, HintLevel.Keywords), turns)
        assertEquals(HintLevel.Keywords, HintLevel.Full.next(controls = false))
        assertEquals(HintLevel.Full, HintLevel.Natural.forRelay(controls = false))
        assertEquals(HintLevel.Natural, HintLevel.Natural.forRelay(controls = true))
    }

    @Test
    fun theWaitIsInTenthsUnderTenSecondsAndTenPlusFromThere() {
        assertEquals("0.4", FirstWords.seconds(380, rtl = false))
        assertEquals("1.5", FirstWords.seconds(1_500, rtl = false))
        assertEquals("3", FirstWords.seconds(3_000, rtl = false))
        assertEquals("9.9", FirstWords.seconds(9_940, rtl = false))
        assertEquals("10+", FirstWords.seconds(10_000, rtl = false))
        assertEquals("10+", FirstWords.seconds(48_000, rtl = false))
        assertEquals("the plus stays after the 10 in Urdu", "\u206610+\u2069", FirstWords.seconds(12_000, rtl = true))
        assertEquals("1.5", FirstWords.seconds(1_500, rtl = true))
    }

    @Test
    fun aRewriteTapWaitsForTheRelaysAnswerSoADoubleTapIsNotBilledTwice() {
        val done = play(ready, start("s-1"), Token("s-1", "Yes"), SuggestionEnd("s-1", EndStatus.Done))
        assertTrue(done.rewriteOpen(pendingAt = null))
        // Tapped: closed until the relay starts the rewrite or answers with an error (the card's 1.5 s also opens it).
        val tapped = done.replies
        assertFalse(done.rewriteOpen(tapped))
        val refused = play(Error("rate_limited", "One change at a time: try again in a moment.", true, null, false), from = done)
        assertTrue("an error is the relay's answer", refused.rewriteOpen(tapped))
        val started = play(start("s-2", SuggestionKind.Shorter, replaces = "s-1"), from = done)
        assertFalse("its start opens the gate, but the rewrite is still being written", started.rewriteOpen(tapped))
        val written = play(Token("s-2", "Yes."), SuggestionEnd("s-2", EndStatus.Done), from = started)
        assertTrue(written.rewriteOpen(tapped))
    }

    @Test
    fun rewritesWaitWhileAnAnswerIsWrittenAndRateLimitedKeepsTheAnswer() {
        assertFalse("nothing on the card", CardState().canRewrite)
        val writing = play(ready, start("s-1"), Token("s-1", "Yes"))
        assertFalse(writing.canRewrite)
        val done = play(SuggestionEnd("s-1", EndStatus.Done), from = writing)
        assertTrue(done.canRewrite)
        // A rewrite pressed too soon: the relay says rate_limited (retry, no suggestion named) and the answer stays.
        val limited = play(Error("rate_limited", "One change at a time: try again in a moment.", true, null, false), from = done)
        assertEquals("Yes", limited.shown?.text)
        assertEquals(AssistProblem.TooFast, limited.problem)
        val rewrite = play(start("s-2", SuggestionKind.Detailed, replaces = "s-1"), Token("s-2", "Yes, and in detail"), from = limited)
        assertNull(rewrite.problem)
        assertEquals(SuggestionKind.Detailed, rewrite.shown?.kind)
        assertFalse(rewrite.canRewrite)
    }

    @Test
    fun theOutputContractsParts() {
        val p = SuggestionText.parse(
            "Yes, **4,200** holds.\n- Delivery **Thursday**\n- PO number\n- Third\n- Fourth\nSay next: Shall I send the quote?\nUrdu: وہ ریٹ پوچھ رہے ہیں"
        )
        assertEquals("Yes, **4,200** holds.", p.first)
        assertEquals(3, p.bullets.size)
        assertEquals("Shall I send the quote?", p.sayNext)
        assertEquals("Urdu" to "وہ ریٹ پوچھ رہے ہیں", p.language)
        assertEquals(listOf("Yes, " to false, "4,200" to true, " holds." to false), SuggestionText.boldParts(p.first))
    }

    @Test
    fun thePlansLinesComeFromCodesAndAGoDeeperRefusedIsALineNotAProblem() {
        val answered = play(ready, start("s-1"), Token("s-1", "We ship weekly."), SuggestionEnd("s-1", EndStatus.Done))
        val locked = AssistCard.reduce(answered, AssistMessage.UpgradeHint("tier_locked", "standard", null))
        assertEquals("tier_locked", locked.hint?.code)
        assertEquals("standard", locked.hint?.tier)
        assertEquals("the relay answered the Go deeper: the chips open again", answered.replies + 1, locked.replies)
        assertEquals("the answer on the card stays", "We ship weekly.", locked.shown?.text)
        // The same line again is a new line (its 8 s start again).
        val again = AssistCard.reduce(locked, AssistMessage.UpgradeHint("tier_locked", "standard", null))
        assertTrue(again.hint!!.serial > locked.hint!!.serial)
        // In the grace a Go deeper is refused with an error: a line, never a problem.
        val grace = AssistCard.reduce(answered, Error("deeper_unavailable_in_grace", "x", false, null, false))
        assertEquals("deeper_unavailable_in_grace", grace.hint?.code)
        assertNull(grace.problem)
        assertEquals("budget_light", AssistCard.reduce(answered, AssistMessage.Notice("budget_light")).hint?.code)
        assertNull(AssistCard.reduce(locked, AssistMessage.HintSeen).hint)
    }

    @Test
    fun aBetterAnswerIsOfferedOnlyForTheAnswerOnTheCardAndNeverSwappedIn() {
        val answered = play(ready, start("s-1"), Token("s-1", "About 40 shops."), SuggestionEnd("s-1", EndStatus.Done))
        val offered = AssistCard.reduce(answered, AssistMessage.BetterReady("s-2", "s-1", "About forty shops, every week."))
        assertEquals("s-1", offered.shownId)
        assertEquals("s-2", offered.betterOffer?.suggestionId)
        // Show: the better one on the card, the one before among the earlier answers.
        val shown = AssistCard.reduce(offered, AssistMessage.ShowWaiting)
        assertEquals("s-2", shown.shownId)
        assertEquals("About forty shops, every week.", shown.shown?.text)
        assertEquals(SuggestionStatus.Done, shown.shown?.status)
        assertEquals("About 40 shops.", shown.suggestions.first { it.id == "s-1" }.text)
        assertNull(shown.betterOffer)
        // For an answer no longer on the card: dropped, and an offer whose answer left the card goes with it.
        assertNull(AssistCard.reduce(answered, AssistMessage.BetterReady("s-9", "s-0", "Old")).betterOffer)
        val moved = play(start("s-3", turn = "t-2"), from = offered)
        assertNull(moved.betterOffer)
    }

    @Test
    fun aNewQuestionWaitsOffTheCardWhileTheAnswerIsReadUntilShow() {
        // Card v2 has the bar with Show.
        val reading =
            play(
                ready,
                start("s-1"),
                Token("s-1", "We ship weekly."),
                SuggestionEnd("s-1", EndStatus.Done),
                from = CardState(cardV2 = true)
            )
        val asked = play(
            AssistMessage.Turn("o-13", other = true, text = "And the price?", final = true),
            AssistMessage.NewQuestion("s-2", "o-13"),
            start("s-2", turn = "o-13"),
            Token("s-2", "It is 40 dollars."),
            from = reading
        )
        assertEquals("what is being read stays", "s-1", asked.shownId)
        assertEquals("s-2", asked.newQuestion?.id)
        assertEquals("o-13", asked.waitingTurn)
        val shown = AssistCard.reduce(asked, AssistMessage.ShowWaiting)
        assertEquals("s-2", shown.shownId)
        assertNull(shown.newQuestion)
        // A waiting answer that goes without words takes its bar with it.
        val gone = play(
            AssistMessage.NewQuestion("s-2", "o-13"),
            start("s-2", turn = "o-13"),
            SuggestionEnd("s-2", EndStatus.Cancelled),
            from = reading
        )
        assertNull(gone.newQuestion)
        assertNull(gone.waitingId)
        // With nothing on the card to read, the new answer takes it at once.
        val empty = play(ready, AssistMessage.NewQuestion("s-1", "t-1"), start("s-1"), from = CardState(cardV2 = true))
        assertEquals("s-1", empty.shownId)
        assertNull(empty.newQuestion)
        // A better answer for the one being read and a new question both wait: the card shows the new question's bar,
        // so Show opens the new question, and the better answer of the old one goes with it.
        val both = AssistCard.reduce(asked, AssistMessage.BetterReady("s-3", "s-1", "We ship every Monday."))
        assertEquals("s-3", both.betterOffer?.suggestionId)
        val opened = AssistCard.reduce(both, AssistMessage.ShowWaiting)
        assertEquals("s-2", opened.shownId)
        assertNull(opened.betterOffer)
        assertNull(opened.better)
    }

    /** The old card (flag off) has no Show: a new question's answer takes the card as it starts, as before part 2. */
    @Test
    fun onTheOldCardANewQuestionsAnswerTakesTheCardAsItStarts() {
        val reading = play(ready, start("s-1"), Token("s-1", "We ship weekly."), SuggestionEnd("s-1", EndStatus.Done))
        val asked = play(AssistMessage.NewQuestion("s-2", "o-13"), start("s-2", turn = "o-13"), Token("s-2", "40 dollars."), from = reading)
        assertEquals("s-2", asked.shownId)
        assertEquals("40 dollars.", asked.shown?.text)
        assertNull(asked.waitingId)
        assertNull(asked.newQuestion)
        // A session whose answers come marked is drawn on card v2 with the flag off too: there it waits.
        val marked = play(ready.copy(keyWords = true), start("s-1"), Token("s-1", "We ship weekly."), SuggestionEnd("s-1", EndStatus.Done))
        assertEquals("s-1", play(AssistMessage.NewQuestion("s-2", "o-13"), start("s-2", turn = "o-13"), from = marked).shownId)
    }

    /** PROTOCOL.md `new_question`: the card keeps what I'm reading and shows the new one when I stop. */
    @Test
    fun whenThePersonStopsSpeakingTheWaitingNewQuestionTakesTheCard() {
        val reading =
            play(
                ready,
                start("s-1"),
                Token("s-1", "We ship weekly."),
                SuggestionEnd("s-1", EndStatus.Done),
                from = CardState(cardV2 = true)
            )
        val asked = play(AssistMessage.NewQuestion("s-2", "o-13"), start("s-2", turn = "o-13"), Token("s-2", "40 dollars."), from = reading)
        assertEquals("s-1", asked.shownId)
        val stopped = AssistCard.reduce(asked, AssistMessage.MeStopped)
        assertEquals("s-2", stopped.shownId)
        assertNull(stopped.waitingId)
        // Nothing waiting: stopping changes nothing; a better answer still waits for Show (never swapped in).
        assertEquals(reading, AssistCard.reduce(reading, AssistMessage.MeStopped))
        val better = AssistCard.reduce(reading, AssistMessage.BetterReady("s-3", "s-1", "Every Monday."))
        assertEquals("s-1", AssistCard.reduce(better, AssistMessage.MeStopped).shownId)
    }

    /** A new question's answer still being written when the connection dropped is cleared, and its bar with it. */
    @Test
    fun aResumedReadyOrALostStreamTakesAWaitingAnswerStillBeingWritten() {
        val reading =
            play(
                ready,
                start("s-1"),
                Token("s-1", "We ship weekly."),
                SuggestionEnd("s-1", EndStatus.Done),
                from = CardState(cardV2 = true)
            )
        val asked = play(AssistMessage.NewQuestion("s-2", "o-13"), start("s-2", turn = "o-13"), Token("s-2", "40"), from = reading)
        for (gone in listOf(ready.copy(resumed = true), AssistMessage.Lost(setOf("s-2")))) {
            val after = AssistCard.reduce(asked, gone)
            assertNull("$gone", after.waitingId)
            assertNull("$gone", after.waitingTurn)
            assertNull("$gone", after.newQuestion)
            assertEquals("$gone", "s-1", after.shownId)
        }
        // A finished one waits on: it has its whole answer.
        val finished = AssistCard.reduce(asked, SuggestionEnd("s-2", EndStatus.Done))
        assertEquals("s-2", AssistCard.reduce(finished, ready.copy(resumed = true)).newQuestion?.id)
    }

    /** Saving hours' line says why the mode changed: that change gets no note of its own, then or after the line goes. */
    @Test
    fun savingHoursCoversItsModeChangeForGoodInEitherOrder() {
        val answered = play(ready, start("s-1"), Token("s-1", "We ship weekly."), SuggestionEnd("s-1", EndStatus.Done))
        val budget = AssistMessage.ModeChanged(LiveMode.Fast, ModeReason.Budget)
        for (order in listOf(listOf(AssistMessage.Notice("budget_light"), budget), listOf(budget, AssistMessage.Notice("budget_light")))) {
            val lined = AssistCard.reduce(order, answered)
            assertEquals(LiveMode.Fast, lined.mode)
            assertNull("$order", lined.modeChange)
            assertNull("$order", AssistCard.reduce(lined, AssistMessage.HintSeen).modeChange)
        }
        // The minutes line covers captions-only's note only while it shows: then the card says why suggestions stopped.
        val minutes = AssistCard.reduce(
            listOf(AssistMessage.Notice("live_minutes_used"), AssistMessage.ModeChanged(LiveMode.CaptionsOnly, ModeReason.AssistTime)),
            answered
        )
        assertEquals(LiveMode.CaptionsOnly to ModeReason.AssistTime, minutes.modeChange)
        assertEquals("live_minutes_used", minutes.hint?.code)
        // Another budget change later, with no line about it, has its note.
        assertEquals(LiveMode.Fast to ModeReason.Budget, AssistCard.reduce(answered, budget).modeChange)
    }

    /** A one-click start asks the kind of call once: an answer that leaves the card never brings the question back. */
    @Test
    fun theKindOfCallIsAskedOnce() {
        val oneClick = CardState(oneClick = true)
        assertFalse(play(ready, from = oneClick).typeAsked)
        val answered = play(ready, start("s-1"), Token("s-1", "We ship weekly."), from = oneClick)
        assertTrue(answered.typeAsked)
        val cancelled = AssistCard.reduce(answered, SuggestionEnd("s-1", EndStatus.Cancelled))
        assertNull(cancelled.shownId)
        assertTrue(cancelled.typeAsked)
    }

    @Test
    fun aMeetingTypeChosenOnTheCardIsTheSessions() {
        // A one-click start has no prep, so its ready names no meeting type.
        val noPrep = ready.copy(meetingType = null)
        val chosen = play(noPrep, AssistMessage.MeetingChosen(MeetingType.Interview), from = CardState(oneClick = true))
        assertEquals(MeetingType.Interview, chosen.meetingType)
        assertTrue(chosen.oneClick)
        // A later ready (a reconnect) keeps it.
        assertEquals(MeetingType.Interview, AssistCard.reduce(chosen, noPrep.copy(resumed = true)).meetingType)
    }
}
