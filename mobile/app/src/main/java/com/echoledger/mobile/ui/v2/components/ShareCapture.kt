package com.echoledger.mobile.ui.v2.components

import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.PathEffect
import androidx.compose.ui.graphics.Shape
import androidx.compose.ui.graphics.drawOutline
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.drawscope.inset
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.unit.Dp
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * A live-words window's Private or Visible state as its header shows it (docs/PLAN_CALL_ASSISTANT.md CA-A4): [hidden]
 * (Private: left out of screen shares and recordings, still shown to the person), and [onToggle] to change it.
 */
@Immutable
data class ShareCapture(val hidden: Boolean, val onToggle: () -> Unit)

/**
 * The colours of the switch, the line and the border: the private colour (green) while Private, the warning colour
 * while Visible. The floating windows are always dark.
 */
object ShareCaptureColors {
    val private: Color = EchoTokens.Dark.successDefault
    val visible: Color = EchoTokens.Dark.warningDefault

    /** Private where it is not yet measured (Android 15+): said quietly, never in the private colour. */
    val unchecked: Color = EchoTokens.Dark.textSecondary

    /** How strongly the border shows the colour: a thin, quiet line, so the words stay what the eye reads. */
    const val BORDER_ALPHA = 0.7f
}

/**
 * The switch in a window's header, top right: 🔒 Private or 👁 Visible, in the state's colour. For screen readers it is
 * a switch named "Hide this window from screen shares", on while Private.
 */
@Composable
fun ShareCaptureButton(
    capture: ShareCapture,
    modifier: Modifier = Modifier,
    /** The state's word, in the window's own type (Urdu in Nastaliq where the window uses it). */
    textStyle: TextStyle = EchoV2.type.caption
) {
    val name = stringResource(R.string.share_switch)
    val state = stringResource(if (capture.hidden) R.string.share_private else R.string.share_visible)
    val colour = if (capture.hidden) ShareCaptureColors.private else ShareCaptureColors.visible
    Row(
        modifier
            .defaultMinSize(minHeight = EchoTokens.Layout.controlTouchMin)
            .clip(CircleShape)
            .toggleable(value = capture.hidden, role = Role.Switch, onValueChange = { capture.onToggle() })
            .semantics {
                contentDescription = name
                stateDescription = state
            }
            .padding(horizontal = EchoTokens.Space.s4),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Row(
            Modifier
                .clearAndSetSemantics {}
                .border(EchoTokens.Border.hairline, colour.copy(alpha = 0.5f), CircleShape)
                .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s4),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
        ) {
            Icon(
                if (capture.hidden) EchoIcons.PrivateWindow else EchoIcons.VisibleWindow,
                contentDescription = null,
                modifier = Modifier.size(EchoTokens.Icon.sm),
                tint = colour
            )
            Text(
                state,
                color = colour,
                style = textStyle,
                maxLines = 1
            )
        }
    }
}

/**
 * The line at a window's bottom: "Private · only you can see this" in green (from Android 15, until measured there,
 * "Private · not yet checked on this phone" in a muted colour; [com.echoledger.mobile.core.ShareGuard.privateClaimChecked]),
 * or
 * "Visible · others can see this…" in the warning colour.
 */
@Composable
fun ShareCaptureLine(
    hidden: Boolean,
    modifier: Modifier = Modifier,
    style: TextStyle = EchoV2.type.meta,
    privateColor: Color = ShareCaptureColors.private,
    visibleColor: Color = ShareCaptureColors.visible,
    uncheckedColor: Color = ShareCaptureColors.unchecked
) {
    val checked = com.echoledger.mobile.core.ShareGuard.privateClaimChecked()
    val words = when {
        !hidden -> R.string.share_visible_line
        checked -> R.string.share_private_line
        else -> R.string.share_not_checked_line
    }
    Text(
        stringResource(words),
        style = style,
        color = when {
            !hidden -> visibleColor
            checked -> privateColor
            else -> uncheckedColor
        },
        modifier = modifier
    )
}

/**
 * The window's border in [shape]: dashed in the private colour while Private, solid in the warning colour while Visible,
 * [width] wide, drawn just inside the edge over what the window draws.
 */
fun Modifier.shareCaptureBorder(
    hidden: Boolean,
    shape: Shape,
    width: Dp = EchoTokens.Border.hairline,
    privateColor: Color = ShareCaptureColors.private,
    visibleColor: Color = ShareCaptureColors.visible
): Modifier = drawWithContent {
    drawContent()
    val stroke = width.toPx()
    val dashes = if (hidden) PathEffect.dashPathEffect(floatArrayOf(DASH.toPx(), GAP.toPx())) else null
    val colour = (if (hidden) privateColor else visibleColor).copy(alpha = ShareCaptureColors.BORDER_ALPHA)
    inset(stroke / 2) {
        drawOutline(shape.createOutline(size, layoutDirection, this), colour, style = Stroke(width = stroke, pathEffect = dashes))
    }
}

private val DASH = EchoTokens.Space.s8
private val GAP = EchoTokens.Space.s4
