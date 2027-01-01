package com.echoledger.mobile.ui

import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.IntrinsicSize
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.Undo
import androidx.compose.material.icons.rounded.Call
import androidx.compose.material.icons.rounded.Close
import androidx.compose.material.icons.rounded.Edit
import androidx.compose.material.icons.rounded.FileUpload
import androidx.compose.material.icons.rounded.Mic
import androidx.compose.material.icons.rounded.Pause
import androidx.compose.material.icons.rounded.PlayArrow
import androidx.compose.material.icons.rounded.SportsEsports
import androidx.compose.material.icons.rounded.Tv
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.echoledger.mobile.core.DeviceCheck
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.privilege.AppCallCapture
import com.echoledger.mobile.privilege.Capabilities
import com.echoledger.mobile.recording.LiveRecording
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.ui.design.AlertDialog
import com.echoledger.mobile.ui.design.BannerKind
import com.echoledger.mobile.ui.design.ButtonKind
import com.echoledger.mobile.ui.design.CompactBarIcon
import com.echoledger.mobile.ui.design.DropdownMenu
import com.echoledger.mobile.ui.design.EchoButton
import com.echoledger.mobile.ui.design.EchoFilterChip
import com.echoledger.mobile.ui.design.EchoTopBar
import com.echoledger.mobile.ui.design.InlineBanner
import com.echoledger.mobile.ui.design.ModalBottomSheet
import com.echoledger.mobile.ui.design.SectionHeader
import com.echoledger.mobile.ui.design.SettingsRow
import com.echoledger.mobile.ui.design.SourceAppTile
import com.echoledger.mobile.ui.design.TextButton
import com.echoledger.mobile.ui.design.tabular
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/** What the Record screen shows: a voice note (record, import) or calls and meetings (auto-record, Keep/Discard). */
enum class RecordMode { VOICE, CALLS, GAME, WATCH }

/**
 * The Auto-record calls switch with its one line (on Record › Calls & meetings and, since v1.8.1 (bug P-016), at the
 * top of Settings › Calls & meetings): the same row in both places.
 */
@Composable
internal fun AutoRecordCallsRow(capabilities: Capabilities, settings: com.echoledger.mobile.data.AppSettings, onSetup: () -> Unit) {
    val context = androidx.compose.ui.platform.LocalContext.current
    SettingsRow(
        Icons.Rounded.Call,
        "Auto-record calls",
        summary = when {
            !capabilities.helperInBuild -> Capabilities.NOT_IN_THIS_BUILD

            !capabilities.callCaptureSupportedByOs -> "Needs Android 12 or newer"

            !capabilities.helperConnected -> "Enable call capture in Setup first"

            else -> androidx.compose.ui.res.stringResource(
                com.echoledger.mobile.calls.CallChoice.SETTING_WORDS.first {
                    it.first == com.echoledger.mobile.calls.CallChoice.setting(settings)
                }.third
            )
        },
        onClick = if (capabilities.helperConnected || !capabilities.helperInBuild) null else onSetup,
        trailing = {
            Switch(
                checked = settings.autoRecordArmed,
                enabled = capabilities.canCaptureCalls,
                modifier = Modifier.semantics { contentDescription = "Auto-record calls" },
                onCheckedChange = { on ->
                    context.startForegroundService(
                        RecordingService.intent(context, if (on) RecordingService.ACTION_ARM else RecordingService.ACTION_DISARM)
                    )
                }
            )
        }
    )
}

/**
 * The Record sheet (since v1.3), from the centre button: four modes in a 2×2 grid, each with a one-line status.
 * Game and Watch translate (Phase B) say whether they are on. Since v1.6 (tap audit): Record now on top starts at once,
 * so a voice note is two taps (a call going on is recorded on both sides).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun RecordSheet(
    capabilities: Capabilities,
    autoRecordOn: Boolean,
    onPick: (RecordMode) -> Unit,
    onDismiss: () -> Unit,
    liveTranslate: Boolean = true,
    readyChip: com.echoledger.mobile.core.ReadyChip = com.echoledger.mobile.core.ReadyChip.NONE,
    onReady: () -> Unit = {},
    /** Since v1.6: Live Translate not in the plan shows its badge; a tap opens the plans instead of the mode. */
    liveTranslateLock: com.echoledger.mobile.core.PlanState.Lock? = null,
    onLocked: (com.echoledger.mobile.core.PlanState.Lock) -> Unit = {},
    onRecordNow: (() -> Unit)? = null
) {
    ModalBottomSheet(onDismissRequest = onDismiss, containerColor = Brand.Surface) {
        Column(Modifier.fillMaxWidth().navigationBarsPadding().padding(horizontal = Space.screen).padding(bottom = Space.s5)) {
            Row(Modifier.fillMaxWidth().padding(bottom = Space.s4), verticalAlignment = Alignment.CenterVertically) {
                Text("New", style = LocalEchoType.current.titleM, color = Brand.Text, modifier = Modifier.weight(1f))
                ReadyChipView(readyChip, onReady)
            }
            if (onRecordNow != null) {
                EchoButton("Record now", onRecordNow, Modifier.fillMaxWidth())
                Text(
                    "A call going on is recorded on both sides, anything else as a voice note. Tap the centre button again to stop.",
                    style = LocalEchoType.current.labelM,
                    color = Brand.Muted,
                    modifier = Modifier.padding(top = Space.s1, bottom = Space.s4)
                )
            }
            val calls = when (capabilities.appCalls) {
                AppCallCapture.NOT_IN_THIS_BUILD -> "Calls: not in this version"
                AppCallCapture.NONE -> "Calls: needs Android 12"
                AppCallCapture.NEEDS_HELPER, AppCallCapture.VOICE_ONLY_NEEDS_HELPER -> "Calls: set up first"
                AppCallCapture.VOICE_ONLY -> "Calls: your voice only"
                AppCallCapture.BOTH_SIDES -> if (autoRecordOn) "Calls: auto-record on" else "Calls: ready"
            }
            Row(Modifier.height(IntrinsicSize.Min), horizontalArrangement = Arrangement.spacedBy(Space.s3)) {
                ModeTile(Icons.Rounded.Mic, "Voice & files", "Record or import", Modifier.weight(1f)) { onPick(RecordMode.VOICE) }
                ModeTile(Icons.Rounded.Call, "Calls & meetings", calls, Modifier.weight(1f)) { onPick(RecordMode.CALLS) }
            }
            // Since v1.5: a plan without Live Translate shows neither mode; since v1.6 they show with the plan's badge.
            if (!liveTranslate && liveTranslateLock != null) {
                Spacer(Modifier.height(Space.s3))
                Row(Modifier.height(IntrinsicSize.Min), horizontalArrangement = Arrangement.spacedBy(Space.s3)) {
                    ModeTile(Icons.Rounded.SportsEsports, "Game translate", liveTranslateLock.badge, Modifier.weight(1f)) {
                        onLocked(liveTranslateLock)
                    }
                    ModeTile(Icons.Rounded.Tv, "Watch translate", liveTranslateLock.badge, Modifier.weight(1f)) {
                        onLocked(liveTranslateLock)
                    }
                }
            }
            if (liveTranslate) Spacer(Modifier.height(Space.s3))
            if (liveTranslate) {
                Row(Modifier.height(IntrinsicSize.Min), horizontalArrangement = Arrangement.spacedBy(Space.s3)) {
                    val translating by com.echoledger.mobile.translate.LiveTranslateService.state.collectAsState()
                    // What Soniox said last time it refused ("Needs Soniox credit"), until a session runs again.
                    val blocked = com.echoledger.mobile.translate.TranslateStatus.blocked(androidx.compose.ui.platform.LocalContext.current)
                    ModeTile(
                        Icons.Rounded.SportsEsports,
                        "Game translate",
                        when {
                            translating == com.echoledger.mobile.translate.TranslateMode.GAME -> "Game: on"
                            blocked != null -> blocked
                            else -> "Game: off"
                        },
                        Modifier.weight(1f)
                    ) { onPick(RecordMode.GAME) }
                    ModeTile(
                        Icons.Rounded.Tv,
                        "Watch translate",
                        when {
                            translating == com.echoledger.mobile.translate.TranslateMode.WATCH -> "Watch: on"
                            blocked != null -> blocked
                            else -> "Watch: off"
                        },
                        Modifier.weight(1f)
                    ) { onPick(RecordMode.WATCH) }
                }
            }
        }
    }
}

@Composable
private fun ModeTile(icon: ImageVector, name: String, status: String, modifier: Modifier, enabled: Boolean = true, onClick: () -> Unit) {
    val c = LocalEchoColors.current
    val type = LocalEchoType.current
    // At least 112 dp (since 1.3.2: a flexible spacer stretched each tile to the whole sheet); since v1.8.1 (bug P-012) it
    // grows with large text so the status line is never cut off.
    Column(
        modifier
            .fillMaxHeight()
            .heightIn(min = 112.dp)
            .clip(RoundedCornerShape(Radius.md))
            .background(c.surface2)
            .clickable(enabled = enabled, role = Role.Button, onClick = onClick)
            .padding(horizontal = Space.s4, vertical = Space.s3),
        verticalArrangement = Arrangement.SpaceBetween
    ) {
        Box(
            // Neutral (since v1.7): the tiles no longer take the accent, so Wallpaper colours cannot tint them.
            Modifier.size(36.dp).clip(CircleShape).background(c.surface3),
            contentAlignment = Alignment.Center
        ) {
            Icon(icon, contentDescription = null, tint = if (enabled) c.text else c.textFaint, modifier = Modifier.size(20.dp))
        }
        Column {
            Text(name, style = type.bodyL, color = if (enabled) c.text else c.textMuted, maxLines = 1, overflow = TextOverflow.Ellipsis)
            Text(status, style = type.labelM, color = c.textMuted, maxLines = 2, overflow = TextOverflow.Ellipsis)
        }
    }
}

/**
 * Record (since v1.3). Voice: a live waveform, a large tabular timer, and discard · record or stop · pause, then the
 * live controls and transcript; Import file opens the system picker. Calls: auto-record and calls waiting for their choice.
 */
@Composable
fun RecordScreen(
    vm: MainViewModel,
    capabilities: Capabilities,
    onSetup: () -> Unit,
    mode: RecordMode = RecordMode.VOICE,
    onReviewWaiting: () -> Unit = {}
) {
    // Game and Watch translate have their own pages (Phase B).
    if (mode == RecordMode.GAME || mode == RecordMode.WATCH) {
        LiveTranslatePage(
            vm,
            if (mode ==
                RecordMode.GAME
            ) {
                com.echoledger.mobile.translate.TranslateMode.GAME
            } else {
                com.echoledger.mobile.translate.TranslateMode.WATCH
            },
            onSetup
        )
        return
    }
    val context = LocalContext.current
    val settings by vm.settings.collectAsState()
    val pending by vm.pending.collectAsState()
    val learn by vm.learn.collectAsState()
    val clients by vm.clients.collectAsState()
    val live by RecordingService.live.collectAsState()
    LaunchedEffect(Unit) { vm.reloadLocal() }
    val haptics = LocalHapticFeedback.current
    val type = LocalEchoType.current
    val waiting = pending.filter { it.state == "pending_decision" }
    // Import (since 1.4): pick one file or many, then one client and language for all of them in the sheet.
    var picked by remember { mutableStateOf<List<com.echoledger.mobile.share.FileImport.Picked>>(emptyList()) }
    var discardingHeld by remember { mutableStateOf<String?>(null) }
    var deletingFailed by remember { mutableStateOf<String?>(null) }
    val scope = rememberCoroutineScope()
    val import = rememberLauncherForActivityResult(ActivityResultContracts.OpenMultipleDocuments()) { uris ->
        if (uris.isNotEmpty()) scope.launch { picked = vm.describeFiles(uris) }
    }
    if (picked.isNotEmpty()) ImportSheet(vm, picked, onDone = { picked = emptyList() })
    Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(bottom = 96.dp)) {
        EchoTopBar(if (mode == RecordMode.CALLS && !live.active) "Calls & meetings" else "Voice note")
        // Since v1.5: a newer website build of the app (the Google Play build never shows this).
        UpdateBanner(vm, Modifier.padding(horizontal = Space.screen, vertical = Space.s1))
        // Since v1.5: a viewer opens what is shared with them and records nothing.
        if (settings.plan.viewer) {
            InlineBanner(PlanState.viewerText(settings.plan.workspace), Modifier.padding(horizontal = Space.screen, vertical = Space.s2))
            return@Column
        }
        if (mode == RecordMode.VOICE || live.active) {
            RecordStage(live) { action ->
                if (action == RecordingService.ACTION_TOGGLE) {
                    haptics.performHapticFeedback(if (live.active) HapticFeedbackType.ToggleOff else HapticFeedbackType.ToggleOn)
                    runCatching { context.startForegroundService(RecordingService.intent(context, action, from = "Record tab")) }
                } else {
                    recordingAction(context, action)
                }
            }
            Spacer(Modifier.height(Space.s3))
            if (live.active) {
                Box(Modifier.padding(horizontal = Space.screen)) { LiveRecordingCard(live, settings) }
            } else {
                // Since v1.5: a connected Bluetooth headset would record through its narrow-band microphone.
                val headset = remember(live.active) { com.echoledger.mobile.recording.BluetoothMic.connected(context) }
                if (headset) {
                    InlineBanner(
                        "A Bluetooth headset is connected. ${com.echoledger.mobile.recording.BluetoothMic.NOTE}.",
                        Modifier.padding(horizontal = Space.screen),
                        kind = BannerKind.Warning
                    )
                }
                Box(Modifier.fillMaxWidth(), contentAlignment = Alignment.Center) {
                    EchoButton("Import files", {
                        import.launch(arrayOf("audio/*", "video/*"))
                    }, kind = ButtonKind.Text, icon = Icons.Rounded.FileUpload)
                }
            }
        }
        if (mode == RecordMode.CALLS) {
            if (live.active) SectionHeader("Calls & meetings")
            AutoRecordCallsRow(capabilities, settings, onSetup)
            // Since v1.5: what a call records on this phone is said before any call, not found out after one.
            DeviceCheck.callLine(capabilities.appCalls)?.takeIf { capabilities.helperInBuild }?.let { line ->
                InlineBanner(line, Modifier.padding(horizontal = Space.screen, vertical = Space.s2), kind = BannerKind.Info)
            }
            if (!capabilities.helperConnected && capabilities.helperInBuild && capabilities.callCaptureSupportedByOs) {
                Box(Modifier.padding(horizontal = Space.screen)) { EchoButton("Open setup", onSetup, kind = ButtonKind.Secondary) }
            }
            // Calls waiting for a decision: one card, the list is one tap away (since 1.3.2).
            WaitingSummaryCard(waiting, onReview = onReviewWaiting)
            // The apps auto-record listens to, right under its switch (since 1.3.2).
            if (capabilities.helperInBuild) {
                Box(Modifier.padding(horizontal = Space.screen, vertical = Space.s2)) {
                    AutoRecordSection(vm, settings, phoneAppBlock = false)
                }
            }
        }
        // Since v1.5: recordings made under another account wait for it (core/Owner) instead of uploading here. Each says what it
        // says in the Library, with its app, its day and its length, and never whose it is.
        val held = pending.filter {
            it.state in setOf("queued", "uploading", "failed") && Owner.heldFor(it.owner, settings.account) != null
        }
        held.forEach { rec ->
            key(rec.id) {
                val about = listOf(SourceApp.from(rec.sourceApp).label, formatWhen(rec.startedAt), formatDuration(rec.durationMs))
                InlineBanner(
                    about.filter { it.isNotEmpty() }.joinToString(" · ") + "\n" + SOMEONE_ELSES,
                    Modifier.padding(horizontal = Space.screen, vertical = Space.s2),
                    kind = BannerKind.Info,
                    action = "Discard",
                    onAction = { discardingHeld = rec.id }
                )
            }
        }
        discardingHeld?.let { id ->
            AlertDialog(
                onDismissRequest = { discardingHeld = null },
                title = { Text("Discard this recording?") },
                text = { Text(SOMEONE_ELSES) },
                confirmButton = {
                    TextButton(onClick = {
                        discardingHeld = null
                        vm.decide(id, keep = false)
                    }) { Text("Discard", color = Brand.Danger) }
                },
                dismissButton = { TextButton(onClick = { discardingHeld = null }) { Text("Keep") } }
            )
        }
        val heldIds = held.map { it.id }.toSet()
        val queued = pending.filter { it.state in setOf("queued", "uploading") && it.id !in heldIds }
        if (queued.isNotEmpty()) {
            InlineBanner(
                "Uploading ${queued.size} recording(s)…" +
                    (queued.mapNotNull { it.lastError }.firstOrNull()?.let { " Will retry: $it" } ?: ""),
                Modifier.padding(horizontal = Space.screen, vertical = Space.s2),
                action = "Retry now",
                onAction = { vm.retryPending() }
            )
        }
        // Storage full (STO-C): kept on this phone, never deleted, and sent by itself once there's room.
        val storageHeld = pending.filter { it.state == com.echoledger.mobile.core.StorageRules.HELD }
        storageHeld.forEach { rec ->
            Column(
                Modifier.fillMaxWidth().padding(horizontal = Space.screen, vertical = Space.s1).clip(RoundedCornerShape(Radius.md))
                    .background(LocalEchoColors.current.surface2).padding(horizontal = Space.s4, vertical = Space.s3)
            ) {
                Text("${SourceApp.from(rec.sourceApp).label} · ${formatWhen(rec.startedAt)}", style = type.bodyL, color = Brand.Text)
                Text(com.echoledger.mobile.net.UploadWorker.STORAGE_FULL, style = type.labelM, color = Brand.Muted)
            }
        }
        val failedUploads = pending.filter { it.state == "failed" && it.id !in heldIds }
        if (failedUploads.isNotEmpty()) {
            SectionHeader("${failedUploads.size} recording(s) could not be uploaded")
            failedUploads.forEach { rec ->
                Column(
                    Modifier.fillMaxWidth().padding(horizontal = Space.screen, vertical = Space.s1).clip(RoundedCornerShape(Radius.md))
                        .background(LocalEchoColors.current.dangerSoft).padding(start = Space.s4, top = Space.s3, end = Space.s2)
                ) {
                    Text("${SourceApp.from(rec.sourceApp).label} · ${formatWhen(rec.startedAt)}", style = type.bodyL, color = Brand.Text)
                    rec.lastError?.let { Text(it, style = type.labelM, color = Brand.Muted) }
                    Row {
                        EchoButton("Retry", { vm.retryUpload(rec.id) }, kind = ButtonKind.Text)
                        // Since v1.8.1 (bug P-004): it deletes the only copy, so it says so and asks first.
                        EchoButton("Delete", { deletingFailed = rec.id }, kind = ButtonKind.Text)
                    }
                }
            }
        }
        deletingFailed?.let { id ->
            ConfirmDialog(DELETE_NOT_UPLOADED, "Delete", onConfirm = {
                deletingFailed = null
                vm.deleteNotUploaded(id)
            }, onDismiss = { deletingFailed = null })
        }
        if (mode == RecordMode.VOICE) {
            Text(
                "Voice notes are never recorded automatically — share them to EchoLedger from WhatsApp.",
                style = type.caption,
                color = Brand.Muted,
                modifier = Modifier.padding(Space.screen)
            )
        }
    }
}

/** The recording stage: status, a live waveform, a 48 sp tabular timer and the three controls. */
@Composable
internal fun RecordStage(live: LiveRecording, onAction: ((String) -> Unit)? = null) {
    val context = LocalContext.current
    val act: (String) -> Unit = onAction ?: { action -> recordingAction(context, action) }
    val c = LocalEchoColors.current
    val type = LocalEchoType.current
    val pill by RecordingService.pillState.collectAsState()
    val levels = remember { mutableStateListOf<Float>() }
    LaunchedEffect(live.elapsedMs, live.active) {
        if (!live.active) {
            levels.clear()
        } else if (!live.paused) {
            levels += maxOf(live.meLevel, live.clientLevel).coerceIn(0f, 1f)
            while (levels.size > 48) levels.removeAt(0)
        }
    }
    Column(Modifier.fillMaxWidth().padding(horizontal = Space.screen), horizontalAlignment = Alignment.CenterHorizontally) {
        Text(
            when {
                !live.active -> "Not recording"
                live.paused -> "Paused"
                else -> "Recording"
            },
            style = type.labelM,
            color = when {
                !live.active -> c.textMuted
                live.paused -> c.warning
                else -> c.danger
            }
        )
        Waveform(levels, live.active && !live.paused, Modifier.fillMaxWidth().height(72.dp).padding(vertical = Space.s2))
        Text(
            formatDuration(live.elapsedMs).ifEmpty { "0:00" },
            style = type.display.copy(fontSize = 48.sp, lineHeight = 56.sp).tabular(),
            color = c.text
        )
        Spacer(Modifier.height(Space.s5))
        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceEvenly, verticalAlignment = Alignment.Top) {
            if (live.active) {
                if (pill.discarding) {
                    StageButton(Icons.AutoMirrored.Rounded.Undo, "Undo", 48.dp, c.surface2, c.text) {
                        act(RecordingService.ACTION_UNDO_DISCARD)
                    }
                } else {
                    StageButton(Icons.Rounded.Close, "Discard", 48.dp, c.surface2, c.danger) {
                        act(RecordingService.ACTION_DISCARD_NOW)
                    }
                }
            } else {
                Spacer(Modifier.size(64.dp))
            }
            StageButton(
                if (live.active) null else Icons.Rounded.Mic,
                if (live.active) "Stop" else "Record",
                72.dp,
                if (live.active) c.dangerStrong else c.recordFill,
                Color.White
            ) { act(RecordingService.ACTION_TOGGLE) }
            if (live.active) {
                StageButton(
                    if (live.paused) Icons.Rounded.PlayArrow else Icons.Rounded.Pause,
                    if (live.paused) "Resume" else "Pause",
                    48.dp,
                    c.surface2,
                    c.text
                ) { act(if (live.paused) RecordingService.ACTION_RESUME else RecordingService.ACTION_PAUSE) }
            } else {
                Spacer(Modifier.size(64.dp))
            }
        }
    }
}

/** A round control with its word underneath; a null [icon] draws the stop square. */
@Composable
private fun StageButton(icon: ImageVector?, label: String, size: Dp, fill: Color, tint: Color, onClick: () -> Unit) {
    Column(
        horizontalAlignment = Alignment.CenterHorizontally,
        modifier = Modifier.clickable(role = Role.Button, onClick = onClick).padding(Space.s1)
    ) {
        Box(Modifier.size(size).clip(CircleShape).background(fill), contentAlignment = Alignment.Center) {
            if (icon == null) {
                Box(Modifier.size(size * 0.3f).clip(RoundedCornerShape(4.dp)).background(tint))
            } else {
                Icon(icon, contentDescription = null, tint = tint, modifier = Modifier.size(size * 0.42f))
            }
        }
        Spacer(Modifier.height(Space.s1))
        Text(label, style = LocalEchoType.current.labelM, color = Brand.Muted)
    }
}

/** The live waveform: 2 dp bars of the latest levels, newest on the right; a flat line before recording. */
@Composable
private fun Waveform(levels: List<Float>, running: Boolean, modifier: Modifier) {
    val bar = if (running) LocalEchoColors.current.danger else LocalEchoColors.current.borderStrong
    Canvas(modifier) {
        val count = 48
        val step = size.width / count
        val w = 2.dp.toPx()
        val mid = size.height / 2
        for (i in 0 until count) {
            val level = levels.getOrNull(levels.size - count + i) ?: 0f
            val h = maxOf(w, level * size.height)
            drawRoundRect(bar, Offset(i * step + (step - w) / 2, mid - h / 2), Size(w, h), CornerRadius(w / 2))
        }
    }
}

/**
 * A finished call waiting for its choice (since v1.3 look; the copy deck's words since 2.0.5): the call's title (typed
 * here, or "WhatsApp call · 2:05" left to the server), when it was, the client and the language, then Delete, Save
 * audio only and Transcribe (primary); an optional learning question underneath. The after-call card uses the same
 * words. One that somebody else made on this phone ([someoneElses]) says only that, with its app, its day and its length.
 */
@Composable
fun KeepDiscardCard(
    whenText: String?,
    title: String,
    app: SourceApp,
    language: String?,
    onLanguage: (String?) -> Unit,
    onKeep: (title: String?) -> Unit,
    onDiscard: () -> Unit,
    /** Save audio only: kept without a transcript (transcribed later from the Library if wanted). */
    onSaveAudio: (title: String?) -> Unit,
    question: String? = null,
    onAnswer: (Boolean) -> Unit = {},
    typedTitle: String? = null,
    onTitle: (String) -> Unit = {},
    clients: List<ClientDto> = emptyList(),
    clientId: String? = null,
    onClient: (String?) -> Unit = {},
    someoneElses: Boolean = false
) {
    val c = LocalEchoColors.current
    val type = LocalEchoType.current
    // What the person has typed here; null until then, and the field shows the title as it is, also one that comes a moment after
    // the page. Somebody else signs in while it is typed: nothing of it stays in the field.
    var changed by remember(someoneElses) { mutableStateOf<String?>(null) }
    val text = changed ?: typedTitle.orEmpty()
    val titleFocus = remember { FocusRequester() }
    // Kept when leaving without a decision; Keep itself always carries the words typed so far.
    LaunchedEffect(changed) {
        changed?.takeIf { it != typedTitle.orEmpty() && !someoneElses }?.let {
            delay(600)
            onTitle(it)
        }
    }
    Column(
        Modifier.fillMaxWidth().padding(
            horizontal = Space.screen,
            vertical = Space.s2
        ).clip(RoundedCornerShape(Radius.lg)).background(c.surface)
            .border(1.dp, c.border, RoundedCornerShape(Radius.lg)).padding(Space.s4),
        verticalArrangement = Arrangement.spacedBy(Space.s3)
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            SourceAppTile(app, size = 40.dp)
            Column(Modifier.padding(start = Space.s3).weight(1f)) {
                Box {
                    if (text.isEmpty()) Text(title, style = type.bodyL, color = c.text, maxLines = 1, overflow = TextOverflow.Ellipsis)
                    if (!someoneElses) {
                        BasicTextField(
                            value = text,
                            onValueChange = { changed = it.take(200) },
                            singleLine = true,
                            textStyle = type.bodyL.copy(color = c.text),
                            cursorBrush = SolidColor(c.accentText),
                            modifier = Modifier.fillMaxWidth().focusRequester(titleFocus).semantics { contentDescription = "Title" }
                        )
                    }
                }
                whenText?.let { Text(it, style = type.labelM, color = c.textMuted) }
            }
            // The title is typed in place; the pencil says so and puts the cursor there.
            if (!someoneElses) CompactBarIcon(Icons.Rounded.Edit, "Rename", { runCatching { titleFocus.requestFocus() } })
        }
        if (someoneElses) {
            Text(SOMEONE_ELSES, style = type.labelM, color = c.textMuted)
        } else {
            if (clients.isNotEmpty()) ClientChip(clients, clientId, onClient)
            LanguageChips(language, onLanguage)
        }
        // The three choices wrap onto a second row when they don't fit (a small phone, large text, Urdu).
        androidx.compose.foundation.layout.FlowRow(
            Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(Space.s2, Alignment.End),
            verticalArrangement = Arrangement.spacedBy(Space.s2)
        ) {
            val typed = { changed?.takeIf { it != typedTitle.orEmpty() && !someoneElses } }
            EchoButton(androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.cc_delete), onDiscard, kind = ButtonKind.Text)
            EchoButton(
                androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.cc_save_audio_only),
                { onSaveAudio(typed()) },
                kind = ButtonKind.Secondary
            )
            EchoButton(androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.cc_transcribe), { onKeep(typed()) })
        }
        question?.let { q ->
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(q, style = type.labelM, color = c.textMuted, modifier = Modifier.weight(1f))
                EchoButton("No", { onAnswer(false) }, kind = ButtonKind.Text)
                EchoButton("Yes", { onAnswer(true) }, kind = ButtonKind.Text)
            }
        }
    }
}

/** In the place of a recording's words when somebody else made it on this phone (the new design's words, v2_someone_elses). */
internal const val SOMEONE_ELSES = "This recording may have been made with another account. You can keep it or delete it."

/** "Project ▾" (or the project's name): picks the project a waiting call is filed under. */
@Composable
internal fun ClientChip(clients: List<ClientDto>, clientId: String?, onClient: (String?) -> Unit) {
    var open by remember { mutableStateOf(false) }
    val chosen = clients.firstOrNull { it.id == clientId }
    Box {
        EchoFilterChip(
            "${chosen?.name ?: "Project"} ▾",
            active = chosen != null,
            onClick = { open = true },
            modifier = Modifier.semantics { contentDescription = "Project: ${chosen?.name ?: "none"}" }
        )
        DropdownMenu(expanded = open, onDismissRequest = { open = false }) {
            DropdownMenuItem(text = { Text("No project") }, onClick = {
                open = false
                onClient(null)
            })
            clients.sortedBy { it.name.lowercase() }.forEach { client ->
                DropdownMenuItem(text = { Text(client.name) }, onClick = {
                    open = false
                    onClient(client.id)
                })
            }
        }
    }
}
