package com.echoledger.mobile.ui.v2.requests

import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.LinkAnnotation
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.TextLinkStyles
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextDecoration
import androidx.compose.ui.text.withLink
import androidx.compose.ui.text.withStyle
import androidx.compose.ui.unit.TextUnit
import com.echoledger.mobile.ui.v2.theme.COLOUR_AROUND

/** One block of a submission's message, drawn by the app itself ([MessageView]). [rtl]: the block's `dir` (null: auto). */
internal sealed interface MessageBlock {
    val rtl: Boolean?

    data class Paragraph(val text: AnnotatedString, override val rtl: Boolean? = null) : MessageBlock

    data class Heading(val level: Int, val text: AnnotatedString, override val rtl: Boolean? = null) : MessageBlock

    /** A list item: its marker ("•" or "3."), how deep its list is (0 for the outer one) and its words. */
    data class Item(val marker: String, val depth: Int, val text: AnnotatedString, override val rtl: Boolean? = null) : MessageBlock

    data class Quote(val text: AnnotatedString, override val rtl: Boolean? = null) : MessageBlock

    /** A table's rows of cells; [header] the rows made of `th` cells. */
    data class Table(val rows: List<List<AnnotatedString>>, val header: Set<Int>) : MessageBlock {
        override val rtl: Boolean? get() = null
    }
}

/** How the message's own marks draw: its links, its six colours (`data-color`) and its two sizes (`data-size`). */
internal data class MessageLook(val link: Color, val colours: Map<String, Color>, val small: TextUnit, val large: TextUnit)

/**
 * A submission's message (contract 2.0.0-cc "The message") as blocks to draw. The server sends it cleaned to an
 * allow-list; the phone still trusts nothing in it: it never shows it in a web view and runs nothing, it reads only the
 * allow-list's elements and attributes (any other element keeps its words, its attributes go), and a link opens only an
 * http, https or mailto address (anything else keeps its words without the link). It never fails: what it can't read
 * stays as words.
 */
internal object MessageHtml {
    private val TOKEN = Regex(
        "<!--.*?-->|<(/?)([a-zA-Z][a-zA-Z0-9]*)((?:[^>\"']|\"[^\"]*\"|'[^']*')*)>",
        RegexOption.DOT_MATCHES_ALL
    )
    private val ATTRIBUTE = Regex("""([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'>]+))""")
    private val SPACE = Regex("[ \\t\\r\\n\\f]+")
    private val BLOCKS = setOf("p", "h2", "h3", "li", "blockquote")

    /** Elements that go with everything inside them, as the server drops them (never there in a cleaned message). */
    private val DROPPED = setOf(
        "script", "style", "iframe", "object", "embed", "svg", "math", "picture", "video", "audio", "form", "template", "noscript"
    )

    private data class Mark(val tag: String, val style: SpanStyle?, val href: String?)

    fun parse(html: String, look: MessageLook): List<MessageBlock> {
        val blocks = mutableListOf<MessageBlock>()
        val marks = mutableListOf<Mark>()
        val lists = mutableListOf<Pair<Boolean, Int>>()
        val runs = mutableListOf<Pair<String, Mark?>>()
        var kind = "p"
        var dir: Boolean? = null
        var quotes = 0
        var table: MutableList<List<AnnotatedString>>? = null
        val header = mutableSetOf<Int>()
        var row: MutableList<AnnotatedString>? = null
        var rowHeader = false
        var dropping: String? = null

        fun text(): AnnotatedString = words(runs, look)

        fun flush() {
            val all = text()
            runs.clear()
            pieces(all).forEachIndexed { i, t ->
                blocks += when {
                    kind == "h2" -> MessageBlock.Heading(2, t, dir)

                    kind == "h3" -> MessageBlock.Heading(3, t, dir)

                    kind == "li" -> {
                        val (ordered, n) = lists.lastOrNull() ?: (false to 0)
                        // A long item's further pieces go on under it, without a second marker.
                        val marker = when {
                            i > 0 -> ""
                            ordered -> "$n."
                            else -> "•"
                        }
                        MessageBlock.Item(marker, (lists.size - 1).coerceIn(0, MAX_INDENT), t, dir)
                    }

                    quotes > 0 -> MessageBlock.Quote(t, dir)

                    else -> MessageBlock.Paragraph(t, dir)
                }
            }
        }

        fun cell() {
            row?.add(capped(text()))
            runs.clear()
        }

        var at = 0
        for (m in TOKEN.findAll(html)) {
            if (m.range.first > at && dropping == null) runs += decode(html.substring(at, m.range.first)) to marks.lastOrNull()
            at = m.range.last + 1
            if (m.value.startsWith("<!--")) continue
            val closing = m.groupValues[1] == "/"
            val tag = m.groupValues[2].lowercase()
            if (dropping != null) {
                if (closing && tag == dropping) dropping = null
                continue
            }
            if (tag in DROPPED) {
                if (!closing && !m.groupValues[3].trimEnd().endsWith("/")) dropping = tag
                continue
            }
            val attrs = if (closing) emptyMap() else attributes(m.groupValues[3])
            when {
                tag == "br" -> runs += "\n" to marks.lastOrNull()

                // Inside a table a cell keeps its paragraphs and lists as lines.
                table != null && (tag in BLOCKS || tag == "ul" || tag == "ol") -> if (closing) runs += "\n" to null

                table != null && tag in setOf("td", "th") -> if (closing) {
                    cell()
                } else {
                    runs.clear()
                    if (tag == "th") rowHeader = true
                }

                table != null && tag == "tr" -> if (closing) {
                    val r = row
                    val t = table
                    if (r != null && r.isNotEmpty()) {
                        if (rowHeader) header += t.size
                        t.add(r)
                    }
                    row = null
                } else {
                    row = mutableListOf()
                    rowHeader = false
                }

                tag == "table" -> if (closing) {
                    table?.takeIf { it.isNotEmpty() }?.let { blocks += MessageBlock.Table(it, header.toSet()) }
                    table = null
                } else {
                    flush()
                    table = mutableListOf()
                    header.clear()
                }

                tag == "ul" || tag == "ol" -> if (closing) {
                    flush()
                    lists.removeLastOrNull()
                } else {
                    flush()
                    lists += (tag == "ol") to 0
                }

                tag in BLOCKS -> {
                    flush()
                    if (tag == "blockquote") quotes = (quotes + if (closing) -1 else 1).coerceAtLeast(0)
                    if (closing) {
                        kind = "p"
                        dir = null
                    } else {
                        kind = if (tag == "blockquote") "p" else tag
                        dir = when (attrs["dir"]) {
                            "rtl" -> true
                            "ltr" -> false
                            else -> null
                        }
                        if (tag == "li" && lists.isNotEmpty()) lists[lists.lastIndex] = lists.last().let { (o, n) -> o to n + 1 }
                    }
                }

                // An inline element's end takes off its look (and that of any left open inside it).
                closing -> marks.indexOfLast { it.tag == tag }.takeIf { it >= 0 }?.let { i -> marks.subList(i, marks.size).clear() }

                else -> mark(tag, attrs, marks.lastOrNull(), look)?.let { marks += it }
            }
        }
        if (at < html.length && dropping == null) runs += decode(html.substring(at)) to marks.lastOrNull()
        if (table != null) cell()
        flush()
        return blocks
    }

    /**
     * [text] in pieces of at most [MAX_LINES] lines, each drawn as its own block: a stranger's message of thousands of
     * line breaks never becomes one huge layout. Pieces of nothing but breaks go.
     */
    private fun pieces(text: AnnotatedString): List<AnnotatedString> {
        val breaks = text.text.indices.filter { text.text[it] == '\n' }
        if (breaks.size < MAX_LINES) return listOf(text).filter { it.isNotBlank() }
        val out = mutableListOf<AnnotatedString>()
        var start = 0
        for (i in MAX_LINES - 1 until breaks.size step MAX_LINES) {
            out += text.subSequence(start, breaks[i])
            start = breaks[i] + 1
        }
        if (start < text.length) out += text.subSequence(start, text.length)
        return out.filter { it.isNotBlank() }
    }

    /** A table cell of at most [MAX_LINES] lines, "…" after them (the plain-text copy and the ZIP keep every line). */
    private fun capped(text: AnnotatedString): AnnotatedString {
        val breaks = text.text.indices.filter { text.text[it] == '\n' }
        if (breaks.size < MAX_LINES) return text
        return buildAnnotatedString {
            append(text.subSequence(0, breaks[MAX_LINES - 1]))
            append("…")
        }
    }

    /** The most lines one block or table cell is drawn with. */
    const val MAX_LINES = 100

    /** A list nested deeper than this is drawn at this depth, as the server's plain copy does: its words keep their room. */
    const val MAX_INDENT = 4

    /** An inline element's look on top of the one around it; null for one that changes nothing. */
    private fun mark(tag: String, attrs: Map<String, String>, outer: Mark?, look: MessageLook): Mark? {
        val own = when (tag) {
            "strong", "b" -> SpanStyle(fontWeight = FontWeight.SemiBold)

            "em", "i" -> SpanStyle(fontStyle = FontStyle.Italic)

            "u" -> SpanStyle(textDecoration = TextDecoration.Underline)

            "s" -> SpanStyle(textDecoration = TextDecoration.LineThrough)

            "span" -> SpanStyle(
                color = attrs["data-color"]?.let { look.colours[it] } ?: COLOUR_AROUND,
                fontSize = when (attrs["data-size"]) {
                    "small" -> look.small
                    "large" -> look.large
                    else -> TextUnit.Unspecified
                }
            )

            "a" -> null

            else -> return null
        }
        val href = if (tag == "a") safeLink(attrs["href"]) else null
        val style = when {
            outer?.style == null -> own

            own == null -> outer.style

            // Underline and line-through together, as the browser draws <u><s>.
            own.textDecoration != null && outer.style.textDecoration != null -> {
                val both = TextDecoration.combine(listOfNotNull(outer.style.textDecoration, own.textDecoration))
                outer.style.merge(own).copy(textDecoration = both)
            }

            else -> outer.style.merge(own)
        }
        return Mark(tag, style, href ?: outer?.href)
    }

    /** An http, https or mailto address, else null (the words stay, without a link). */
    fun safeLink(href: String?): String? {
        val h = href?.trim() ?: return null
        val scheme = h.substringBefore(':', "").lowercase()
        return h.takeIf { scheme == "http" || scheme == "https" || scheme == "mailto" }
    }

    private fun attributes(raw: String): Map<String, String> = ATTRIBUTE.findAll(raw).associate { a ->
        a.groupValues[1].lowercase() to decode(a.groupValues.drop(2).firstOrNull { it.isNotEmpty() }.orEmpty())
    }

    /** The runs' words, spaces as a browser shows them (each run of spaces one, none at a line's ends), with their marks. */
    private fun words(runs: List<Pair<String, Mark?>>, look: MessageLook): AnnotatedString = buildAnnotatedString {
        var lastSpace = true
        for ((raw, mark) in runs) {
            val t = if (raw == "\n") "\n" else raw.replace(SPACE, " ").let { if (lastSpace) it.trimStart() else it }
            if (t.isEmpty()) continue
            lastSpace = t.endsWith(" ") || t.endsWith("\n")
            val link = mark?.href
            when {
                link != null -> {
                    val linked = TextLinkStyles(SpanStyle(color = look.link, textDecoration = TextDecoration.Underline))
                    withLink(LinkAnnotation.Url(link, linked)) { mark.style?.let { withStyle(it) { append(t) } } ?: append(t) }
                }

                mark?.style != null -> withStyle(mark.style) { append(t) }

                else -> append(t)
            }
        }
    }.let { s -> s.subSequence(0, s.text.trimEnd().length) }

    /** The few character references a cleaned message has (`&amp;`, `&lt;`, `&nbsp;`, `&#39;`, `&#x2019;` …). */
    fun decode(s: String): String = if ('&' !in s) {
        s
    } else {
        Regex("&(#[xX][0-9a-fA-F]+|#[0-9]+|[a-zA-Z]+);").replace(s) { m ->
            val n = m.groupValues[1]
            when {
                n.startsWith("#x") || n.startsWith("#X") -> codePoint(n.drop(2).toIntOrNull(16))
                n.startsWith("#") -> codePoint(n.drop(1).toIntOrNull())
                else -> NAMED[n.lowercase()]
            } ?: m.value
        }
    }

    private fun codePoint(n: Int?): String? = n?.takeIf { it > 0 && Character.isValidCodePoint(it) }?.let { String(Character.toChars(it)) }

    private val NAMED = mapOf("amp" to "&", "lt" to "<", "gt" to ">", "quot" to "\"", "apos" to "'", "nbsp" to "\u00A0")
}
