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
}
