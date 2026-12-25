package com.echoledger.mobile.ui.v2.components

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.isSpecified
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** What a status means. Red appears only for [Recording] and [Danger]. */
enum class EchoStatusKind { Neutral, Accent, Success, Warning, Danger, Recording }

/**
 * A status: a dot and a short word on a soft fill ("Ready", "Needs setup", "Failed"). The word carries the meaning, so
 * it reads without colour. At most one per row.
 */
@Composable
fun EchoStatus(label: String, kind: EchoStatusKind, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    val (fill, ink) = when (kind) {
        EchoStatusKind.Neutral -> c.bgSubtle to c.textSecondary
        EchoStatusKind.Accent -> c.accentSoft to c.accentText
        EchoStatusKind.Success -> c.successSoft to c.success
        EchoStatusKind.Warning -> c.warningSoft to c.warning
        EchoStatusKind.Danger -> c.dangerSoft to c.danger
        EchoStatusKind.Recording -> c.recordSoft to c.record
    }
    Row(
        modifier
            .background(fill, RoundedCornerShape(EchoTokens.Component.chipRadius))
            .padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s2),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        Box(Modifier.size(EchoTokens.Component.statusDotSize).background(ink, CircleShape))
        // Given less room than it needs, the word ends in "…".
        Text(EchoV2.type.latinRuns(label), style = EchoV2.type.captionStrong, color = ink, maxLines = 1, overflow = TextOverflow.Ellipsis)
    }
}

/** A count badge (unread, waiting). [contentDescription] says what is counted ("3 untranscribed"). */
@Composable
fun EchoCountBadge(
    count: Int,
    contentDescription: String,
    modifier: Modifier = Modifier,
    color: Color = EchoV2.colors.accent,
    /** Above this the badge says "9+" (Activity, as classic) or "99+". */
    cap: Int = 99,
    /**
     * A ring around it, 2 dp, in the colour of what it sits on: kept apart from an icon it overlaps (the bottom bar's,
     * More's dots). The ring is outside the badge, which keeps its size and place; and such a badge's number grows with
     * the text size up to 1.3× only, so it stays at the icon's corner instead of covering it.
     */
    ring: Color? = null
) {
    val base = EchoV2.type.contentCaption.copy(fontWeight = EchoTokens.Type.bodyStrong.fontWeight)
    val fontScale = LocalDensity.current.fontScale
    val style = if (ring == null || fontScale <= BADGE_ON_ICON_SCALE_MAX) {
        base
    } else {
        val k = BADGE_ON_ICON_SCALE_MAX / fontScale
        base.copy(fontSize = base.fontSize * k, lineHeight = if (base.lineHeight.isSpecified) base.lineHeight * k else base.lineHeight)
    }
    Box(
        modifier
            .then(
                if (ring == null) {
                    Modifier
                } else {
                    Modifier
                        .offset(x = -EchoTokens.Space.s2, y = -EchoTokens.Space.s2)
                        .background(ring, RoundedCornerShape(EchoTokens.Component.chipRadius))
                        .padding(EchoTokens.Space.s2)
                }
            )
            .defaultMinSize(minWidth = EchoTokens.Space.s20, minHeight = EchoTokens.Space.s20)
            .background(color, RoundedCornerShape(EchoTokens.Component.chipRadius))
            .padding(horizontal = EchoTokens.Space.s4)
            .semantics { this.contentDescription = contentDescription },
        contentAlignment = Alignment.Center
    ) {
        // The number left to right in Urdu too ("99+", never "+99"), in the Latin face, so the pill keeps its height.
        Text(
            "\u2066" + (if (count > cap) "$cap+" else count.toString()) + "\u2069",
            style = style,
            color = EchoV2.colors.textOnAccent,
            maxLines = 1
        )
    }
}

/** The most a badge on an icon ([EchoCountBadge] with a ring) grows with the text size, as Material's. */
private const val BADGE_ON_ICON_SCALE_MAX = 1.3f
