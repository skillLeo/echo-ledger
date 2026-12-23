package com.echoledger.mobile.ui.v2.live

import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.core.snap
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.focusable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.PhotoCamera
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.text.style.TextOverflow
import com.echoledger.mobile.R
import com.echoledger.mobile.calls.CallChoice
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.recording.PillEvent
import com.echoledger.mobile.recording.PillMachine
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.ui.reduceMotion
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.components.ShareCaptureColors
import com.echoledger.mobile.ui.v2.components.ShareCaptureLine
import com.echoledger.mobile.ui.v2.components.shareCaptureBorder
import com.echoledger.mobile.ui.v2.library.PhoneAction
import com.echoledger.mobile.ui.v2.library.actionId
import com.echoledger.mobile.ui.v2.shell.sourceName
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Colors
import com.echoledger.mobile.ui.v2.theme.LocalEchoV2Colors
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.delay

/**
 * The recording pill (PILL-08, one layout for every recording, as on the computer). It floats over other apps, so it
 * always uses the dark roles.
 *
 * Small: `● 1:40  Muneeb · WhatsApp`. A tap opens it in place with its buttons underneath: Pause, Stop (a second tap
 * stops), Captions, Take a screenshot (a call only) and More; a voice note has Pause, Stop and More. A long press on a
 * button says its name where the name of the call is. More opens [V2PillMenu] in a window of its own beside the pill.
 * The buttons fade in and out; the pill changes size once each way, never while it moves.
 */
@Composable
fun V2RecordingPill(
    state: PillState,
    nowMs: Long,
    /** Who it is with, when the caller knows better than [PillState.who]; null: the state's. */
    title: String?,
    onEvent: (PillEvent) -> Unit,
    modifier: Modifier = Modifier,
    /**
     * Over other apps (D2, CA-A4): the pill's Private or Visible state, its 🔒 switch among the buttons, its outline
     * (tinted only while Visible) and, for 2 s after a change, the line under it. None: the pill alone, as in a picture of it.
     */
    share: ShareCapture? = null
) {
    CompositionLocalProvider(LocalEchoV2Colors provides EchoV2Colors.Dark) {
        when (state.mode) {
            PillState.Mode.HIDDEN -> Unit
            PillState.Mode.DOT -> PillDot(state, onEvent, modifier, share)
            PillState.Mode.PILL, PillState.Mode.MENU -> PillBody(state, nowMs, title ?: state.who, onEvent, modifier, share)
        }
    }
}

/** How long the line under the pill stays after its Private or Visible switch changes. */
private const val SHARE_LINE_MS = 2_000L

/** The pill's corner: half the small pill's height, so the small pill is round at both ends and the open one is soft. */
private val PILL_RADIUS = EchoTokens.Layout.controlTouchMin / 2

/** How long a long press shows a button's name. */
private const val HINT_MS = 2_000L

/** The buttons' fade (none with Remove animations). */
private const val FADE_MS = 150

@Composable
private fun PillDot(state: PillState, onEvent: (PillEvent) -> Unit, modifier: Modifier, share: ShareCapture?) {
    val c = EchoV2.colors
    val label = stringResource(R.string.v2_live_pill_recording, PillMachine.timer(state.elapsedMs))
    val shareState = share?.let { stringResource(if (it.hidden) R.string.share_private else R.string.share_visible) }
    Surface(
        onClick = { onEvent(PillEvent.Tap) },
        shape = CircleShape,
        color = c.bgOverlay,
        border = if (share == null) BorderStroke(EchoTokens.Border.hairline, c.borderDefault) else null,
        shadowElevation = EchoTokens.Space.s8,
        modifier = modifier
            .size(EchoTokens.Layout.controlTouchMin)
            .then(if (share != null) Modifier.shareCaptureBorder(share.hidden, CircleShape) else Modifier)
            .semantics {
                contentDescription = label
                shareState?.let { stateDescription = it }
            }
    ) {
        Box(contentAlignment = Alignment.Center) { StateDot(state) }
    }
}

@Composable
private fun PillBody(state: PillState, nowMs: Long, who: String?, onEvent: (PillEvent) -> Unit, modifier: Modifier, share: ShareCapture?) {
    val c = EchoV2.colors
    // CA-A4: the pill is too small for a line, so after a change of its switch the line shows under it for 2 s.
    var shareLine by remember { mutableStateOf(false) }
    var lastHidden by remember { mutableStateOf(share?.hidden) }
    LaunchedEffect(share?.hidden) {
        val now = share?.hidden
        if (now != null && lastHidden != null && now != lastHidden) {
            shareLine = true
            lastHidden = now
            delay(SHARE_LINE_MS)
            shareLine = false
        } else {
            lastHidden = now
        }
    }
    val open = state.mode == PillState.Mode.MENU && !state.discarding
    var hint by remember { mutableStateOf<String?>(null) }
    LaunchedEffect(hint) {
        if (hint != null) {
            delay(HINT_MS)
            hint = null
        }
    }
    val still = reduceMotion()
    Surface(
        shape = RoundedCornerShape(PILL_RADIUS),
        color = c.bgOverlay,
        contentColor = c.textPrimary,
        border = if (share == null) BorderStroke(EchoTokens.Border.hairline, c.borderDefault) else null,
        shadowElevation = EchoTokens.Space.s8,
        modifier = modifier
            .widthIn(max = PILL_MAX_WIDTH)
            .then(if (share != null) Modifier.shareCaptureBorder(share.hidden, RoundedCornerShape(PILL_RADIUS)) else Modifier)
    ) {
        Column {
            LabelRow(state, nowMs, who, open, hint, onEvent)
            AnimatedVisibility(
                visible = open,
                enter = fadeIn(if (still) snap() else tween(FADE_MS)),
                exit = fadeOut(if (still) snap() else tween(FADE_MS))
            ) {
                Column {
                    ButtonRow(state, onEvent, onHint = { hint = it }, share = share)
                    state.warning?.let {
                        // Said when it comes, as the line above is.
                        Text(
                            it,
                            style = EchoV2.type.meta,
                            color = c.warning,
                            modifier = Modifier
                                .widthIn(max = BUTTONS_WIDTH)
                                .padding(start = EchoTokens.Space.s16, end = EchoTokens.Space.s16, bottom = EchoTokens.Space.s12)
                                .semantics { liveRegion = LiveRegionMode.Polite }
                        )
                    }
                }
            }
            if (share != null && shareLine) {
                ShareCaptureLine(
                    share.hidden,
                    Modifier
                        .widthIn(max = BUTTONS_WIDTH)
                        .padding(start = EchoTokens.Space.s16, end = EchoTokens.Space.s16, bottom = EchoTokens.Space.s8)
                        .semantics { liveRegion = LiveRegionMode.Polite },
                    style = EchoV2.type.meta,
                    privateColor = c.success,
                    visibleColor = c.warning,
                    window = share.window,
                    failedColor = c.danger
                )
            }
        }
    }
}

/**
 * The pill's line: the dot, the time and who it is with; the whole line opens and closes the pill (Undo while deleting).
 * TalkBack reads it as the button ("Recording 1:40") and then what the line says, which is a node of its own, apart from
 * the time that changes every second: it says the line when it changes (Paused, On hold, Tap again to stop, Screenshot
 * saved, Voice note saved), politely, and a warning the small pill shows only as its sign.
 */
@Composable
private fun LabelRow(state: PillState, nowMs: Long, who: String?, open: Boolean, hint: String?, onEvent: (PillEvent) -> Unit) {
    val c = EchoV2.colors
    val time = PillMachine.timer(state.elapsedMs)
    val description = stringResource(if (open) R.string.v2_pill_close else R.string.v2_live_pill_recording, time)
    Row(
        Modifier
            .defaultMinSize(minHeight = EchoTokens.Layout.controlTouchMin)
            .clickable(role = Role.Button) { onEvent(if (state.discarding) PillEvent.Undo else PillEvent.Tap) }
            .semantics(mergeDescendants = true) { if (!state.discarding) contentDescription = description }
            .padding(horizontal = EchoTokens.Space.s16),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        if (state.discarding) {
            Icon(EchoIcons.Delete, null, Modifier.size(EchoTokens.Icon.md), tint = c.textSecondary)
            // The after-call card's word for it, so a recording deleted is called one thing wherever it is said.
            Text(stringResource(R.string.cc_done_deleted), style = EchoV2.type.label)
            Text(
                stringResource(R.string.v2_live_pill_undo, state.undoSeconds(nowMs)),
                style = EchoV2.type.label,
                color = c.accentText
            )
            return@Row
        }
        StateDot(state)
        // The time in the app's Latin face with even digits, left to right in either language.
        Text(
            time,
            style = EchoV2.type.label.copy(
                fontFamily = EchoV2.type.latin,
                fontFeatureSettings = "tnum",
                textDirection = TextDirection.Ltr
            ),
            maxLines = 1
        )
        val line = lineText(state, who, hint)
        // The name and the app apart, each in its own script's face (a Latin name or "WhatsApp" keeps the Latin face in
        // Urdu), with the dot between them in either direction; a long name gives way first.
        Row(
            Modifier
                .weight(1f, fill = false)
                .semantics(mergeDescendants = true) { liveRegion = LiveRegionMode.Polite },
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            Text(
                line.text,
                style = EchoV2.type.content(line.text, EchoV2.type.label),
                color = line.color ?: c.textSecondary,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
                modifier = Modifier.weight(1f, fill = false)
            )
            line.where?.let { where ->
                Text("·", style = EchoV2.type.label.copy(fontFamily = EchoV2.type.latin), color = c.textSecondary)
                Text(where, style = EchoV2.type.content(where, EchoV2.type.label), color = c.textSecondary, maxLines = 1)
            }
        }
        if (state.shots > 0 && line.name) {
            val shots = stringResource(R.string.v2_pill_shots, state.shots)
            Row(
                Modifier.semantics(mergeDescendants = true) { contentDescription = shots },
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)
            ) {
                Icon(EchoIcons.Screens, null, Modifier.size(EchoTokens.Icon.sm), tint = c.textSecondary)
                Text(
                    state.shots.toString(),
                    style = EchoV2.type.label.copy(fontFamily = EchoV2.type.latin, fontFeatureSettings = "tnum"),
                    color = c.textSecondary
                )
            }
        }
        state.warning?.let { warning ->
            // Open, the words are under the buttons; small, only the sign shows, so it carries them.
            val said = if (open) {
                Modifier
            } else {
                Modifier.semantics(mergeDescendants = true) {
                    contentDescription = warning
                    liveRegion = LiveRegionMode.Polite
                }
            }
            Icon(EchoIcons.Warning, null, Modifier.size(EchoTokens.Icon.md).then(said), tint = c.warning)
        }
    }
}

/**
 * What the line says after the time: [text], and [where] (the app) after a dot when [text] is who it is with; [name]
 * when it is the recording's name (the screenshot count goes with that only).
 */
private data class Line(val text: String, val color: Color? = null, val name: Boolean = false, val where: String? = null)

@Composable
private fun lineText(state: PillState, who: String?, hint: String?): Line {
    val c = EchoV2.colors
    return when {
        hint != null -> Line(hint, c.textPrimary)
        state.stopArmed -> Line(stringResource(R.string.v2_live_pill_stop_again), c.record)
        state.notice == PillState.Notice.VOICE_NOTE_SAVED -> Line(stringResource(R.string.v2_pill_voice_note_saved), c.textPrimary)
        state.notice == PillState.Notice.SHOT_SAVED -> Line(stringResource(R.string.v2_pill_shot_saved), c.textPrimary)
        state.notice == PillState.Notice.SHOT_FAILED -> Line(stringResource(R.string.v2_pill_shot_failed), c.warning)
        state.held -> Line(stringResource(R.string.v2_live_pill_on_hold), c.warning)
        state.paused -> Line(stringResource(R.string.v2_live_pill_paused), c.warning)
        else -> recordingName(state, who)
    }
}

/** "Muneeb · WhatsApp", "WhatsApp", "Voice note" or "Recording": brand names as they are written, in either language. */
@Composable
private fun recordingName(state: PillState, who: String?): Line {
    val res = LocalContext.current.resources
    val source = SourceApp.from(state.source)
    val where = when {
        state.voiceNote -> stringResource(R.string.v2_source_voice_note)
        source == SourceApp.OTHER -> null
        else -> sourceName(res, state.source)
    }
    val name = who?.trim()?.takeIf { it.isNotEmpty() }
    return when {
        name != null -> Line(name, name = true, where = where)
        where != null -> Line(where, name = true)
        else -> Line(stringResource(R.string.n_recording), name = true)
    }
}

/** Recording red and gently pulsing; paused or on hold, a still amber dot. */
@Composable
private fun StateDot(state: PillState) {
    if (state.paused || state.held) {
        Box(
            Modifier
                .size(EchoTokens.Component.statusDotSize + EchoTokens.Space.s2)
                .background(EchoV2.colors.warning, CircleShape)
        )
    } else {
        com.echoledger.mobile.ui.v2.components.EchoRecordingDot(live = true)
    }
}

/** Pause · Stop · Captions · Take a screenshot · More (a voice note: Pause · Stop · More). */
@Composable
private fun ButtonRow(state: PillState, onEvent: (PillEvent) -> Unit, onHint: (String) -> Unit, share: ShareCapture? = null) {
    val c = EchoV2.colors
    Row(
        Modifier.padding(start = EchoTokens.Space.s8, end = EchoTokens.Space.s8, bottom = EchoTokens.Space.s4),
        verticalAlignment = Alignment.CenterVertically
    ) {
        // UX-21: Pause recording or Resume recording, and Show or Hide captions, are actions.json's (words and icons).
        PillButton(PhoneAction.PauseRecording, state.paused, onHint, enabled = !state.held) { onEvent(PillEvent.TogglePause) }
        PillButton(
            EchoIcons.Stop,
            stringResource(if (state.stopArmed) R.string.v2_live_pill_stop_again else R.string.v2_pill_stop),
            onHint,
            tint = if (state.stopArmed) c.record else null
        ) { onEvent(PillEvent.Stop) }
        if (!state.voiceNote) {
            PillButton(PhoneAction.Captions, state.captions, onHint, selected = state.captions) { onEvent(PillEvent.ToggleCaptions) }
        }
        if (state.inCall) {
            PillButton(SCREENSHOT_ICON, stringResource(R.string.v2_pill_screenshot), onHint) { onEvent(PillEvent.CaptureScreen) }
        }
        if (share != null) PillShareButton(share)
        PillButton(EchoIcons.More, stringResource(R.string.v2_lib_more), onHint, selected = state.more) { onEvent(PillEvent.More) }
    }
}

/** The pill's 🔒 switch (CA-A4): "Hide this window from screen shares", on while Private, in the state's colour. */
@Composable
private fun PillShareButton(share: ShareCapture) {
    val name = stringResource(R.string.share_switch)
    val state = stringResource(if (share.hidden) R.string.share_private else R.string.share_visible)
    Box(
        Modifier
            .size(EchoTokens.Layout.controlTouchMin)
            .clip(CircleShape)
            .toggleable(value = share.hidden, role = Role.Switch, onValueChange = { share.onToggle() })
            .semantics {
                contentDescription = name
                stateDescription = state
            },
        contentAlignment = Alignment.Center
    ) {
        Icon(
            if (share.hidden) EchoIcons.PrivateWindow else EchoIcons.VisibleWindow,
            contentDescription = null,
            modifier = Modifier.size(EchoTokens.Icon.lg),
            tint = if (share.hidden) ShareCaptureColors.private else ShareCaptureColors.visible
        )
    }
}

/** A pill button that is [action] (UX-21): its icon and its name for the state now, and its id, all the action's. */
@Composable
private fun PillButton(
    action: PhoneAction,
    stateOn: Boolean,
    onHint: (String) -> Unit,
    selected: Boolean? = null,
    enabled: Boolean = true,
    onClick: () -> Unit
) = PillButton(
    action.icon(stateOn)!!,
    stringResource(action.words(stateOn)),
    onHint,
    selected = selected,
    enabled = enabled,
    modifier = Modifier.actionId(action),
    onClick = onClick
)

/** A 48 dp round button with a 24 dp icon; on (Captions shown, More open) it sits on a soft disc. */
@OptIn(ExperimentalFoundationApi::class)
@Composable
private fun PillButton(
    icon: ImageVector,
    name: String,
    onHint: (String) -> Unit,
    selected: Boolean? = null,
    enabled: Boolean = true,
    tint: Color? = null,
    modifier: Modifier = Modifier,
    onClick: () -> Unit
) {
    val c = EchoV2.colors
    Box(
        modifier
            .size(EchoTokens.Layout.controlTouchMin)
            .background(if (selected == true) c.accentSoft else c.clear, CircleShape)
            .combinedClickable(
                enabled = enabled,
                role = Role.Button,
                onClickLabel = name,
                onLongClick = { onHint(name) },
                onClick = onClick
            )
            .semantics {
                contentDescription = name
                if (selected != null) this.selected = selected
            },
        contentAlignment = Alignment.Center
    ) {
        Icon(
            icon,
            null,
            Modifier.size(EchoTokens.Icon.lg),
            tint = when {
                !enabled -> c.textDisabled
                tint != null -> tint
                selected == true -> c.accentText
                else -> c.textPrimary
            }
        )
    }
}

/**
 * The pill's More menu, in its own window next to the open pill: Transcribe (this call) and Save audio only, the
 * language, Shrink to a dot, Hide controls, Hide EchoLedger windows, and Stop and delete last, in red, which asks first
 * (and then Undo on the pill).
 * As it opens, focus goes to its first line, so TalkBack starts there.
 */
@Composable
fun V2PillMenu(
    state: PillState,
    onEvent: (PillEvent) -> Unit,
    modifier: Modifier = Modifier,
    /** Hide EchoLedger windows: every floating window a grey dot until it is tapped. */
    onHideWindows: () -> Unit = { com.echoledger.mobile.core.ShareGuard.setHidden(true) }
) {
    val first = remember { FocusRequester() }
    LaunchedEffect(Unit) { runCatching { first.requestFocus() } }
    var deleteAsked by remember { mutableStateOf(false) }
    // The first line takes the focus without looking chosen: its own focus point, apart from the line's press ripple.
    val firstLine = Modifier.focusRequester(first).focusable()
    CompositionLocalProvider(LocalEchoV2Colors provides EchoV2Colors.Dark) {
        val c = EchoV2.colors
        Surface(
            shape = RoundedCornerShape(EchoTokens.Component.menuRadius),
            color = c.bgOverlay,
            contentColor = c.textPrimary,
            border = BorderStroke(EchoTokens.Border.hairline, c.borderDefault),
            shadowElevation = EchoTokens.Space.s8,
            modifier = modifier.widthIn(min = MENU_MIN_WIDTH, max = PILL_MAX_WIDTH)
        ) {
            Column(Modifier.verticalScroll(rememberScrollState()).padding(vertical = EchoTokens.Space.s4)) {
                if (state.choosable) {
                    val chosen = CallChoice.Pick.of(state.choice)
                    // A voice note's Transcribe and Save audio only are actions.json's (UX-21); a call's "Transcribe this
                    // call" is the pill's own. The one chosen shows a tick instead of its icon.
                    val transcribe = chosen == CallChoice.Pick.TRANSCRIBE
                    if (state.call) {
                        MenuRow(
                            stringResource(R.string.cc_pill_transcribe),
                            icon = if (transcribe) EchoIcons.Check else EchoIcons.Transcribe,
                            selected = transcribe,
                            modifier = firstLine
                        ) { onEvent(PillEvent.Choose(CallChoice.Pick.TRANSCRIBE)) }
                    } else {
                        MenuRow(PhoneAction.ChooseTranscribe, selected = transcribe, modifier = firstLine) {
                            onEvent(PillEvent.Choose(CallChoice.Pick.TRANSCRIBE))
                        }
                    }
                    MenuRow(PhoneAction.SaveAudioOnly, selected = chosen == CallChoice.Pick.AUDIO) {
                        onEvent(PillEvent.Choose(CallChoice.Pick.AUDIO))
                    }
                    MenuDivider()
                }
                // "Auto" in the screen's language; a language's own code (UR, EN, UR+EN) as it is.
                val language = if (state.language == "Auto") stringResource(R.string.v2_pill_auto) else state.language
                MenuRow(
                    stringResource(R.string.v2_live_pill_language, language),
                    icon = EchoIcons.Language,
                    modifier = if (state.choosable) Modifier else firstLine
                ) {
                    onEvent(PillEvent.NextLanguage)
                }
                MenuRow(stringResource(R.string.v2_live_pill_shrink), icon = EchoIcons.Shrink) { onEvent(PillEvent.ShrinkToDot) }
                MenuRow(stringResource(R.string.v2_live_pill_hide), icon = EchoIcons.Close) { onEvent(PillEvent.HideControls) }
                // Before a screen share (as classic since v1.8.1): every floating window becomes a grey dot until it is tapped.
                MenuRow(stringResource(R.string.v2_live_pill_hide_windows), icon = EchoIcons.HideWindows) {
                    onEvent(PillEvent.CloseMenu)
                    onHideWindows()
                }
                MenuDivider()
                // Deleting asks first (the recording notification has no delete): Stop and delete, then the question
                // with Stop and delete or Keep recording; Undo on the pill still takes it back for a few seconds.
                if (deleteAsked) {
                    DeleteQuestion(
                        onDelete = { onEvent(PillEvent.DiscardNow(System.currentTimeMillis())) },
                        onKeep = { deleteAsked = false }
                    )
                } else {
                    MenuRow(PhoneAction.StopAndDelete, danger = true) { deleteAsked = true }
                }
            }
        }
    }
}

@Composable
private fun MenuDivider() =
    HorizontalDivider(color = EchoV2.colors.borderDefault, modifier = Modifier.padding(vertical = EchoTokens.Space.s4))

/**
 * A menu line of the pill that is [action] (UX-21): its words, its icon (a tick instead while it is the call's choice,
 * [selected]) and its id, all the action's.
 */
@Composable
private fun MenuRow(
    action: PhoneAction,
    selected: Boolean? = null,
    danger: Boolean = false,
    modifier: Modifier = Modifier,
    onClick: () -> Unit
) = MenuRow(
    stringResource(action.label),
    icon = if (selected == true) EchoIcons.Check else action.icon()!!,
    selected = selected,
    danger = danger,
    modifier = modifier.actionId(action),
    onClick = onClick
)

/** Stop and delete's question in the menu, before anything is deleted: the two answers, Keep recording first. */
@Composable
private fun DeleteQuestion(onDelete: () -> Unit, onKeep: () -> Unit) {
    val c = EchoV2.colors
    Column(
        Modifier
            .fillMaxWidth()
            .padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s8)
            .testTag(PILL_DELETE_ASK_TAG),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Text(
            stringResource(R.string.v2_pill_delete_ask),
            style = EchoV2.type.body,
            color = c.textPrimary,
            modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite }
        )
        EchoButton(stringResource(R.string.v2_pill_delete_keep), onKeep, Modifier.fillMaxWidth(), kind = EchoButtonKind.Secondary)
        EchoButton(stringResource(R.string.cc_pill_stop_delete), onDelete, Modifier.fillMaxWidth(), kind = EchoButtonKind.Danger)
    }
}

/** Stop and delete's question in the pill's menu (tests). */
const val PILL_DELETE_ASK_TAG = "pill-delete-ask"

/** A menu line of the pill: 48 dp, its icon and words; the whole line is the button. */
@Composable
private fun MenuRow(
    title: String,
    icon: ImageVector,
    selected: Boolean? = null,
    danger: Boolean = false,
    modifier: Modifier = Modifier,
    onClick: () -> Unit
) {
    val c = EchoV2.colors
    Row(
        Modifier
            .fillMaxWidth()
            .heightIn(min = EchoTokens.Layout.controlTouchMin)
            .then(modifier)
            .clickable(role = Role.Button, onClick = onClick)
            // A call's choice says whether it is the one chosen (TalkBack: "selected").
            .then(if (selected != null) Modifier.semantics { this.selected = selected } else Modifier)
            .padding(horizontal = EchoTokens.Space.s16),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
    ) {
        Icon(icon, null, Modifier.size(EchoTokens.Icon.md), tint = if (danger) c.danger else c.textSecondary)
        Text(
            title,
            style = EchoV2.type.body,
            color = if (danger) c.danger else c.textPrimary,
            modifier = Modifier.padding(vertical = EchoTokens.Space.s8)
        )
    }
}

/** The widest the pill and its menu get (320 dp): room for the five buttons and a name, on a 360 dp phone too. */
private val PILL_MAX_WIDTH = EchoTokens.Space.s64 * 5

/** The five buttons' row (5 × 48 dp + its 8 dp sides): the warning line wraps within it. */
private val BUTTONS_WIDTH = EchoTokens.Layout.controlTouchMin * 5 + EchoTokens.Space.s16

/** The narrowest the menu gets (220 dp). */
private val MENU_MIN_WIDTH = EchoTokens.Component.pillMenuWidthMin + EchoTokens.Space.s20

/** Take a screenshot: a camera, as on the computer's pill (the icon set has no camera yet). */
private val SCREENSHOT_ICON: ImageVector get() = Icons.Outlined.PhotoCamera
