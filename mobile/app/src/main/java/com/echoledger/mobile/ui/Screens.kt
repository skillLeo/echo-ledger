@file:OptIn(ExperimentalLayoutApi::class)

package com.echoledger.mobile.ui

import android.Manifest
import android.content.ClipData
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.provider.Settings
import androidx.activity.compose.BackHandler
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.LibraryBooks
import androidx.compose.material.icons.automirrored.rounded.ArrowBack
import androidx.compose.material.icons.outlined.Checklist
import androidx.compose.material.icons.outlined.ContentCopy
import androidx.compose.material.icons.outlined.Delete
import androidx.compose.material.icons.outlined.DeleteOutline
import androidx.compose.material.icons.outlined.Notifications
import androidx.compose.material.icons.outlined.QrCodeScanner
import androidx.compose.material.icons.outlined.Refresh
import androidx.compose.material.icons.outlined.Schedule
import androidx.compose.material.icons.rounded.Cancel
import androidx.compose.material.icons.rounded.CheckCircle
import androidx.compose.material.icons.rounded.Close
import androidx.compose.material.icons.rounded.ContentCopy
import androidx.compose.material.icons.rounded.MoreVert
import androidx.compose.material.icons.rounded.RadioButtonUnchecked
import androidx.compose.material.icons.rounded.RemoveCircleOutline
import androidx.compose.material.icons.rounded.Search
import androidx.compose.material3.Badge
import androidx.compose.material3.BadgedBox
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.RadioButton
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.clip
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.platform.LocalClipboard
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.platform.toClipEntry
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.semantics.testTagsAsResourceId
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.core.app.ActivityCompat
import androidx.core.content.ContextCompat
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import com.echoledger.mobile.BuildConfig
import com.echoledger.mobile.calls.SkippedCalls
import com.echoledger.mobile.core.Bookmarks
import com.echoledger.mobile.core.DeviceCheck
import com.echoledger.mobile.core.ItemStatus
import com.echoledger.mobile.core.LibraryFilters
import com.echoledger.mobile.core.LibraryQuery
import com.echoledger.mobile.core.LibrarySort
import com.echoledger.mobile.core.Organise
import com.echoledger.mobile.core.PairingPayload
import com.echoledger.mobile.core.PhoneBrand
import com.echoledger.mobile.core.RecordingSteps
import com.echoledger.mobile.core.SmartView
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.core.SourceDevice
import com.echoledger.mobile.core.TranscriptText
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.SearchItemDto
import com.echoledger.mobile.data.SessionMarkerDto
import com.echoledger.mobile.data.TranscriptDto
import com.echoledger.mobile.data.TranscriptViewsDto
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.privilege.Capabilities
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.ui.design.AlertDialog
import com.echoledger.mobile.ui.design.BannerKind
import com.echoledger.mobile.ui.design.BarIcon
import com.echoledger.mobile.ui.design.ButtonKind
import com.echoledger.mobile.ui.design.DropdownMenu
import com.echoledger.mobile.ui.design.EchoButton
import com.echoledger.mobile.ui.design.EchoTopBar
import com.echoledger.mobile.ui.design.InlineBanner
import com.echoledger.mobile.ui.design.OutlinedTextField
import com.echoledger.mobile.ui.design.TextButton
import com.echoledger.mobile.ui.design.sharedElement
import com.echoledger.mobile.ui.design.tabular
import com.echoledger.mobile.ui.v2.library.FollowImprove
import com.echoledger.mobile.ui.v2.library.ImproveAnnouncer
import com.echoledger.mobile.ui.v2.library.ImproveTracker
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

@Composable
fun SessionScreen(
    vm: MainViewModel,
    item: LibraryItem,
    onBack: () -> Unit,
    startAtMs: Long? = null,
    onCaptureTest: () -> Unit = {},
    backToSource: Pair<String, () -> Unit>? = null,
    /** Opens a Settings page by its id (since 1.8.1-b: "Check your key" on a refused own key). */
    onOpenSettings: (String) -> Unit = {}
) {
    var transcript by remember { mutableStateOf<TranscriptDto?>(null) }
    var loaded by remember { mutableStateOf(false) }
    var loadFailed by remember { mutableStateOf(false) }
    var attempt by remember { mutableStateOf(0) }
    var playbackUrl by remember { mutableStateOf<String?>(null) }
    var sound by remember { mutableStateOf<com.echoledger.mobile.data.SoundKept?>(null) }
    // Why its details did not come; null: they did, or are on their way.
    var detailProblem by remember { mutableStateOf<String?>(null) }
    var bookmarks by remember { mutableStateOf<List<SessionMarkerDto>>(emptyList()) }
    var speakerNames by remember { mutableStateOf<Map<String, String>>(emptyMap()) }
    var pendingSeek by remember { mutableStateOf(startAtMs) }
    val scope = androidx.compose.runtime.rememberCoroutineScope()
    var shownTitle by remember(item.id) { mutableStateOf(item.title) }
    // U19: whether the title shown is one the person chose, and so theirs to edit in Rename.
    var shownIsOwn by remember(item.id) { mutableStateOf(ownTitle(item)) }
    var renamingTitle by remember { mutableStateOf(false) }
    if (renamingTitle) {
        RenameDialog(shownTitle.orEmpty(), own = shownIsOwn, onRename = { title ->
            renamingTitle = false
            scope.launch {
                if (vm.organise(item.id, title = title)) {
                    shownTitle = title.ifEmpty { null }
                    shownIsOwn = title.isNotEmpty()
                    // The server's own title after a clear, and where it came from, as the view-ready reading below.
                    vm.refreshQuietly().join()
                    vm.library.value.firstOrNull { it.id == item.id }?.let { fresh ->
                        if (fresh.title != null) shownTitle = fresh.title
                        shownIsOwn = ownTitle(fresh)
                    }
                }
            }
        }, onDismiss = { renamingTitle = false })
    }
    val clipboard = LocalClipboard.current
    val player = rememberRecordingPlayer(playbackUrl)
    // A playback link that ran out while the page was open: a new one, and playback goes on at the same spot.
    player.freshUrl = remember(item.id) { suspend { vm.playbackUrl(item.id) } }
    player.knownMs = item.durationMs ?: 0L
    // The newest version is shown first; the previous one (after Re-transcribe as) is one tap away.
    var version by remember(item.id) { mutableStateOf(TranscriptVersion.CURRENT) }
    // Improve (RTX-01), as on the new recording page: its line above the transcript says how far it is, no floating message;
    // once the page saw it done, the Library and the page read the better transcript.
    val latestItem by androidx.compose.runtime.rememberUpdatedState(item)
    val improver = remember(item.id) { ImproveTracker(vm, item.id) { latestItem.language } }
    FollowImprove(improver) {
        vm.refreshQuietly().join()
        loaded = false
        attempt++
    }
    // The recording's details are read once per load; switching the version reads only the other transcript.
    var detailFor by remember { mutableStateOf<Pair<String, Int>?>(null) }
    // Opening the page counts as opening the recording (the unopened dot goes away here and on the server).
    LaunchedEffect(item.id) { vm.markOpened(item) }
    // The final transcript's id and status are keys too, so the page loads it as soon as the server has it (since v1.6).
    LaunchedEffect(item.id, attempt, version, item.transcript?.finalTranscriptId, item.transcript?.finalStatus) {
        val previous = previousVersionId(item).takeIf { version == TranscriptVersion.PREVIOUS }
        val id = previous ?: item.transcript?.finalTranscriptId ?: item.transcript?.liveTranscriptId
        // Retry in the player's place: its words are loaded, only the details did not come.
        val keepsWords = loaded && detailFor != item.id to attempt && transcript?.id == id
        if (!keepsWords) transcript = id?.let { vm.transcript(it) }
        // Only a finished transcript that does not arrive is a load failure; otherwise its status says more.
        loadFailed = id != null && transcript == null && (previous != null || item.transcript?.finalStatus == "completed")
        loaded = true
        if (detailFor == item.id to attempt) return@LaunchedEffect
        detailFor = item.id to attempt
        val read = vm.readDetail(item.id)
        detailProblem = read.exceptionOrNull()?.let { com.echoledger.mobile.core.Problems.recording(it) }
        val detail = read.getOrNull()
        playbackUrl = detail?.playbackUrl
        sound = detail?.sound
        bookmarks = detail?.markers.orEmpty().sortedBy { it.atMs }
        speakerNames = detail?.speakerNames.orEmpty()
    }
    // Opened from a search match: play from that moment once the recording is ready.
    LaunchedEffect(player.ready, pendingSeek) {
        val target = pendingSeek
        if (player.ready && target != null) {
            player.seekTo(target)
            pendingSeek = null
        }
    }
    val t = transcript
    // Since v1.6 (P5.4): Upload · Transcribe · Improve while it is on its way; the page follows it by itself (the
    // Library's live refresh does not run while a recording is open).
    val steps = RecordingSteps.of(item, t.takeIf { version == TranscriptVersion.CURRENT })
    // A quick transcript (a backup engine wrote it) offers Improve; a running, finished or failed Improve says so (RTX-01).
    val improveLine = improver.line(
        t != null && t.backupEngine && t.kind == "final" && t.status == "completed" && version == TranscriptVersion.CURRENT,
        t?.id
    )
    // TalkBack hears its start and end (and a Cancel that worked) once, line drawn or not.
    ImproveAnnouncer(improveLine, improver)
    val following = steps?.working == true
    LaunchedEffect(item.id, following) {
        while (following) {
            delay(LIVE_PAGE_REFRESH_MS)
            vm.refreshQuietly()
            val shown = transcript
            if (version == TranscriptVersion.CURRENT && shown != null && shown.status in IN_PROGRESS) {
                vm.transcript(shown.id)?.let { transcript = it }
            }
        }
    }
    // Nothing was heard: no player, no sharing, no failure card; say what to do and offer delete in one tap.
    val noAudio = ItemStatus.of(item) == ItemStatus.NO_AUDIO || t?.errorCode == "no_audio"
    val segments = t?.segments.orEmpty()
    val speakerList = segments.map { it.speaker }
    // Highlight the segment under the playhead; binary search keeps this cheap for long calls.
    val activeIndex = if (player.playing || player.positionMs > 0) {
        segments.indexOfLast { it.startMs <= player.positionMs }
    } else {
        -1
    }
    // Show as (since v1.2): the Roman Urdu or English view of the transcript, once the server has written it. It belongs to
    // the words it was made of: another version, or a fix that was taken, begins without one, and what was asked for before
    // comes too late.
    var showAs by remember(item.id, t?.id) { mutableStateOf(ShowAs.ORIGINAL) }
    var views by remember(item.id, t?.id, segments) { mutableStateOf<TranscriptViewsDto?>(null) }
    LaunchedEffect(showAs, views?.status, t?.id) {
        val id = t?.id ?: return@LaunchedEffect
        // Asked again until it is written, then the lines swap to it.
        while (showAs != ShowAs.ORIGINAL && views?.status == "making") {
            delay(ShowAs.POLL_MS)
            views = vm.transcriptViews(id) ?: views
        }
    }
    // Once a view it waited for is written, the server gives an automatic Urdu-script title in Roman Urdu: read it again.
    var waitedForView by remember(item.id) { mutableStateOf(false) }
    LaunchedEffect(views?.status) {
        when (views?.status) {
            "making" -> waitedForView = true

            "ready" -> if (waitedForView) {
                waitedForView = false
                val before = shownTitle
                vm.refreshQuietly().join()
                val fresh = vm.library.value.firstOrNull { it.id == item.id }
                val now = fresh?.title
                if (now != null && shownTitle == before) {
                    shownTitle = now
                    shownIsOwn = ownTitle(fresh)
                }
            }
        }
    }
    // A view costs, so only a press orders it; otherwise the page looks whether it is made or on its way.
    fun chooseView(view: ShowAs, pressed: Boolean = true) {
        showAs = view
        val id = t?.id ?: return
        if (view == ShowAs.ORIGINAL || views?.status == "ready") return
        scope.launch {
            var state = vm.transcriptViews(id)
            if (pressed && (state == null || state.status == "none" || state.status == "failed")) {
                state = vm.makeTranscriptViews(id) ?: state
            }
            views = state
            if (state == null || (!pressed && state.status == "none")) showAs = ShowAs.ORIGINAL
        }
    }
    // The words have changed while a view is read: it is asked for again, and the lines show as they were said until then.
    LaunchedEffect(segments) { if (showAs != ShowAs.ORIGINAL && views == null) chooseView(showAs, pressed = false) }
    // Open in the default view (Roman Urdu for Urdu): at once when it is made, else as soon as it is (U19).
    LaunchedEffect(t?.id) { ShowAs.autoView(t?.views)?.let { chooseView(it, pressed = false) } }
    val shown = ShowAs.lines(segments, showAs, views)
    val appSettings by vm.settings.collectAsState()
    // Screen moments (since v1.5): what was on the shared screen, after the line it belongs to; asked only when there are some.
    var screens by remember(item.id) { mutableStateOf<List<com.echoledger.mobile.data.ScreenDto>>(emptyList()) }
    LaunchedEffect(item.id, item.screenCount) { if ((item.screenCount ?: 0) > 0) screens = vm.screens(item.id) }
    val screensAfter = remember(screens, segments) { com.echoledger.mobile.core.ScreenMoments.byLine(segments, screens) }
    var openScreen by remember { mutableStateOf<com.echoledger.mobile.data.ScreenDto?>(null) }

    // Unsure words go into the copy as "[?word]" (or the console's style); Copy for AI starts with the note (plan A4).
    fun copy(withTimestamps: Boolean, forAi: Boolean = false) {
        scope.launch {
            val text = TranscriptText.copied(
                segments,
                { i -> shown?.getOrNull(i) },
                withTimestamps,
                appSettings.unsureStyle,
                appSettings.unsureThreshold,
                appSettings.unsureNote,
                forAi,
                screens
            )
            clipboard.setClipEntry(ClipData.newPlainText("EchoLedger transcript", text).toClipEntry())
            vm.showMessage(
                when {
                    forAi -> "Copied for AI, with the note on unsure words"
                    withTimestamps -> "Copied with timestamps"
                    else -> "Copied"
                }
            )
        }
    }

    openScreen?.let { screen ->
        ScreenViewer(
            vm,
            screen,
            onPlay = if (player.ready) {
                {
                    player.seekTo(screen.atMs)
                    openScreen = null
                }
            } else {
                null
            },
            onDismiss = { openScreen = null }
        )
    }

    // The page (since v1.3): top bar (back, Copy, more), the title with its source, the transcript as the hero with
    // speaker blocks, the tools, and the player docked at the bottom.
    val c = LocalEchoColors.current
    val type = LocalEchoType.current
    var confirmDelete by remember { mutableStateOf(false) }
    var menuOpen by remember { mutableStateOf(false) }
    val clientList by vm.clients.collectAsState()
    val library by vm.library.collectAsState()
    val live = library.firstOrNull { it.id == item.id } ?: item
    val canCopy = t != null && t.status !in IN_PROGRESS && t.status != "failed" && segments.isNotEmpty()
    val listState = rememberLazyListState()
    // Find in transcript (since v1.3): matches in the view on screen; the current one is tinted and scrolled to.
    var finding by remember(item.id) { mutableStateOf(false) }
    var findQuery by remember(item.id) { mutableStateOf("") }
    var findAt by remember(item.id) { mutableStateOf(0) }
    val findHits = remember(findQuery, shown, segments) {
        TranscriptFind.matches(segments.mapIndexed { i, s -> shown?.getOrNull(i) ?: s.text }, findQuery)
    }
    val findLine = findHits.getOrNull(findAt.coerceIn(0, (findHits.size - 1).coerceAtLeast(0)))
    LaunchedEffect(findLine) {
        // The transcript lines come after the page head and the transcript head.
        if (findLine != null) listState.animateScrollToItem(findLine + 2)
    }
    var lineMenu by remember(item.id) { mutableStateOf<Int?>(null) }
    val haptics = LocalHapticFeedback.current
    val context = LocalContext.current
    // The title moves into the bar once the page head has scrolled away (a collapsing header).
    val scrolled by remember { derivedStateOf { listState.firstVisibleItemIndex > 0 } }
    Column(Modifier.fillMaxSize()) {
        EchoTopBar(
            if (scrolled) shownTitle ?: "Untitled" else "",
            large = false,
            navigation = { BarIcon(Icons.AutoMirrored.Rounded.ArrowBack, "Back", onBack, tint = c.text) },
            actions = {
                if (canCopy && !finding) BarIcon(Icons.Rounded.Search, "Find in transcript", { finding = true })
                if (canCopy) BarIcon(Icons.Rounded.ContentCopy, "Copy", { copy(withTimestamps = false) })
                Box {
                    BarIcon(Icons.Rounded.MoreVert, "More", { menuOpen = true })
                    DropdownMenu(expanded = menuOpen, onDismissRequest = { menuOpen = false }) {
                        fun pick(action: () -> Unit) {
                            menuOpen = false
                            action()
                        }
                        // A voice note shared from another app (since v1.5): back to that app, while Back goes to the Library.
                        backToSource?.let { (label, go) -> DropdownMenuItem(text = { Text("Back to $label") }, onClick = { pick(go) }) }
                        if (canCopy) {
                            DropdownMenuItem(text = {
                                Text("Copy for AI")
                            }, onClick = { pick { copy(withTimestamps = false, forAi = true) } })
                        }
                        DropdownMenuItem(text = { Text(if (live.pinned) "Unpin" else "Pin") }, onClick = {
                            pick { scope.launch { vm.organise(item.id, pinned = !live.pinned) } }
                        })
                        DropdownMenuItem(text = { Text(if (live.keep) "Stop keeping" else "Keep forever") }, onClick = {
                            pick { scope.launch { vm.organise(item.id, keep = !live.keep) } }
                        })
                        if (playbackUrl != null && !noAudio) {
                            DropdownMenuItem(text = { Text(if (player.skipSilence) "Play silences" else "Skip silences") }, onClick = {
                                pick { player.changeSkipSilence(!player.skipSilence) }
                            })
                        }
                        DropdownMenuItem(text = { Text("Delete", color = c.danger) }, onClick = { pick { confirmDelete = true } })
                    }
                }
            }
        )
        if (confirmDelete) {
            ConfirmDialog(
                text = androidx.compose.ui.res.stringResource(
                    com.echoledger.mobile.R.string.trash_delete_confirm,
                    com.echoledger.mobile.ui.v2.library.keepWords(
                        androidx.compose.ui.platform.LocalContext.current.resources,
                        appSettings.trashKeepHours
                    )
                ),
                confirmLabel = "Delete",
                onConfirm = {
                    confirmDelete = false
                    scope.launch {
                        vm.delete(item)
                        onBack()
                    }
                },
                onDismiss = { confirmDelete = false }
            )
        }
        if (finding && canCopy) {
            FindBar(
                findQuery,
                {
                    findQuery = it
                    findAt = 0
                },
                current = findAt,
                total = findHits.size,
                onStep = { step -> if (findHits.isNotEmpty()) findAt = Math.floorMod(findAt + step, findHits.size) },
                onClose = {
                    finding = false
                    findQuery = ""
                }
            )
        }
        LazyColumn(Modifier.weight(1f), state = listState, contentPadding = PaddingValues(bottom = Space.s5)) {
            item(key = "head") {
                Column(Modifier.padding(horizontal = Space.screen)) {
                    // Tap the title to rename the recording (since 1.4); the new name shows at once.
                    Text(
                        shownTitle ?: "Untitled",
                        style = type.titleL,
                        color = c.text,
                        modifier = Modifier.sharedElement("title-${item.id}")
                            .clickable(onClickLabel = "Rename") { renamingTitle = true }
                    )
                    Row(verticalAlignment = Alignment.CenterVertically, modifier = Modifier.padding(top = Space.s2)) {
                        val app = SourceApp.from(item.sourceApp)
                        val device = SourceDevice.from(item.sourceDevice)
                        Box(Modifier.sharedElement("tile-${item.id}")) { com.echoledger.mobile.ui.design.SourceAppTile(app, size = 20.dp) }
                        Spacer(Modifier.width(Space.s2))
                        Text(item.sourceAppLabel ?: app.label, style = type.labelM, color = c.textMuted)
                        Text("  ·  ", style = type.labelM, color = c.textFaint)
                        Icon(device.icon(), contentDescription = null, tint = c.textMuted, modifier = Modifier.size(14.dp))
                        Spacer(Modifier.width(Space.s1))
                        Text(item.sourceDeviceLabel ?: device.label, style = type.labelM, color = c.textMuted)
                    }
                    Text(
                        listOf(formatWhen(item.startedAt), formatDuration(item.durationMs), item.client?.name)
                            .filter { !it.isNullOrBlank() }
                            .joinToString(" · "),
                        style = type.labelM.tabular(),
                        color = c.textMuted,
                        modifier = Modifier.padding(top = Space.s1)
                    )
                    if (bookmarks.isNotEmpty()) {
                        Row(
                            Modifier.padding(top = Space.s3).horizontalScroll(rememberScrollState()),
                            horizontalArrangement = Arrangement.spacedBy(Space.s2)
                        ) {
                            bookmarks.forEach { b ->
                                com.echoledger.mobile.ui.design.EchoFilterChip(
                                    listOfNotNull(formatDuration(b.atMs), b.tag).joinToString(" "),
                                    active = false,
                                    onClick = { if (player.ready) player.seekTo(b.atMs) },
                                    enabled = playbackUrl != null
                                )
                            }
                        }
                    }
                    Spacer(Modifier.height(Space.s4))
                }
            }
            if (noAudio) {
                item(key = "no-audio") {
                    SectionCard(Modifier.padding(horizontal = Space.screen)) {
                        Text("No audio", style = type.bodyL, color = c.textMuted)
                        Text(
                            "Nothing was heard in this recording, so there is nothing to play or transcribe. " +
                                "Run the capture test to find out why, then delete it.",
                            style = type.bodyM,
                            color = c.textMuted
                        )
                        // P-115: when both don't fit, Delete goes under Run capture test, never cut.
                        FlowRow(
                            horizontalArrangement = Arrangement.spacedBy(Space.s2),
                            verticalArrangement = Arrangement.spacedBy(Space.s2)
                        ) {
                            EchoButton("Run capture test", onCaptureTest)
                            // Since v1.8.1 (bug P-007): the same question as the ⋮ menu's Delete.
                            EchoButton("Delete", { confirmDelete = true }, kind = ButtonKind.Secondary)
                        }
                    }
                }
            }
            when {
                noAudio -> Unit

                !loaded -> item(key = "loading") {
                    Row(Modifier.padding(horizontal = Space.screen), verticalAlignment = Alignment.CenterVertically) {
                        com.echoledger.mobile.ui.design.Spinner(16.dp)
                        Spacer(Modifier.width(Space.s2))
                        Text("Loading transcript…", style = type.bodyM, color = c.textMuted)
                    }
                }

                t == null && loadFailed -> item(key = "load-failed") {
                    InlineBanner(
                        "Couldn't load the transcript. Check the connection and try again.",
                        Modifier.padding(horizontal = Space.screen),
                        kind = BannerKind.Error,
                        action = "Retry",
                        onAction = {
                            loaded = false
                            attempt++
                        }
                    )
                }

                t == null && steps != null && steps.working -> item(key = "progress") {
                    RecordingStepsBlock(item.id, steps, { vm.notifyWhenReady(item.id) }, Modifier.padding(horizontal = Space.screen))
                }

                t == null -> item(key = "no-transcript") {
                    val status = item.transcript?.finalStatus
                    Text(
                        when (status) {
                            null -> "No transcript for this recording."
                            "failed" -> "Transcription failed."
                            else -> TranscriptText.transcribing(item.transcript?.finalProgress)
                        },
                        style = type.bodyM,
                        color = c.textMuted,
                        modifier = Modifier.padding(horizontal = Space.screen)
                    )
                }

                // One compact row with the action (since v1.3): the server starts again with the best engine.
                t.status == "failed" -> item(key = "failed") {
                    val retryScope = rememberCoroutineScope()
                    var retrying by remember { mutableStateOf(false) }
                    // A refused own key (1.8.1-b): first "Check your key"; once a key was saved after the failure,
                    // Retry, so "then try again" can be done right here.
                    val keySaved by vm.settings.collectAsState()
                    val checkKey = t.errorCode == "own_key_rejected" && !KeyRetry.newerKey(keySaved.ownKeySavedAt, item.updatedAt)
                    InlineBanner(
                        "Transcription failed. ${failureText(t)}",
                        Modifier.padding(horizontal = Space.screen),
                        kind = BannerKind.Error,
                        action = when {
                            checkKey -> "Check your key"
                            t.errorCode in NO_RETRY -> null
                            retrying -> "Retrying…"
                            else -> "Retry"
                        },
                        onAction = {
                            if (checkKey) {
                                onOpenSettings(TRANSCRIPTION_KEY_PAGE)
                            } else if (!retrying) {
                                retrying = true
                                retryScope.launch {
                                    // Started: the Library and the page read it again, so the failure gives way to the steps.
                                    if (vm.retranscribe(item.id, item.language)) {
                                        vm.refreshQuietly().join()
                                        loaded = false
                                        attempt++
                                    }
                                    retrying = false
                                }
                            }
                        }
                    )
                }

                t.status in IN_PROGRESS && steps != null && steps.working -> item(key = "progress") {
                    RecordingStepsBlock(item.id, steps, { vm.notifyWhenReady(item.id) }, Modifier.padding(horizontal = Space.screen))
                }

                t.status in IN_PROGRESS -> item(key = "progress") {
                    Row(Modifier.padding(horizontal = Space.screen), verticalAlignment = Alignment.CenterVertically) {
                        com.echoledger.mobile.ui.design.Spinner(16.dp)
                        Spacer(Modifier.width(Space.s2))
                        Text(
                            // Since v1.5 Urdu waits for its best engine when it is busy, instead of a weaker one.
                            TranscriptText.waitingForEngine(t) ?: TranscriptText.transcribing(t.progress ?: item.transcript?.finalProgress),
                            style = type.bodyM,
                            color = c.textMuted
                        )
                    }
                }

                segments.isEmpty() -> item(key = "empty") {
                    Text(
                        "The transcript is empty: no speech was detected.",
                        style = type.bodyM,
                        color = c.textMuted,
                        modifier = Modifier.padding(horizontal = Space.screen)
                    )
                }

                else -> {
                    // Since v1.6 (P5.4): the transcript can be read while its views are written; U19: until the default
                    // view (Roman Urdu) is on screen.
                    if (steps != null && steps.onlyImproving && shown == null) {
                        item(key = "improving") {
                            ImprovingBar(steps, Modifier.padding(horizontal = Space.screen).padding(bottom = Space.s3))
                        }
                    }
                    // U19: the default view could not be made: say so, with Try again (which asks for it again).
                    val viewStage = com.echoledger.mobile.core.RowProgress.of(live)
                    if (viewStage?.step == com.echoledger.mobile.core.RowProgress.Step.VIEW_FAILED && views?.status != "making" &&
                        shown == null
                    ) {
                        item(key = "convert-failed") {
                            InlineBanner(
                                com.echoledger.mobile.core.RowProgress.convertFailedWords(
                                    live.transcript?.views?.default.orEmpty(),
                                    tryAgain = false
                                ),
                                Modifier.padding(horizontal = Space.screen).padding(bottom = Space.s3),
                                kind = BannerKind.Warning,
                                action = "Try again",
                                onAction = { chooseView(ShowAs.of(live.transcript?.views?.default)) }
                            )
                        }
                    } else if (views?.status == "making" && shown == null && showAs != ShowAs.ORIGINAL &&
                        !(steps != null && steps.onlyImproving)
                    ) {
                        item(key = "converting") {
                            Row(
                                Modifier.padding(horizontal = Space.screen).padding(bottom = Space.s3),
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(Space.s2)
                            ) {
                                com.echoledger.mobile.ui.design.Spinner(14.dp)
                                val own = views?.progress?.get(showAs.key)?.takeIf {
                                    it.total > 0
                                }?.let { (it.done * 100 / it.total).coerceIn(0, 100) }
                                Text(
                                    com.echoledger.mobile.core.RowProgress.convertingWords(showAs.key, own),
                                    style = type.bodyM,
                                    color = c.textMuted
                                )
                            }
                        }
                    }
                    // Since v1.5 a backup engine may write a quick transcript; Improve makes a better one in the recording's own
                    // language (RTX-01: never the language the quick run came back in), and its line follows it.
                    if (improveLine != null) {
                        item(key = "improve") {
                            ClassicImproveLine(
                                improveLine,
                                improver,
                                item.language,
                                Modifier.padding(horizontal = Space.screen).padding(bottom = Space.s3)
                            )
                        }
                    }
                    // Suggested fixes (since 1.4): likely mishearings, changed only when accepted, and only in the version that
                    // the recording shows.
                    if (t.suggestions.isNotEmpty() && version == TranscriptVersion.CURRENT) {
                        item(key = "suggestions") {
                            Box(Modifier.padding(horizontal = Space.screen).padding(bottom = Space.s3)) {
                                SuggestedFixes(t.suggestions, segments, onSeek = { pendingSeek = it }) { id, accept ->
                                    scope.launch {
                                        val now = when (val came = vm.decideSuggestion(t.id, id, accept)) {
                                            is ApiClient.EditedLine.Saved -> came.transcript
                                            is ApiClient.EditedLine.Newer -> came.now
                                            null -> return@launch
                                        }
                                        // The page may show another version by now: that one stays.
                                        if (transcript?.id == t.id) transcript = now
                                    }
                                }
                            }
                        }
                    }
                    item(key = "transcript-head") {
                        Column(
                            Modifier
                                .semantics { testTagsAsResourceId = true }
                                .testTag(TRANSCRIPT_TAG)
                                .padding(horizontal = Space.screen),
                            verticalArrangement = Arrangement.spacedBy(Space.s3)
                        ) {
                            val available = t.views?.available.orEmpty()
                            // Since v1.6: views not in the plan show its badge; a tap opens the plans.
                            val viewsLock = appSettings.plan.lockFor("views")
                            if (t.kind == "final" && t.status == "completed" && viewsLock != null) {
                                var upgrade by remember { mutableStateOf(false) }
                                Row(
                                    verticalAlignment = Alignment.CenterVertically,
                                    horizontalArrangement = Arrangement.spacedBy(Space.s2)
                                ) {
                                    Text(
                                        "Roman Urdu and English",
                                        color = LocalEchoColors.current.textMuted,
                                        style = LocalEchoType.current.labelM
                                    )
                                    PlanBadge(viewsLock, onClick = { upgrade = true })
                                }
                                if (upgrade) UpgradeSheet(vm, appSettings.plan, viewsLock) { upgrade = false }
                            } else if (t.kind == "final" && t.status == "completed" && available.isNotEmpty()) {
                                ShowAsRow(available, showAs, views) { chooseView(it) }
                            }
                            FlowRow(
                                horizontalArrangement = Arrangement.spacedBy(Space.s2),
                                verticalArrangement = Arrangement.spacedBy(Space.s2)
                            ) {
                                EchoButton("Copy text", {
                                    copy(withTimestamps = false)
                                }, kind = ButtonKind.Secondary, icon = Icons.Rounded.ContentCopy)
                                EchoButton("Copy with timestamps", { copy(withTimestamps = true) }, kind = ButtonKind.Secondary)
                            }
                            EchoButton("Copy for AI (marks unsure words)", {
                                copy(withTimestamps = false, forAi = true)
                            }, kind = ButtonKind.Text, maxLines = 2)
                            // A finished transcript needs no label (RTX-01 removed "Final transcript"), as on the new page.
                            if (t.kind != "final") {
                                Text("Live captions (final pending)", style = type.labelM, color = c.textMuted)
                            }
                        }
                    }
                    itemsIndexed(segments, key = { i, _ -> "s-$i" }, contentType = { _, _ -> "line" }) { index, s ->
                        val active = index == activeIndex
                        val newTurn = !continuesTurn(speakerList, index)
                        val name = speakerName(speakerNames, s.speaker).let { if (it == "Me") "You" else it }
                        val lineText = shown?.getOrNull(index) ?: s.text
                        Column(
                            Modifier
                                .fillMaxWidth()
                                .padding(horizontal = Space.s2)
                                .clip(RoundedCornerShape(Radius.field))
                                .background(
                                    when {
                                        finding && index == findLine -> c.warningFill.copy(alpha = if (c.isDark) 0.18f else 0.24f)
                                        active -> c.accentSoft
                                        else -> androidx.compose.ui.graphics.Color.Transparent
                                    }
                                )
                                .combinedClickable(
                                    onClick = { if (player.ready) player.seekTo(s.startMs) },
                                    onLongClick = {
                                        haptics.performHapticFeedback(HapticFeedbackType.LongPress)
                                        lineMenu = index
                                    },
                                    onLongClickLabel = "Line actions"
                                )
                                .padding(horizontal = Space.s2, vertical = Space.s1)
                        ) {
                            // Long-press a line (since v1.3): copy it, share it, or play from it.
                            DropdownMenu(expanded = lineMenu == index, onDismissRequest = { lineMenu = null }) {
                                DropdownMenuItem(text = { Text("Copy line") }, onClick = {
                                    lineMenu = null
                                    scope.launch {
                                        clipboard.setClipEntry(ClipData.newPlainText("EchoLedger line", "$name: $lineText").toClipEntry())
                                        vm.showMessage("Line copied")
                                    }
                                })
                                DropdownMenuItem(text = { Text("Share line") }, onClick = {
                                    lineMenu = null
                                    val send = Intent(
                                        Intent.ACTION_SEND
                                    ).setType("text/plain").putExtra(Intent.EXTRA_TEXT, "$name: $lineText")
                                    context.startActivity(Intent.createChooser(send, "Share line"))
                                })
                                if (player.ready) {
                                    DropdownMenuItem(text = { Text("Play from here") }, onClick = {
                                        lineMenu = null
                                        player.seekTo(s.startMs)
                                    })
                                }
                            }
                            if (newTurn) {
                                Row(
                                    verticalAlignment = Alignment.CenterVertically,
                                    modifier = Modifier.padding(top = Space.s3, bottom = Space.s1)
                                ) {
                                    com.echoledger.mobile.ui.design.Avatar(name, size = 28.dp)
                                    Spacer(Modifier.width(Space.s2))
                                    Text(
                                        name,
                                        style = type.labelM.copy(fontWeight = FontWeight.SemiBold),
                                        color = if (s.channel ==
                                            2
                                        ) {
                                            c.client
                                        } else {
                                            c.me
                                        }
                                    )
                                    Spacer(Modifier.width(Space.s2))
                                    Text(TranscriptText.stamp(s.startMs), style = type.caption.tabular(), color = c.textFaint)
                                }
                            }
                            val spoken = if (active && s.words.isNotEmpty()) s.words.indexOfLast { it.startMs <= player.positionMs } else -1
                            val lineLanguage = when (showAs) {
                                ShowAs.ORIGINAL -> t.language
                                ShowAs.URDU -> "ur"
                                ShowAs.ARABIC -> "ar"
                                else -> "en"
                            }
                            Box(Modifier.padding(start = 36.dp)) {
                                TranscriptLine(
                                    s,
                                    spoken,
                                    enabled = player.ready,
                                    override = shown?.getOrNull(index),
                                    language = lineLanguage,
                                    keptOriginal = shown != null && index in views?.kept?.get(showAs.key).orEmpty(),
                                    onAgain = { player.listenAgain(s.startMs, s.endMs) }
                                ) {
                                    player.seekTo(it)
                                }
                            }
                        }
                        screensAfter[index]?.forEach { screen -> ScreenMomentRow(vm, screen) { openScreen = screen } }
                    }
                }
            }
            // Call notes (since 1.4): for a recording filed under a project, written after its transcript; only when the
            // plan has AI notes (since v1.5: off by default, the connector is the main AI path).
            if (item.client != null && t?.status == "completed" && appSettings.plan.aiNotes) {
                item(key = "call-notes") {
                    Box(Modifier.padding(horizontal = Space.screen).padding(top = Space.s5)) {
                        CallNotesSection(vm, item.id, onSeek = { pendingSeek = it })
                    }
                }
            } else if (item.client != null && t?.status == "completed") {
                // Since v1.6.2: shown locked with its badge rather than left out.
                item(key = "call-notes-locked") {
                    LockedFeature(
                        vm,
                        appSettings.plan,
                        "ai_notes",
                        "Call notes",
                        Modifier.padding(horizontal = Space.screen).padding(top = Space.s5)
                    )
                }
            }
            // The tools come after the transcript: reading it is the main job of this page.
            if (!noAudio) {
                item(key = "tools") {
                    Column(
                        Modifier.padding(horizontal = Space.screen).padding(top = Space.s5),
                        verticalArrangement = Arrangement.spacedBy(Space.s3)
                    ) {
                        ExportShareRow(
                            vm,
                            item.id,
                            t?.id?.takeIf { t.status == "completed" && t.kind == "final" },
                            hasAudio = playbackUrl != null,
                            view = showAs.key.takeIf { shown != null }
                        )
                        if (item.transcript?.finalStatus != null) {
                            RetranscribeRow(item, version, onVersion = { version = it }, onRetranscribe = { improver.start(it, null) })
                        }
                    }
                }
            }
            item(key = "organise") {
                Box(Modifier.padding(horizontal = Space.screen).padding(top = Space.s3)) {
                    OrganiseSection(
                        live,
                        Organise.folders(library, clientList),
                        Organise.labels(library),
                        onPin = { scope.launch { vm.organise(item.id, pinned = it) } },
                        onMove = { id -> scope.launch { vm.organise(item.id, clientId = id, clearClient = id == null) } },
                        onCreateClient = { name -> scope.launch { vm.createClient(name)?.let { vm.organise(item.id, clientId = it.id) } } },
                        onLabels = { scope.launch { vm.organise(item.id, labels = it) } },
                        onKeep = { scope.launch { vm.organise(item.id, keep = it) } }
                    )
                }
            }
        }
        when {
            noAudio -> Unit

            playbackUrl != null -> RecordingPlayer(player)

            // Of a recording somebody sent it is said why there is nothing to play, and when only its words came, why.
            library.none { it.id == item.id } -> {
                sound?.let { NothingToPlay(com.echoledger.mobile.core.Problems.noSound(it)) }
                detailProblem?.takeIf { t != null }?.let { problem ->
                    NothingToPlay(problem, onRetry = {
                        detailProblem = null
                        attempt++
                    })
                }
            }
        }
    }
}

@Composable
fun SetupScreen(vm: MainViewModel, capabilities: Capabilities, onBack: () -> Unit, onRecheck: () -> Unit) {
    val context = LocalContext.current
    val clipboard = LocalClipboard.current
    val scope = androidx.compose.runtime.rememberCoroutineScope()
    val helper by vm.helper.collectAsState()
    val settings by vm.settings.collectAsState()
    val micLauncher = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { onRecheck() }
    val notifLauncher = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { onRecheck() }
    Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(16.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            IconButton(onClick = onBack) { Icon(Icons.AutoMirrored.Rounded.ArrowBack, contentDescription = "Back") }
            Text("Setup", fontSize = 24.sp, fontWeight = FontWeight.Bold)
        }
        SectionCard {
            Text("1 · Permissions", fontWeight = FontWeight.SemiBold)
            StepRow("Microphone", capabilities.micPermission) { micLauncher.launch(Manifest.permission.RECORD_AUDIO) }
            if (Build.VERSION.SDK_INT >=
                33
            ) {
                StepRow("Notifications (Stop / Keep / Discard actions)", capabilities.notificationPermission) {
                    notifLauncher.launch(Manifest.permission.POST_NOTIFICATIONS)
                }
            }
            StepRow(
                "Display over other apps (optional)",
                capabilities.overlayPermission,
                detail = "For EchoLedger's floating windows: the recording controls, captions, the after-call card and Live Translate."
            ) {
                context.startActivity(Intent(Settings.ACTION_MANAGE_OVERLAY_PERMISSION, Uri.parse("package:${context.packageName}")))
            }
        }
        SectionCard {
            Text("2 · Call capture", fontWeight = FontWeight.SemiBold)
            if (!capabilities.helperInBuild) {
                Text(
                    "${Capabilities.NOT_IN_THIS_BUILD} Audio files can still be shared to EchoLedger.",
                    color = Brand.Muted,
                    fontSize = 13.sp
                )
            } else if (!capabilities.callCaptureSupportedByOs) {
                Text(DeviceCheck.callLine(capabilities.appCalls).orEmpty(), color = Brand.Muted, fontSize = 13.sp)
            } else {
                // Since v1.5: below Android 14 the helper records your voice only, and the phone says so first.
                if (capabilities.sdkInt < Capabilities.MIN_CALL_CAPTURE_SDK) {
                    Text(DeviceCheck.callLine(capabilities.appCalls).orEmpty(), color = Brand.Warning, fontSize = 13.sp)
                }
                Text(SetupText.helper(helper), color = if (helper.connected) Brand.Success else Brand.Muted, fontSize = 13.sp)
                if (helper.connected && helper.stale) {
                    Text(
                        "The running helper belongs to an older version of the app, so call recording fixes do not reach it. " +
                            "Restart it: Connect via Shizuku again, or run the command below again (or restart the phone).",
                        color = Brand.Warning,
                        fontSize = 13.sp
                    )
                }
                CaptureTestCard(vm, farSide = capabilities.sdkInt >= Capabilities.MIN_CALL_CAPTURE_SDK)
                val problem by com.echoledger.mobile.recording.CaptureProblems.last.collectAsState()
                LaunchedEffect(Unit) { com.echoledger.mobile.recording.CaptureProblems.load(context) }
                problem?.let {
                    Text(SetupText.problem(it.message, formatWhen(it.at.toString())), color = Brand.Danger, fontSize = 12.sp)
                }
                // Since v1.5: the paths differ per phone maker.
                val brand = PhoneBrand.of(Build.MANUFACTURER, Build.BRAND)
                Text("First, on ${brand.label}:", fontSize = 13.sp, fontWeight = FontWeight.SemiBold)
                brand.developerSteps.forEach { Text(it, color = Brand.Muted, fontSize = 13.sp) }
                Text(
                    "Option A — Shizuku (recommended): install Shizuku, start it with Wireless debugging (one-time 6-digit pairing), then:",
                    fontSize = 13.sp
                )
                OutlinedButton(onClick = { vm.connectShizuku() }) { Text("Connect via Shizuku") }
                Text("Option B — computer with ADB: enable USB or Wireless debugging and run once after every reboot:", fontSize = 13.sp)
                Text(vm.adbCommand(), fontSize = 11.sp, color = Brand.Cyan, modifier = Modifier.background(Brand.SurfaceAlt).padding(8.dp))
                TextButton(onClick = {
                    scope.launch { clipboard.setClipEntry(ClipData.newPlainText("adb", vm.adbCommand()).toClipEntry()) }
                }) { Text("Copy command") }
                Text(
                    "Keep Wireless/USB debugging enabled. After a reboot, re-start Shizuku (or run the command again); the 6-digit code is not needed again.",
                    color = Brand.Muted,
                    fontSize = 12.sp
                )
            }
        }
        SectionCard {
            Text("3 · Keep EchoLedger alive", fontWeight = FontWeight.SemiBold)
            BrandStepsCard(PhoneBrand.of(Build.MANUFACTURER, Build.BRAND))
        }
        SectionCard {
            Text("4 · Consent", fontWeight = FontWeight.SemiBold)
            Text(
                "Recording laws differ by country. Tell the people in your meeting that you are recording where the law requires it. A recording notification is always shown.",
                color = Brand.Muted,
                fontSize = 13.sp
            )
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text("I understand", modifier = Modifier.weight(1f))
                Switch(
                    checked = settings.consentAcknowledged,
                    modifier = Modifier.semantics {
                        contentDescription = "I understand"
                    },
                    onCheckedChange = { v ->
                        vm.updateSettings { it.copy(consentAcknowledged = v) }
                    }
                )
            }
        }
    }
}

@Composable
private fun StepRow(title: String, done: Boolean, detail: String? = null, onFix: () -> Unit) {
    Row(verticalAlignment = Alignment.CenterVertically) {
        Icon(
            if (done) Icons.Rounded.CheckCircle else Icons.Rounded.RadioButtonUnchecked,
            contentDescription = null,
            tint = if (done) Brand.Success else Brand.Muted,
            modifier = Modifier.size(18.dp)
        )
        Spacer(Modifier.width(8.dp))
        Column(Modifier.weight(1f).semantics(mergeDescendants = true) { stateDescription = if (done) "Done" else "Needed" }) {
            Text(title, color = if (done) Brand.Success else Brand.Text, fontSize = 14.sp)
            detail?.let { Text(it, color = Brand.Muted, fontSize = 12.sp) }
        }
        if (!done) TextButton(onClick = onFix) { Text("Allow") }
    }
}

/** A short yes/no question before an action that cannot be undone (A6.M4). */
@Composable
internal fun ConfirmDialog(text: String, confirmLabel: String, onConfirm: () -> Unit, onDismiss: () -> Unit) {
    AlertDialog(
        onDismissRequest = onDismiss,
        text = { Text(text) },
        confirmButton = { TextButton(onClick = onConfirm) { Text(confirmLabel, color = Brand.Danger) } },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Cancel") } }
    )
}

/**
 * After a call (since v1.5): keep automatically (a small "Saved · Undo") or ask with the ✓ / ✕ chip, and which calls
 * are skipped quietly (shorter than the setting; unanswered and silent calls always are).
 */
@Composable
private fun ChoiceRow(selected: Boolean, label: String, help: String?, enabled: Boolean = true, onClick: () -> Unit) {
    // A 48 dp row a finger can hit (P-031): the radio and words are drawn as before, centred in it.
    Row(
        Modifier.fillMaxWidth()
            .heightIn(min = 48.dp)
            .selectable(selected = selected, enabled = enabled, role = Role.RadioButton, onClick = onClick),
        verticalAlignment = Alignment.CenterVertically
    ) {
        RadioButton(selected = selected, onClick = null, enabled = enabled)
        Column(Modifier.padding(start = 8.dp)) {
            Text(label)
            if (help != null) Text(help, color = Brand.Muted, fontSize = 12.sp)
        }
    }
}

@Composable
internal fun DecisionTimeoutSection(vm: MainViewModel, settings: AppSettings) {
    // After each call and When to ask (since 2.0.5, the call-choice plan): the deck's words.
    SectionCard {
        Text(androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.cc_setting_title), fontWeight = FontWeight.SemiBold)
        val current = com.echoledger.mobile.calls.CallChoice.setting(settings)
        Column(Modifier.selectableGroup()) {
            com.echoledger.mobile.calls.CallChoice.SETTING_WORDS.forEach { (value, label, help) ->
                ChoiceRow(current == value, androidx.compose.ui.res.stringResource(label), androidx.compose.ui.res.stringResource(help)) {
                    vm.updateSettings { it.copy(afterEachCall = value) }
                }
            }
        }
    }
    SectionCard {
        Text(androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.cc_when_title), fontWeight = FontWeight.SemiBold)
        val asking = com.echoledger.mobile.calls.CallChoice.setting(settings) == com.echoledger.mobile.calls.CallChoice.ASK
        val current = com.echoledger.mobile.calls.CallChoice.whenToAsk(settings)
        Column(Modifier.selectableGroup()) {
            com.echoledger.mobile.calls.CallChoice.WHEN_WORDS.forEach { (value, label) ->
                ChoiceRow(current == value, androidx.compose.ui.res.stringResource(label), null, enabled = asking) {
                    vm.updateSettings { it.copy(whenToAsk = value) }
                }
            }
        }
    }
    SectionCard {
        Text("Skip calls shorter than", fontWeight = FontWeight.SemiBold)
        Text(
            "Calls that were not answered, or where nobody spoke, are always skipped. Skipped calls can be restored from Activity for 24 hours.",
            color = Brand.Muted,
            fontSize = 12.sp
        )
        Column(Modifier.selectableGroup()) {
            SkippedCalls.SHORTER_THAN_CHOICES.forEach { seconds ->
                Row(
                    Modifier.fillMaxWidth()
                        .heightIn(min = 48.dp)
                        .selectable(
                            selected = settings.skipCallsShorterThanS == seconds,
                            role = Role.RadioButton,
                            onClick = { vm.updateSettings { it.copy(skipCallsShorterThanS = seconds) } }
                        ),
                    verticalAlignment = Alignment.CenterVertically
                ) {
                    RadioButton(selected = settings.skipCallsShorterThanS == seconds, onClick = null)
                    val label =
                        SkippedCalls.shorterThanLabel(seconds) + if (seconds == SkippedCalls.DEFAULT_SHORTER_THAN_S) " (default)" else ""
                    Text(label, modifier = Modifier.padding(start = 8.dp))
                }
            }
        }
    }
    SectionCard {
        Text("Undecided calls", fontWeight = FontWeight.SemiBold)
        Text("Keep automatically, so a call you forgot is never lost", color = Brand.Muted, fontSize = 12.sp)
        Column(Modifier.selectableGroup()) {
            com.echoledger.mobile.calls.UndecidedKeepWorker.CHOICES.forEach { (hours, label) ->
                Row(
                    Modifier.fillMaxWidth()
                        .heightIn(min = 48.dp)
                        .selectable(
                            selected = settings.undecidedKeepHours == hours,
                            role = Role.RadioButton,
                            onClick = { vm.updateSettings { it.copy(undecidedKeepHours = hours) } }
                        ),
                    verticalAlignment = Alignment.CenterVertically
                ) {
                    RadioButton(selected = settings.undecidedKeepHours == hours, onClick = null)
                    Text(label, modifier = Modifier.padding(start = 8.dp))
                }
            }
        }
    }
}

/**
 * The App lock group, always visible. When the phone has no screen lock the switch is disabled and the reason and a
 * shortcut to the security settings are shown. Switching the lock on takes one successful unlock, so nobody can lock
 * themselves out with a screen lock they cannot answer; switching it off takes the same, so nobody else at the open app can.
 */
@Composable
internal fun AppLockSection(vm: MainViewModel, settings: AppSettings) {
    val context = LocalContext.current
    var recheck by remember { mutableIntStateOf(0) }
    // A screen lock set in the system settings counts as soon as the user comes back.
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { recheck++ }
    val availability = remember(recheck) { lockAvailability(context) }
    val prompter = LocalUnlockPrompter.current ?: rememberUnlockPrompter()
    val available = availability.method != Method.None
    val on = settings.appLockEnabled && available
    val unlockFirst = rememberUnlockFirst(prompter, lockIsOn = on)
    SectionCard {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text("App lock", fontWeight = FontWeight.SemiBold)
                Text("Ask for your fingerprint, face or screen lock when EchoLedger opens.", color = Brand.Muted, fontSize = 12.sp)
            }
            Switch(
                checked = on,
                enabled = available && prompter != null,
                onCheckedChange = { wanted -> unlockFirst { vm.updateSettings { it.copy(appLockEnabled = wanted) } } }
            )
        }
        if (!available) {
            availability.reason?.let { Text(it, color = Brand.Warning, fontSize = 12.sp) }
            TextButton(onClick = { runCatching { context.startActivity(Intent(Settings.ACTION_SECURITY_SETTINGS)) } }) {
                Text("Open security settings")
            }
        }
        if (on) {
            Text("Lock after", color = Brand.Muted, fontSize = 12.sp)
            val lockAfter = LockAfter.normalize(settings.lockAfterMs)
            Column(Modifier.selectableGroup()) {
                LockAfter.choices.forEach { (ms, label) ->
                    Row(
                        Modifier.fillMaxWidth()
                            .heightIn(min = 48.dp)
                            .selectable(
                                selected = lockAfter == ms,
                                role = Role.RadioButton,
                                onClick = { vm.updateSettings { it.copy(lockAfterMs = ms) } }
                            ),
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        RadioButton(selected = lockAfter == ms, onClick = null)
                        Text(label, modifier = Modifier.padding(start = 8.dp))
                    }
                }
            }
            // Hiding the app's content in screenshots and Recents is Privacy & data's Block screenshots now (2.0.5).
        }
        // Since v1.6 (Phase 1C I4): the widget can name recordings by their app only. With the lock on it shows none.
        if (!on) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Column(Modifier.weight(1f)) {
                    Text("Hide recording titles on the widget")
                    Text(
                        "The home-screen widget then says \"WhatsApp call\" or \"Voice note\". With App lock on it shows no recordings.",
                        color = Brand.Muted,
                        fontSize = 12.sp
                    )
                }
                Switch(
                    checked = settings.widgetHideTitles,
                    onCheckedChange = { v -> vm.setWidgetHideTitles(v) },
                    modifier = Modifier.semantics { contentDescription = "Hide recording titles on the widget" }
                )
            }
        }
    }
}

fun Context.capabilities(helperConnected: Boolean): Capabilities = Capabilities(
    sdkInt = Build.VERSION.SDK_INT,
    helperConnected = helperConnected,
    micPermission = checkSelfPermission(Manifest.permission.RECORD_AUDIO) == android.content.pm.PackageManager.PERMISSION_GRANTED,
    notificationPermission =
        Build.VERSION.SDK_INT < 33 ||
            checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) == android.content.pm.PackageManager.PERMISSION_GRANTED,
    overlayPermission = Settings.canDrawOverlays(this),
    helperInBuild = BuildConfig.CAPTURE_HELPER
)

/** Final transcript states that are still being worked on: never shown as an empty transcript (A6.M5). */
private const val LIVE_PAGE_REFRESH_MS = 5_000L

private val IN_PROGRESS = setOf("pending", "submitted", "processing", "awaiting_device")

/**
 * Why a transcript failed, in the phone's own plain words per `error_code` (contract 1.8.1-a: apps may ignore `error`),
 * never an engine's or vendor's name; only the Free plan's key step names Groq, which the person must act on.
 */
internal fun failureText(t: TranscriptDto): String = when (t.errorCode) {
    "no_audio" -> "No audio was captured in this recording. Check Setup → Call capture (the helper must be running) and record again."

    "budget_exceeded" -> "This month's transcription limit is reached."

    "provider_unreachable" -> "The transcription service could not be reached. Tap Retry in a while."

    "provider_rejected" -> "The transcription service could not transcribe this recording. Tap Retry, or choose another language."

    "provider_not_configured" -> "Transcription is not set up on the server yet. Ask your admin."

    "provider_timeout" -> "Transcription took too long and was stopped. Tap Retry."

    "interrupted" -> "Transcription was interrupted. Tap Retry."

    "recording_missing" -> "The audio did not fully reach the server, or it is no longer stored."

    // Since v1.6: a plan without included transcription uses the person's own free Groq key.
    "needs_transcription_key" ->
        "This plan transcribes with your own free Groq key. Add it in Settings › Transcription key, then tap Retry."

    // Since 1.8.1-b (P-076): the person's own key was refused; the page's "Check your key" opens it.
    "own_key_rejected" -> "Groq did not accept your key. Check it in Transcription key, then try again."

    // Since 2.0.0-bv: the console's Turn off now stopped transcription for a while; Retry once it is back on.
    "turned_off" -> "Transcription is turned off for now. Your audio is safe: try again later."

    else -> "The transcript could not be made. Tap Retry."
}

/** Failed transcripts a Retry cannot help (since 1.8.1-b): nothing was heard, or the audio is not on the server. */
internal val NO_RETRY = setOf("no_audio", "recording_missing")

/**
 * Setup's call capture line and last problem in plain words (since v1.8.1, bug P-020). The helper's source and user id
 * and its own words about a problem go only into Copy diagnostics.
 */
internal object SetupText {
    const val ON = "Call capture is on."
    const val NOT_ON = "Not enabled yet."

    fun helper(state: com.echoledger.mobile.privilege.HelperConnection.State): String {
        val error = state.error
        return when {
            state.connected -> ON

            error == null -> NOT_ON

            error.startsWith("Capture helper stopped") ->
                "Call capture stopped: the phone restarted, or Wireless debugging is off. Turn it on again below."

            error.startsWith("Shizuku") -> "Shizuku stopped. Start Shizuku again, then tap Connect via Shizuku."

            else -> "Call capture is off. Turn it on again below."
        }
    }

    /**
     * "Test the other side"'s result: the phone's own reasons as they are, the helper's (an AudioRecord error, "sink: …")
     * as one plain sentence; the capture log keeps them all.
     */
    fun farSide(result: String): String {
        val why = result.removePrefix("fail: ")
        return when {
            result.startsWith("ok") -> "Works: the other side of calls can be recorded."
            why.startsWith("the helper is not running") || why.startsWith("hearing the other side needs Android") -> "Did not work: $why"
            why == "silent" -> "Did not work: the test sound was not heard. Turn the volume up and try again."
            else -> "Did not work: the other side could not be heard. Copy diagnostics in Help has the details."
        }
    }

    fun problem(message: String, at: String): String = "Last capture problem ($at): ${com.echoledger.mobile.recording.CaptureProblems.plain(
        message
    )} Copy diagnostics in Help has the details."
}

/** When a refused own key's banner offers Retry (since 1.8.1-b): a key saved on this phone after the failure. */
internal object KeyRetry {
    /** Whether [keySavedAt] is after [failedAt] (the recording's last change, when its transcript failed). */
    fun newerKey(keySavedAt: String?, failedAt: String?): Boolean {
        val saved = keySavedAt?.let { runCatching { java.time.Instant.parse(it) }.getOrNull() } ?: return false
        val failed = failedAt?.let { runCatching { java.time.OffsetDateTime.parse(it).toInstant() }.getOrNull() } ?: return true
        return saved.isAfter(failed)
    }
}

/** The Settings page of the Free plan's own key ([SettingsIndex] id), opened by "Check your key". */
internal const val TRANSCRIPTION_KEY_PAGE = "key"

/** Setup → Call capture: the guided test and "Copy diagnostics". */
@Composable
private fun CaptureTestCard(vm: MainViewModel, farSide: Boolean = true) {
    val clipboard = LocalClipboard.current
    val scope = androidx.compose.runtime.rememberCoroutineScope()
    val testing by vm.captureTesting.collectAsState()
    val result by vm.captureTest.collectAsState()
    var left by remember { mutableStateOf(0) }
    LaunchedEffect(testing) {
        left = com.echoledger.mobile.recording.CaptureTest.SECONDS
        while (testing && left > 0) {
            kotlinx.coroutines.delay(1_000)
            left--
        }
    }
    Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
        // P-116: when both don't fit, Copy diagnostics goes under Test call capture, never broken inside a word.
        FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp), itemVerticalAlignment = Alignment.CenterVertically) {
            Button(onClick = { vm.runCaptureTest() }, enabled = !testing) {
                // As wide as its widest label, so Copy diagnostics never moves when a test starts or ends (P-116).
                Box(contentAlignment = Alignment.Center) {
                    listOf("Test call capture", "Testing… ${com.echoledger.mobile.recording.CaptureTest.SECONDS} s").forEach { widest ->
                        Text(widest, Modifier.alpha(0f).clearAndSetSemantics {})
                    }
                    Text(if (testing) "Testing… $left s" else "Test call capture")
                }
            }
            TextButton(onClick = {
                scope.launch { clipboard.setClipEntry(ClipData.newPlainText("diagnostics", vm.captureDiagnostics()).toClipEntry()) }
            }) { Text("Copy diagnostics") }
        }
        // Since v1.3: proves the other side's path without a call (a soft beep played as a call and heard back).
        val farTest by vm.farSideTest.collectAsState()
        if (farSide) {
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
                OutlinedButton(onClick = { vm.runFarSideTest() }, enabled = farTest != "running") { Text("Test the other side") }
                farTest?.takeIf { it != "running" }?.let {
                    Text(
                        SetupText.farSide(it),
                        color = if (it.startsWith("ok")) Brand.Success else Brand.Danger,
                        fontSize = 12.sp,
                        modifier = Modifier.weight(1f)
                    )
                }
            }
        }
        if (testing) {
            Text("Speak for a few seconds. For the other side, run the test during a WhatsApp call.", color = Brand.Muted, fontSize = 12.sp)
        }
        result?.let { r ->
            val colour = when (r.verdict) {
                com.echoledger.mobile.recording.CaptureTest.Verdict.READY -> Brand.Success
                com.echoledger.mobile.recording.CaptureTest.Verdict.PARTLY -> Brand.Warning
                com.echoledger.mobile.recording.CaptureTest.Verdict.NOT_READY -> Brand.Danger
            }
            Text(r.headline, color = colour, fontWeight = FontWeight.SemiBold, fontSize = 14.sp)
            r.stages.forEach { stage ->
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
                    Icon(
                        when (stage.ok) {
                            true -> Icons.Rounded.CheckCircle
                            false -> Icons.Rounded.Cancel
                            null -> Icons.Rounded.RemoveCircleOutline
                        },
                        contentDescription = when (stage.ok) {
                            true -> "Works"
                            false -> "Does not work"
                            null -> "Not checked"
                        },
                        tint = when (stage.ok) {
                            true -> Brand.Success
                            false -> Brand.Danger
                            null -> Brand.Muted
                        },
                        modifier = Modifier.size(16.dp)
                    )
                    Text("${stage.title}: ${stage.detail}", fontSize = 13.sp)
                }
            }
            r.fix?.let { Text("What to do: $it", fontSize = 13.sp) }
        }
    }
}
