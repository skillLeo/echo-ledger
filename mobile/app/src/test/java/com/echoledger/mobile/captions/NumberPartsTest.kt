package com.echoledger.mobile.captions

import java.io.File
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.boolean
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** The shared table of Arabic numbers in parts, which the desktop's rule passes too (`number_parts.rs`). */
class NumberPartsTest {
    private fun shared(name: String): JsonObject {
        val places = generateSequence(File("").absoluteFile) { it.parentFile }.map { File(it, "services/madad-core/data/$name") }
        return Json.parseToJsonElement(places.first { it.isFile }.readText()).jsonObject
    }

    private fun JsonElement.strings() = jsonArray.map { it.jsonPrimitive.content }

    private val table = shared("number_parts.json")

    @Test
    fun `every row of the shared table`() {
        val rows = table.getValue("cases").jsonArray.map { it.jsonObject }
        assertTrue(rows.size > 60)
        val wrong = rows.mapNotNull { row ->
            val got = NumberParts.joined(
                row.getValue("heard").jsonPrimitive.content,
                closed = row["closed"]?.jsonPrimitive?.boolean ?: true
            )
            "$row: $got".takeIf { got != row.getValue("shown").jsonPrimitive.content }
        }
        assertEquals(emptyList<String>(), wrong)
    }

    @Test
    fun `its words are those of the shared tables`() {
        assertEquals(table.getValue("words").jsonObject.mapValues { it.value.strings() }, NumberParts.WORDS)
        val arabic = shared("number_words.json").getValue("numbers").jsonObject.getValue("ar").jsonObject
        assertEquals(arabic.getValue("own_number").strings(), NumberParts.OWN_NUMBER)
    }
}
