package com.echoledger.mobile.madad.call

import java.io.File
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonArray
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.long
import kotlinx.serialization.json.put
import kotlinx.serialization.json.putJsonArray
import kotlinx.serialization.json.putJsonObject

internal fun JsonObject.at(vararg path: String): JsonElement? = path.fold(this as JsonElement?) { here, name ->
    (here as? JsonObject)?.get(name)
}
internal fun JsonObject.text(vararg path: String): String? = (at(*path) as? JsonPrimitive)?.contentOrNull
internal fun JsonObject.list(vararg path: String): List<JsonElement> = (at(*path) as? JsonArray).orEmpty()

/**
 * An invented call of the design (tools/madad-pretend-call/calls), read backwards. The file has what the screens saw; from
 * it comes what the first ear and the relay must have said. The rules of the app make the screens' messages from that again.
 */
internal class Story(name: String = "story-ur") {
    class Said(val atMs: Long, val line: Long, val input: String)

    /** A message of the file with what stands in it. */
    class Row(val atMs: Long, val type: String, val data: JsonObject) {
        val line: JsonObject? = data["line"]?.jsonObject
        val shown = line?.text("shown", "text")
    }

    val rows: List<Row> = File("../../tools/madad-pretend-call/calls/$name.jsonl").readLines().drop(1).map { row ->
        val message = Json.parseToJsonElement(row).jsonObject
        Row(message.getValue("at_ms").jsonPrimitive.long, message.text("type")!!, message.getValue("data").jsonObject)
    }

    /** The lines as they stand at the end. */
    val lines: List<JsonObject> = rows.mapNotNull { it.line }.associateBy { it.text("id") }.values.toList()

    /** Everything the first ear said. */
    val ear: List<Said> = run {
        val numbers = mutableMapOf<String, Long>()
        rows.mapNotNull { row ->
            val line = row.line ?: return@mapNotNull null
            val number = numbers.getOrPut(line.text("id")!!) { numbers.size + 1L }
            val input = when (row.type) {
                "line.words" -> words(line, number)
                "line.final" -> end(line, number)
                "line.translation" -> ownTranslation(line, number)
                else -> return@mapNotNull null
            }
            Said(row.atMs, number, input)
        }
    }

    private fun words(line: JsonObject, number: Long) = input("words") {
        put("side", line.text("side"))
        put("ear_line", number)
        put("start_ms", line.getValue("start_ms"))
        put("lang", line.text("lang"))
        halves(line.getValue("shown").jsonObject)
        line["translation"]?.let { putJsonObject("translation") { halves(it.jsonObject) } }
    }

    /** What is fixed, and what may still move. A word that is only half fixed moves. */
    private fun kotlinx.serialization.json.JsonObjectBuilder.halves(from: JsonObject) {
        val text = from.text("text")!!
        val stable = from["stable"]?.jsonPrimitive?.int ?: text.length
        val fixed = if (stable >= text.length) text else text.take(stable).substringBeforeLast(' ', "")
        put("fixed", split(fixed))
        put("moving", split(text.drop(fixed.length)))
    }

    private fun split(text: String) = JsonArray(text.split(' ').filter { it.isNotEmpty() }.map(::JsonPrimitive))

    private fun end(line: JsonObject, number: Long) = input("end") {
        put("side", line.text("side"))
        put("ear_line", number)
        for (name in listOf("start_ms", "end_ms", "lang")) put(name, line.getValue(name))
        put("text", line.text("heard", "text"))
        putJsonArray("words") {
            for (word in split(line.text("heard", "text")!!)) {
                add(
                    buildJsonObject {
                        put("text", word)
                        put("conf", line.at("heard", "conf")!!)
                    }
                )
            }
        }
    }

    /** The first ear's own translation, whole once the line is over. */
    private fun ownTranslation(line: JsonObject, number: Long) = input("own_translation") {
        put("side", line.text("side"))
        put("ear_line", number)
        put("made_from", line.text("heard", "text"))
        put("text", line.text("translation", "text"))
    }

    /** What the second ear made of a line it was given as [heard]. */
    fun secondEar(heard: String): Row? = rows.firstOrNull { it.type == "line.settled" && it.line!!.text("heard", "text") == heard }

    /** What the checks said about the facts of the line [id] of the file, each with the row that was there before it. */
    fun facts(id: String): List<Row> = rows.filter { it.type.startsWith("fact.") && it.line!!.text("id") == id }

    /** The translation of exactly [text]. */
    fun translation(text: String): String? =
        rows.lastOrNull { it.shown == text && it.line!!.text("translation", "state") == "settled" }?.line?.text("translation", "text")

    companion object {
        fun input(name: String, data: kotlinx.serialization.json.JsonObjectBuilder.() -> Unit): String = buildJsonObject {
            put("in", name)
            put("data", buildJsonObject(data))
        }.toString()

        fun madeFrom(line: String, text: String) = buildJsonArray {
            add(
                buildJsonObject {
                    put("line_id", line)
                    put("text", text)
                }
            )
        }
    }
}
