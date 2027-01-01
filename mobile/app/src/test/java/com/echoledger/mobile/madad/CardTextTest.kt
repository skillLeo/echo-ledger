package com.echoledger.mobile.madad

import com.echoledger.mobile.util.AppClock
import com.echoledger.mobile.util.FixedClockRule
import java.io.File
import java.time.Instant
import java.time.ZoneOffset
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test

/**
 * What the cards say, on the samples the computer reads too (docs/madad-samples/cards) and on the saved story: read on 18
 * December 2026, as in the story.
 */
class CardTextTest {
    @get:Rule
    val clock = FixedClockRule(Instant.parse("2026-12-18T09:00:00Z"))

    private val languages = listOf("en", "ar", "ur")

    private fun card(name: String): CallCard {
        val message = CallJson.decodeFromString<CallMessage>(File("../../docs/madad-samples/cards/$name.json").readText())
        return CallJson.decodeFromJsonElement(CallCard.serializer(), message.data.jsonObject.getValue("card"))
    }

    private fun text(name: String, language: String = "en", hidden: Boolean = true) =
        cardText(card(name), SavedCall.words(language), "James", about = null, hidden = hidden)

    /** Without the invisible marks around words from outside. */
    private fun String.plain() = filterNot { it in '\u2066'..'\u2069' }

    private fun said(name: String, language: String = "en", hidden: Boolean = true): List<String> = text(name, language, hidden)!!.run {
        (listOf(title) + boxes.map { listOfNotNull(it.label, it.text, it.under).joinToString(" | ") }).map { it.plain() }
    }

    @Test
    fun `each card says its title and its values side by side`() {
        assertEquals(
            listOf("Careful: the deal changed", "Agreed | Separate price | Mobile app", "Now | 4,000 SAR | Website and Mobile app"),
            said("1-deal-changed")
        )
        assertEquals(listOf("This changed in the same call", "Before | 50%", "Now | 30%"), said("2-changed-in-call"))
        assertEquals(listOf("This was never agreed", "Mobile app | 150 SAR per hour"), said("3-extra-work"))
        assertEquals(
            listOf("That day is a day off", "day off | Monday 22 February 2027 | Founding Day", "good | Tuesday 23 February 2027"),
            said("4-day-off")
        )
        assertEquals(
            listOf("That day may be a day off", "Eid al-Fitr | Wednesday 10 March 2027", "good | Monday 8 March 2027"),
            said("4-day-off-expected")
        )
        assertEquals(
            listOf("A promise is still open", "The new photos | Sunday 20 December", "Now | Monday 28 December"),
            said("5-promise")
        )
        assertEquals(
            listOf("This is against your rule", "Your rule | at least 4,500 SAR | Website", "Now | 4,000 SAR | Agreed 5,000 SAR"),
            said("6-your-rule-and-the-agreed-price")
        )
        assertEquals("nothing of it where others may see it", 1, said("6-your-rule-and-the-agreed-price", hidden = false).size)
        assertEquals(listOf("Made clear for James", "James said | one lakh", " | 100,000"), said("8-other-words"))
        assertEquals(
            listOf("Made clear for James", "You said | بعد المغرب", "Riyadh | 5:10 PM", "London | 2:10 PM"),
            said("8-other-words-clock")
        )
        assertEquals(listOf("Agreed. Both said yes"), said("9-both-yes"))
    }

    /** In January the promise of last December is another one than one of this December; what is near then has no year. */
    @Test
    fun `a day of another year has its year on a card`() {
        AppClock.fix(Instant.parse("2027-01-04T09:00:00Z"), ZoneOffset.UTC)
        assertEquals(
            listOf("A promise is still open", "The new photos | Sunday 20 December 2026", "Now | Monday 28 December 2026"),
            said("5-promise")
        )
        assertEquals(listOf("الأحد 20 ديسمبر 2026", "الإثنين 28 ديسمبر 2026"), text("5-promise", "ar")!!.boxes.map { it.text.plain() })
        assertEquals(listOf("اتوار 20 دسمبر 2026", "پیر 28 دسمبر 2026"), text("5-promise", "ur")!!.boxes.map { it.text.plain() })
        assertEquals(
            listOf("That day is a day off", "day off | Monday 22 February | Founding Day", "good | Tuesday 23 February"),
            said("4-day-off")
        )
    }

    /** The two clocks over New Year: the day that is not in this year has its year, the other one has none. */
    @Test
    fun `two clocks over New Year say which day is in another year`() {
        AppClock.fix(Instant.parse("2027-01-01T05:00:00Z"), ZoneOffset.UTC)
        val mine = """{"city":"Riyadh","time":"01:30","date":"2027-01-01"}"""
        val theirs = """{"city":"New York","time":"17:30","date":"2026-12-31"}"""
        val vars = CallJson.parseToJsonElement("""{"said":"tonight","clock":{"me":$mine,"them":$theirs}}""").jsonObject
        val text = cardText(card("8-other-words-clock").copy(vars = vars), SavedCall.words("en"), "James", about = null, hidden = true)!!
        assertEquals(listOf("Friday 1 January", "Thursday 31 December 2026"), text.boxes.drop(1).map { it.under?.plain() })
    }

    /** A deal that is a day itself: one year apart they are two deals. */
    @Test
    fun `a day that was agreed has its own year`() {
        val words = SavedCall.words("en")
        fun on(year: Int) = words.value(CallValue("date", CallJson.parseToJsonElement("""{"day":14,"month":1,"year":$year}""")))
        assertEquals(listOf("14 January 2027", "14 January 2028"), listOf(on(2027), on(2028)))
    }

    @Test
    fun `a card has the same parts in Arabic and Urdu`() {
        for (file in File("../../docs/madad-samples/cards").listFiles()!!) {
            val name = file.nameWithoutExtension
            val english = text(name)!!
            for (language in languages) {
                val other = text(name, language)!!
                assertTrue("$name in $language", other.title.isNotBlank())
                assertEquals("$name in $language", english.boxes.map { it.marked }, other.boxes.map { it.marked })
                assertTrue("$name in $language", other.boxes.all { it.text.isNotBlank() })
            }
        }
        assertEquals(
            listOf("دھیان دیں: بات بدل گئی ہے", "طے شدہ | الگ قیمت | موبائل ایپ", "ابھی | 4,000 ریال | ویب سائٹ اور موبائل ایپ"),
            said("1-deal-changed", "ur")
        )
    }

    /** Its own text is English and for older readers: it never stands on the screen as words of the other side. */
    @Test
    fun `a yes that was given by hand is told in the words of the screen`() {
        val message = CallJson.decodeFromString<CallMessage>(File("../../docs/madad-samples/agreed.changed-yes-by-hand.json").readText())
        val deal = CallJson.decodeFromJsonElement(Agreed.serializer(), message.data).items.single().deal!!
        val byHand = deal.proof.filter { it.kind == "user" }
        assertEquals(
            listOf("You read it aloud · 11:11 AM", "You heard the yes · 11:11 AM"),
            byHand.map { proofWords(it, SavedCall.words("en")) }
        )
        val before = byHand.map { proofWords(it, SavedCall.words("en"), withDay = true)!! }
        assertTrue("before another call it has its day: $before", before.all { "25 Dec" in it && "11:11" in it })
        for (language in languages) {
            for (proof in byHand) {
                assertFalse(proof.text!! in proofWords(proof, SavedCall.words(language))!!)
            }
        }
        assertEquals("You wrote this", proofWords(Proof("user", text = "14 days is too short"), SavedCall.words("en")))
    }

    @Test
    fun `several names are joined as each language does it`() {
        val names = listOf("A", "B", "C", "D")
        fun joined(language: String) = (1..4).map { listed(names.take(it), language) }
        assertEquals(listOf("A", "A and B", "A, B, and C", "A, B, C, and D"), joined("en"))
        assertEquals(listOf("A", "A وB", "A وB وC", "A وB وC وD"), joined("ar"))
        assertEquals(listOf("A", "A اور B", "A، B، اور C", "A، B، C، اور D"), joined("ur"))
    }

    /** Security demand D-25: on a screen that others may see, a private rule says neither its number nor that it exists. */
    @Test
    fun `a private rule is written only on a screen that is hidden from others`() {
        assertEquals(
            listOf("This is against your rule", "Your rule | at least 4,500 SAR | Website", "Now | 4,000 SAR"),
            said("6-your-rule")
        )
        assertEquals(listOf("This is against your rule", "Your rule | never", "Now | 3 installments"), said("6-your-rule-never"))
        for (language in languages) {
            for (name in listOf("6-your-rule", "6-your-rule-never")) {
                val seen = text(name, language, hidden = false)!!
                assertTrue("$name in $language", seen.boxes.isEmpty() && seen.choices.isEmpty())
                assertFalse("$name in $language", seen.title.any { it.isDigit() })
            }
        }
        assertEquals("Check your rule", text("6-your-rule", hidden = false)!!.title)
        // A web page gets the card without its content: then there is nothing to write either way.
        assertEquals(emptyList<CardBox>(), text("6-your-rule-on-a-web-page")!!.boxes)
    }

    /** The contract's own example: extra work, our own price for it, and a rule as its proof. */
    @Test
    fun `a card of another check that stands on a rule is as private as the rule`() {
        val message = CallJson.decodeFromString<CallMessage>(File("../../docs/madad-samples/bad/rule-proof-not-private.json").readText())
        val forgotten = CallJson.decodeFromJsonElement(CallCard.serializer(), message.data.jsonObject.getValue("card"))
        for (card in listOf(forgotten, forgotten.copy(isPrivate = true), forgotten.copy(isPrivate = true, proof = emptyList()))) {
            for (language in languages) {
                val words = SavedCall.words(language)
                assertEquals(CardText(words.word("card.checkRule")), cardText(card, words, "James", about = null, hidden = false))
                assertEquals(1, cardText(card, words, "James", about = null, hidden = true)!!.boxes.size)
            }
        }
        assertEquals("one without a rule is told on every screen", 1, text("3-extra-work", hidden = false)!!.boxes.size)
    }

    @Test
    fun `the cities of the two clocks stand in the words of the screen`() {
        fun cities(language: String) = text("8-other-words-clock", language)!!.boxes.drop(1).map { it.label.plain() }
        assertEquals(listOf("Riyadh", "London"), cities("en"))
        assertEquals(listOf("الرياض", "لندن"), cities("ar"))
        assertEquals(listOf("ریاض", "لندن"), cities("ur"))
    }

    @Test
    fun `two clocks say their days only when it is another day over there`() {
        fun clocks(me: String, them: String): List<String?> {
            val mine = """{"city":"Riyadh","time":"23:30"$me}"""
            val theirs = """{"city":"New York","time":"15:30"$them}"""
            val vars = CallJson.parseToJsonElement("""{"said":"بعد المغرب","clock":{"me":$mine,"them":$theirs}}""").jsonObject
            val card = card("8-other-words-clock").copy(vars = vars)
            val text = cardText(card, SavedCall.words("en"), "James", about = null, hidden = true)!!
            return text.boxes.drop(1).map { it.under?.plain() }
        }
        assertEquals(listOf("Friday 25 December", "Thursday 24 December"), clocks(""","date":"2026-12-25"""", ""","date":"2026-12-24""""))
        assertEquals(listOf(null, null), clocks(""","date":"2026-12-25"""", ""","date":"2026-12-25""""))
        assertEquals(listOf(null, null), clocks(""","date":"2026-12-25"""", ""))
    }

    @Test
    fun `not sure asks which of the heard values was right, by its place in the fact`() {
        for (language in languages) {
            val now = SavedCall.at(language, SavedCall.NOT_SURE)
            val card = now.card!!
            val line = now.lines.first { it.line.id == card.why!!.lineId }.line
            val text = cardText(card, SavedCall.words(language), "James", line, hidden = true)!!
            assertEquals(listOf(0 to "15%", 1 to "50%"), text.choices.map { it.place to it.text })
        }
        assertEquals("without the line there is nothing to choose", emptyList<CardChoice>(), text("7-not-sure")!!.choices)
    }

    @Test
    fun `an ear that heard nothing is no answer, and the others keep their place`() {
        val now = SavedCall.at("en", SavedCall.NOT_SURE)
        val card = now.card!!
        val line = now.lines.first { it.line.id == card.why!!.lineId }.line
        fun choices(nothing: Int, more: Boolean): List<Pair<Int, String>> {
            val facts = line.facts.map { fact ->
                if (fact.id != card.why!!.factId) return@map fact
                val silent = fact.readings.first().copy(value = JsonNull, text = "…")
                fact.copy(readings = fact.readings.toMutableList().apply { if (more) add(nothing, silent) else set(nothing, silent) })
            }
            val text = cardText(card, SavedCall.words("en"), "James", line.copy(facts = facts), hidden = true)!!
            return text.choices.map { it.place to it.text }
        }
        assertEquals(listOf(1 to "15%", 2 to "50%"), choices(nothing = 0, more = true))
        assertEquals(listOf(0 to "15%", 2 to "50%"), choices(nothing = 1, more = true))
        assertEquals("one value alone is no question", emptyList<Pair<Int, String>>(), choices(nothing = 0, more = false))
    }

    @Test
    fun `a changed day has its own title, and half of a comparison is never shown`() {
        val card = card("1-deal-changed")
        fun with(now: String) = cardText(
            card.copy(vars = CallJson.parseToJsonElement("""{"agreed":{"kind":"weekday","value":"thursday"},"now":$now}""").jsonObject),
            SavedCall.words("en"),
            "James",
            about = null,
            hidden = true
        )!!
        assertEquals("Careful: the day changed", with("""{"kind":"weekday","value":"sunday"}""").title)
        assertEquals(listOf("Thursday", "Sunday"), with("""{"kind":"weekday","value":"sunday"}""").boxes.map { it.text })
        assertEquals("Careful: the deal changed", with("""{"kind":"amount","value":"5000"}""").title)
        assertEquals(emptyList<CardBox>(), with("""{"kind":"amount","value":"5000"}""").boxes)
        assertEquals(emptyList<CardBox>(), with("5").boxes)
    }

    @Test
    fun `a card this version does not know is not shown, and one without a name says the other side`() {
        assertNull(cardText(card("2-changed-in-call").copy(check = 12), SavedCall.words("en"), "James", null, true))
        assertNull(cardText(card("2-changed-in-call").copy(titleKey = "check.something_new"), SavedCall.words("en"), "James", null, true))
        assertNotNull(text("8-other-words"))
        for (language in languages) {
            val nameless = cardText(card("8-other-words"), SavedCall.words(language), null, null, true)!!
            assertFalse(nameless.title, nameless.title.contains("{"))
            assertEquals(SavedCall.words(language).word("card.madeClearThem"), nameless.title)
        }
    }
}
