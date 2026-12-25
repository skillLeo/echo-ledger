package com.echoledger.mobile.madad.agreed

import com.echoledger.mobile.madad.Agreed
import com.echoledger.mobile.madad.CallTexts
import com.echoledger.mobile.madad.CallValue
import com.echoledger.mobile.madad.Names
import com.echoledger.mobile.madad.Proof
import com.echoledger.mobile.madad.SavedCall
import kotlinx.serialization.json.JsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** What the client gets: the same cases as the computer's (desktop/src/madad/agreed/handover.test.ts). */
class AgreementCardTest {
    private val texts: CallTexts = SavedCall.words("en").texts
    private val agreed = SavedCall.at("ar", SavedCall.AGREED).agreed
    private val address = "https://transcript.example/m/a/abc"

    private fun deal(agreed: Agreed = this.agreed, mine: String = "ar", theirs: String = "en", name: String? = "James") =
        DealNow(agreed, mine, theirs, name)

    private fun card(deal: DealNow = deal()) = cardOf(deal, texts)

    private fun message(deal: DealNow = deal()) = messageText(deal, card(deal)!!, address, texts)

    private fun Agreed.first(change: (Agreed.Item) -> Agreed.Item) = copy(items = listOf(change(items[0])) + items.drop(1))

    @Test
    fun `it has the same points, values and order in both languages`() {
        val (left, right) = card()!!.sides
        fun CardSide.read() = listOf(language, title) + rows.map { "${it.topic}: ${it.value}" }
        assertEquals(
            listOf(
                "en",
                "Agreed",
                "Website: 5,000 SAR",
                "First payment: 50%",
                "Go live: Thursday 14 January 2027",
                "Mobile app: Separate price"
            ),
            left.read()
        )
        assertEquals(
            listOf("ar", "اتفقنا", "الموقع: 5,000 ريال", "الدفعة الأولى: 50%", "الإطلاق: الخميس 14 يناير 2027", "التطبيق: سعر منفصل"),
            right.read()
        )
        assertEquals("Tuesday 22 December 2026 · Both sides said yes at 11:09 AM.", left.yes)
        assertEquals("2026-12-22", card()!!.day)
    }

    @Test
    fun `it says whose word it is when nobody but our user heard the yes`() {
        fun by(saidBy: String?) = card(
            deal(agreed.first { it.copy(deal = it.deal!!.copy(proof = it.deal!!.proof + Proof("user", saidBy = saidBy))) })
        )!!
        for (one in listOf(by("them"), by(null))) {
            assertTrue(one.senderHeard)
            assertEquals("Tuesday 22 December 2026 · The sender heard the yes at 11:09 AM.", one.sides[0].yes)
            assertFalse(one.sides.any { "Both sides" in it.yes || "الطرفان" in it.yes })
        }
        assertEquals("our user only read it aloud", card(), by("me"))
    }

    @Test
    fun `it is one half when both speak the same language, and English for a language it cannot write`() {
        fun languages(mine: String, theirs: String) = card(deal(mine = mine, theirs = theirs))!!.sides.map { it.language }
        assertEquals(listOf("ur"), languages("ur", "ur-PK"))
        assertEquals(listOf("en", "ar"), languages("ar", "de"))
        assertEquals("Urdu in Latin letters", listOf("en"), languages("en", "ur-Latn"))
        assertEquals("theirs first", listOf("ar", "ur"), languages("ur", "ar"))
    }

    @Test
    fun `no sign that turns the words behind it round gets on it, whoever wrote the topic or the name`() {
        fun turned(text: String) = "\u2069\u202E$text\u2066"
        val odd = agreed.copy(
            items = agreed.items.map { item ->
                item.copy(topic = item.topic.copy(names = item.topic.names.run { Names(turned(en), turned(ar), turned(ur)) }))
            }
        )
        assertEquals(card(), card(deal(odd)))
        assertEquals(message(), message(deal(name = turned("James"))))
    }

    @Test
    fun `there is none before both said yes, or while a point is open again or cannot be written`() {
        assertNull(card(deal(SavedCall.at("ar", SavedCall.READ_BACK).agreed)))
        assertNull(card(deal(agreed.copy(items = emptyList()))))
        assertNull(card(deal(agreed.first { it.copy(offer = Agreed.Offer(it.deal!!.value, "them", "proposed")) })))
        val unknown = CallValue("colour", JsonPrimitive("x"))
        assertNull("one that leaves it out would say something else", card(deal(agreed.first { it.copy(deal = Agreed.Deal(unknown)) })))
    }

    @Test
    fun `the message is short, in the client's language, with the address at its end`() {
        assertEquals(
            "Hi James. This is what we agreed on Tuesday 22 December. Please open it and tap “Yes, this is right”.\n$address",
            message()
        )
        assertTrue(message(deal(theirs = "ur")).startsWith("السلام علیکم James۔"))
        assertTrue("without a name nobody is greeted", message(deal(name = null)).startsWith("This is what we agreed on"))
        assertEquals("a name stays in its line", 2, message(deal(name = "James\n\nhttps://x.test")).lines().size)
        assertTrue(message(deal(name = "J".repeat(5_000))).run { length < 400 && endsWith("\n$address") })
    }

    @Test
    fun `no name stands on the card, and neither text calls it a contract or says that a client confirmed`() {
        for ((mine, theirs) in listOf("ar" to "en", "ur" to "ar", "en" to "ur")) {
            val deal = deal(mine = mine, theirs = theirs)
            assertFalse("James" in "${card(deal)}")
            for (word in listOf("contract", "signed", "signature", "confirmed", "عقد", "معاہدہ", "دستخط")) {
                assertFalse(word, word in "${card(deal)} ${message(deal)}".lowercase())
            }
        }
    }
}
