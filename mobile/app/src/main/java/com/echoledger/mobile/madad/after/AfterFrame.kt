package com.echoledger.mobile.madad.after

import androidx.compose.foundation.ScrollState
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Tune
import androidx.compose.material3.Icon
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.PathEffect
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.madad.own
import com.echoledger.mobile.madad.people.Line
import com.echoledger.mobile.madad.people.LocalPeopleWords
import com.echoledger.mobile.madad.people.ToneBox
import com.echoledger.mobile.madad.people.Trouble
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoDivider
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.LocalPageMargin
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.largeText
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** What happened last: something good, something that waits for our user, or neither. The words beside it say which. */
internal enum class Dot { Good, Asks, Quiet }

/** The words over a page: whose it is, and what happened last. */
internal class Head(val name: String, val under: String, val dot: Dot = Dot.Good)

/**
 * The frame of the pages after a call (pictures 65 and 66): who it is about, "Only you", the page, and its buttons along the
 * bottom. With large letters the buttons stand at the end of the page, so they never cover it.
 */
@Composable
internal fun AfterFrame(
    head: Head,
    only: String,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    /** The name of the sliders at the end; null: there are none. */
    settings: String? = null,
    onSettings: () -> Unit = {},
    scroll: ScrollState = rememberScrollState(),
    bottom: (@Composable ColumnScope.() -> Unit)? = null,
    content: @Composable ColumnScope.() -> Unit
) {
    val c = EchoV2.colors
    val margin = LocalPageMargin.current
    val under = largeText()
    Column(modifier.fillMaxSize().background(c.bgCanvas)) {
        Row(
            Modifier.fillMaxWidth().background(c.bgSurface).padding(horizontal = EchoTokens.Space.s4, vertical = EchoTokens.Space.s8),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
        ) {
            EchoIconButton(EchoIcons.Back, EchoV2.strings.back, onBack)
            Column(Modifier.weight(1f)) {
                if (head.name.isNotBlank()) Line(own(head.name), EchoV2.type.bodyStrong, maxLines = HEAD_LINES)
                if (head.under.isNotBlank()) {
                    Row(
                        verticalAlignment = Alignment.CenterVertically,
                        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
                    ) {
                        val ink = when (head.dot) {
                            Dot.Good -> c.success
                            Dot.Asks -> c.danger
                            Dot.Quiet -> c.borderStrong
                        }
                        Box(Modifier.size(EchoTokens.Space.s8).background(ink, CircleShape))
                        Line(head.under, EchoV2.type.meta, color = c.textSecondary, maxLines = HEAD_LINES)
                    }
                }
            }
            if (only.isNotBlank()) OnlyYou(only)
            if (settings == null) {
                Spacer(Modifier.width(EchoTokens.Space.s8))
            } else {
                EchoIconButton(Icons.Outlined.Tune, settings, onSettings, tint = c.textSecondary)
            }
        }
        EchoDivider()
        Column(
            Modifier
                .weight(1f)
                .fillMaxWidth()
                .verticalScroll(scroll)
                .padding(horizontal = margin, vertical = EchoTokens.Space.s16),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            content()
            if (under) bottom?.invoke(this)
        }
        if (bottom != null && !under) {
            EchoDivider()
            Column(
                Modifier
                    .fillMaxWidth()
                    .background(c.bgSurface)
                    .navigationBarsPadding()
                    .imePadding()
                    .padding(horizontal = margin, vertical = EchoTokens.Space.s12),
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
                content = bottom
            )
        }
    }
}

/** The dashed sign beside the name, or over a part of the page: nobody else sees this. With large letters the lock says it alone. */
@Composable
internal fun OnlyYou(text: String) {
    val c = EchoV2.colors
    Row(
        Modifier
            .clearAndSetSemantics { contentDescription = text }
            .drawBehind {
                val line = EchoTokens.Phone.callDash.toPx()
                val dash = PathEffect.dashPathEffect(floatArrayOf(EchoTokens.Space.s4.toPx(), EchoTokens.Space.s4.toPx()))
                drawRoundRect(
                    c.success,
                    style = Stroke(line, pathEffect = dash),
                    cornerRadius = CornerRadius(EchoTokens.Phone.controlRadius.toPx())
                )
            }
            .padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s4),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        Icon(EchoIcons.Lock, null, Modifier.size(EchoTokens.Icon.sm), tint = c.success)
        if (!largeText()) Line(text, EchoV2.type.caption, color = c.success, maxLines = 1)
    }
}

/** The large name of a page, and one quiet line under it. */
@Composable
internal fun PageTitle(title: String, text: String) = Column {
    if (title.isNotBlank()) Line(title, EchoV2.type.titleL, Modifier.semantics { heading() })
    if (text.isNotBlank()) Line(text, EchoV2.type.body, color = EchoV2.colors.textSecondary)
}

/** A button along the bottom, as wide as the page. The first one is as high as the call screens' own. */
@Composable
internal fun WideButton(
    text: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    main: Boolean = false,
    kind: EchoButtonKind = if (main) EchoButtonKind.Primary else EchoButtonKind.Secondary,
    enabled: Boolean = true,
    loading: Boolean = false,
    icon: ImageVector? = null
) = EchoButton(
    LocalPeopleWords.current.drawn(text),
    onClick,
    modifier.fillMaxWidth().then(if (main) Modifier.heightIn(min = EchoTokens.Phone.callMainHeight) else Modifier),
    kind = kind,
    enabled = enabled,
    loading = loading,
    icon = icon
)

/** Why the last press changed nothing, in the server's own sentence, else in the app's. */
@Composable
internal fun Refused(desk: Desk) {
    val c = EchoV2.colors
    val words = LocalPeopleWords.current
    val why = desk.refusal
    val text = when {
        why?.text != null -> why.text
        why?.trouble == Trouble.Offline -> words.of(R.string.md_af_offline)
        why?.trouble == Trouble.ReadOnly -> words.of(R.string.md_pe_read_only)
        why != null -> words.of(R.string.md_pe_failed_about)
        desk.nothingOpened -> words.of(R.string.md_af_nothing_opened)
        else -> return
    }
    ToneBox(c.warningSoft, c.warning) {
        Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            Icon(EchoIcons.Warning, null, Modifier.size(EchoTokens.Icon.md), tint = c.warning)
            Line(text, EchoV2.type.body, Modifier.weight(1f))
        }
    }
}

/** A small coloured word at the end of a card's first line. */
@Composable
internal fun Badge(text: String, ground: Color, ink: Color, modifier: Modifier = Modifier) = Line(
    text,
    EchoV2.type.captionStrong,
    modifier
        .background(ground, RoundedCornerShape(EchoTokens.Phone.rowRadius))
        .padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s2),
    color = ink,
    maxLines = 1
)

/** The picture in front of a card's name, on its own small ground. */
@Composable
internal fun Sign(icon: ImageVector, ground: Color, ink: Color) {
    val shape = RoundedCornerShape(EchoTokens.Phone.controlRadius)
    Box(
        Modifier.size(EchoTokens.Space.s32).background(ground, shape).border(EchoTokens.Border.hairline, ground, shape),
        contentAlignment = Alignment.Center
    ) { Icon(icon, null, Modifier.size(EchoTokens.Icon.md), tint = ink) }
}

/** What Madad heard, or what stands on a page: a quiet name and its value, a line under each but the last. */
@Composable
internal fun ToldRows(rows: List<Told>, open: String = "") {
    val c = EchoV2.colors
    rows.forEachIndexed { i, row ->
        if (i > 0) EchoDivider()
        val value: @Composable (Modifier) -> Unit = { place ->
            if (row.value.isBlank()) {
                Line(open, EchoV2.type.meta, place, color = c.warning)
            } else {
                Line(own(row.value), EchoV2.type.bodyStrong, place)
            }
        }
        // A long value takes a line of its own, as every value does with large letters.
        if (row.name.isBlank() || largeText() || row.name.length + row.value.length > SHORT) {
            Column(Modifier.fillMaxWidth().padding(vertical = EchoTokens.Space.s4)) {
                if (row.name.isNotBlank()) Line(own(row.name), EchoV2.type.meta, color = c.textSecondary)
                value(Modifier)
            }
        } else {
            Row(
                Modifier.fillMaxWidth().padding(vertical = EchoTokens.Space.s4),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
            ) {
                Line(own(row.name), EchoV2.type.meta, Modifier.weight(1f), color = c.textSecondary)
                value(Modifier)
            }
        }
    }
}

/** A long name takes a second line before anything of it is cut. */
private const val HEAD_LINES = 2

/** Letters of a name and its value that fit beside each other on the narrowest phone. */
private const val SHORT = 34
