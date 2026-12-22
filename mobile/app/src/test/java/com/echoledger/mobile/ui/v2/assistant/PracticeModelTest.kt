package com.echoledger.mobile.ui.v2.assistant

import com.echoledger.mobile.assist.PracticeEvent
import com.echoledger.mobile.assist.PracticeMic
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
        assertEquals(4, Practice.keyWords("I managed several important migrations across different platforms").size)
        assertEquals("I am Ayesha, a designer.", Practice.firstSentence("I am ⟦Ayesha⟧, a ⟦designer⟧. I led two launches."))
        assertEquals("Plain words", Practice.plain("⟦Plain⟧ words"))
    }

    @Test
    fun `feedback keeps the pace, what went well and the questions to practise again`() {
        val ui = Practice.feedback(asked(), feedback())
        assertEquals(PracticePhase.Feedback, ui.phase)
        assertEquals(listOf(130), ui.wpms)
        assertEquals(listOf("Clear."), ui.wentWell)
        assertEquals(listOf("Tell me about yourself."), ui.again)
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
        assertEquals("Because growth", written.hintSource)
        assertEquals(ui, Practice.suggestionStart(ui, "g-2", "o-other"))
    }
}
