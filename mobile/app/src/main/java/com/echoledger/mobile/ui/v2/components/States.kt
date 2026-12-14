package com.echoledger.mobile.ui.v2.components

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Icon
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Dp
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.largeText
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * A static placeholder block while content loads: the hairline colour, no shimmer and no pulse (only the recording dot
 * moves). [fraction] is the share of the available width.
 */
@Composable
fun EchoSkeletonBlock(modifier: Modifier = Modifier, fraction: Float = 1f, height: Dp = EchoTokens.Space.s12) {
    Box(
        modifier
            .fillMaxWidth(fraction)
            .height(height)
            .background(EchoV2.colors.borderDefault, RoundedCornerShape(EchoTokens.Radius.sm))
    )
}

/** A static round placeholder (an avatar, the play button). */
@Composable
fun EchoSkeletonCircle(modifier: Modifier = Modifier, size: Dp = EchoTokens.Component.avatarSize) {
    Box(modifier.size(size).background(EchoV2.colors.borderDefault, CircleShape))
}

/**
 * A list of placeholder rows the shape of [EchoListRow] (avatar, title, meta, time), read once as "Loading" by screen
 * readers instead of as empty shapes.
 */
@Composable
fun EchoSkeletonList(rows: Int, modifier: Modifier = Modifier, avatar: Boolean = true) {
    val loading = EchoV2.strings.loading
    Column(modifier.fillMaxWidth().clearAndSetSemantics { contentDescription = loading }) {
        repeat(rows) { i ->
            Row(
                Modifier
                    .fillMaxWidth()
                    .defaultMinSize(minHeight = if (avatar) EchoTokens.Component.listRowHeightMobileTall else EchoTokens.Layout.rowMobile)
                    .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
            ) {
                if (avatar) EchoSkeletonCircle()
                Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
                    // Varied widths so the placeholder reads as text, not as a grid.
                    EchoSkeletonBlock(fraction = listOf(0.55f, 0.7f, 0.45f, 0.62f)[i % 4], height = EchoTokens.Space.s16)
                    EchoSkeletonBlock(fraction = listOf(0.85f, 0.6f, 0.75f, 0.5f)[i % 4])
                }
                if (avatar) EchoSkeletonBlock(Modifier.size(EchoTokens.Space.s40, EchoTokens.Space.s12))
            }
        }
    }
}

/**
 * Something went wrong for the whole screen: a plain error icon, what happened in plain words, that nothing is lost when
 * that is true, and one way forward ([actionLabel], usually "Try again").
 */
@Composable
fun EchoErrorState(title: String, body: String, modifier: Modifier = Modifier, actionLabel: String? = null, onAction: () -> Unit = {}) {
    val c = EchoV2.colors
    Column(
        modifier
            .fillMaxWidth()
            .padding(horizontal = EchoTokens.Space.s32, vertical = EchoTokens.Space.s48)
            .semantics { liveRegion = LiveRegionMode.Polite },
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Icon(EchoIcons.Error, null, Modifier.size(EchoTokens.Icon.xl), tint = c.danger)
        Text(
            title,
            style = EchoV2.type.titleS,
            color = c.textPrimary,
            textAlign = TextAlign.Center,
            modifier = Modifier.padding(top = EchoTokens.Space.s8).semantics { heading() }
        )
        Text(body, style = EchoV2.type.meta, color = c.textSecondary, textAlign = TextAlign.Center)
        if (actionLabel != null) {
            EchoButton(actionLabel, onAction, kind = EchoButtonKind.Secondary, modifier = Modifier.padding(top = EchoTokens.Space.s8))
        }
    }
}

/** What a banner is about. */
enum class EchoBannerKind { Info, Warning, Error }

/**
 * A banner inside a page for a problem that leaves the rest usable ("Couldn't load your plan"): a hairline box on the
 * soft status fill, the icon, the sentence and one quiet action. No coloured edge. TalkBack reads a change of its words
 * ([live]) unless the caller says it some other way (the Improve line has its own announcer).
 */
@Composable
fun EchoBanner(
    text: String,
    kind: EchoBannerKind,
    modifier: Modifier = Modifier,
    actionLabel: String? = null,
    onAction: () -> Unit = {},
    /** A banner that may be put away: its × (named [closeLabel] for TalkBack). */
    onClose: (() -> Unit)? = null,
    closeLabel: String? = null,
    live: Boolean = true
) {
    val c = EchoV2.colors
    val (fill, ink) = when (kind) {
        EchoBannerKind.Info -> c.bgSubtle to c.textSecondary
        EchoBannerKind.Warning -> c.warningSoft to c.warning
        EchoBannerKind.Error -> c.dangerSoft to c.danger
    }
    Surface(
        modifier = modifier.fillMaxWidth().then(if (live) Modifier.semantics { liveRegion = LiveRegionMode.Polite } else Modifier),
        shape = RoundedCornerShape(EchoTokens.Component.cardRadius),
        color = fill,
        contentColor = c.textPrimary,
        border = BorderStroke(EchoTokens.Border.hairline, c.borderDefault)
    ) {
        val padding = Modifier.padding(
            start = EchoTokens.Space.s12,
            end = EchoTokens.Space.s4,
            top = EchoTokens.Space.s4,
            bottom = EchoTokens.Space.s4
        )
        val line: @Composable (Boolean) -> Unit = { withAction ->
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
                Icon(EchoIcons.Error, null, Modifier.size(EchoTokens.Icon.md), tint = ink)
                Text(text, style = EchoV2.type.meta, modifier = Modifier.weight(1f).padding(vertical = EchoTokens.Space.s8))
                if (withAction && actionLabel != null) EchoButton(actionLabel, onAction, kind = EchoButtonKind.Quiet)
                if (onClose != null) EchoIconButton(EchoIcons.Close, closeLabel ?: "", onClose)
            }
        }
        if (actionLabel != null && largeText()) {
            // At 150 % text and more the words keep the width (never one word a line beside Fix and ×): the action goes
            // under them, at the end, as a page title's actions do.
            Column(padding) {
                line(false)
                Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End) {
                    EchoButton(actionLabel, onAction, kind = EchoButtonKind.Quiet)
                }
            }
        } else {
            Box(padding) { line(true) }
        }
    }
}

/**
 * A small progress ring (16 dp: the accent's arc on a hairline track) beside words that say what is on its way
 * ("Converting to Roman Urdu… 60%"). It never loops (v2 has no looping indicators): the arc shows [percent] and moves as
 * the server's measure does; before there is one it shows a short arc. Screen readers hear the words beside it.
 */
@Composable
fun EchoProgressRing(percent: Int?, modifier: Modifier = Modifier, size: Dp = EchoTokens.Icon.sm) {
    val track = EchoV2.colors.borderDefault
    val arc = EchoV2.colors.accent
    Canvas(modifier.size(size).clearAndSetSemantics {}) {
        val stroke = EchoTokens.Border.strong.toPx()
        val inset = stroke / 2
        val box = androidx.compose.ui.geometry.Size(this.size.width - stroke, this.size.height - stroke)
        val at = androidx.compose.ui.geometry.Offset(inset, inset)
        drawArc(track, 0f, 360f, useCenter = false, topLeft = at, size = box, style = Stroke(stroke))
        val sweep = 360f * ((percent ?: 12).coerceIn(4, 100) / 100f)
        drawArc(arc, -90f, sweep, useCenter = false, topLeft = at, size = box, style = Stroke(stroke, cap = StrokeCap.Round))
    }
}
