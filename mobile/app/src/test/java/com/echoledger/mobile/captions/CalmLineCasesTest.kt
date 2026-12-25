package com.echoledger.mobile.captions

import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.boolean
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The shared cases every app's calm rules must pass (caption_lines.json), and the answers the Python reference gave for
 * the same seeded inputs (python_cross_check.json).
 */
class CalmLineCasesTest {
    // Copies: they must equal services/madad-core/data/caption_lines.json and calm-rs/tests/python_cross_check.json.
    private val shared = file("caption_lines.json")
    private val python = file("python_cross_check.json")

    private fun file(name: String): JsonObject = Json.parseToJsonElement(javaClass.getResource("/captions/$name")!!.readText()).jsonObject

    private fun JsonObject.str(key: String): String = getValue(key).jsonPrimitive.content

    private fun JsonObject.int(key: String): Int = getValue(key).jsonPrimitive.int

    private fun JsonObject.rows(key: String): List<JsonElement> = getValue(key).jsonArray

    private fun JsonElement.texts(): List<String> = jsonArray.map { it.jsonPrimitive.content }

    /** `[final words, moving words]` or `[final words, moving words, line finished]`. */
    private fun JsonElement.message(): Message =
        jsonArray.let { Message(it[0].texts(), it[1].texts(), it.getOrNull(2)?.jsonPrimitive?.boolean ?: false) }

    /** A value as the Python wrote it into the file: a tuple is a list, None is null. */
    private fun json(value: Any?): JsonElement = when (value) {
        null -> JsonNull
        is String -> JsonPrimitive(value)
        is Number -> JsonPrimitive(value)
        is Boolean -> JsonPrimitive(value)
        is List<*> -> JsonArray(value.map(::json))
        else -> error("no Python value for $value")
    }

    private val Tag.python: String get() = name.lowercase()

    private fun ops(ops: List<Op>): JsonElement = json(
        ops.map {
            when (it) {
                is Op.Add -> listOf("add", it.i, it.text)
                is Op.Change -> listOf("change", it.i, it.old, it.new)
                is Op.Remove -> listOf("remove", it.i, it.text)
                is Op.Settle -> listOf("settle", it.tag.python, it.old, it.new)
                is Op.Correct -> listOf("correct", it.i, it.old, it.new)
            }
        }
    )

    private fun words(line: CaptionLine): JsonElement = json(line.words.map { listOf(it.text, it.final, it.wish) })

    @Test
    fun `every shared case ends with its words, never gets shorter while someone speaks, and moves no more than without the rules`() {
        val cases = shared.rows("cases").map { it.jsonObject }
        assertTrue("no cases", cases.isNotEmpty())
        for (case in cases) {
            val name = "${case.str("id")} (${case.str("name")})"
            val messages = case.rows("messages").map { it.message() }
            val line = CaptionLine()
            var longest = 0
            for (m in messages) {
                line.update(m.final, m.moving, m.done)
                if (!line.closed) {
                    assertTrue("$name: the line got shorter while speaking", line.words.size >= longest)
                    longest = line.words.size
                }
            }
            assertEquals("$name: words lost at the end", case.str("end"), line.text())
            val without = withoutRules(messages)
            assertTrue("$name: ${line.changesBehind} changes behind, $without without the rules", line.changesBehind <= without)
            println("${case.str("id")} words that moved behind the last two: $without without the rules, ${line.changesBehind} with them")
        }
    }

    @Test
    fun `the matcher gives difflib's opcodes, ties and long lines included`() {
        val pairs = python.rows("settle_pairs").map { it.jsonObject }
        assertEquals(40, pairs.size)
        for (p in pairs) {
            val opcodes = SequenceMatcher(p.getValue("a").texts(), p.getValue("b").texts()).getOpcodes()
            assertEquals("seed ${p.str("seed")}", p["opcodes"], json(opcodes.map { listOf(it.tag.python, it.i1, it.i2, it.j1, it.j2) }))
        }
    }

    @Test
    fun `settling a line gives Python's changes`() {
        for (p in python.rows("settle_pairs").map { it.jsonObject }) {
            val line = CaptionLine()
            line.update(p.getValue("a").texts(), emptyList(), done = true)
            assertEquals("seed ${p.str("seed")}", p["settle"], ops(line.settle(p.getValue("b").texts())))
            assertEquals("seed ${p.str("seed")}", p.getValue("b").texts().joinToString(" "), line.text())
        }
    }

    @Test
    fun `message after message, the changes, the words and the counters are Python's`() {
        val streams = python.rows("update_streams").map { it.jsonObject }
        assertEquals(40, streams.size)
        for (s in streams) {
            val line = CaptionLine()
            val messages = s.rows("messages").map { it.message() }
            val steps = s.rows("steps").map { it.jsonObject }
            assertEquals(messages.size, steps.size)
            messages.zip(steps).forEachIndexed { n, (m, want) ->
                val at = "seed ${s.str("seed")}, message $n"
                assertEquals("$at: changes", want["ops"], ops(line.update(m.final, m.moving, m.done)))
                assertEquals("$at: words", want["words"], words(line))
                assertEquals("$at: closed", want.getValue("closed").jsonPrimitive.boolean, line.closed)
                assertEquals("$at: changes at the end", want.int("at_end"), line.changesAtEnd)
                assertEquals("$at: changes behind", want.int("behind"), line.changesBehind)
            }
            assertEquals("seed ${s.str("seed")}: without the rules", s.int("without_rules"), withoutRules(messages))
            s.rows("after").map { it.jsonObject }.forEachIndexed { n, want ->
                val at = "seed ${s.str("seed")}, after the messages $n"
                val changes = want["correct"]?.jsonArray?.let { (i, text) -> line.correct(i.jsonPrimitive.int, text.jsonPrimitive.content) }
                    ?: line.settle(want.getValue("settle").texts())
                assertEquals("$at: changes", want["ops"], ops(changes))
                assertEquals("$at: words", want["words"], words(line))
            }
            assertEquals("seed ${s.str("seed")}: text", s.str("text"), line.text())
        }
    }

    @Test
    fun `pieces join into Python's words, with every kind of space`() {
        val lists = python.rows("whole_words").map { it.jsonObject }
        assertEquals(40, lists.size)
        for (w in lists) {
            val pieces = w.rows("pieces").map { it.jsonArray }.map { (text, final) ->
                text.jsonPrimitive.content to final.jsonPrimitive.boolean
            }
            assertEquals("seed ${w.str("seed")}", w.getValue("final").texts() to w.getValue("moving").texts(), wholeWords(pieces))
        }
    }
}
