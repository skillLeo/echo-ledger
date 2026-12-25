package com.echoledger.mobile.madad

import java.io.File
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The words and values of the call screens, read from the files the computer and the web read too (tokens/words). */
class CallWordsTest {
    private val folder = File("../../tokens/words")
    private val file = CallJson.parseToJsonElement(File(folder, "values.json").readText()).jsonObject
    private val values = ValueText(File(folder, "values.json").readText())
    private val words = CallWords(File(folder, "call.json").readText())
    private val languages = listOf("en", "ar", "ur")

    private fun cases(name: String): List<JsonObject> = file.getValue(name).jsonArray.map { it.jsonObject }
    private fun texts(name: String): List<String> = file.getValue(name).jsonArray.map { it.jsonPrimitive.content }
    private fun JsonObject.text(key: String) = getValue(key).jsonPrimitive.content

    @Test
    fun `every value is written as the shared table says, in each language`() {
        assertTrue(cases("cases").size > 50)
        for (case in cases("cases")) {
            val value = CallJson.decodeFromJsonElement(CallValue.serializer(), case.getValue("value"))
            for (lang in languages) assertEquals("${case["value"]} in $lang", case.text(lang), values.of(value, lang))
        }
    }

    @Test
    fun `a value that is missing or unknown gives no text, never a guess`() {
        for (case in cases("empty_cases")) {
            val value = CallJson.decodeFromJsonElement(CallValue.serializer(), case)
            for (lang in languages) assertNull("$case in $lang", values.of(value, lang))
        }
    }

    @Test
    fun `days and proofs are written as the shared table says`() {
        for (case in cases("date_cases")) for (lang in languages) assertEquals(case.text(lang), values.day(case.text("date"), lang))
        for (case in cases("proof_cases")) {
            val proof = CallJson.decodeFromJsonElement(Proof.serializer(), case.getValue("proof"))
            for (lang in languages) assertEquals(case.text(lang), values.proof(proof, lang))
        }
        for (case in cases("clock_cases")) for (lang in languages) assertEquals(case.text(lang), values.clock(case.text("time"), lang))
        for (none in texts("empty_dates")) assertNull(none, values.day(none, "en"))
        for (none in texts("empty_clocks")) assertNull(none, values.clock(none, "en"))
        assertNull("a rule is private: its line says nothing", values.proof(Proof("rule", text = "Not below 4,500"), "en"))
    }

    @Test
    fun `every kind in the samples can be written, or is a word that nobody could read`() {
        val lines = File("../../docs/madad-samples/kinds").listFiles()!!.sorted().map {
            CallJson.decodeFromString<CallMessage>(it.readText()).data.jsonObject.getValue("line")
        }
        val facts = lines.flatMap { CallJson.decodeFromJsonElement(CallLine.serializer(), it).facts }
        assertTrue(facts.size > 15)
        for (fact in facts.filter { it.value !== UNREADABLE }) {
            for (lang in languages) {
                val text = values.of(CallValue(fact.kind, fact.value, fact.unit, fact.per), lang)
                assertFalse("${fact.kind} in $lang", text.isNullOrBlank())
            }
        }
    }

    @Test
    fun `a word takes its places, and one that is not drawn this round gives nothing`() {
        assertEquals("Clear. Now 9,000", words.of("line.clearNow", "en", "value" to "9,000"))
        assertEquals("James کو سنائی دیتا ہے:", words.of("L.hears", "ur", "name" to "James"))
        assertEquals("", words.of("L.sayFor", "en"))
        assertEquals("", words.of("no.such.word", "en"))
        assertEquals("Urdu", words.language("ur-Latn", "en"))
        assertEquals("fa", words.language("fa", "en"))
    }

    /** A key that is misspelled would leave an empty place on a call screen, so every one in the sources is looked up. */
    @Test
    fun `every word the call screens ask for is there in three languages`() {
        val folders = listOf("src/main/java", "src/debug/java").map { File(it, "com/echoledger/mobile/madad") }
            .flatMap { listOf(it, File(it, "call")) }
        // The names of messages and commands look like words, and stand in these two files only.
        val names = setOf("CallReader.kt", "CallCommands.kt")
        val asked = folders.flatMap { it.listFiles().orEmpty().toList() }.filter { it.isFile && it.name !in names }
            .flatMap { KEY.findAll(it.readText()).map { m -> m.groupValues[1] }.toList() }
            .distinct()
        assertTrue("the words are found in the sources", asked.size > 10)
        // The assistant's name is its word's only content ("{assistant}"), so that place is filled.
        for (key in asked) for (lang in languages) assertTrue("$key in $lang", words.of(key, lang, "assistant" to "Madad").isNotBlank())
    }

    private companion object {
        val KEY = Regex(""""((?:L|W|bar|card|level|line|phone|side|window)\.[A-Za-z0-9_.]+)"""")
    }
}
