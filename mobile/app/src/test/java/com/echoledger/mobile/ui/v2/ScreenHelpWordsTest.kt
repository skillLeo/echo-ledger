package com.echoledger.mobile.ui.v2

import com.echoledger.mobile.R
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.ui.v2.assist.CardHint
import com.echoledger.mobile.ui.v2.assist.HintCodes
import com.echoledger.mobile.ui.v2.assist.ScreenHelpWords
import java.io.File
import java.time.ZoneId
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Screen help's words on the phone (V23-28): every line in English and Urdu, the desktop's where the phone does the same,
 * each error code with its own sentence, no warning line in the sheet (D9), never the banned privacy words, and the
 * phone's one line says how it differs from the desktop.
 */
class ScreenHelpWordsTest : AppTest() {
    private val banned = listOf("undetectable", "stealth", "invisible to proctors", "cheat", "bypass")

    /** Every string of strings_v2_screen_help.xml, by its name. */
    private fun names(): List<String> {
        val file = listOf("src/main/res/values/strings_v2_screen_help.xml", "app/src/main/res/values/strings_v2_screen_help.xml")
            .map(::File).first { it.exists() }
        return Regex("""<(?:string|plurals) name="([a-z0-9_]+)"""").findAll(file.readText()).map { it.groupValues[1] }.toList()
    }

    @Test
    fun `every line is in english and urdu, the line to say stays english`() {
        val en = AppWords.resources(app, "en")
        val ur = AppWords.resources(app, "ur")
        val names = names()
        assertTrue(names.size > 50)
        for (name in names) {
            val plural = name == "sh_looks_left"
            val id = app.resources.getIdentifier(name, if (plural) "plurals" else "string", app.packageName)
            val english = if (plural) en.getQuantityString(id, 2, 2) else en.getString(id)
            val urdu = if (plural) ur.getQuantityString(id, 2, 2) else ur.getString(id)
            assertTrue(name, english.isNotBlank() && urdu.isNotBlank())
            for (word in banned) {
                assertFalse("$name: $word", english.contains(word, ignoreCase = true))
            }
            assertFalse("$name has Latin AI in Urdu", Regex("""\bAI\b""").containsMatchIn(urdu))
            if (name == "sh_quick_look") {
                assertEquals("said on the call, in English", english, urdu)
            } else {
                assertNotEquals("$name is in Urdu too", english, urdu)
                assertTrue(name, urdu.any { it in '\u0600'..'\u06FF' })
            }
        }
        assertEquals("Let me take a quick look at this.", en.getString(R.string.sh_quick_look))
        assertEquals("اسکرین دیکھیں", ur.getString(R.string.sh_look))
        assertEquals("قریب سے دیکھیں", ur.getString(R.string.sh_look_closer))
        assertEquals("رکھیں", ur.getString(R.string.sh_keep))
        assertEquals("پھر بھی بھیجیں", ur.getString(R.string.sh_send_anyway))
        assertEquals("نہ بھیجیں", ur.getString(R.string.sh_dont_send))
    }

    @Test
    fun `the questions before sending are the desktop's, and the one line says how the phone differs`() {
        val en = AppWords.resources(app, "en")
        assertEquals("Couldn't check this screen for passwords or keys. Send it anyway?", en.getString(R.string.sh_unread))
        assertEquals(
            "Screen help isn't for tests and exams. Your question names one, so nothing was sent.",
            en.getString(R.string.sh_test_page)
        )
        val oneLine = en.getString(R.string.sh_one_line, "Call Assistant")
        assertTrue(oneLine, oneLine.startsWith("Call Assistant looks only when you press Look at screen or Look closer."))
        assertTrue(oneLine, oneLine.contains("can't check a picture for passwords, keys or test pages"))
        assertTrue(oneLine, oneLine.contains("asks before it sends the first one of each call, and again once your OK is over"))
        assertTrue(oneLine, oneLine.contains("once your OK is over 10 minutes old."))
        assertTrue(oneLine, oneLine.endsWith("The picture is saved on your phone only if you press Keep."))
        val ur = AppWords.resources(app, "ur")
        val urdu = ur.getString(R.string.sh_one_line, "کال اسسٹنٹ")
        assertTrue(urdu, urdu.contains("اجازت 10 منٹ سے زیادہ پرانی"))
        assertTrue(urdu, urdu.contains(ur.getString(R.string.sh_keep)))
        // The sheet: three lines of what it does, none a warning (D9): no interview or test line.
        val sheet = listOf(R.string.sh_sheet_line1, R.string.sh_sheet_line2, R.string.sh_sheet_line3).map(en::getString)
        for (line in sheet) {
            for (word in listOf(
                "interview",
                "test",
                "exam",
                "allow",
                "rules",
                "!"
            )) {
                assertFalse("$line has $word", line.contains(word, true))
            }
        }
        assertTrue(sheet[2].contains("password managers"))
        // What happens to the picture: who has it, for how long, and that only Keep saves it.
        assertEquals(
            "The picture goes through our server to the company that writes the answer, which deletes it within 30 days, " +
                "or later if its safety check flags it. It's saved on your phone only if you press Keep.",
            sheet[1]
        )
        assertEquals("Not saved", en.getString(R.string.sh_not_kept))
        assertEquals("We don't save these answers. They stay here until you close the card.", en.getString(R.string.sh_after_line))
    }

    /** Urdu has no capital letters: a button inside a sentence is quoted, in the words the button itself shows. */
    @Test
    fun `in Urdu a button's name inside a sentence stands in quotation marks`() {
        val en = AppWords.resources(app, "en")
        val ur = AppWords.resources(app, "ur")
        val buttons = listOf(R.string.sh_look, R.string.sh_look_closer, R.string.sh_keep)
        val sentences = listOf(
            R.string.sh_sheet_line1,
            R.string.sh_sheet_line2,
            R.string.sh_one_line,
            R.string.sh_code_frame_invalid,
            R.string.sh_code_frame_skipped,
            R.string.sh_code_nothing
        )
        var named = 0
        for (sentence in sentences) {
            val english = en.getString(sentence, "Call Assistant")
            val urdu = ur.getString(sentence, "کال اسسٹنٹ")
            assertFalse(english, english.contains("Nothing is kept", true))
            for (button in buttons.filter { english.contains(en.getString(it)) }) {
                named++
                assertTrue(urdu, urdu.contains("“${ur.getString(button)}”"))
            }
        }
        assertEquals(8, named)
    }

    /**
     * The relay's `upgrade_hint` comes before screen help's `error tier_locked` (1.10.1): the card's plan line says it
     * once, and the panel says only what the plan line doesn't.
     */
    @Test
    fun `a screen error the plan line says already is said once`() {
        val screenLocked = CardHint("tier_locked", tier = "standard", feature = "screen_help")
        val deeperLocked = CardHint("tier_locked", tier = "standard")
        assertTrue(HintCodes.planLineSays("screen_help_not_in_plan", screenLocked))
        assertTrue(HintCodes.planLineSays("deeper_locked", deeperLocked))
        // Another hint, or none, leaves the panel's line.
        assertFalse(HintCodes.planLineSays("screen_help_not_in_plan", deeperLocked))
        assertFalse(HintCodes.planLineSays("deeper_locked", screenLocked))
        assertFalse(HintCodes.planLineSays("deeper_locked", null))
        assertFalse(HintCodes.planLineSays("screen_help_limit", screenLocked))
        assertFalse(HintCodes.planLineSays("deeper_used_up", CardHint("deeper_used_up", tier = "standard")))
        assertFalse(HintCodes.planLineSays(null, screenLocked))
    }

    @Test
    fun `every screen error code has its own words, and see plans only for the plan`() {
        val en = AppWords.resources(app, "en")
        val ur = AppWords.resources(app, "ur")
        for (code in HintCodes.SCREEN_CODES) {
            val line = HintCodes.screenLine(code)
            assertNotEquals("$code has its own words", R.string.sh_code_other, line.words)
            assertTrue(code, en.getString(line.words).trimEnd().last() == '.')
            assertTrue(code, ur.getString(line.words).isNotBlank())
        }
        assertEquals(R.string.sh_code_other, HintCodes.screenLine("something_new").words)
        assertTrue(HintCodes.screenLine("screen_help_limit").plans)
        assertTrue(HintCodes.screenLine("screen_help_not_in_plan").plans)
        assertTrue(HintCodes.screenLine("deeper_locked").plans)
        assertFalse(HintCodes.screenLine("deeper_used_up").plans)
        assertFalse(HintCodes.screenLine("frame_invalid").plans)
        // No picture on this token: Look at screen goes, a question still works; on HTTP nothing of it can.
        assertTrue(HintCodes.screenLine("screen_help_unavailable").hide)
        assertFalse(HintCodes.screenLine("screen_help_unavailable").hideAll)
        assertTrue(HintCodes.screenLine("screen_http_unavailable").hideAll)
        assertEquals("You've used this month's screen looks.", en.getString(R.string.sh_code_limit))
        assertEquals("Still looking at the last one.", en.getString(HintCodes.screenLine("rate_limited").words))
    }

    @Test
    fun `a plan's change and a time of day as the card says them`() {
        assertEquals("(new)", ScreenHelpWords.change("new", "(new)", "(edit)"))
        assertEquals("(edit)", ScreenHelpWords.change(" Edit ", "(new)", "(edit)"))
        assertEquals("+2", ScreenHelpWords.change("+2 lines", "(new)", "(edit)"))
        assertEquals("+1", ScreenHelpWords.change("+1 line", "(new)", "(edit)"))
        assertEquals("moved", ScreenHelpWords.change("moved", "(new)", "(edit)"))
        val utc = ZoneId.of("UTC")
        assertEquals("14:05", ScreenHelpWords.time(1_766_412_300_000, is24 = true, zone = utc))
        assertEquals("2:05 PM", ScreenHelpWords.time(1_766_412_300_000, is24 = false, zone = utc))
    }
}
