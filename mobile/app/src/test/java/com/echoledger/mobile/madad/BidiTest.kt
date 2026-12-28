package com.echoledger.mobile.madad

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** Numbers and Latin words keep their own place in an Arabic or Urdu row, as on the computer (desktop/src/madad/bidi.test.ts). */
class BidiTest {
    private fun runs(text: String) = drawnRow(text, rtl = true).run { runs.map { this.text.substring(it.first, it.last + 1) } }

    @Test
    fun `a number, a price, a time and a name of two words are one run each`() {
        assertEquals(listOf("5,000", "15%"), runs("السعر 5,000 ريال و 15% أولًا"))
        assertEquals(listOf("Harbor Foods"), runs("میں Harbor Foods سے ہوں"))
        assertEquals(listOf("5:20 PM", "2:20 PM"), runs("ریاض میں 5:20 PM کے بعد، لندن میں 2:20 PM کے بعد"))
        assertEquals(listOf("+971 50 123 4567"), runs("رقم +971 50 123 4567"))
        assertEquals(listOf("COVID-19", "v2.1", "info@harbor.com"), runs("COVID-19 اور v2.1 اور info@harbor.com"))
        assertEquals(listOf("٥٬٠٠٠"), runs("السعر ٥٬٠٠٠ ريال"))
        assertEquals(listOf("\$500"), runs("کل \$500 ہے"))
        assertEquals(emptyList<String>(), runs("جی تیار ہے، بس ڈرائیور دو دن مصروف ہے۔"))
    }

    @Test
    fun `no line ends inside a time or a phone number, but it may inside a long name`() {
        fun drawn(text: String) = drawnRow(text, rtl = true).unbroken().filterNot { it in '\u2066'..'\u2069' }
        assertEquals("ریاض میں 5:20\u00A0PM کے بعد", drawn("ریاض میں 5:20 PM کے بعد"))
        assertEquals("رقم +971\u00A050\u00A0123\u00A04567", drawn("رقم +971 50 123 4567"))
        val others = listOf("میں Harbor Foods سے ہوں", "Harbor Foods Trading Company 2026 کی فائل", "جی ہاں")
        assertEquals(others, others.map(::drawn))
    }

    @Test
    fun `no line of a proof ends inside a time or between the word and its number, but it may inside a long date or a name`() {
        fun whole(line: String) = line.shortPartsWhole().replace('\u00A0', '_')
        assertEquals("Call · Tue_1_Dec_2026, 3:12_PM · minute_14:32", whole("Call · Tue 1 Dec 2026, 3:12 PM · minute 14:32"))
        assertEquals("کال · پیر 14 دسمبر 2026، 10:20_AM · منٹ_1:01", whole("کال · پیر 14 دسمبر 2026، 10:20 AM · منٹ 1:01"))
        val arabic = "مكالمة · الإثنين 14 ديسمبر 2026, 10:20_ص · الدقيقة_1:01"
        assertEquals(arabic, whole(arabic.replace('_', ' ')))
        assertEquals("5,000_SAR", whole("5,000 SAR"))
        assertEquals("Quotation for the website v2.pdf · صفحہ\u00A02", "Quotation for the website v2.pdf · صفحہ 2".shortPartsWhole())
        assertEquals("You\u00A0wrote\u00A0this", "You wrote this".shortPartsWhole())
    }

    /** The marks of [text] by names that can be read: no part may stand inside another one (see `flat`). */
    private fun marks(text: String) = drawnRow(text, rtl = true).text.map { MARKS[it] ?: it }.joinToString("")

    @Test
    fun `no part of a row stands inside another one, because Android then puts the money before its number`() {
        assertEquals("<40> کارٹن · <3,200> ریال", marks("40 کارٹن · \u20683,200 ریال\u2069"))
        assertEquals("<Website, 8 pages>: میری تجویز", marks("\u2068Website, 8 pages\u2069: میری تجویز"))
        assertEquals("ورژن <2> · منگل <5> جنوری، <8:16 AM>", marks("ورژن \u20682\u2069 · \u2068منگل 5 جنوری، 8:16 AM\u2069"))
        val two = "\u2068James · First payment، \u206850%\u2069\u2069 اب \u2068\u20682,250 ریال\u2069، منگل 5 جنوری\u2069"
        assertEquals("<James · First payment، 50%> اب <2,250> ریال، منگل <5> جنوری", marks(two))
        val twice = marks(drawnRow(two, rtl = true).text)
        assertEquals("a second time adds no part", marks(two).count { it == '<' }, twice.count { it == '<' })
        val mixed = "<Sends the price>، منگل <5> جنوری <2027>"
        assertEquals("a day in Urdu behind English", mixed, marks(own("Sends the price، منگل 5 جنوری 2027")))
        assertEquals("nothing ends it", "<Ahmed>", marks("\u2068Ahmed"))
        assertEquals("<3,200> ریال", marks("\u2067\u20663,200\u2069 ریال\u2069"))
        assertEquals("two numbers stay two", "<2><3>", marks("\u20682\u2069\u20683\u2069"))
    }

    @Test
    fun `English beside Urdu or Arabic stays whole, and numbers go with the word they stand beside`() {
        for ((text, drawn) in BESIDE) {
            assertEquals(drawn, marks(own(text)))
            val row = drawnRow(own(text), rtl = true)
            for (i in text.indices) assertEquals("$text at $i", text[i], row.text[row.place(i + 1)])
        }
        val inner = "\u2068Smith & Sons\u2069، منگل 5 جنوری"
        assertEquals("a part of its own inside", "<Smith & Sons>، منگل <5> جنوری", marks(own(inner)))
    }

    @Test
    fun `what a person wrote comes as it is, but for its parts in a row from the right`() {
        val said = saidRow("40 کارٹن: \u20683,200 ریال\u2069").map { MARKS[it] ?: it }.joinToString("")
        assertEquals("<40> کارٹن: <3,200> ریال", said)
        val same = listOf("40 کارٹن: 3,200 ریال", "\u2068احمد\u2069 sends 40 boxes", "\u20683,200 ریال\u2069", "Harbor Foods", "")
        assertEquals(same, same.map(::saidRow))
    }

    @Test
    fun `every place is found again also where parts were marked`() {
        val text = "ورژن \u20682\u2069 · \u2068\u20682,250 ریال\u2069، Falcon Trading\u2069 اور \u2068James 7\u2069"
        val row = drawnRow(text, rtl = true)
        for (i in text.indices) if (text[i] !in '\u2066'..'\u2069') assertEquals("$i", text[i], row.text[row.place(i)])
        assertEquals(row.text.length, row.place(text.length))
    }

    @Test
    fun `a left-to-right row is drawn as it is`() {
        val row = drawnRow("We agreed 5,000 riyals.", rtl = false)
        assertEquals("We agreed 5,000 riyals.", row.text)
        assertEquals(7, row.place(7))
        assertTrue(row.runs.isEmpty())
    }

    @Test
    fun `every place of the text is found again between the marks`() {
        for (text in listOf("السعر 5,000 ريال", "5,000", "15% یا 50%؟", "abc د 12", "")) {
            val row = drawnRow(text, rtl = true)
            assertEquals(text, row.text.filterNot { it in '\u2066'..'\u2069' })
            for (i in text.indices) assertEquals("$text at $i", text[i], row.text[row.place(i)])
            assertEquals(row.text.length, row.place(text.length))
        }
    }

    private companion object {
        /** What stands in a row, and how it is drawn: each `<` and `>` holds one part from left to right. */
        val BESIDE = listOf(
            "Smith & Sons · ویب سائٹ" to "<Smith & Sons> · ویب سائٹ",
            "Smith & Sons کی فائل" to "<Smith & Sons> کی فائل",
            "Delivery 3 - 5 days، منگل 5 جنوری 2027" to "<Delivery 3 - 5 days>، منگل <5> جنوری <2027>",
            "5 - 10 days، منگل" to "<5 - 10 days>، منگل",
            "Delivery 3 - 5 دن" to "<Delivery 3> - <5> دن",
            "3 - 5 دن" to "<3> - <5> دن",
            "Website, 8 pages، 3,200 ریال" to "<Website, 8 pages>، <3,200> ریال",
            "Website, 8 pages: میری تجویز" to "<Website, 8 pages>: میری تجویز",
            "Go live. Soon، جمعرات 14 جنوری" to "<Go live. Soon>، جمعرات <14> جنوری",
            "Logo، 800 ریال۔ Which day will you pay?" to "<Logo>، <800> ریال۔ <Which day will you pay?>",
            "پیر 14 دسمبر 2026, 10:20 AM" to "پیر <14> دسمبر <2026>, <10:20 AM>",
            "“Okay, منگل کو”" to "“<Okay>, منگل کو”",
            "Smith & Sons · الموقع" to "<Smith & Sons> · الموقع",
            "Delivery 3 - 5 days، الثلاثاء 5 يناير 2027" to "<Delivery 3 - 5 days>، الثلاثاء <5> يناير <2027>",
            "Falcon (Dubai) · الموقع" to "<Falcon (Dubai)> · الموقع",
            "مع Falcon (Dubai) في دبي" to "مع <Falcon (Dubai)> في دبي",
            "Website, 8 pages، 3,200 ريال" to "<Website, 8 pages>، <3,200> ريال",
            "من 3 - 5 أيام" to "من <3> - <5> أيام",
            "أعمل في Smith & Sons." to "أعمل في <Smith & Sons>.",
            "5000 SAR, 7 أيام" to "<5000 SAR>, <7> أيام"
        )
        val MARKS = mapOf('\u2066' to '<', '\u2069' to '>', '\u2067' to '[', '\u2068' to '{', '\u200F' to '|', '\u200E' to '^')
    }
}
