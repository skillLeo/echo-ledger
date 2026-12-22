package com.echoledger.mobile.ui.v2

import com.echoledger.mobile.R
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.ui.v2.assist.CardHint
import com.echoledger.mobile.ui.v2.assist.HintCodes
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The plan's lines on card v2 (V23-10), as the desktop's hint codes: every code the relay sends has its own sentence in
 * English and in Urdu, plain (never a warning), no Latin "AI" in Urdu, and See plans only where a bigger plan helps.
 */
class HintCodesTest : AppTest() {
    @Test
    fun `every code has its own words in english and urdu`() {
        val en = AppWords.resources(app, "en")
        val ur = AppWords.resources(app, "ur")
        val ids = HintCodes.ALL.map { hint -> HintCodes.words(hint) ?: error("no words for $hint") }
        assertEquals("one sentence per code", ids.size, ids.toSet().size)
        for (id in ids) {
            val english = en.getString(id)
            val urdu = ur.getString(id)
            assertTrue(english, english.isNotBlank() && english.trimEnd().last() == '.')
            assertTrue(urdu, urdu.isNotBlank())
            assertNotEquals("$english is in Urdu too", english, urdu)
            assertTrue(urdu, urdu.any { it in '\u0600'..'\u06FF' })
            assertFalse(urdu, Regex("""\bAI\b""").containsMatchIn(urdu))
            // Plain words, never an alarm (D9), and never the banned privacy words.
            for (word in listOf("!", "warning", "undetectable", "stealth", "cheat", "bypass")) {
                assertFalse("$english has $word", english.contains(word, ignoreCase = true))
            }
        }
        assertEquals("See plans", en.getString(R.string.cv2_see_plans))
        assertEquals("پلان دیکھیں", ur.getString(R.string.cv2_see_plans))
        // The owner's words for Best (CA-A10, 7.8), with its button; Best is بہترین in Urdu, as the plan rows say it.
        assertEquals("Go deeper uses the Best model, which comes with Business.", en.getString(R.string.cv2_hint_best_locked))
        assertTrue(ur.getString(R.string.cv2_hint_best_locked).contains("بہترین ماڈل"))
        assertFalse(ur.getString(R.string.cv2_hint_best_locked).contains("بیسٹ"))
        assertEquals("Keep fast answers", en.getString(R.string.cv2_keep_fast))
        assertEquals("تیز جوابات رکھیں", ur.getString(R.string.cv2_keep_fast))
    }

    @Test
    fun `go deeper refused by the plan is a line, and see plans only where a bigger plan helps`() {
        assertTrue(HintCodes.isPlanLine("deeper_used_up"))
        assertTrue(HintCodes.isPlanLine("deeper_unavailable_in_grace"))
        assertFalse(HintCodes.isPlanLine("relay_unavailable"))
        assertEquals(R.string.cv2_hint_standard_locked, HintCodes.words(CardHint("tier_locked", tier = "standard")))
        assertEquals(R.string.cv2_hint_best_locked, HintCodes.words(CardHint("tier_locked", tier = "best")))
        assertEquals(R.string.cv2_hint_screen_help_locked, HintCodes.words(CardHint("tier_locked", "standard", "screen_help")))
        assertNull("an unknown code shows nothing", HintCodes.words(CardHint("something_new")))
        assertNull(HintCodes.words(CardHint("tier_locked", "standard", "something_new")))
        assertTrue(HintCodes.seePlans(CardHint("tier_locked", tier = "standard")))
        assertTrue(HintCodes.seePlans(CardHint("live_minutes_used")))
        assertFalse(HintCodes.seePlans(CardHint("budget_light")))
        assertFalse(HintCodes.seePlans(CardHint("deeper_unavailable_in_grace")))
        // Keep fast answers only on Go deeper's upgrade line.
        assertTrue(HintCodes.keepFast(CardHint("tier_locked", tier = "best")))
        assertTrue(HintCodes.keepFast(CardHint("tier_locked", tier = "standard")))
        assertFalse(HintCodes.keepFast(CardHint("tier_locked", "standard", "screen_help")))
        assertFalse(HintCodes.keepFast(CardHint("deeper_used_up", tier = "standard")))
        assertFalse(HintCodes.keepFast(CardHint("live_minutes_used")))
        assertTrue(HintCodes.coversModeChange(CardHint("budget_light")))
        assertFalse(HintCodes.coversModeChange(CardHint("tier_locked")))
        assertEquals(8_000L, HintCodes.LINE_MS)
    }
}
