package com.echoledger.mobile.ui.v2

import com.echoledger.mobile.assist.ScreenHelp
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CardState
import com.echoledger.mobile.ui.v2.assist.CodeBlock
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.PlanItem
import com.echoledger.mobile.ui.v2.assist.ScreenAnswer
import com.echoledger.mobile.ui.v2.assist.ScreenAnswers
import com.echoledger.mobile.ui.v2.assist.ScreenAsk
import com.echoledger.mobile.ui.v2.assist.ScreenState
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Screen help's answers on the card (V23-28), as the desktop's answersReducer: the first sentences grow as they come,
 * the whole answer takes their place, a chip's answer keeps the code of the one it rewrites, a failure drops what was
 * shown, and none of it ever touches the card's own answer.
 */
class ScreenAnswersTest {
    private val ready = AssistMessage.Ready("s1", LiveMode.Balanced, emptyList(), false, null)
    private val look = ScreenAsk(looked = true, atMs = 1_000)

    private fun reduce(vararg m: AssistMessage, from: ScreenState = ScreenState()) = m.fold(from, ScreenAnswers::reduce)

    private val code = listOf(CodeBlock("php", "'phone' => ['nullable'],", "app/Http/Controllers/UserController.php", "Validate it."))

    private fun answer(id: String, say: String, looksLeft: Int? = null) = ScreenAnswer(
        id,
        intent = "change",
        say = say,
        where = "In UserController, in store.",
        plan = listOf(PlanItem("app/Http/Controllers/UserController.php", "+2 lines")),
        code = code,
        looksLeft = looksLeft
    )

    @Test
    fun `the first sentences grow as they come, and the whole answer takes their place`() {
        val partial = reduce(
            AssistMessage.ScreenAsked(look),
            AssistMessage.ScreenStart("h1"),
            AssistMessage.SayDelta("h1", "I'd add an optional ⟦phone⟧ rule.", reset = false),
            AssistMessage.SayDelta("h1", "Then save it.", reset = false)
        )
        assertEquals("I'd add an optional ⟦phone⟧ rule. Then save it.", partial.latest!!.say)
        assertTrue(partial.latest!!.partial)
        assertTrue(partial.latest!!.looked)
        assertTrue(partial.waiting)
        assertTrue("an answer still coming is not in the list after the call", partial.finished.isEmpty())

        val done = reduce(AssistMessage.ScreenAnswered(answer("h1", "The whole answer.", looksLeft = 4)), from = partial)
        assertEquals(1, done.answers.size)
        assertEquals("The whole answer.", done.latest!!.say)
        assertFalse(done.latest!!.partial)
        assertEquals(1_000L, done.latest!!.atMs)
        assertTrue(done.latest!!.looked)
        assertEquals(4, done.latest!!.looksLeft)
        assertFalse(done.waiting)
        assertEquals(1, done.finished.size)
    }

    @Test
    fun `a reset clears the sentences shown, a refusal's calm line too`() {
        val s = reduce(
            AssistMessage.ScreenAsked(look),
            AssistMessage.ScreenStart("h1"),
            AssistMessage.SayDelta("h1", "First words.", reset = false),
            AssistMessage.SayDelta("h1", "Let me take a closer look at that and come back to it.", reset = true),
            AssistMessage.SayDelta("h1", "The fallback's words.", reset = true)
        )
        assertEquals("The fallback's words.", s.latest!!.say)
    }

    @Test
    fun `a chip's answer changes only what is said, in the place of the one it rewrites`() {
        val first = reduce(
            AssistMessage.ScreenAsked(look),
            AssistMessage.ScreenStart("h1"),
            AssistMessage.ScreenAnswered(answer("h1", "A long answer about the change.")),
            AssistMessage.SuggestionEnd("h1", EndStatus.Done)
        )
        val chip = ScreenAsk(looked = true, atMs = 2_000, rewriteOf = "h1", rewrite = ScreenHelp.Again.Shorter, again = true)
        val writing = reduce(
            AssistMessage.ScreenAsked(chip),
            AssistMessage.ScreenStart("h2"),
            AssistMessage.SayDelta("h2", "Shorter words.", reset = false),
            from = first
        )
        assertEquals("the first words show with the code they go with", code, writing.latest!!.code)
        assertEquals("Shorter words.", writing.latest!!.say)
        val done = reduce(AssistMessage.ScreenAnswered(ScreenAnswer("h2", say = "Shorter.")), from = writing)
        assertEquals(1, done.answers.size)
        val a = done.latest!!
        assertEquals("h2", a.suggestionId)
        assertEquals("Shorter.", a.say)
        assertEquals(code, a.code)
        assertEquals("In UserController, in store.", a.where)
        assertEquals(ScreenHelp.Again.Shorter, a.rewrite)
        assertEquals(2_000L, a.atMs)
    }

    @Test
    fun `a failure drops the words shown and says why, the next request clears it`() {
        val failed = reduce(
            AssistMessage.ScreenAsked(look),
            AssistMessage.ScreenStart("h1"),
            AssistMessage.SayDelta("h1", "First words.", reset = false),
            AssistMessage.ScreenFailed("provider_unavailable", "Try again.", "h1")
        )
        assertTrue(failed.answers.isEmpty())
        assertEquals("provider_unavailable", failed.error!!.code)
        assertFalse(failed.waiting)
        val again = reduce(AssistMessage.ScreenAsked(look), from = failed)
        assertNull(again.error)
        assertTrue(again.waiting)
        val gaveUp = reduce(AssistMessage.ScreenGaveUp, from = again)
        assertEquals("screen_no_answer", gaveUp.error!!.code)
        assertFalse(gaveUp.waiting)
    }

    @Test
    fun `cancelled or superseded before its answer, its words go, and a done end keeps the answer`() {
        val writing = reduce(
            AssistMessage.ScreenAsked(look),
            AssistMessage.ScreenStart("h1"),
            AssistMessage.SayDelta("h1", "First words.", reset = false)
        )
        val cancelled = reduce(AssistMessage.SuggestionEnd("h1", EndStatus.Cancelled), from = writing)
        assertTrue(cancelled.answers.isEmpty())
        assertFalse(cancelled.waiting)
        val done =
            reduce(AssistMessage.ScreenAnswered(answer("h1", "Done.")), AssistMessage.SuggestionEnd("h1", EndStatus.Done), from = writing)
        assertEquals(1, done.finished.size)
        // The card's own suggestion ends are not screen help's.
        assertEquals(done, reduce(AssistMessage.SuggestionEnd("g7", EndStatus.Cancelled), from = done))
    }

    @Test
    fun `a resumed session keeps the answers, a new one starts with none, and ten are kept`() {
        var s = ScreenState()
        repeat(12) { i ->
            s = reduce(
                AssistMessage.ScreenAsked(look),
                AssistMessage.ScreenStart("h$i"),
                AssistMessage.ScreenAnswered(answer("h$i", "Answer $i.")),
                from = s
            )
        }
        assertEquals(ScreenAnswers.KEPT, s.answers.size)
        assertEquals("h11", s.latest!!.suggestionId)
        val asked = reduce(AssistMessage.ScreenAsked(look), from = s)
        val resumed = reduce(ready.copy(resumed = true), from = asked)
        assertEquals(ScreenAnswers.KEPT, resumed.answers.size)
        assertFalse("the request in flight gets no answer", resumed.waiting)
        assertTrue(reduce(ready, from = s).answers.isEmpty())
    }

    @Test
    fun `copy all is every finished answer's words and code, without the key words' marks`() {
        val text = ScreenAnswers.copyAll(
            listOf(
                answer("h1", "Add a ⟦phone⟧ rule."),
                ScreenAnswer("h2", say = "Partial.", partial = true),
                ScreenAnswer("h3", say = "Plain.")
            )
        )
        assertEquals("Add a phone rule.\n\n'phone' => ['nullable'],\n\n---\n\nPlain.", text)
    }

    /** One row of chips (D3): whose answer came last, by the order of the messages (never by when the screen drew them). */
    @Test
    fun `screen help's answer is the newest from its first words until the card's next answer`() {
        fun cardAnswer(id: String, turn: String) = listOf(
            AssistMessage.SuggestionStart(id, turn, SuggestionKind.Answer, false, null, LiveMode.Balanced, false),
            AssistMessage.Token(id, "The card's answer."),
            AssistMessage.SuggestionEnd(id, EndStatus.Done)
        )
        val card = AssistCard.reduce(listOf(ready) + cardAnswer("g1", "t1"), CardState(cardV2 = true))
        assertFalse(card.screenNewest)
        val words = AssistCard.reduce(listOf(AssistMessage.ScreenAsked(look), AssistMessage.ScreenStart("h1")), card)
        assertFalse("asked, nothing said yet", words.screenNewest)
        val first = AssistCard.reduce(words, AssistMessage.SayDelta("h1", "Screen words.", reset = false))
        assertTrue("its first words", first.screenNewest)
        val whole = AssistCard.reduce(
            listOf(AssistMessage.ScreenAnswered(answer("h1", "Screen answer.")), AssistMessage.SuggestionEnd("h1", EndStatus.Done)),
            first
        )
        assertTrue(whole.screenNewest)
        // The card's next answer: its own chips come back.
        val next = AssistCard.reduce(cardAnswer("g2", "t2"), whole)
        assertFalse(next.screenNewest)
        // A newer look's first words dropped: the earlier answer is the latest again, and the card's stays the newest.
        val dropped = AssistCard.reduce(
            listOf(AssistMessage.ScreenAsked(look), AssistMessage.ScreenStart("h2"), AssistMessage.SayDelta("h2", "Half.", reset = false)),
            next
        )
        assertTrue(dropped.screenNewest)
        val gone = AssistCard.reduce(dropped, AssistMessage.SuggestionEnd("h2", EndStatus.Cancelled))
        assertEquals("h1", gone.screen.latest!!.suggestionId)
        assertTrue("still the screen's, as it was when h2 started", gone.screenNewest)
        // A new session starts with the card's.
        val third = AssistCard.reduce(next, AssistMessage.ScreenAnswered(answer("h3", "Third.")))
        val again = AssistCard.reduce(third, ready.copy(sessionId = "s2"))
        assertFalse(again.screenNewest)
    }

    @Test
    fun `screen help never touches the card's own answer`() {
        val card = AssistCard.reduce(
            listOf(
                ready.copy(keyWords = true),
                AssistMessage.SuggestionStart("g1", "t1", SuggestionKind.Answer, false, null, LiveMode.Balanced, false),
                AssistMessage.Token("g1", "The card's answer."),
                AssistMessage.SuggestionEnd("g1", EndStatus.Done)
            ),
            CardState(cardV2 = true)
        )
        val after = AssistCard.reduce(
            listOf(
                AssistMessage.ScreenAsked(look),
                AssistMessage.ScreenStart("h1"),
                AssistMessage.SayDelta("h1", "Screen words.", reset = false),
                AssistMessage.ScreenAnswered(answer("h1", "Screen answer.")),
                AssistMessage.SuggestionEnd("h1", EndStatus.Done),
                AssistMessage.ScreenFailed("frame_invalid", "", null)
            ),
            card
        )
        assertEquals("g1", after.shownId)
        assertEquals("The card's answer.", after.shown!!.text)
        assertEquals(card.suggestions, after.suggestions)
        assertNull("a screen error is not the card's problem", after.problem)
        assertEquals(card.replies, after.replies)
        assertEquals("Screen answer.", after.screen.latest!!.say)
        assertEquals("frame_invalid", after.screen.error!!.code)
    }
}
