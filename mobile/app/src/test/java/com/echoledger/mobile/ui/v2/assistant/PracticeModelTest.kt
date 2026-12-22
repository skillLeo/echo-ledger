package com.echoledger.mobile.ui.v2.assistant

import com.echoledger.mobile.assist.PracticeEvent
import com.echoledger.mobile.assist.PracticeMic
import com.echoledger.mobile.assist.PracticeQuestion
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Practice's rules on the phone (V23-24, as the desktop's V23-23): the hold, the 4 s answer, the pause, the pace. */
class PracticeModelTest {
    private val q1 = PracticeEvent.Question("q-1", "o-1", 1, 5, "Tell me about yourself.", prepared = true)

    private fun asked(prepared: String? = "I am ⟦Ayesha⟧, a ⟦designer⟧. I led two launches.") =
        Practice.reading(Practice.question(PracticeUi(), q1, prepared), false, 1_000)

    private fun feedback(wpm: Int? = 130, fillers: Int? = 1, words: Int? = 100, tip: String? = "Say the result first.") =
        PracticeEvent.Feedback("q-1", 1, "Clear.", tip, "Better…", null, words, wpm, fillers, "Prepared…")

    @Test
    fun `the prepared answer is held until the person's own answer after the question`() {
        val ui = asked()
        assertTrue(ui.holds)
        assertEquals("I am ⟦Ayesha⟧, a ⟦designer⟧. I led two launches.", ui.prepared)
        // Key words and the first sentence may show; the whole answer waits.
        val two = Practice.hintMore(Practice.hintMore(ui))
        assertEquals(2, two.hintStep)
        assertFalse(two.canHintMore)
        assertEquals(2, Practice.hintMore(two).hintStep)
        // A turn that began before the question is not the answer.
        val before = Practice.final(ui, "um, hello", 2_000, begunBeforeQuestion = true)
        assertTrue(before.holds)
        val answered = Practice.final(ui, "I am a designer.", 3_000, begunBeforeQuestion = false)
        assertFalse(answered.holds)
        assertTrue(Practice.hintMore(Practice.hintMore(Practice.hintMore(answered))).hintStep == 3)
    }

    @Test
    fun `trouble hearing the person lets the hold go`() {
        val ui = Practice.trouble(asked(), PracticeMic.Trouble.Unavailable)
        assertFalse(ui.holds)
        assertTrue(Practice.hintMore(Practice.hintMore(Practice.hintMore(ui))).hintStep == 3)
    }

    @Test
    fun `the answer is done 4 s after the person stops speaking, never while the question is read`() {
        val reading = Practice.question(PracticeUi(), q1, null)
        assertEquals(Practice.Tick.Nothing, Practice.tick(reading, 60_000))
        val ui = Practice.final(asked(), "I am a designer.", 10_000, begunBeforeQuestion = false)
        assertEquals(Practice.Tick.Nothing, Practice.tick(ui, 13_999))
        assertEquals(Practice.Tick.Answered, Practice.tick(ui, 14_000))
        // Still speaking (a partial under way): not done.
        val speaking = Practice.partial(ui, "and then", 13_000)
        assertEquals(Practice.Tick.Nothing, Practice.tick(speaking, 20_000))
        // Sent: no second answer.
        assertEquals(Practice.Tick.Nothing, Practice.tick(Practice.answered(ui, feedback = true), 20_000))
    }

    @Test
    fun `a pause over 3 s before answering shows the tip once`() {
        val ui = asked()
        assertEquals(Practice.Tick.Nothing, Practice.tick(ui, 3_999))
        val shown = Practice.tick(ui, 4_000)
        assertTrue(shown is Practice.Tick.Shown)
        val tipped = (shown as Practice.Tick.Shown).ui
        assertTrue(tipped.pauseTip)
        assertEquals(Practice.Tick.Nothing, Practice.tick(tipped, 9_000))
        assertFalse("speaking puts it away", Practice.partial(tipped, "Well", 9_500).pauseTip)
    }

    @Test
    fun `the pace is calm, a bit fast or a bit slow, then follows the person's own`() {
        assertEquals(Pace.Calm, Practice.pace(130, emptyList()))
        assertEquals(Pace.Calm, Practice.pace(165, emptyList()))
        assertEquals(Pace.Fast, Practice.pace(175, emptyList()))
        assertEquals(Pace.Slow, Practice.pace(85, emptyList()))
        assertNull(Practice.pace(null, emptyList()))
        // A fast speaker's own pace is never flagged after three answers.
        assertEquals(Pace.Calm, Practice.pace(185, listOf(180, 182, 178)))
        assertEquals(Pace.Fast, Practice.pace(210, listOf(180, 182, 178)))
    }

    @Test
    fun `fillers are said only above about 4 per 100 words`() {
        assertFalse(Practice.manyFillers(4, 100))
        assertTrue(Practice.manyFillers(5, 100))
        assertFalse(Practice.manyFillers(null, 100))
        assertFalse(Practice.manyFillers(3, 0))
    }

    @Test
    fun `the hint's key words are the marked ones, else the longest words, and its first sentence`() {
        assertEquals(listOf("Ayesha", "designer"), Practice.keyWords("I am ⟦Ayesha⟧, a ⟦designer⟧. I led two launches."))
        assertEquals(5, Practice.keyWords("I managed several important migrations across different platforms").size)
        assertEquals("I am Ayesha, a designer.", Practice.firstSentence("I am ⟦Ayesha⟧, a ⟦designer⟧. I led two launches."))
        assertEquals("Plain words", Practice.plain("⟦Plain⟧ words"))
    }

    @Test
    fun `feedback keeps the pace, what went well and the questions to practise again`() {
        val ui = Practice.feedback(asked(), feedback())
        assertEquals(PracticePhase.Feedback, ui.phase)
        assertEquals(listOf(130), ui.wpms)
        assertEquals(listOf("Clear."), ui.wentWell)
        assertEquals(listOf("Tell me about yourself."), ui.again.map { it.text })
        assertFalse(ui.holds)
        // Another question's feedback is not this one's.
        val other = Practice.feedback(asked(), feedback().copy(questionId = "q-9"))
        assertNull(other.feedback)
    }

    @Test
    fun `say it in Urdu first, then its English, a fresh answer in English`() {
        val urdu = Practice.urduFirst(asked())
        assertTrue(urdu.urduFirst)
        val spoke = Practice.final(urdu, "Main designer hoon.", 5_000, begunBeforeQuestion = false)
        val english = Practice.english(spoke, PracticeEvent.English("q-1", "I am a designer."))
        assertEquals("I am a designer.", english.english)
        assertFalse(english.spoke)
        assertFalse(english.urduFirst)
        assertEquals("", english.heard)
    }

    @Test
    fun `a refusal gives Next question back, ending keeps how it ended`() {
        val asking = Practice.asking(asked())
        assertTrue(asking.nextAsked)
        val refused = Practice.refused(asking, "no_answer")
        assertFalse(refused.nextAsked)
        assertEquals("no_answer", refused.problem)
        val ended = Practice.ended(asked(), PracticeEnd.Recording)
        assertEquals(PracticePhase.Done, ended.phase)
        assertEquals(PracticeEnd.Recording, ended.ended)
        assertEquals(PracticeEnd.Recording, Practice.ended(ended, PracticeEnd.Person).ended)
    }

    @Test
    fun `a model's question gets its hint from the suggestion written for its turn`() {
        val q = PracticeEvent.Question("q-2", "o-2", 2, 5, "Why us?")
        val ui = Practice.reading(Practice.question(PracticeUi(), q, null), false, 0)
        val started = Practice.suggestionStart(ui, "g-1", "o-2")
        val written = Practice.token(Practice.token(started, "g-1", "Because ⟦growth⟧"), "g-9", " ignored")
        // The source keeps its marks (the key words); what is shown has them off.
        assertEquals("Because ⟦growth⟧", written.hintSource)
        assertEquals("Because growth", Practice.plain(written.hintSource))
        assertEquals(ui, Practice.suggestionStart(ui, "g-2", "o-other"))
    }

    private val hint = "I want ⟦more responsibility⟧ and a ⟦bigger team⟧. My current role has no room to grow.\n" +
        "Urdu: وہ پوچھ رہے ہیں کہ آپ موجودہ نوکری کیوں چھوڑنا چاہتے ہیں۔"

    @Test
    fun `the hint leaves out the line that explains the question, which Explain in Urdu shows`() {
        val text = Practice.hintText(hint)
        assertFalse(text.contains("Urdu:"))
        assertEquals(listOf("more responsibility", "bigger team"), Practice.keyWords(text))
        assertEquals(
            listOf("enjoy", "customers", "travelling", "cities"),
            Practice.keyWords("Say that you enjoy customers and travelling between cities.")
        )
        assertEquals(listOf("enjoy customers", "travel"), Practice.keyWords("Say you **enjoy customers** and **travel**."))
        assertEquals("I want more responsibility and a bigger team.", Practice.firstSentence(text))
        val urdu = "وہ پوچھ رہے ہیں کہ آپ موجودہ نوکری کیوں چھوڑنا چاہتے ہیں۔"
        assertEquals(Practice.Explanation("Urdu", urdu), Practice.explanation(hint))
        assertEquals("Roman Urdu", Practice.explanation("Say it.\nRoman Urdu: Woh poochh rahe hain")?.language)
        assertNull(Practice.explanation("Just the answer."))
        assertEquals("I want a team.", Practice.hintText("I want a team.\nSay next: ask about the role"))
    }

    @Test
    fun `the first sentence never gives the whole hint, an outline's first point, at most 12 words`() {
        val outline = "- retry with no idempotency key on the payment call\n- added the key and a test for it\n" +
            "- double charges stopped the same day"
        assertEquals("retry with no idempotency key on the payment call", Practice.firstSentence(outline))
        val long = "I fixed a payment bug where customers were charged twice because the retry had no key and nobody noticed for weeks\n" +
            "Then I added a test"
        assertEquals(12, Practice.firstSentence(long).split(" ").size)
        assertTrue(Practice.firstSentence(long).endsWith("…"))
        // A whole hint in one long line: at most half of it.
        assertEquals(10, Practice.firstSentence(long.lines().first()).split(" ").size)
        // One short sentence alone: its first half, never all of it.
        assertEquals("I added an idempotency…", Practice.firstSentence("I added an idempotency key to the retry"))
        for (h in listOf(outline, long, "I added an idempotency key to the retry", Practice.hintText(hint))) {
            assertTrue(Practice.firstSentence(h) != Practice.plainHint(h))
        }
    }

    @Test
    fun `the end's questions to practise again are the two answers with the most to work on, in the order asked`() {
        fun f(id: String, good: String, englishFix: String? = null, fillers: Int = 1, words: Int = 80) =
            PracticeEvent.Feedback(id, 1, good, "", "", englishFix, words, 120, fillers, null)
        val log = listOf(
            PracticeRecord("1", "Tell me about yourself.", true, f("1", "A warm start.")),
            PracticeRecord("2", "Why this company?", true, f("2", "Clear.", englishFix = "x", fillers = 9, words = 60)),
            PracticeRecord("3", "Your weakness?", false, null),
            PracticeRecord("4", "Where in 5 years?", false, f("4", "You stayed calm."))
        )
        val again = Practice.again(log)
        assertEquals(listOf("Why this company?", "Your weakness?"), again.map { it.text })
        // Two or fewer asked: all of them.
        assertEquals(log.take(2), Practice.again(log.take(2)))
        // As Practice these again asks them: a prepared one with its answer, the other likely.
        val answers = mapOf(PracticeController.key("Why this company?") to "Because…")
        assertEquals(
            listOf(PracticeQuestion("Why this company?", "Because…", "prepared"), PracticeQuestion("Your weakness?", "", "likely")),
            PracticeController.againQuestions(again, answers)
        )
    }

    @Test
    fun `practice these again counts only the chosen questions that aren't follow-ups, and ends after the last`() {
        val chosen = PracticeEvent.Question("q-1", "o-1", 7, 20, "Why us?", prepared = true)
        val followUp = chosen.copy(questionId = "q-2", followUp = true)
        val model = chosen.copy(questionId = "q-3", prepared = false)
        assertTrue(Practice.countsAsChosen(chosen))
        assertFalse(Practice.countsAsChosen(followUp))
        assertFalse(Practice.countsAsChosen(model))
        assertFalse(Practice.countsAsChosen(chosen.copy(attempt = 2)))
        // "Question 1 of 2", a follow-up keeps its question's number; without chosen questions the relay's own numbers.
        assertEquals(1 to 2, Practice.numbers(2, 1, chosen).let { it.index to it.total })
        assertEquals(1 to 2, Practice.numbers(2, 1, followUp).let { it.index to it.total })
        assertEquals(7 to 20, Practice.numbers(null, 3, chosen).let { it.index to it.total })
        assertFalse(Practice.finishedHere(2, 1))
        assertTrue(Practice.finishedHere(2, 2))
        assertFalse(Practice.finishedHere(null, 9))
    }

    @Test
    fun `a hint asked before the relay wrote one says Finding a hint, Explain in Urdu waits for its line`() {
        val q = PracticeEvent.Question("q-2", "o-2", 2, 5, "Why us?")
        val ui = Practice.reading(Practice.question(PracticeUi(), q, null), false, 0)
        assertTrue(Practice.needsHint(ui))
        val asked = Practice.hintAsked(Practice.hintMore(ui))
        assertFalse(Practice.needsHint(asked))
        assertTrue(asked.findingHint)
        val explaining = Practice.explain(asked)
        assertTrue(explaining.explain)
        assertNull(explaining.explanation)
        val written = Practice.token(Practice.suggestionStart(explaining, "g-1", null), "g-1", hint)
        assertFalse(written.findingHint)
        assertEquals("Urdu", written.explanation?.language)
        // Nothing came: the page says so instead of waiting.
        val none = Practice.suggestionEnd(Practice.token(Practice.suggestionStart(explaining, "g-1", null), "g-1", "Because."), "g-1")
        assertTrue(none.suggestionDone)
        assertNull(none.explanation)
    }
}
