package com.echoledger.mobile.ui.v2.shell

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Popup
import androidx.compose.ui.window.PopupPositionProvider
import androidx.compose.ui.window.PopupProperties
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * The avatar's first-run tip (v2.1 UX-19), the app's second of three after the Record hint: "Your account, theme and
 * settings are here" under the header avatar. From the second opening of the app, in a session the Record hint did not
 * show in once that hint is over, one session at a time, in at most [SHOWS] sessions; its × or the account sheet opened
 * ends it for good. Never while something is recorded: it waits.
 */
internal object AvatarTip {
    const val SHOWS = 3

    /** The Record hint, the tip before this one, is over: used, or shown in all its sessions. */
    fun recordHintOver(s: AppSettings): Boolean = s.recordHintDone || s.recordHintShows >= RecordHint.SHOWS

    /** Whether this session's tip is the avatar's; [recordHintThisSession]: the Record hint showed in this one already. */
    fun due(s: AppSettings, recordHintThisSession: Boolean): Boolean =
        s.appOpens >= 2 && !recordHintThisSession && recordHintOver(s) && !s.avatarTipDone && s.avatarTipShows < SHOWS

    /**
     * Where the bubble goes in the window (px): under the avatar ([anchor]), so never over it, its end edge with the
     * avatar's (the right in left to right, the left in right to left), at least [margin] inside the window.
     */
    fun place(anchor: IntRect, window: IntSize, rtl: Boolean, size: IntSize, gap: Int, margin: Int): IntOffset {
        val x = if (rtl) anchor.left else anchor.right - size.width
        val most = maxOf(margin, window.width - size.width - margin)
        return IntOffset(x.coerceIn(margin, most), anchor.bottom + gap)
    }
}

/**
 * The avatar's tip while it may show: [onShown] once it is drawn (the shell counts a session once), [onClose] its ×
 * (never again), [onHide] a tap on its words (gone for this session, as the Record hint's tap).
 */
class AvatarTipUi(val onShown: () -> Unit, val onClose: () -> Unit, val onHide: () -> Unit)

/** The tip's bubble under the avatar it is drawn in, in the Record hint's dark style, with its own ×. */
@Composable
internal fun AvatarTipBubble(tip: AvatarTipUi) {
    val density = LocalDensity.current
    val gap = with(density) { EchoTokens.Space.s4.roundToPx() }
    val margin = with(density) { EchoTokens.Space.s8.roundToPx() }
    val below = remember(gap, margin) {
        object : PopupPositionProvider {
            override fun calculatePosition(
                anchorBounds: IntRect,
                windowSize: IntSize,
                layoutDirection: LayoutDirection,
                popupContentSize: IntSize
            ): IntOffset = AvatarTip.place(anchorBounds, windowSize, layoutDirection == LayoutDirection.Rtl, popupContentSize, gap, margin)
        }
    }
    val words = stringResource(R.string.v2_tip_avatar)
    // With TalkBack on it is said once as it appears; its words and its × can be reached as well.
    val context = LocalContext.current
    val view = LocalView.current
    LaunchedEffect(words) {
        tip.onShown()
        val a11y = context.getSystemService(android.view.accessibility.AccessibilityManager::class.java)
        if (a11y?.isTouchExplorationEnabled == true) view.announceForAccessibility(words)
    }
    // Not focusable: a touch anywhere else goes on to the page under it.
    Popup(popupPositionProvider = below, properties = PopupProperties(focusable = false)) {
        val c = EchoV2.colors
        Surface(
            modifier = Modifier.widthIn(max = TIP_MAX_WIDTH),
            shape = RoundedCornerShape(EchoTokens.Component.menuRadius),
            color = c.textPrimary,
            contentColor = c.bgSurface,
            shadowElevation = EchoTokens.Elevation.floating
        ) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Box(
                    Modifier
                        .weight(1f, fill = false)
                        .heightIn(min = EchoTokens.Layout.controlTouchMin)
                        .clickable(onClick = tip.onHide)
                        .padding(start = EchoTokens.Space.s12, top = EchoTokens.Space.s8, bottom = EchoTokens.Space.s8),
                    contentAlignment = Alignment.CenterStart
                ) {
                    Text(words, style = EchoV2.type.meta)
                }
                EchoIconButton(EchoIcons.Close, stringResource(R.string.v2_tip_close), tip.onClose, tint = c.bgSurface)
            }
        }
    }
}

/** The bubble wraps its words past this width (two short lines on a phone). */
private val TIP_MAX_WIDTH = 280.dp
