package com.echoledger.mobile.assist

import com.echoledger.mobile.ui.v2.assist.AssistMessage
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Practice's messages both ways (V23-24, as the desktop's V23-08 and V23-23) and the settings a prep or practice sends. */
class PracticeProtocolTest {
    private fun json(text: String): JsonObject = Json.parseToJsonElement(text).jsonObject

    private fun JsonObject.s(key: String) = this[key]?.jsonPrimitive?.content

    private fun decode(text: String) = RelayDecoder.decode(text, 0, null)

    @Test
    fun `the phone's practice steps carry the question they are about`() {
        val answered = json(ClientMessage.PracticeAnswered("q-2").frame(4))
        assertEquals("practice_answered", answered.s("type"))
        assertEquals("q-2", answered.s("question_id"))
        assertFalse("no question: no id", json(ClientMessage.PracticeAnswered(null).frame(5)).containsKey("question_id"))

        val retry = json(ClientMessage.PracticeRetry.frame(6))
        assertEquals("practice_retry", retry.s("type"))
        assertFalse(retry.containsKey("question_id"))

        val english = json(ClientMessage.PracticeInEnglish("q-2").frame(7))
        assertEquals("practice_in_english", english.s("type"))
        assertEquals("q-2", english.s("question_id"))
        assertEquals("practice_next", json(ClientMessage.PracticeNext.frame(8)).s("type"))
    }

    @Test
    fun `a question comes as a practice event and as the card's question`() {
        val event = decode(
            """{"type":"practice_question","seq":3,"question_id":"q-1","turn_id":"o-9","index":1,"total":8,
               "text":"Tell me about yourself.","prepared":true,"follow_up":false,"attempt":1}"""
        ) as RelayEvent.Practice
        val q = event.event as PracticeEvent.Question
        assertEquals("q-1", q.questionId)
        assertEquals("o-9", q.turnId)
        assertEquals(1, q.index)
        assertEquals(8, q.total)
        assertEquals("Tell me about yourself.", q.text)
        assertTrue(q.prepared)
        assertFalse(q.followUp)
        assertTrue(event.card is AssistMessage.PracticeQuestion)
        assertFalse("no words in its log line", q.toString().contains("yourself"))
    }

    @Test
    fun `feedback is gentle words and counts, never a score`() {
        val event = decode(
            """{"type":"practice_feedback","seq":4,"question_id":"q-1","attempt":2,"good":"Clear example.","tip":"Say the result first.",
               "better_answer":"I led the move…","english_fix":"I have done → I did","words":120,"wpm":140,"fillers":3,
               "prepared_answer":"In my last role…","score":9}"""
        ) as RelayEvent.Practice
        val f = event.event as PracticeEvent.Feedback
        assertEquals("q-1", f.questionId)
        assertEquals(2, f.attempt)
        assertEquals("Clear example.", f.good)
        assertEquals("Say the result first.", f.tip)
        assertEquals("I led the move…", f.betterAnswer)
        assertEquals("I have done → I did", f.englishFix)
        assertEquals(120, f.words)
        assertEquals(140, f.wpm)
        assertEquals(3, f.fillers)
        assertEquals("In my last role…", f.preparedAnswer)
        assertNull("feedback shows nothing on the card", event.card)
        assertFalse(PracticeEvent.Feedback::class.java.declaredFields.any { it.name.contains("score", ignoreCase = true) })
    }

    @Test
    fun `the English of an Urdu answer, and the end of the practice`() {
        val english = (
            decode(
                """{"type":"practice_english","seq":5,"question_id":"q-1","text":"I worked there for two years."}"""
            ) as RelayEvent.Practice
            ).event
        assertEquals(PracticeEvent.English("q-1", "I worked there for two years."), english)
        val done = decode("""{"type":"practice_done","seq":6,"asked":7}""") as RelayEvent.Practice
        assertEquals(PracticeEvent.Done(7), done.event)
        assertTrue(done.card is AssistMessage.PracticeDone)
    }

    @Test
    fun `a practice's level and language go only with the controls, its mode and language help always`() {
        val settings = AssistSettings.first(null, AssistChoice(), paused = false)
            .copy(mode = "fast", languageHelp = "urdu", practiceLevel = "tough", uiLanguage = "ur", answerLanguage = "roman_urdu")
        val withControls = settings.forRelay(controls = true).fields["settings"]!!.jsonObject
        assertEquals("fast", withControls.s("mode"))
        assertEquals("urdu", withControls.s("language_help"))
        assertEquals("tough", withControls.s("practice_level"))
        assertEquals("ur", withControls.s("ui_language"))
        assertEquals("roman_urdu", withControls.s("answer_language"))
        val plain = settings.forRelay(controls = false).fields["settings"]!!.jsonObject
        assertEquals("fast", plain.s("mode"))
        assertEquals("urdu", plain.s("language_help"))
        assertFalse(plain.containsKey("practice_level"))
        assertFalse(plain.containsKey("ui_language"))
        assertFalse(plain.containsKey("answer_language"))
    }
}
