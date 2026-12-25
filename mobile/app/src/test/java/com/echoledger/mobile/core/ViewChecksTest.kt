package com.echoledger.mobile.core

import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptViewsDto
import com.echoledger.mobile.data.ViewCheckDto
import com.echoledger.mobile.ui.v2.library.LineMenu
import kotlinx.serialization.json.Json
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** "Check amount" in the reading views. The lines are the invented ones of services/madad-core/data/translation_cases.json. */
class ViewChecksTest {
    private val line = "The price is 50,000 rupees"
    private val heard = "پندرہ ہزار روپے"
    private val price = ViewCheckDto("amount", heard, "50,000 rupees", listOf(13, 26))
    private val json = Json { ignoreUnknownKeys = true }

    private fun shown(checks: List<ViewCheckDto>, text: String): List<String> {
        val onScreen = TranscriptText.MARKED.replace(text, "$1")
        return ViewChecks.places(checks, text).map { onScreen.substring(it) }
    }

    @Test
    fun `the server's answer is read by view and line, and one without the field has nothing to check`() {
        val views = json.decodeFromString<TranscriptViewsDto>(
            """{"status":"ready","english":["Hello.","$line"],"roman":["Salam.","Qeemat pandrah hazaar rupay hai"],
               "check":{"english":{"1":[{"kind":"amount","heard":"$heard","shown":"50,000 rupees","at":[13,26]}]}}}"""
        )
        assertEquals(mapOf(1 to listOf(price)), ViewChecks.of(views, "english"))
        assertTrue("another view has its own", ViewChecks.of(views, "roman").isEmpty())
        assertTrue("the original words are never checked", ViewChecks.of(views, null).isEmpty())
        val older = json.decodeFromString<TranscriptViewsDto>("""{"status":"ready","english":["Hello.","$line"]}""")
        assertTrue(ViewChecks.of(older, "english").isEmpty())
        assertTrue(ViewChecks.of(null, "english").isEmpty())
        val none = json.decodeFromString<TranscriptViewsDto>("""{"status":"ready","english":["Hello."],"check":{}}""")
        assertTrue(ViewChecks.of(none, "english").isEmpty())
    }

    @Test
    fun `each kind has its word, and one the phone does not know is an amount`() {
        val words = listOf("amount", "percent", "duration", "number", "code", "date", "month", "time", "something new")
            .associateWith { ViewChecks.word(it).english }
        assertEquals(
            mapOf(
                "amount" to "Check amount",
                "percent" to "Check amount",
                "duration" to "Check amount",
                "number" to "Check number",
                "code" to "Check number",
                "date" to "Check date",
                "month" to "Check date",
                "time" to "Check time",
                "something new" to "Check amount"
            ),
            words
        )
    }

    @Test
    fun `the words in doubt are found in the line, also behind an unsure mark whose brackets are not shown`() {
        assertEquals(listOf("50,000 rupees"), shown(listOf(price), line))
        assertEquals(listOf("50,000 rupees"), shown(listOf(price.copy(at = listOf(16, 29))), "The [?price] is 50,000 rupees"))
        assertEquals(listOf("50,000 rupees"), shown(listOf(price.copy(at = listOf(13, 29))), "The price is [?50,000] rupees"))
        // The place starts inside the mark: the words are still whole.
        assertEquals(listOf("50,000 rupees"), shown(listOf(price.copy(at = listOf(15, 29))), "The price is [?50,000] rupees"))
    }

    @Test
    fun `a place that is not in the line is left out and the mark stays`() {
        for (at in listOf(null, emptyList(), listOf(13), listOf(20, 13), listOf(-1, 4), listOf(13, 99))) {
            val check = price.copy(at = at)
            assertTrue("$at", ViewChecks.places(listOf(check), line).isEmpty())
            assertEquals("$at", listOf(ViewChecks.Mark(ViewChecks.Word.AMOUNT, heard)), ViewChecks.marks(listOf(check)))
        }
    }

    @Test
    fun `a mark says each thing once, and nothing bare beside the same with words`() {
        val added = ViewCheckDto("amount", heard = null, shown = "20", at = null)
        val date = ViewCheckDto("date", heard = null, shown = null, at = null)
        assertEquals(
            listOf(ViewChecks.Mark(ViewChecks.Word.AMOUNT, heard), ViewChecks.Mark(ViewChecks.Word.DATE, null)),
            ViewChecks.marks(listOf(added, price, price, date))
        )
        assertEquals(" [Check amount]", ViewChecks.plain(listOf(added)))
        // The pieces of an unsure mark inside the original's words are not read out.
        val unsure = ViewCheckDto("number", "[?پندرہ|پچاس]  ہزار", null, null)
        assertEquals(" [Check number: پندرہ ہزار]", ViewChecks.plain(listOf(unsure), isolated = false))
    }

    @Test
    fun `everything copied carries the mark behind its line, and is as before without one`() {
        val segments = listOf(SegmentDto(1, "Me", 0, 1_000, "سلام"), SegmentDto(1, "Me", 2_000, 4_000, "قیمت پندرہ ہزار روپے ہے"))
        val english = listOf("Hello.", line)
        fun copied(checks: Map<Int, List<ViewCheckDto>>, forAi: Boolean) =
            TranscriptText.copied(segments, { english[it] }, false, "off", 0.5, false, forAi = forAi, checks = checks)

        val checks = mapOf(1 to listOf(price))
        assertEquals("Hello.\n$line [Check amount: \u2068$heard\u2069]", copied(checks, forAi = false))
        assertEquals("Hello.\n$line [Check amount: $heard]", copied(checks, forAi = true))
        assertEquals("Hello.\n$line", copied(emptyMap(), forAi = false))
        assertEquals("Ali: Hello. $line [Check amount: \u2068$heard\u2069]", LineMenu.turnText(segments, english, 0, "Ali", checks))
        assertEquals("Ali: Hello. $line", LineMenu.turnText(segments, english, 0, "Ali"))
    }

    @Test
    fun `a text that is cut never ends with a number whose mark is gone`() {
        val mark = ViewChecks.plain(listOf(price))
        val text = "Hello.\n$line$mark\nBye."
        val whole = "Hello.\n$line$mark"
        fun cut(length: Int) = ViewChecks.cut(text.take(length), text)
        // From the first letter of that line to the last one before its mark is whole, the line is left out.
        for (length in "Hello.\n".length until whole.length) assertEquals("$length", "Hello.", cut(length))
        assertEquals(whole, cut(whole.length))
        assertEquals("$whole\nBy", cut(whole.length + 3))
        // A first line stays, and so does one with nothing to check or with brackets of its own.
        assertEquals("$line [Ch", ViewChecks.cut("$line [Ch", "$line$mark"))
        assertEquals("Hello.\nThe pri", ViewChecks.cut("Hello.\nThe pri", "Hello.\nThe price [from May] is $5."))
    }
}
