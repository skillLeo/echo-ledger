package com.echoledger.mobile.ui.v2.assistant

import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The Assistant page's words (V23-24) in English and Urdu: the same keys and arguments; Urdu lines never carry a Latin
 * "AI"; no interview reminder (D9); practice's trouble lines never speak of the call or the recording; no score.
 */
class AssistantWordsTest {
    private val res = File("src/main/res")

    private fun lines(folder: String): Map<String, String> {
        val text = res.resolve("$folder/strings_v2_assistant.xml").readText()
        val strings = Regex("""<string name="([^"]+)"[^>]*>(.*?)</string>""", RegexOption.DOT_MATCHES_ALL).findAll(text)
            .associate { it.groupValues[1] to it.groupValues[2] }
        val plurals = Regex("""<plurals name="([^"]+)"[^>]*>(.*?)</plurals>""", RegexOption.DOT_MATCHES_ALL).findAll(text)
            .associate { it.groupValues[1] to it.groupValues[2] }
        return strings + plurals
    }

    private val en = lines("values")
    private val ur = lines("values-ur")

    private fun args(s: String) = Regex("""%\d\$[sd]""").findAll(s).map { it.value }.toSortedSet()

    @Test
    fun `every line is in both languages with the same arguments`() {
        assertEquals(en.keys, ur.keys)
        for ((key, words) in en) assertEquals(key, args(words), args(ur.getValue(key)))
        assertTrue(en.keys.all { it.startsWith("ca_") })
    }

    @Test
    fun `no Latin AI in the Urdu lines`() {
        val latin = ur.filterValues { Regex("""\bAI\b""").containsMatchIn(it) }
        assertTrue("$latin", latin.isEmpty())
    }

    @Test
    fun `no interview reminder, no score, and practice's trouble never speaks of the call or the recording`() {
        val all = en.values.joinToString("\n")
        assertTrue(!Regex("""tell (them|the interviewer)|interviewer.*(know|told)""", RegexOption.IGNORE_CASE).containsMatchIn(all))
        assertTrue(en.values.none { Regex("""\bscore\b""", RegexOption.IGNORE_CASE).containsMatchIn(it) })
        val trouble = en.filterKeys {
            it.startsWith("ca_pr_trouble") || it == "ca_pr_failed" || it == "ca_pr_no_mic" || it == "ca_pr_budget" ||
                it == "ca_pr_ended_lost"
        }
        assertTrue(trouble.isNotEmpty())
        for ((key, words) in trouble) {
            assertTrue(key, !Regex("""\b(the call|your recording|recording)\b""", RegexOption.IGNORE_CASE).containsMatchIn(words))
        }
    }

    @Test
    fun `no number of a plan is written into the words`() {
        // Counts and sizes are the server's, put in as arguments.
        val fixed = en.filterKeys {
            it.startsWith("ca_limit") || it.startsWith("ca_plan") || it.startsWith("ca_err_file") ||
                it.startsWith("ca_err_voice")
        }
            .filterValues { Regex("""\b\d+\b""").containsMatchIn(it.replace(Regex("""%\d\$[sd]"""), "")) }
        assertTrue("$fixed", fixed.isEmpty())
    }
}
