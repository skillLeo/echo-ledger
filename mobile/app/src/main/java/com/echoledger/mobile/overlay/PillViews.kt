package com.echoledger.mobile.overlay

import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.IntrinsicSize
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.sizeIn
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Check
import androidx.compose.material.icons.rounded.ClosedCaption
import androidx.compose.material.icons.rounded.ClosedCaptionDisabled
import androidx.compose.material.icons.rounded.Delete
import androidx.compose.material.icons.rounded.Pause
import androidx.compose.material.icons.rounded.PlayArrow
import androidx.compose.material.icons.rounded.RemoveCircleOutline
import androidx.compose.material.icons.rounded.Stop
import androidx.compose.material.icons.rounded.StopScreenShare
import androidx.compose.material.icons.rounded.VisibilityOff
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.onClick
import androidx.compose.ui.semantics.role
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.recording.PillEvent
import com.echoledger.mobile.recording.PillMachine
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.ui.design.EchoType
import com.echoledger.mobile.ui.design.tabular
import com.echoledger.mobile.ui.reduceMotion
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.components.ShareCaptureButton
import com.echoledger.mobile.ui.v2.components.ShareCaptureLine
import com.echoledger.mobile.ui.v2.components.shareCaptureBorder

/** The pill's own palette: it floats over other apps, so it is always dark whatever the app's theme. */
private val PILL_BG = Color(0xEB111113)
private val PILL_LINE = Color(0x1AFFFFFF)
private val PILL_TEXT = Color(0xFFEDEEF0)
private val PILL_MUTED = Color(0xFFB0B4BA)
private val PILL_BUTTON = Color(0x14FFFFFF)
internal val PILL_REC = Color(0xFFE5484D)
private val PILL_WARN = Color(0xFFFFCA16)

/** The 8 dp recording dot: pulses while recording (still with Remove animations on), grey and still while paused or on hold. */
@Composable
private fun RecDot(live: Boolean) {
    val alpha = if (live && !reduceMotion()) {
        val t = rememberInfiniteTransition(label = "rec")
        t.animateFloat(1f, 0.35f, infiniteRepeatable(tween(900), RepeatMode.Reverse), label = "dot").value
    } else {
        1f
    }
    Box(Modifier.size(8.dp).alpha(alpha).background(if (live) PILL_REC else PILL_MUTED, CircleShape))
}

/**
 * The collapsed pill (since v1.3 design): 48 dp (its touch target), near-black at 92 %, a hairline border, the dot and
 * a tabular clock.
 */
@Composable
internal fun PillView(
    s: PillState,
    modifier: Modifier = Modifier,
    onEvent: (PillEvent) -> Unit = {},
    /** In a call (D2): Private or Visible, its outline tinted only while Visible; the switch is in the open toolbar. */
    share: ShareCapture? = null
) {
    val now = System.currentTimeMillis()
    val type = EchoType.Bundled
    Row(
        modifier
            .height(48.dp)
            .background(PILL_BG, CircleShape)
            .then(
                if (share !=
                    null
                ) {
                    Modifier.shareCaptureBorder(share.hidden, CircleShape)
                } else {
                    Modifier.border(1.dp, PILL_LINE, CircleShape)
                }
            )
            .padding(horizontal = 14.dp)
            .semantics { contentDescription = "Recording ${PillMachine.clock(s.elapsedMs)}. Tap for the controls." },
        verticalAlignment = Alignment.CenterVertically
    ) {
        if (s.discarding) {
            Text("Discarded", style = type.labelM, color = PILL_TEXT)
            Spacer(Modifier.width(10.dp))
            // Undo's touch target is the pill's whole height.
            Box(
                Modifier
                    .fillMaxHeight()
                    .clickable(role = Role.Button, onClickLabel = "Undo the discard") { onEvent(PillEvent.Undo) }
                    .padding(horizontal = 6.dp),
                contentAlignment = Alignment.Center
            ) {
                Text("Undo ${s.undoSeconds(now)}", style = type.labelL.tabular(), color = PILL_WARN)
            }
        } else {
            RecDot(live = !s.paused && !s.held)
            Spacer(Modifier.width(8.dp))
            Text(if (s.held) "On hold" else PillMachine.clock(s.elapsedMs), style = type.labelL.tabular(), color = PILL_TEXT)
            // The storage (STO-C): the recording may stay on the phone; said in words, not only a mark.
            if (s.storage != null) {
                Spacer(Modifier.width(8.dp))
                Text(s.storage, style = type.labelM, color = PILL_WARN, maxLines = 1)
            } else if (s.warning != null) {
                Spacer(Modifier.width(6.dp))
                Text("!", style = type.labelL, color = PILL_WARN)
            }
        }
    }
}

/**
 * Minimised: a 20 dp dot at the edge (grey while paused) in a 48 dp touch target. A tap, or TalkBack's double-tap, is
 * [onOpen]: the recording controls open.
 */
@Composable
internal fun PillDot(s: PillState, modifier: Modifier = Modifier, onOpen: () -> Unit = {}, share: ShareCapture? = null) {
    val shareState = share?.let {
        androidx.compose.ui.res.stringResource(if (it.hidden) R.string.share_private else R.string.share_visible)
    }
    Box(
        modifier
            .size(48.dp)
            .clip(CircleShape)
            .then(if (share != null) Modifier.shareCaptureBorder(share.hidden, CircleShape) else Modifier)
            .clickable(role = Role.Button, onClickLabel = OPEN_CONTROLS, onClick = onOpen)
            .semantics {
                contentDescription = if (s.paused) "Recording paused" else "Recording"
                shareState?.let { stateDescription = it }
            },
        contentAlignment = Alignment.Center
    ) {
        Box(Modifier.size(20.dp).background(if (s.paused) PILL_MUTED else PILL_REC, CircleShape).border(2.dp, PILL_BG, CircleShape))
    }
}

/** What a tap on the minimised dot does. */
internal const val OPEN_CONTROLS = "Open the recording controls"

/**
 * While EchoLedger's floating windows are hidden (Hide EchoLedger windows, or a screen share Android reports): a plain
 * 16 dp grey dot without text, in a 48 dp touch target. A tap, or TalkBack's double-tap, is [onShow]: "Show EchoLedger
 * windows".
 */
@Composable
internal fun PrivateDot(onShow: () -> Unit, modifier: Modifier = Modifier) {
    Box(
        modifier
            .size(48.dp)
            .clip(CircleShape)
            .clickable(role = Role.Button, onClickLabel = SHOW_WINDOWS, onClick = onShow)
            .semantics { contentDescription = "EchoLedger's floating windows are hidden" },
        contentAlignment = Alignment.Center
    ) {
        Box(Modifier.size(16.dp).background(PILL_MUTED, CircleShape).border(2.dp, PILL_BG, CircleShape))
    }
}

/** The action that takes every floating window off the screen at once, and its undo (docs/DESIGN_SYSTEM.md). */
internal const val HIDE_WINDOWS = "Hide EchoLedger windows"
internal const val SHOW_WINDOWS = "Show EchoLedger windows"

/**
 * The open recording controls: a floating toolbar of 48 dp buttons (Captions · Pause · Stop · Shrink · Hide · Hide
 * EchoLedger windows · Discard) under the clock and the language. A long-press shows a button's name; Stop asks for a
 * second tap, because the toolbar lies over the call app's own buttons. Discard is last, away from Stop, as the
 * computer's Stop and delete is; a call's Stop and delete is the last line, under the buttons past a gap and a rule.
 */
@Composable
internal fun PillToolbar(
    s: PillState,
    modifier: Modifier = Modifier,
    header: Modifier = Modifier,
    onEvent: (PillEvent) -> Unit = {},
    /** In a call (D2, CA-A4): the 🔒 Private or 👁 Visible switch in the header, the line at the bottom, the outline. */
    share: ShareCapture? = null
) {
    val type = EchoType.Bundled
    var hint by remember { mutableStateOf<String?>(null) }
    Column(
        modifier
            .widthIn(max = TOOLBAR_WIDTH)
            .width(IntrinsicSize.Max)
            .background(PILL_BG, RoundedCornerShape(22.dp))
            .then(
                if (share != null) {
                    Modifier.shareCaptureBorder(share.hidden, RoundedCornerShape(22.dp))
                } else {
                    Modifier.border(1.dp, PILL_LINE, RoundedCornerShape(22.dp))
                }
            )
            .padding(6.dp)
    ) {
        Row(header.padding(start = 10.dp, end = 4.dp, top = 4.dp, bottom = 2.dp), verticalAlignment = Alignment.CenterVertically) {
            RecDot(live = !s.paused)
            Spacer(Modifier.width(8.dp))
            Text(
                if (s.paused) "Paused · ${PillMachine.clock(s.elapsedMs)}" else PillMachine.clock(s.elapsedMs),
                style = type.labelL.tabular(),
                color = PILL_TEXT,
                modifier = Modifier.weight(1f)
            )
            if (share != null) ShareCaptureButton(share)
            // The chip as it looks, inside a 48 dp touch target.
            Box(
                Modifier
                    .sizeIn(minWidth = 48.dp, minHeight = 48.dp)
                    .clickable(role = Role.Button, onClickLabel = "Change the language") { onEvent(PillEvent.NextLanguage) },
                contentAlignment = Alignment.Center
            ) {
                Text(
                    s.language,
                    style = type.labelM.copy(fontWeight = FontWeight.SemiBold),
                    color = PILL_TEXT,
                    modifier = Modifier
                        .border(1.dp, PILL_LINE, CircleShape)
                        .padding(horizontal = 10.dp, vertical = 6.dp)
                )
            }
        }
        val message = when {
            s.stopArmed -> "Tap again to stop recording"
            hint != null -> hint
            else -> s.warning ?: s.storage
        }
        if (message != null) {
            Text(
                message,
                style = type.labelM,
                color = if (s.stopArmed) {
                    PILL_REC
                } else if (hint != null) {
                    PILL_MUTED
                } else {
                    PILL_WARN
                },
                modifier = Modifier.padding(horizontal = 10.dp, vertical = 2.dp)
            )
        }
        val showHint: (String) -> Unit = { hint = it }
        // Stop and delete asks first (as the new pill's menu): Keep recording, or Stop and delete.
        var deleteAsked by remember { mutableStateOf(false) }
        // A call (since 2.0.5): what happens to it, chosen here, so nothing asks after it.
        if (s.call) {
            Column(Modifier.padding(top = 2.dp)) {
                CallChoiceRow(
                    androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.cc_pill_transcribe),
                    s.choice == com.echoledger.mobile.calls.CallChoice.Pick.TRANSCRIBE.wire
                ) {
                    onEvent(PillEvent.Choose(com.echoledger.mobile.calls.CallChoice.Pick.TRANSCRIBE))
                }
                CallChoiceRow(
                    androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.cc_pill_audio),
                    s.choice == com.echoledger.mobile.calls.CallChoice.Pick.AUDIO.wire
                ) {
                    onEvent(PillEvent.Choose(com.echoledger.mobile.calls.CallChoice.Pick.AUDIO))
                }
            }
        }
        val captionsIcon = if (s.captions) Icons.Rounded.ClosedCaptionDisabled else Icons.Rounded.ClosedCaption
        val pauseIcon = if (s.paused) Icons.Rounded.PlayArrow else Icons.Rounded.Pause
        // One row; where the screen is narrower than its seven buttons, the last ones go under it at their full size.
        FlowRow(Modifier.padding(top = 2.dp)) {
            PillButton(captionsIcon, if (s.captions) "Hide captions" else "Show captions", showHint) { onEvent(PillEvent.ToggleCaptions) }
            PillButton(pauseIcon, if (s.paused) "Resume" else "Pause", showHint) { onEvent(PillEvent.TogglePause) }
            PillButton(Icons.Rounded.Stop, if (s.stopArmed) "Tap again to stop recording" else "Stop", showHint, PILL_REC, s.stopArmed) {
                onEvent(PillEvent.Stop)
            }
            PillButton(Icons.Rounded.RemoveCircleOutline, "Shrink to a dot", showHint) { onEvent(PillEvent.ShrinkToDot) }
            PillButton(Icons.Rounded.VisibilityOff, "Hide controls (keeps recording)", showHint) { onEvent(PillEvent.HideControls) }
            // Before a screen share (since v1.8.1): every floating window becomes a grey dot until it is tapped.
            PillButton(Icons.Rounded.StopScreenShare, HIDE_WINDOWS, showHint) {
                onEvent(PillEvent.CloseMenu)
                com.echoledger.mobile.core.ShareGuard.setHidden(true)
            }
            // Last, away from Stop, in the text colour: a call's Stop and delete is the toolbar's last line, below.
            if (!s.call) {
                // The same words as the question it asks ("Stop and delete"), and as a call's line.
                PillButton(
                    Icons.Rounded.Delete,
                    androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.cc_pill_stop_delete),
                    showHint
                ) { deleteAsked = true }
            }
        }
        // A call's Stop and delete: never next to Stop (P-032), but last, past a gap and a rule under the buttons.
        if (s.call || deleteAsked) {
            Box(Modifier.padding(top = STOP_DELETE_GAP, bottom = 2.dp).fillMaxWidth().height(1.dp).background(PILL_LINE))
        }
        if (deleteAsked) {
            DeleteAsk(
                onDelete = {
                    deleteAsked = false
                    onEvent(PillEvent.DiscardNow(System.currentTimeMillis()))
                },
                onKeep = { deleteAsked = false }
            )
        } else if (s.call) {
            CallChoiceRow(androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.cc_pill_stop_delete), false) {
                deleteAsked = true
            }
        }
        // CA-A4: the line at the bottom says who can see the pill.
        if (share != null) ShareCaptureLine(share.hidden, Modifier.padding(horizontal = 10.dp, vertical = 4.dp), window = share.window)
    }
}

/** The toolbar is never wider than its seven buttons in one row: a longer line of words goes on in the next line. */
internal val TOOLBAR_WIDTH = 348.dp

/** Between the toolbar's buttons and a call's Stop and delete under them. */
internal val STOP_DELETE_GAP = 12.dp

/** "Stop recording and delete it?" with Keep recording and Stop and delete (in the recording red), in the toolbar. */
@Composable
private fun DeleteAsk(onDelete: () -> Unit, onKeep: () -> Unit) {
    Column(Modifier.testTag(com.echoledger.mobile.ui.v2.live.PILL_DELETE_ASK_TAG)) {
        Text(
            androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_pill_delete_ask),
            style = EchoType.Bundled.labelL,
            color = PILL_TEXT,
            modifier = Modifier
                .padding(horizontal = 10.dp, vertical = 6.dp)
                .semantics { liveRegion = androidx.compose.ui.semantics.LiveRegionMode.Polite }
        )
        CallChoiceRow(androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_pill_delete_keep), false, onClick = onKeep)
        CallChoiceRow(
            androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.cc_pill_stop_delete),
            false,
            colour = PILL_REC,
            onClick = onDelete
        )
    }
}

/** One line of a call's choices in the toolbar: 48 dp high, its words, a check once chosen. */
@Composable
private fun CallChoiceRow(label: String, chosen: Boolean, colour: Color = PILL_TEXT, onClick: () -> Unit) {
    Row(
        Modifier
            .fillMaxWidth()
            .heightIn(min = 48.dp)
            .clip(RoundedCornerShape(12.dp))
            .clickable(role = Role.Button, onClick = onClick)
            .semantics { selected = chosen }
            .padding(horizontal = 10.dp),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Text(label, style = EchoType.Bundled.labelL, color = colour, modifier = Modifier.weight(1f))
        if (chosen) Icon(Icons.Rounded.Check, contentDescription = null, tint = PILL_TEXT, modifier = Modifier.size(18.dp))
    }
}

/** One 48 dp toolbar button; TalkBack reads [label], a long-press shows it. */
@Composable
private fun PillButton(
    icon: ImageVector,
    label: String,
    onHint: (String) -> Unit,
    tint: Color = PILL_TEXT,
    armed: Boolean = false,
    onTap: () -> Unit
) {
    Box(
        Modifier
            .size(48.dp)
            .background(if (armed) PILL_REC.copy(alpha = 0.22f) else Color.Transparent, CircleShape)
            .pointerInput(label) { detectTapGestures(onTap = { onTap() }, onLongPress = { onHint(label) }) }
            .semantics {
                contentDescription = label
                role = Role.Button
                onClick {
                    onTap()
                    true
                }
            },
        contentAlignment = Alignment.Center
    ) {
        Box(Modifier.size(36.dp).background(PILL_BUTTON, CircleShape), contentAlignment = Alignment.Center) {
            Icon(icon, contentDescription = null, tint = tint, modifier = Modifier.size(20.dp))
        }
    }
}
