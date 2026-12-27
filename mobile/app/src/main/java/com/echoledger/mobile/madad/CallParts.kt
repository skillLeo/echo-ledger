package com.echoledger.mobile.madad

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.IntrinsicSize
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Icon
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Dp
import com.echoledger.mobile.ui.v2.theme.largeText
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** The ground, the line around it and the ink of a part. */
internal class Tone(val ground: Color, val line: Color, val ink: Color)

@Composable
internal fun plainTone(): Tone = CallLook.colors.run { Tone(app.bgSurface, app.borderDefault, app.accentText) }

internal enum class ButtonLook {
    MAIN,
    SOFT,
    LINED,

    /** Its place is kept while it cannot be pressed. */
    QUIET
}

/** A button with its words, never lower than a finger needs. The words may take a second line with large letters. */
@Composable
internal fun CallButton(
    text: String,
    icon: ImageVector?,
    look: ButtonLook,
    modifier: Modifier = Modifier,
    height: Dp = EchoTokens.Phone.callRowHeight,
    onClick: (() -> Unit)? = null
) {
    val app = CallLook.colors.app
    val shape = RoundedCornerShape(EchoTokens.Phone.rowRadius)
    val tone = when (look) {
        ButtonLook.MAIN -> Tone(app.accent, app.clear, app.textOnAccent)
        ButtonLook.SOFT -> Tone(app.accentSoft, app.clear, app.accentText)
        ButtonLook.LINED -> Tone(app.clear, app.borderStrong, app.textPrimary)
        ButtonLook.QUIET -> Tone(app.clear, app.borderDefault, app.textSecondary)
    }
    Row(
        modifier
            .heightIn(min = height)
            .clip(shape)
            .background(tone.ground, shape)
            .border(BorderStroke(EchoTokens.Border.hairline, tone.line), shape)
            .then(onClick?.let { Modifier.clickable(role = Role.Button, onClick = it) } ?: Modifier.semantics(mergeDescendants = true) { })
            .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s4),
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8, Alignment.CenterHorizontally),
        verticalAlignment = Alignment.CenterVertically
    ) {
        if (icon != null) Sign(icon, tone.ink)
        Word(text, EchoTokens.Phone.callAction, tone.ink, align = TextAlign.Center)
    }
}

/** A sign alone, with its words for a screen reader. */
@Composable
internal fun SignButton(icon: ImageVector, words: String, tint: Color, onClick: () -> Unit) = Box(
    Modifier
        .size(EchoTokens.Layout.controlTouchMin)
        .clip(RoundedCornerShape(EchoTokens.Phone.rowRadius))
        .clickable(role = Role.Button, onClick = onClick)
        .semantics { contentDescription = words },
    contentAlignment = Alignment.Center
) { Icon(icon, contentDescription = null, modifier = Modifier.size(EchoTokens.Icon.lg), tint = tint) }

/** A part of a screen on its own ground. [closes]: its first line has a cross, which brings the room above it along. */
@Composable
internal fun Part(tone: Tone, modifier: Modifier = Modifier, closes: Boolean = false, content: @Composable ColumnScope.() -> Unit) {
    val shape = RoundedCornerShape(EchoTokens.Phone.cardRadius)
    Column(
        modifier
            .fillMaxWidth()
            .background(tone.ground, shape)
            .border(BorderStroke(EchoTokens.Border.hairline, tone.line), shape)
            .padding(horizontal = EchoTokens.Space.s16)
            .padding(top = if (closes) EchoTokens.Space.s2 else EchoTokens.Space.s12, bottom = EchoTokens.Space.s12),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
        content = content
    )
}

/** Rows on one ground, a line between them from edge to edge. */
@Composable
internal fun <T> RowsPart(rows: List<T>, row: @Composable (T) -> Unit) {
    val tone = plainTone()
    val shape = RoundedCornerShape(EchoTokens.Phone.cardRadius)
    Column(
        Modifier
            .fillMaxWidth()
            .background(tone.ground, shape)
            .border(BorderStroke(EchoTokens.Border.hairline, tone.line), shape)
    ) {
        rows.forEachIndexed { at, one ->
            if (at > 0) Edge()
            row(one)
        }
    }
}

@Composable
internal fun Edge() = Box(Modifier.fillMaxWidth().height(EchoTokens.Border.hairline).background(CallLook.colors.app.borderDefault))

/** The first line of a part: its sign and its title, and a cross where it can be closed. */
@Composable
internal fun PartTitle(
    icon: ImageVector,
    title: String,
    ink: Color,
    modifier: Modifier = Modifier,
    end: @Composable RowScope.() -> Unit = {}
) = Row(
    modifier.fillMaxWidth(),
    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
    verticalAlignment = Alignment.CenterVertically
) {
    Sign(icon, ink)
    Word(title, EchoTokens.Phone.callAction, ink, Modifier.weight(1f))
    end()
}

/** Side by side; one under the other with large letters, so nothing is cut. */
@Composable
internal fun <T> SideBySide(items: List<T>, modifier: Modifier = Modifier, item: @Composable (T, Modifier) -> Unit) {
    if (items.isEmpty()) return
    val gap = Arrangement.spacedBy(EchoTokens.Space.s8)
    if (largeText()) {
        Column(modifier.fillMaxWidth(), verticalArrangement = gap) { for (one in items) item(one, Modifier.fillMaxWidth()) }
    } else {
        Row(modifier.fillMaxWidth().height(IntrinsicSize.Min), horizontalArrangement = gap) {
            for (one in items) item(one, Modifier.weight(1f).fillMaxHeight())
        }
    }
}
