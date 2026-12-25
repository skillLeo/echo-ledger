package com.echoledger.mobile.ui.v2.components

import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Shape
import androidx.compose.ui.graphics.drawOutline
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.drawscope.inset
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.unit.Dp
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.R
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * A live-words window's Private or Visible state as its header shows it (docs/PLAN_CALL_ASSISTANT.md CA-A4): [hidden]
 * (Private: left out of screen shares and recordings, still shown to the person), and [onToggle] to change it. Its
 * [window], where known, lets the line say why it is Private or that its flag did not hold ([ShareCaptureLine]).
 */
@Immutable
data class ShareCapture(val hidden: Boolean, val window: LiveWindow? = null, val onToggle: () -> Unit)

/**
 * The colours of the switch, the line and the border: the private colour (green) while Private, the warning colour
 * while Visible. The floating windows are always dark.
 */
object ShareCaptureColors {
    val private: Color = EchoTokens.Dark.successDefault
    val visible: Color = EchoTokens.Dark.warningDefault

    /** Private where it is not yet measured (Android 15+): said quietly, never in the private colour. */
    val unchecked: Color = EchoTokens.Dark.textSecondary

    /** A window whose flag did not hold ("Couldn't keep this window private"). */
    val failed: Color = EchoTokens.Dark.dangerDefault

    /** A line's action (Change, Try again): plain teal, as every link in the app. */
    val action: Color = EchoTokens.Dark.accentText

    /** A private window's border: the hairline every card has, never a colour of its own. */
    val edge: Color = EchoTokens.Dark.borderDefault

    /** How strongly a visible window's border shows the warning colour: a thin line, so the words stay what the eye reads. */
    const val BORDER_ALPHA = 0.7f
}

/**
 * The switch in a window's header, top right: 🔒 Private or 👁 Visible, in the state's colour; [compact] where the header
 * is tight (large text, a narrow phone), the icon alone in its ring. For screen readers it is a switch named "Hide this
 * window from screen shares", on while Private, either way.
 */
@Composable
fun ShareCaptureButton(
    capture: ShareCapture,
    modifier: Modifier = Modifier,
    /** The state's word, in the window's own type (Urdu in Nastaliq where the window uses it). */
    textStyle: TextStyle = EchoV2.type.caption,
    /** False where the window is not open (Privacy & data's rows): greyed, and a tap does nothing. */
    enabled: Boolean = true,
    /** The state's colours: the floating windows' (always dark) unless a page in the app's theme says its own. */
    privateColor: Color = ShareCaptureColors.private,
    visibleColor: Color = ShareCaptureColors.visible,
    /** Its name for screen readers where more than one window's switch is on screen (Privacy & data's rows). */
    name: String = stringResource(R.string.share_switch),
    /** The icon alone, without the state's word. */
    compact: Boolean = false,
    /** The state's word: a window with words of its own (a call's) says its own. */
    state: String = stringResource(if (capture.hidden) R.string.share_private else R.string.share_visible)
) {
    val colour = (if (capture.hidden) privateColor else visibleColor)
        .let { if (enabled) it else it.copy(alpha = DISABLED_ALPHA) }
    Row(
        modifier
            .defaultMinSize(minHeight = EchoTokens.Layout.controlTouchMin)
            .clip(CircleShape)
            .toggleable(value = capture.hidden, enabled = enabled, role = Role.Switch, onValueChange = { capture.onToggle() })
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
                .padding(horizontal = if (compact) EchoTokens.Space.s8 else EchoTokens.Space.s12, vertical = EchoTokens.Space.s4),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
        ) {
            Icon(
                if (capture.hidden) EchoIcons.PrivateWindow else EchoIcons.VisibleWindow,
                contentDescription = null,
                modifier = Modifier.size(EchoTokens.Icon.sm),
                tint = colour
            )
            if (!compact) {
                Text(
                    state,
                    color = colour,
                    style = textStyle,
                    maxLines = 1
                )
            }
        }
    }
}

/**
 * The line at a window's bottom: "Private · only you can see this" in green, or "Visible · others can see this…" in
 * the warning colour. From Android 15, until a whole-screen share and the phone's own recorder are measured there
 * ([ShareGuard.privateClaimChecked]), only "Private · Change" in a muted colour: what isn't checked yet is said once, on
 * Privacy & data, which Change opens. With its [window] (V23-12): "Private · set for your account · Change" while the
 * account's switch made it Private, and "Couldn't keep this window private. It may show in screen shares. Try again" in
 * red while its flag did not hold. [quiet] (Call Assistant's card, whose header says Private already): only the lines
 * with something to say or do, Visible, a failed window and the account's.
 */
@Composable
fun ShareCaptureLine(
    hidden: Boolean,
    modifier: Modifier = Modifier,
    style: TextStyle = EchoV2.type.meta,
    privateColor: Color = ShareCaptureColors.private,
    visibleColor: Color = ShareCaptureColors.visible,
    uncheckedColor: Color = ShareCaptureColors.unchecked,
    window: LiveWindow? = null,
    failedColor: Color = ShareCaptureColors.failed,
    actionColor: Color = ShareCaptureColors.action,
    quiet: Boolean = false
) {
    val fromAccount by ShareGuard.fromAccount.collectAsState()
    val failed by ShareGuard.failed.collectAsState()
    // Only while it should be Private: a Visible window has nothing to keep out.
    if (hidden && window != null && window in failed) {
        LineWithAction(
            stringResource(R.string.share_failed_line),
            failedColor,
            stringResource(R.string.share_try_again),
            actionColor,
            style,
            modifier
        ) {
            ShareGuard.retry()
        }
        return
    }
    if (!hidden) {
        Text(stringResource(R.string.share_visible_line), style = style, color = visibleColor, modifier = modifier)
        return
    }
    val checked = ShareGuard.privateClaimChecked()
    val account = window != null && window in fromAccount
    if (quiet && !account) return
    val context = LocalContext.current
    when {
        !checked -> LineWithAction(
            stringResource(R.string.share_private),
            uncheckedColor,
            stringResource(R.string.share_change),
            actionColor,
            style,
            modifier
        ) {
            openShareSettings(context)
        }

        account -> LineWithAction(
            stringResource(R.string.share_private_for_account),
            privateColor,
            stringResource(R.string.share_change),
            actionColor,
            style,
            modifier
        ) { openShareSettings(context) }

        else -> Text(stringResource(R.string.share_private_line), style = style, color = privateColor, modifier = modifier)
    }
}

/**
 * The line's words and, after them, an action in plain teal (as every link in the app): a button for screen readers,
 * with a touch target of [EchoTokens.Layout.controlTouchMin]. After a sentence (a full stop) only a space comes before
 * it; when the words take more than one line the action stands in its own column, so nothing trails them.
 */
@Composable
private fun LineWithAction(
    words: String,
    colour: Color,
    action: String,
    actionColour: Color,
    style: TextStyle,
    modifier: Modifier,
    onAction: () -> Unit
) {
    // Once the words wrap they stay without the gap (no back and forth when the gap alone made them wrap).
    var wraps by remember(words) { mutableStateOf(false) }
    Row(modifier, verticalAlignment = Alignment.CenterVertically) {
        Text(
            if (wraps) words else words + gapAfter(words),
            style = style,
            color = colour,
            modifier = Modifier.weight(1f, fill = false),
            onTextLayout = { if (it.lineCount > 1) wraps = true }
        )
        if (wraps) Spacer(Modifier.width(EchoTokens.Space.s8))
        Box(
            Modifier
                .defaultMinSize(minWidth = EchoTokens.Layout.controlTouchMin, minHeight = EchoTokens.Layout.controlTouchMin)
                .clickable(role = Role.Button, onClick = onAction),
            contentAlignment = Alignment.CenterStart
        ) {
            Text(action, style = style, color = actionColour, maxLines = 1)
        }
    }
}

/** What comes between a line's words and its action: " · ", or a space after a whole sentence. */
internal fun gapAfter(words: String): String = if (words.trimEnd().lastOrNull() in SENTENCE_ENDS) " " else SEPARATOR

private val SENTENCE_ENDS = setOf('.', '۔', '!', '?', '؟')

/**
 * Privacy & data at the account's switch (its setting `privacy.share`, lit as a search result is), from a window's
 * "Set for your account · Change".
 */
fun openShareSettings(context: android.content.Context) {
    val open = android.content.Intent(context, MainActivity::class.java)
        .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_SETTINGS_PREFIX + SHARE_SETTING)
        .addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK or android.content.Intent.FLAG_ACTIVITY_CLEAR_TOP)
    runCatching { context.startActivity(open) }
}

private const val SEPARATOR = " · "

/** The account's switch on Privacy & data, as Settings search names it ([com.echoledger.mobile.core.SettingsIndex]). */
const val SHARE_SETTING = "privacy.share"
private const val DISABLED_ALPHA = 0.38f

/**
 * The window's border in [shape]: a quiet solid hairline while Private, as every card's ([privateColor]), and the
 * warning colour while Visible, [width] wide, drawn just inside the edge over what the window draws. The switch in the
 * header says which it is; the border is tinted only when others can see the window.
 */
fun Modifier.shareCaptureBorder(
    hidden: Boolean,
    shape: Shape,
    width: Dp = EchoTokens.Border.hairline,
    privateColor: Color = ShareCaptureColors.edge,
    visibleColor: Color = ShareCaptureColors.visible
): Modifier = drawWithContent {
    drawContent()
    val stroke = width.toPx()
    val colour = if (hidden) privateColor else visibleColor.copy(alpha = ShareCaptureColors.BORDER_ALPHA)
    inset(stroke / 2) {
        drawOutline(shape.createOutline(size, layoutDirection, this), colour, style = Stroke(width = stroke))
    }
}
