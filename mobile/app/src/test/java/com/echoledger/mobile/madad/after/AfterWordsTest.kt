package com.echoledger.mobile.madad.after

import android.content.res.Configuration
import com.echoledger.mobile.R
import com.echoledger.mobile.madad.CallTexts
import com.echoledger.mobile.madad.people.PeopleWords
import com.echoledger.mobile.testsupport.AppTest
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** The few sentences that the phone says itself after a call. Everything else comes from the server. */
class AfterWordsTest : AppTest() {
    private val lines = R.string::class.java.fields.filter { it.name.startsWith("md_af_") }.associate { it.name to it.getInt(null) }

    private fun words(language: String): PeopleWords {
        val config = Configuration(app.resources.configuration)
        config.setLocale(Locale.forLanguageTag(if (language == "ur") "ur" else "en"))
        return PeopleWords(language, app.createConfigurationContext(config).resources, CallTexts.of(app).values)
    }

    @Test
    fun `every line is there in three languages with the same places`() {
        assertEquals(lines.values.toSet(), AfterArabic.LINES.keys)
        for ((name, id) in lines) {
            val english = words("en").of(id, "‹1›")
            for (other in listOf("ur", "ar")) {
                val said = words(other).of(id, "‹1›")
                assertNotEquals("$name in $other", english, said)
                assertEquals("$name in $other", "‹1›" in english, "‹1›" in said)
            }
        }
    }

    @Test
    fun `the notice has no number and no name in any language`() {
        for (language in listOf("en", "ur", "ar")) {
            for (id in listOf(R.string.md_af_now, R.string.md_af_now_text)) {
                val said = words(language).of(id)
                assertTrue(said, said.none { it.isDigit() } && '%' !in said)
            }
        }
    }

    @Test
    fun `the server sends every sentence that the pages say`() {
        for (language in listOf("en", "ur", "ar")) {
            val call = AfterSample.call("ready", language).words
            for (key in listOf("now", "check_and_send", "copy", "keep", "check", "only", "ask_me", "yes", "digits", "send_open_whatsapp")) {
                assertTrue("$key in $language", call.say(key).isNotBlank())
            }
            val answer = AfterSample.answer("change", language).words
            for (key in listOf("before", "after", "accept_now", "something_else", "only_you_see", "take_line", "way_call_text", "send")) {
                assertTrue("$key in $language", answer.say(key).isNotBlank())
            }
        }
    }
}
