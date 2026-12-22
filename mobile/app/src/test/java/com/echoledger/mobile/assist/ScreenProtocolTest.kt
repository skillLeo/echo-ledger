package com.echoledger.mobile.assist

import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.boolean
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Screen help's messages both ways (V23-28, PROTOCOL.md `screen_help`, `say_delta`, `screen_answer`). */
class ScreenProtocolTest {
    private fun json(text: String): JsonObject = Json.parseToJsonElement(text).jsonObject

    private fun JsonObject.s(key: String) = this[key]?.jsonPrimitive?.content

    private val picture = ScreenHelp.Encoded(byteArrayOf(1, 2, 3), "AQID", 720, 1600)

    @Test
    fun `a look goes with its question and one picture of the phone's screen, always on a tap`() {
        val sent = json(ClientMessage.ScreenHelp("Why does this fail?", picture).frame(15))
        assertEquals("screen_help", sent.s("type"))
        assertEquals(15, sent["seq"]!!.jsonPrimitive.int)
        assertEquals("Why does this fail?", sent.s("question"))
        assertEquals("auto", sent.s("intent"))
        assertEquals("tap", sent.s("trigger"))
        assertFalse(sent["deeper"]!!.jsonPrimitive.boolean)
        val frame = sent["frame"]!!.jsonObject
        assertEquals("image/jpeg", frame.s("media_type"))
        assertEquals("AQID", frame.s("data"))
        assertEquals(720, frame["width"]!!.jsonPrimitive.int)
        assertEquals(1600, frame["height"]!!.jsonPrimitive.int)
        assertEquals("Phone screen", frame.s("source"))
        assertEquals("me", frame.s("screen_of"))
        assertNull("no text read from the picture", sent["ocr_text"])
    }

    @Test
    fun `a question alone has no picture, Go deeper says so, and none of it shows in a log`() {
        val alone = json(ClientMessage.ScreenHelp("Write a SQL join for orders and users.", null).body())
        assertNull(alone["frame"])
        assertNull(alone["seq"])
        assertEquals("tap", alone.s("trigger"))
        val empty = json(ClientMessage.ScreenHelp("  ", picture, deeper = true).frame(3))
        assertNull("an empty question is left out: the relay answers the latest line", empty["question"])
        assertTrue(empty["deeper"]!!.jsonPrimitive.boolean)
        val long = json(ClientMessage.ScreenHelp("x".repeat(5_000), null).frame(1))
        assertEquals(ScreenHelp.MAX_QUESTION, long.s("question")!!.length)
        val message = ClientMessage.ScreenHelp("my secret question", picture)
        assertFalse(message.toString().contains("secret"))
        assertFalse(message.toString().contains("AQID"))
    }

    @Test
    fun `a screen answer's start, its words and the whole answer are screen help's, never the card's`() {
        val start = RelayDecoder.decode(
            """{"type":"suggestion_start","seq":20,"suggestion_id":"h1","kind":"screen_help","mode":"balanced"}""",
            0,
            null
        ) as RelayEvent.Card
        assertEquals(AssistMessage.ScreenStart("h1"), start.message)
        val card = RelayDecoder.decode("""{"type":"suggestion_start","suggestion_id":"g1","kind":"help_now"}""", 0, null) as RelayEvent.Card
        assertEquals(SuggestionKind.HelpNow, (card.message as AssistMessage.SuggestionStart).kind)

        val delta = RelayDecoder.decode(
            """{"type":"say_delta","seq":30,"suggestion_id":"h1","text":"I'd add an optional ⟦phone⟧ rule.","reset":true}""",
            0,
            null
        ) as RelayEvent.Card
        assertEquals(AssistMessage.SayDelta("h1", "I'd add an optional ⟦phone⟧ rule.", true), delta.message)

        val blocks = (1..8).joinToString(",") { """{"language":"php","code":"line $it","file_hint":null,"note":null}""" }
        val answer = RelayDecoder.decode(
            """{"type":"screen_answer","seq":31,"suggestion_id":"h1","intent":"change","say":"I'd add a rule.",
               "where":"In app/Http/Controllers/UserController.php, in the store method.",
               "plan":[{"file":"app/Models/User.php","change":"+1 line"},{"file":"","change":"new"}],
               "code":[{"language":"php","code":"'phone' => ['nullable'],","file_hint":"app/Http/Controllers/UserController.php",
                        "note":"Validate the phone."},$blocks],
               "open_next":null,"scroll_down":false,"estimate":{"min_minutes":30,"max_minutes":60},"truncated":true,
               "looks_left":59,"edits":[]}""",
            0,
            null
        ) as RelayEvent.Card
        val a = (answer.message as AssistMessage.ScreenAnswered).answer
        assertEquals("h1", a.suggestionId)
        assertEquals("change", a.intent)
        assertEquals("I'd add a rule.", a.say)
        assertEquals("In app/Http/Controllers/UserController.php, in the store method.", a.where)
        assertEquals(1, a.plan.size)
        assertEquals("+1 line", a.plan.single().change)
        assertEquals("at most six blocks", 6, a.code.size)
        assertEquals("app/Http/Controllers/UserController.php", a.code.first().title)
        assertEquals("Validate the phone.", a.code.first().note)
        assertEquals("php", a.code[1].title)
        assertEquals(30 to 60, a.estimate)
        assertTrue(a.truncated)
        assertEquals(59, a.looksLeft)
        assertNull(a.openNext)
        assertTrue(a.laidOut)
        assertTrue(a.hasCode)
        assertFalse("its words never show in a log", a.toString().contains("rule"))

        val bare = RelayDecoder.decode("""{"type":"screen_answer","suggestion_id":"h2","say":"Plain.","intent":"auto"}""", 0, null)
        val plain = ((bare as RelayEvent.Card).message as AssistMessage.ScreenAnswered).answer
        assertEquals("explain", plain.intent)
        assertTrue(plain.code.isEmpty())
        assertNull(plain.looksLeft)
        assertFalse(plain.hasCode)
    }
}
