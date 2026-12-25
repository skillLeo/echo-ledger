package com.echoledger.mobile.ui.v2

import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.LinkAnnotation
import androidx.compose.ui.text.font.FontStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.sp
import com.echoledger.mobile.ui.v2.requests.MessageBlock
import com.echoledger.mobile.ui.v2.requests.MessageHtml
import com.echoledger.mobile.ui.v2.requests.MessageLook
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * A submission's message (contract 2.0.0-cc "The message") read by the phone: the allow-list's blocks and marks become
 * the app's own text, links open only http, https and mailto addresses, and nothing else in the HTML is shown or run.
 */
class MessageHtmlTest {
    private val red = Color(0xFFB42318)
    private val look = MessageLook(link = Color(0xFF0F6E6A), colours = mapOf("red" to red), small = 12.sp, large = 20.sp)

    private fun parse(html: String) = MessageHtml.parse(html, look)

    private fun texts(html: String) = parse(html).map {
        when (it) {
            is MessageBlock.Paragraph -> it.text.text
            is MessageBlock.Heading -> "h${it.level} ${it.text.text}"
            is MessageBlock.Item -> "  ".repeat(it.depth) + "${it.marker} ${it.text.text}"
            is MessageBlock.Quote -> "> ${it.text.text}"
            is MessageBlock.Table -> it.rows.joinToString(" | ") { r -> r.joinToString(",") { c -> c.text } }
        }
    }

    private fun AnnotatedString.links() = getLinkAnnotations(0, length).map { (it.item as LinkAnnotation.Url).url }

    @Test
    fun paragraphsKeepTheirBoldAndItalic() {
        val html = "<p>Here are the <strong>invoices</strong>, <em>all</em> of them.</p><p>Thanks</p>"
        val blocks = parse(html)
        assertEquals(listOf("Here are the invoices, all of them.", "Thanks"), texts(html))
        val first = (blocks[0] as MessageBlock.Paragraph).text
        val bold = first.spanStyles.single { it.item.fontWeight == FontWeight.SemiBold }
        assertEquals("invoices", first.text.substring(bold.start, bold.end))
        val italic = first.spanStyles.single { it.item.fontStyle == FontStyle.Italic }
        assertEquals("all", first.text.substring(italic.start, italic.end))
    }

    @Test
    fun listsHeadingsQuotesAndTheirDirection() {
        assertEquals(
            listOf("1. One", "2. Two", "  • Inner", "h2 Prices", "> Quoted words"),
            texts(
                "<ol><li>One</li><li>Two<ul><li>Inner</li></ul></li></ol><h2>Prices</h2>" +
                    "<blockquote><p>Quoted words</p></blockquote>"
            )
        )
        val urdu = parse("<h3 dir=\"rtl\">قیمتیں</h3><p dir=\"ltr\">Rice</p><p>auto</p>")
        assertEquals(listOf(true, false, null), urdu.map { it.rtl })
    }

    @Test
    fun aTableKeepsItsRowsAndHeader() {
        val html = "<table><thead><tr><th>Item</th><th>Qty</th></tr></thead>" +
            "<tbody><tr><td><p>Rice</p></td><td>40</td></tr></tbody></table>"
        val table = parse(html).single() as MessageBlock.Table
        assertEquals(listOf(listOf("Item", "Qty"), listOf("Rice", "40")), table.rows.map { r -> r.map { it.text } })
        assertEquals(setOf(0), table.header)
    }

    @Test
    fun onlyWebAndMailLinksOpen() {
        val good = "<p><a href=\"https://example.com/a\">site</a> <a href=\"mailto:a@example.com\">mail</a></p>"
        val text = (parse(good)[0] as MessageBlock.Paragraph).text
        assertEquals(listOf("https://example.com/a", "mailto:a@example.com"), text.links())
        // Any other address keeps its words and loses the link.
        val others = "<p><a href=\"javascript:alert(1)\">click</a> <a href=\"data:text/html,x\">data</a></p>"
        val bad = (parse(others)[0] as MessageBlock.Paragraph).text
        assertEquals("click data", bad.text)
        assertTrue(bad.links().isEmpty())
        assertNull(MessageHtml.safeLink(" JavaScript:alert(1)"))
    }

    @Test
    fun nothingElseIsShownOrRun() {
        assertEquals(listOf("ab"), texts("<p>a<script>alert(1)</script>b</p><svg><text>x</text></svg><style>p{}</style>"))
        assertEquals(listOf("hi"), texts("<img src=x onerror=alert(1)><marquee onclick=\"x()\">hi</marquee>"))
        assertEquals(listOf("open"), texts("<p><strong>open"))
        assertEquals(emptyList<String>(), texts(""))
        // Never fails on what it can't read: it stays as words.
        assertEquals(listOf("a < b"), texts("a &lt; b"))
    }

    @Test
    fun thousandsOfBreaksNeverMakeOneHugeBlock() {
        val many = "<br>".repeat(5000)
        val lines = (1..450).joinToString("<br>") { "line $it" }
        // A quote of 450 lines is drawn as five blocks of at most 100 lines; breaks alone draw nothing.
        val quote = parse("<blockquote><p>$many$lines</p></blockquote>")
        assertEquals(5, quote.size)
        assertTrue(quote.all { it is MessageBlock.Quote && it.text.text.count { c -> c == '\n' } < MessageHtml.MAX_LINES })
        assertEquals("line 450", (quote.last() as MessageBlock.Quote).text.text.lines().last())
        // A table cell keeps its first 100 lines, then "…".
        val table = parse("<table><tr><td>$lines</td><td>$many</td></tr></table>").single() as MessageBlock.Table
        assertEquals(100, table.rows[0][0].text.lines().size)
        assertTrue(table.rows[0][0].text.endsWith("…"))
    }

    @Test
    fun spacesEntitiesBreaksSizesAndColours() {
        assertEquals(listOf("Tom & Jerry\u00A0<3 ok"), texts("<p>  Tom &amp; Jerry&nbsp;&lt;3 \n  ok </p>"))
        assertEquals(listOf("one\ntwo"), texts("<p>one<br>two</p>"))
        val text = (parse("<p><span data-color=\"red\" data-size=\"large\">Due</span> today</p>")[0] as MessageBlock.Paragraph).text
        val due = text.spanStyles.single()
        assertEquals("Due", text.text.substring(due.start, due.end))
        assertEquals(red, due.item.color)
        assertEquals(20.sp, due.item.fontSize)
    }

    @Test
    fun aListNestedDeeperThanFourStaysAtFourSoItsWordsKeepTheirRoom() {
        // A stranger's 2,000-deep list would squeeze the words to nothing: drawn at most 4 deep, as the server's copy is.
        val deep = "<ul><li>".repeat(2_000) + "Bottom" + "</li></ul>".repeat(2_000)
        val items = parse(deep).filterIsInstance<MessageBlock.Item>()
        assertEquals(MessageHtml.MAX_INDENT, items.maxOf { it.depth })
        assertEquals(4, MessageHtml.MAX_INDENT)
        assertEquals(MessageHtml.MAX_INDENT, items.single { it.text.text == "Bottom" }.depth)
    }
}
