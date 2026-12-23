package com.echoledger.mobile.ui.v2

import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Test

/**
 * The owner's decision D1 (docs/PLAN_CALL_ASSISTANT.md; V23-03): the feature is "Call Assistant" (کال اسسٹنٹ) everywhere
 * on the phone, its tab "Assistant" (اسسٹنٹ; the tab's page title is the full name), and its tools sit under "Tools". No string the phone
 * shows still says Live Assist, in English or in Urdu, and no Urdu assistant line uses the Latin "AI".
 */
class ResourceNameScanTest {
    private fun strings(folder: String): Map<String, String> = File("src/main/res/$folder").listFiles { f -> f.extension == "xml" }
        .orEmpty()
        .flatMap { file ->
            Regex("""<(?:string|item)(?: name="([^"]+)")?[^>]*>(.*?)</(?:string|item)>""", RegexOption.DOT_MATCHES_ALL)
                .findAll(file.readText())
                .mapIndexed { i, m -> (m.groupValues[1].ifEmpty { "${file.name}#$i" }) to m.groupValues[2] }
                .toList()
        }.toMap()

    /**
     * The call choice's three lines about the retired Hide live words switch are word for word docs/v2/copy/call-choice.md
     * (its own test); they go when that deck renames them.
     */
    private val deckBound = setOf("cc_hide_live_words_help", "cc_hide_live_words_help_old", "cc_live_words_turned_off")

    @Test
    fun `no English string says Live Assist`() {
        val left = strings("values").filter { (k, v) -> k !in deckBound && Regex("(?i)live\\s+assist").containsMatchIn(v) }
        assertEquals(emptyMap<String, String>(), left)
    }

    @Test
    fun `no Urdu string says لائیو اسسٹ`() {
        val left = strings("values-ur").filter { (k, v) -> k !in deckBound && v.contains("لائیو اسسٹ") }
        assertEquals(emptyMap<String, String>(), left)
    }

    @Test
    fun `the name, the tab, the record sheet, the meter, the shortcut and the first-day step say Call Assistant`() {
        val en = strings("values")
        val ur = strings("values-ur")
        assertEquals("Call Assistant", en["v2_assist_title"])
        assertEquals("کال اسسٹنٹ", ur["v2_assist_title"])
        assertEquals("the tab", "Assistant", en["v2_live"])
        assertEquals("the tab", "اسسٹنٹ", ur["v2_live"])
        assertEquals("Assistant", en["v2_livetab_title"])
        assertEquals("the page, as the tab", "اسسٹنٹ", ur["v2_livetab_title"])
        assertEquals("Tools", en["v2_livetab_tools_section"])
        assertEquals("ٹولز", ur["v2_livetab_tools_section"])
        assertEquals("Call Assistant", en["v2_rs_assist"])
        assertEquals("Help in interviews and client meetings", en["v2_rs_assist_help"])
        assertEquals("Call Assistant: %1\$s of %2\$s min left", en["v2_meter_assist"])
        assertEquals("Assistant", en["shortcut_assist"])
        assertEquals("Get ready with Call Assistant", en["v2_fd_check_coach"])
    }

    /** The short "Assist" and "assist hours" are gone too: the feature has one name. */
    @Test
    fun `no string says Assist alone or assist hours`() {
        val en = strings("values").filter { (_, v) ->
            Regex("\\bAssist\\b(?!ant)|assist hours", RegexOption.IGNORE_CASE).containsMatchIn(v) &&
                !v.contains("Live Assist")
        }
        assertEquals(emptyMap<String, String>(), en)
        val ur = strings("values-ur").filter { (_, v) -> Regex("(?<!کال )اسسٹ(?!نٹ)").containsMatchIn(v) && !v.contains("لائیو اسسٹ") }
        assertEquals(emptyMap<String, String>(), ur)
    }

    @Test
    fun `no Urdu assistant line uses the Latin AI`() {
        val files = listOf("strings_v2_assist.xml", "strings_v2_assist_start.xml")
        val lines = files.flatMap { name ->
            Regex("""<string name="([^"]+)"[^>]*>(.*?)</string>""").findAll(File("src/main/res/values-ur/$name").readText())
                .map { it.groupValues[1] to it.groupValues[2] }.toList()
        }
        // The consent sentence is what the person says to the other side, in English, in either language.
        val urdu = lines.filter { it.first != "v2_assist_consent" }
        val latin = urdu.filter { Regex("\\bAI\\b").containsMatchIn(it.second) }
        assertEquals(emptyList<Pair<String, String>>(), latin)
    }
}
