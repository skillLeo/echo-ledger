package com.echoledger.mobile.ui.v2.assistant

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.material3.Icon
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalClipboardManager
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.onClick
import androidx.compose.ui.semantics.role
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.TextRange
import androidx.compose.ui.text.input.TextFieldValue
import androidx.compose.ui.unit.LayoutDirection
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/** How a file comes into a box. */
enum class AttachHow { File, Photo, Camera }

/** What a box asks of its page: each returns once the server answered (the page shows the bubble or the refusal). */
interface BoxActions {
    suspend fun text(section: String, text: String): Boolean
    fun attach(section: String, how: AttachHow)
    fun saved(section: String, cv: LibraryFile)
    suspend fun edit(item: PrepItem, text: String): Boolean
    fun move(item: PrepItem, section: String)
    fun remove(item: PrepItem)

    /** Starts a voice note; false when the microphone must be allowed first (the page asks). */
    fun voiceStart(section: String): Boolean
    fun voiceSend()
    fun voiceCancel()

    /** The microphone's level now (0..1). */
    fun level(): Float = 0f
}

/**
 * One box of Get ready (V23-24, the desktop's Composer, CA-B2), like a chat's input: what the person sent shows above
 * it as bubbles (typed text, files and photos, voice notes with their words, the saved CV), each with ⋯ (Edit or Fix
 * the words, Move to, Delete); under them Attach, a field that grows, and the microphone, which turns into Send once
 * something is typed. A voice note: hold the microphone to record and let go to send, slide away to cancel; a tap
 * starts it too, then Cancel and Send. Its buttons keep their places while it records: Cancel where Attach was, Send
 * where the microphone is. The limits under it come from the server.
 */
@Composable
fun BoxComposer(
    spec: BoxSpec,
    items: List<PrepItem>,
    boxes: List<BoxSpec>,
    actions: BoxActions,
    modifier: Modifier = Modifier,
    /** The voice note recording now, when it is this box's. */
    recording: VoiceRec? = null,
    /** Another box records: this box's microphone waits. */
    otherRecording: Boolean = false,
    error: String? = null,
    /** Something is being sent from this box. */
    busy: Boolean = false,
    /** The saved CVs this box offers (an interview's About you). */
    savedCvs: List<LibraryFile> = emptyList(),
    /** A line under the box (the prep's counts). */
    footer: String? = null,
    /** The plan's longest voice note, in seconds, when the server said. */
    longest: Long? = null,
    now: () -> Long = System::currentTimeMillis
) {
    val c = EchoV2.colors
    val label = stringResource(spec.label)
    var text by rememberSaveable(spec.section, stateSaver = TextFieldValue.Saver) { mutableStateOf(TextFieldValue("")) }
    var sheet by remember { mutableStateOf(false) }
    var menuFor by remember { mutableStateOf<PrepItem?>(null) }
    var editing by remember { mutableStateOf<String?>(null) }
    var holding by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    val clipboard = LocalClipboardManager.current
    val send: () -> Unit = {
        val words = text.text.trim()
        if (words.isNotEmpty() && !busy) {
            scope.launch { if (actions.text(spec.section, words)) text = TextFieldValue("") }
        }
    }

    Column(modifier.fillMaxWidth().testTag("$BOX_TAG-${spec.section}"), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        Text(label, style = EchoV2.type.bodyStrong, color = c.textPrimary, modifier = Modifier.semantics { heading() })
        items.forEach { item ->
            if (editing == item.id) {
                EditBubble(item, onCancel = { editing = null }, onSave = { words ->
                    scope.launch {
                        if (actions.edit(item, words)) {
                            editing =
                                null
                        }
                    }
                }, busy = busy)
            } else {
                Bubble(item, onMore = { menuFor = item })
            }
        }
        val offer = savedCvs.filter { cv -> items.none { it.kind == "saved_cv" && it.name == cv.name } }
        if (offer.isNotEmpty() && recording == null) {
            offer.forEach { cv ->
                EchoButton(
                    stringResource(R.string.ca_use_saved_cv, cv.name),
                    { actions.saved(spec.section, cv) },
                    Modifier.fillMaxWidth(),
                    kind = EchoButtonKind.Secondary,
                    enabled = !busy,
                    icon = EchoIcons.Person
                )
            }
        }
        Surface(
            shape = RoundedCornerShape(EchoTokens.Component.cardRadius * 3),
            color = c.bgSurface,
            border = BorderStroke(EchoTokens.Border.hairline, if (recording != null) c.record else c.borderDefault),
            modifier = Modifier.fillMaxWidth()
        ) {
            Row(
                Modifier.padding(horizontal = EchoTokens.Space.s4, vertical = EchoTokens.Space.s4),
                verticalAlignment = Alignment.Bottom
            ) {
                // The start slot: Attach, or Cancel while a note records.
                if (recording != null) {
                    EchoIconButton(EchoIcons.Close, stringResource(R.string.ca_voice_cancel), actions::voiceCancel, enabled = !busy)
                } else {
                    EchoIconButton(
                        AssistantIcons.Attach,
                        stringResource(R.string.ca_attach, label),
                        { sheet = true },
                        Modifier.testTag("$ATTACH_TAG-${spec.section}"),
                        enabled = !busy
                    )
                }
                Box(Modifier.weight(1f).heightIn(min = EchoTokens.Layout.controlTouchMin), contentAlignment = Alignment.CenterStart) {
                    if (recording != null) {
                        RecordingLine(recording, longest, holding, actions, now)
                    } else {
                        BoxField(text, { text = it }, stringResource(spec.placeholder), label)
                    }
                }
                // The end slot: the microphone (hold or tap), Send once something is typed, Send the voice note.
                VoiceOrSend(
                    section = spec.section,
                    label = label,
                    typed = text.text.isNotBlank(),
                    recording = recording != null,
                    enabled = !busy && !otherRecording,
                    busy = busy,
                    actions = actions,
                    onSendText = send,
                    onHolding = { holding = it }
                )
            }
        }
        error?.let { Problem(it) }
        Text(
            listOfNotNull(stringResource(R.string.ca_any_language), footer).joinToString(" · "),
            style = EchoV2.type.caption,
            color = c.textSecondary
        )
    }

    if (sheet) {
        AttachSheet(
            onDismiss = { sheet = false },
            onPick = { how ->
                sheet = false
                actions.attach(spec.section, how)
            },
            onPaste = {
                sheet = false
                clipboard.getText()?.text?.takeIf { it.isNotBlank() }?.let { pasted ->
                    val joined = listOf(text.text, pasted).filter { it.isNotEmpty() }.joinToString("\n")
                    text = TextFieldValue(joined, TextRange(joined.length))
                }
            }
        )
    }
    menuFor?.let { item ->
        BubbleMenu(
            item = item,
            boxes = boxes,
            onDismiss = { menuFor = null },
            onEdit = {
                menuFor = null
                editing = item.id
            },
            onMove = { section ->
                menuFor = null
                actions.move(item, section)
            },
            onDelete = {
                menuFor = null
                actions.remove(item)
            }
        )
    }
}

/** The box's field: grows with its words up to six lines; the box's placeholder when empty. */
@Composable
private fun BoxField(value: TextFieldValue, onChange: (TextFieldValue) -> Unit, placeholder: String, label: String) {
    val c = EchoV2.colors
    BasicTextField(
        value = value,
        onValueChange = onChange,
        textStyle = EchoV2.type.body.copy(color = c.textPrimary),
        cursorBrush = SolidColor(c.accent),
        maxLines = 6,
        modifier = Modifier
            .fillMaxWidth()
            .padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s12)
            .semantics { contentDescription = label },
        decorationBox = { inner ->
            Box {
                if (value.text.isEmpty()) Text(placeholder, style = EchoV2.type.body, color = c.textSecondary)
                inner()
            }
        }
    )
}

/** A note recording: the dot, its time (and the plan's longest when known), the level; "Slide to cancel" while held. */
@Composable
private fun RecordingLine(recording: VoiceRec, longest: Long?, holding: Boolean, actions: BoxActions, now: () -> Long) {
    val c = EchoV2.colors
    var seconds by remember { mutableLongStateOf(0L) }
    var level by remember { mutableFloatStateOf(0f) }
    LaunchedEffect(recording.startedMs) {
        while (true) {
            seconds = ((now() - recording.startedMs) / 1000).coerceAtLeast(0)
            level = actions.level()
            delay(200)
        }
    }
    val time = PrepRules.clock(seconds) + (longest?.let { " / ${PrepRules.clock(it)}" } ?: "")
    val spoken = stringResource(R.string.ca_voice_recording, PrepRules.clock(seconds))
    Row(
        Modifier.padding(horizontal = EchoTokens.Space.s8).testTag(RECORDING_TAG),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Box(Modifier.size(EchoTokens.Space.s8).background(c.record, CircleShape))
        // The times in their own order in Urdu too.
        androidx.compose.runtime.CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
            Text(time, style = EchoV2.type.bodyStrong, color = c.textPrimary, modifier = Modifier.semantics { contentDescription = spoken })
        }
        if (holding) {
            Text(stringResource(R.string.ca_voice_slide), style = EchoV2.type.meta, color = c.textSecondary, maxLines = 1)
        } else {
            Box(
                Modifier.weight(1f).padding(end = EchoTokens.Space.s8).height(EchoTokens.Space.s4).clip(CircleShape).background(c.bgSubtle)
            ) {
                Box(Modifier.fillMaxHeight().fillMaxWidth(level.coerceIn(0f, 1f)).background(c.record))
            }
        }
    }
}

/**
 * The end slot, one control in one place whatever it shows: the microphone (hold to record and let go to send; slide
 * towards the start to cancel; a tap starts it and keeps it going), Send for typed words, Send for the voice note.
 */
@Composable
private fun VoiceOrSend(
    section: String,
    label: String,
    typed: Boolean,
    recording: Boolean,
    enabled: Boolean,
    busy: Boolean,
    actions: BoxActions,
    onSendText: () -> Unit,
    onHolding: (Boolean) -> Unit
) {
    val c = EchoV2.colors
    val rtl = LocalLayoutDirection.current == LayoutDirection.Rtl
    val mode by rememberUpdatedState(
        when {
            recording -> SlotMode.SendVoice
            typed -> SlotMode.SendText
            else -> SlotMode.Mic
        }
    )
    val on by rememberUpdatedState(enabled)
    val sendText by rememberUpdatedState(onSendText)
    val act by rememberUpdatedState(actions)
    val holdingNow by rememberUpdatedState(onHolding)
    val icon: ImageVector = if (mode == SlotMode.Mic) EchoIcons.Mic else EchoIcons.Send
    val description = when (mode) {
        SlotMode.Mic -> stringResource(R.string.ca_voice_record, label)
        SlotMode.SendText -> stringResource(R.string.ca_send)
        SlotMode.SendVoice -> stringResource(R.string.ca_voice_send)
    }
    val filled = mode != SlotMode.Mic
    val sending = EchoV2.strings.loading
    Box(
        Modifier
            .size(EchoTokens.Layout.controlTouchMin)
            .clip(CircleShape)
            .background(if (filled && (enabled || recording)) c.accent else c.clear)
            .testTag("$VOICE_TAG-$section")
            .semantics {
                role = Role.Button
                contentDescription = description
                if (busy && filled) stateDescription = sending
                onClick {
                    if (!on && mode != SlotMode.SendVoice) return@onClick false
                    when (mode) {
                        SlotMode.Mic -> act.voiceStart(section)
                        SlotMode.SendText -> sendText()
                        SlotMode.SendVoice -> act.voiceSend()
                    }
                    true
                }
            }
            .pointerInput(section) {
                awaitEachGesture {
                    val down = awaitFirstDown()
                    val startMode = mode
                    if (!on && startMode != SlotMode.SendVoice) return@awaitEachGesture
                    if (startMode != SlotMode.Mic) {
                        // A tap: Send (typed words, or the note recording).
                        val up = waitUp()
                        if (up) if (startMode == SlotMode.SendText) sendText() else act.voiceSend()
                        return@awaitEachGesture
                    }
                    if (!act.voiceStart(section)) return@awaitEachGesture
                    val pressedAt = down.uptimeMillis
                    holdingNow(true)
                    var slid = false
                    var releasedAt = pressedAt
                    while (true) {
                        val event = awaitPointerEvent()
                        val change = event.changes.firstOrNull { it.id == down.id } ?: break
                        val dx = change.position.x - down.position.x
                        slid = if (rtl) dx > CANCEL_SLIDE_PX else dx < -CANCEL_SLIDE_PX
                        if (!change.pressed) {
                            releasedAt = change.uptimeMillis
                            break
                        }
                    }
                    holdingNow(false)
                    when {
                        slid -> act.voiceCancel()

                        releasedAt - pressedAt >= HOLD_MS -> act.voiceSend()

                        // A tap: it goes on recording, with Cancel and Send.
                        else -> Unit
                    }
                }
            },
        contentAlignment = Alignment.Center
    ) {
        if (busy && filled) {
            // Sending: the arrow stays, dimmed, and the slot says so (no spinner on the v2 screens).
            Icon(EchoIcons.Send, null, Modifier.size(EchoTokens.Icon.md), tint = c.textOnAccent.copy(alpha = BUSY_ALPHA))
        } else {
            val tint = when {
                filled -> c.textOnAccent
                enabled -> c.textPrimary
                else -> c.textDisabled
            }
            Icon(icon, null, Modifier.size(EchoTokens.Icon.md), tint = tint)
        }
    }
}

private suspend fun androidx.compose.ui.input.pointer.AwaitPointerEventScope.waitUp(): Boolean {
    while (true) {
        val event = awaitPointerEvent()
        if (event.changes.all { !it.pressed }) return true
    }
}

private enum class SlotMode { Mic, SendText, SendVoice }

/** A hold this long sends the note when let go; shorter is a tap (it keeps recording). */
private const val HOLD_MS = 500L

/** How far to slide towards the start to cancel. */
private const val CANCEL_SLIDE_PX = 120f

/** One bubble: its icon, its name or words and what is known of it, and ⋯. */
@Composable
private fun Bubble(item: PrepItem, onMore: () -> Unit) {
    val c = EchoV2.colors
    val res = androidx.compose.ui.platform.LocalContext.current.resources
    val (title, meta) = PrepRules.bubbleLines(res, item)
    val look = PrepRules.lookOf(item)
    val failed = item.status == "failed"
    Surface(
        shape = RoundedCornerShape(EchoTokens.Component.cardRadius * 2),
        color = if (failed) c.dangerSoft else c.bgSubtle,
        modifier = Modifier.fillMaxWidth().testTag("$BUBBLE_TAG-${item.id}")
    ) {
        Row(
            Modifier.padding(start = EchoTokens.Space.s12, top = EchoTokens.Space.s8, bottom = EchoTokens.Space.s8),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            Icon(AssistantIcons.of(look), null, Modifier.size(EchoTokens.Icon.md), tint = if (failed) c.danger else c.textSecondary)
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
                Text(
                    title,
                    style = EchoV2.type.content(title, EchoV2.type.body),
                    color = c.textPrimary,
                    maxLines = if (look ==
                        PrepRules.Look.Text ||
                        look == PrepRules.Look.Voice
                    ) {
                        6
                    } else {
                        2
                    }
                )
                meta?.let {
                    Text(
                        it,
                        style = EchoV2.type.caption,
                        color = if (failed) c.danger else c.textSecondary,
                        modifier = if (item.status == "reading") Modifier.semantics { liveRegion = LiveRegionMode.Polite } else Modifier
                    )
                }
            }
            EchoIconButton(EchoIcons.More, stringResource(R.string.ca_item_menu, title.take(40)), onMore, tint = c.textSecondary)
        }
    }
}

/** A typed bubble or a voice note's words, changed in place: Cancel and Save. */
@Composable
private fun EditBubble(item: PrepItem, onCancel: () -> Unit, onSave: (String) -> Unit, busy: Boolean) {
    var draft by rememberSaveable(item.id) { mutableStateOf(item.text.orEmpty()) }
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        com.echoledger.mobile.ui.v2.components.EchoTextField(
            value = draft,
            onValueChange = { draft = it },
            label = stringResource(if (item.kind == "voice") R.string.ca_fix_words else R.string.ca_edit),
            singleLine = false,
            modifier = Modifier.fillMaxWidth()
        )
        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8, Alignment.End)) {
            EchoButton(stringResource(R.string.ca_cancel), onCancel, kind = EchoButtonKind.Quiet)
            EchoButton(stringResource(R.string.ca_save), { onSave(draft) }, enabled = draft.isNotBlank(), loading = busy)
        }
    }
}

/** ⋯ of a bubble: Edit (or Fix the words), Move to another box, Delete. */
@Composable
private fun BubbleMenu(
    item: PrepItem,
    boxes: List<BoxSpec>,
    onDismiss: () -> Unit,
    onEdit: () -> Unit,
    onMove: (String) -> Unit,
    onDelete: () -> Unit
) {
    val look = PrepRules.lookOf(item)
    val editable = (look == PrepRules.Look.Text || look == PrepRules.Look.Voice) && item.status != "reading"
    val others = boxes.filter { it.section != item.section }
    var moving by remember { mutableStateOf(false) }
    EchoBottomSheet(onDismiss = onDismiss, title = if (moving) stringResource(R.string.ca_move_to) else null) {
        if (moving) {
            others.forEach { box -> EchoSettingRow(stringResource(box.label), onClick = { onMove(box.section) }) }
        } else {
            if (editable) {
                EchoSettingRow(
                    stringResource(if (look == PrepRules.Look.Voice) R.string.ca_fix_words else R.string.ca_edit),
                    icon = EchoIcons.Rename,
                    onClick = onEdit
                )
            }
            if (others.isNotEmpty()) EchoSettingRow(stringResource(R.string.ca_move_to), icon = EchoIcons.Move, onClick = { moving = true })
            EchoSettingRow(stringResource(R.string.ca_delete), icon = EchoIcons.Delete, onClick = onDelete, warning = true)
        }
    }
}

/** Attach: a file (PDF, Word or text), a photo, the camera, or paste. */
@Composable
private fun AttachSheet(onDismiss: () -> Unit, onPick: (AttachHow) -> Unit, onPaste: () -> Unit) {
    EchoBottomSheet(onDismiss = onDismiss) {
        EchoSettingRow(
            stringResource(R.string.ca_attach_file),
            subtitle = stringResource(R.string.ca_attach_file_line),
            icon = AssistantIcons.File,
            onClick = { onPick(AttachHow.File) }
        )
        EchoSettingRow(stringResource(R.string.ca_attach_photo), icon = AssistantIcons.Photo, onClick = { onPick(AttachHow.Photo) })
        EchoSettingRow(stringResource(R.string.ca_attach_camera), icon = AssistantIcons.Camera, onClick = { onPick(AttachHow.Camera) })
        EchoSettingRow(stringResource(R.string.ca_paste), icon = AssistantIcons.Paste, onClick = onPaste)
        androidx.compose.foundation.layout.Spacer(Modifier.height(EchoTokens.Space.s8))
    }
}

const val BOX_TAG = "assistant-box"
const val ATTACH_TAG = "assistant-attach"
const val VOICE_TAG = "assistant-voice"
const val BUBBLE_TAG = "assistant-bubble"
const val RECORDING_TAG = "assistant-recording"

/** The send arrow while a note or words are being sent. */
private const val BUSY_ALPHA = 0.6f
