package com.echoledger.mobile.ui.v2.requests

import androidx.compose.foundation.border
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.LayoutDirection
import com.echoledger.mobile.ui.v2.components.labelLook
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * A submission's message as the sender wrote it (bold, italic, sizes, colours, lists, quotes, tables and links), drawn by
 * the app from the server's cleaned HTML ([MessageHtml]), never in a web view. It can be selected to copy a part; a
 * link opens in the browser. Each block reads in its own direction (`dir`), else its words' own.
 */
@Composable
internal fun MessageView(html: String, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    val type = EchoV2.type
    val colours = mapOf(
        "gray" to c.textSecondary,
        "red" to (labelLook("red")?.text ?: c.danger),
        "amber" to (labelLook("amber")?.text ?: c.warning),
        "green" to (labelLook("green")?.text ?: c.success),
        "blue" to (labelLook("blue")?.text ?: c.accentText),
        // The labels have no purple: their pink is the nearest.
        "purple" to (labelLook("pink")?.text ?: c.accentText)
    )
    val look = MessageLook(c.accentText, colours, type.meta.fontSize, type.titleS.fontSize)
    val blocks = remember(html, look) { MessageHtml.parse(html, look) }
    SelectionContainer(modifier) {
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            blocks.forEach { MessageBlockView(it) }
        }
    }
}

@Composable
private fun MessageBlockView(block: MessageBlock) {
    val c = EchoV2.colors
    val type = EchoV2.type
    val direction = when (block.rtl) {
        true -> TextDirection.Rtl
        false -> TextDirection.Ltr
        null -> TextDirection.Content
    }
    when (block) {
        is MessageBlock.Paragraph -> Text(block.text, style = type.body.copy(textDirection = direction), color = c.textPrimary)

        is MessageBlock.Heading -> Text(
            block.text,
            style = (if (block.level == 2) type.titleS else type.bodyStrong).copy(textDirection = direction),
            color = c.textPrimary,
            modifier = Modifier.semantics { heading() }
        )

        is MessageBlock.Item -> Row(Modifier.padding(start = EchoTokens.Space.s16 * block.depth)) {
            Text(block.marker, style = type.body, color = c.textSecondary, modifier = Modifier.widthIn(min = EchoTokens.Space.s24))
            Text(block.text, style = type.body.copy(textDirection = direction), color = c.textPrimary)
        }

        // A quote: a bar drawn at its start (never measured from its words), its words in the secondary colour.
        is MessageBlock.Quote -> {
            val bar = c.borderStrong
            Text(
                block.text,
                style = type.body.copy(textDirection = direction),
                color = c.textSecondary,
                modifier = Modifier
                    .drawBehind {
                        val w = QUOTE_BAR.toPx()
                        drawRect(bar, Offset(if (layoutDirection == LayoutDirection.Rtl) size.width - w else 0f, 0f), Size(w, size.height))
                    }
                    .padding(start = EchoTokens.Space.s12 + QUOTE_BAR)
            )
        }

        // A table scrolls sideways when wider than the screen; its header rows in the strong weight.
        is MessageBlock.Table -> Column(
            Modifier.horizontalScroll(rememberScrollState()).border(EchoTokens.Border.hairline, c.borderDefault)
        ) {
            block.rows.forEachIndexed { i, cells ->
                Row {
                    cells.forEach { cell ->
                        Text(
                            cell,
                            style = if (i in block.header) type.body.copy(fontWeight = FontWeight.SemiBold) else type.body,
                            color = c.textPrimary,
                            modifier = Modifier
                                .widthIn(min = CELL_MIN, max = CELL_MAX)
                                .border(EchoTokens.Border.hairline / 2, c.borderDefault)
                                .padding(EchoTokens.Space.s8)
                        )
                    }
                }
            }
        }
    }
}

/** A quote's bar (3 dp). */
private val QUOTE_BAR = EchoTokens.Border.hairline * 3

/** A table's cells are 96 to 240 dp wide. */
private val CELL_MIN = EchoTokens.Space.s48 * 2
private val CELL_MAX = EchoTokens.Space.s48 * 5
