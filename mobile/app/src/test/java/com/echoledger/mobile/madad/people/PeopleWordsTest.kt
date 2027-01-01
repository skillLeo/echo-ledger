package com.echoledger.mobile.madad.people

import android.app.Application
import android.content.Context
import android.content.res.Configuration
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.R
import com.echoledger.mobile.madad.CallTexts
import com.echoledger.mobile.util.AppClock
import java.time.Instant
import java.time.OffsetDateTime
import java.time.ZoneOffset
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** Every line in three languages, with the same places in it, and the values as people say them. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], application = Application::class)
class PeopleWordsTest {
    private val context = ApplicationProvider.getApplicationContext<Context>()

    private fun words(language: String): PeopleWords {
        val spoken = if (language == "ar") "en" else language
        val config = Configuration(context.resources.configuration).apply { setLocale(Locale.forLanguageTag(spoken)) }
        return PeopleWords(language, context.createConfigurationContext(config).resources, CallTexts.of(context).values)
    }

    /** As it stands where no line may end inside it. */
    private fun whole(text: String) = text.replace(' ', '\u00A0')

    private fun ids(kind: Class<*>): Map<String, Int> =
        kind.fields.filter { it.name.startsWith("md_pe_") }.associate { it.name to it.getInt(null) }

    private val places = Regex("%\\d[$]s")

    @Test
    fun `every line is there in Urdu and in Arabic with the same places`() {
        val english = words("en")
        val urdu = words("ur")
        val fill = arrayOf("‹1›", "‹2›")
        val lines = ids(R.string::class.java)
        assertTrue("${lines.size}", lines.size > 80)
        assertEquals(lines.values.toSet(), PeopleArabic.LINES.keys)
        for ((name, id) in lines) {
            val en = english.of(id, *fill)
            for (other in listOf(urdu.of(id, *fill), words("ar").of(id, *fill))) {
                assertNotEquals("$name is not translated", en, other)
                for (place in fill) assertEquals("$name $place", place in en, place in other)
            }
            assertFalse(name, places.containsMatchIn(en))
        }
    }

    @Test
    fun `numbers are said the way each language counts`() {
        assertEquals(ids(R.plurals::class.java).values.toSet(), PeopleArabic.NUMBERS.keys)
        assertEquals("1 call", words("en").count(R.plurals.md_pe_calls, 1))
        assertEquals("3 calls", words("en").count(R.plurals.md_pe_calls, 3))
        for (id in PeopleArabic.NUMBERS.keys) {
            val forms = listOf(1, 2, 3, 11, 100).map { words("ar").count(id, it) }
            assertTrue("one, two, few and many differ: $forms", forms.take(4).toSet().size >= 3)
            assertTrue(forms.toString(), "100" in forms.last())
            assertTrue("7" in words("ur").count(id, 7))
        }
    }

    @Test
    fun `a value has its unit and its tax`() {
        val (website, pages) = PeopleSample.person().topics
        assertEquals(whole("5,000 SAR") + " plus tax", words("en").value(website))
        assertEquals(whole("8 pages"), words("en").value(pages))
        assertEquals("Website", words("en").topic(website))
        assertEquals("ویب سائٹ", words("ur").topic(website))
        assertEquals("الموقع", words("ar").topic(website))
        val before = words("en").before(pages).orEmpty()
        assertTrue(before, before.startsWith("Before: ${whole("6 pages")}, on ") && "24" in before && "Nov" in before)
    }

    @Test
    fun `counted things have the form their number asks for, and one we have no word for stays as it came`() {
        fun said(n: String, unit: String, lang: String): String? {
            val value = """{"kind": "count", "value": $n, "unit": "$unit"}"""
            val known = """[{"state": "said", "id": "x", "proof": [], "value": $value}]"""
            val person = PeopleSample.person("""{"project": {"id": "a", "name": "A"}, "topics": $known}""")
            return words(lang).value(person.topics.single())
        }

        fun pages(lang: String, vararg n: String) = n.map { said(it, "page", lang) }
        assertEquals(listOf("1 page", "2 pages", "2.5 pages", "1,200 pages").map(::whole), pages("en", "1", "2", "2.5", "1200"))
        assertEquals(listOf("صفحة واحدة", "صفحتان", "3 صفحات", "11 صفحة").map(::whole), pages("ar", "1", "2", "3", "11"))
        assertEquals(listOf("1 صفحہ", "8 صفحے").map(::whole), pages("ur", "1", "8"))
        assertEquals(whole("3 floor"), said("3", "floor", "en"))
    }

    @Test
    fun `a day is said as people say it`() {
        val now = OffsetDateTime.parse("2026-12-15T12:00:00+03:00")
        val en = words("en")
        assertTrue(en.around("2026-12-15T15:00:00+03:00", now).orEmpty().startsWith("today, 3:00"))
        assertTrue(en.around("2026-12-16T09:30:00+03:00", now).orEmpty().startsWith("tomorrow, 9:30"))
        assertEquals("yesterday", en.around("2026-12-14T23:59:00+03:00", now))
        assertTrue(en.around("2026-12-01T10:00:00+03:00", now).orEmpty().contains("1 Dec"))
        assertEquals(null, en.around("soon", now))
    }

    /** A promise's day and the day in the calendar's field: of another year with its year. */
    @Test
    fun `a day of the calendar has its year when that is not this one`() {
        try {
            AppClock.fix(Instant.parse("2026-12-15T09:00:00Z"), ZoneOffset.UTC)
            assertEquals("Sunday 27 December", words("en").date("2026-12-27"))
            assertEquals("Friday 15 January 2027", words("en").date("2027-01-15"))
            AppClock.fix(Instant.parse("2027-01-02T09:00:00Z"), ZoneOffset.UTC)
            assertEquals("Sunday 27 December 2026", words("en").date("2026-12-27"))
            assertEquals("اتوار 27 دسمبر 2026", words("ur").date("2026-12-27"))
            assertEquals("الأحد 27 ديسمبر 2026", words("ar").date("2026-12-27"))
            assertEquals("Friday 15 January", words("en").date("2027-01-15"))
            assertEquals(null, words("en").date("soon"))
        } finally {
            AppClock.reset()
        }
    }

    @Test
    fun `no line ends inside a time or a minute`() {
        val now = OffsetDateTime.parse("2026-12-15T12:00:00+03:00")
        val proof = PeopleSample.person().topics.first().proof.first()
        for (language in listOf("en", "ur", "ar")) {
            val coming = words(language).around("2026-12-15T15:00:00+03:00", now).orEmpty()
            assertTrue(coming, "3:00\u00A0" in coming)
            val line = words(language).proof(proof).orEmpty()
            assertTrue(line, "3:12\u00A0" in line)
            val minute = line.substringAfterLast(" · ")
            assertTrue(minute, "14:32" in minute && ' ' !in minute)
        }
    }

    @Test
    fun `both agreed is said only of a deal that is sure`() {
        val en = words("en")
        val page = PersonPage(PeopleSample.person())
        assertEquals("Both agreed", en.standing(page.counts.first(), "James"))
        assertEquals("James said yes. Is that right?", en.standing(page.waits.single(), "James"))
        val unsure = PeopleSample.person(
            """{"project": {"id": "a", "name": "A"}, "topics": [{"state": "unsure", "id": "x", "at": "2026-12-01T15:12:00+03:00", "proof": []}]}"""
        ).topics.single()
        val said = en.standing(unsure, "James")
        assertTrue(said, said.startsWith("Agreed on ") && "Both" !in said)
    }

    @Test
    fun `the pages speak the app's language, and Arabic only where nobody chose another one`() {
        assertEquals("ur", peopleLanguage("ur", "ar", chosen = true))
        assertEquals("ar", peopleLanguage("en", "ar", chosen = false))
        assertEquals("en", peopleLanguage("en", "ar", chosen = true))
        assertEquals("en", peopleLanguage("en", "fr", chosen = false))
    }
}
