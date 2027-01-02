package com.echoledger.mobile.ui.v2.library

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.structuralEqualityPolicy
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.testTagsAsResourceId
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.text.style.TextOverflow
import androidx.lifecycle.viewModelScope
import com.echoledger.mobile.R
import com.echoledger.mobile.core.LineEdit
import com.echoledger.mobile.core.Speakers
import com.echoledger.mobile.core.TranscriptText
import com.echoledger.mobile.core.UnsavedLine
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.ScreenDto
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptDto
import com.echoledger.mobile.data.TranscriptViewsDto
import com.echoledger.mobile.data.ViewCheckDto
import com.echoledger.mobile.ui.LocalListenAgain
import com.echoledger.mobile.ui.LocalPeopleNames
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.RecordingPlayerState
import com.echoledger.mobile.ui.ShowAs
import com.echoledger.mobile.ui.TranscriptVersion
import com.echoledger.mobile.ui.printHtml
import com.echoledger.mobile.ui.rememberRecordingPlayer
import com.echoledger.mobile.ui.shareFile
import com.echoledger.mobile.ui.v2.components.EchoActionItem
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoEmptyState
import com.echoledger.mobile.ui.v2.components.EchoErrorState
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoMiniPlayer
import com.echoledger.mobile.ui.v2.components.EchoPlayerLabels
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.components.EchoStatus
import com.echoledger.mobile.ui.v2.components.EchoStatusKind
import com.echoledger.mobile.ui.v2.components.EchoTabs
import com.echoledger.mobile.ui.v2.components.EchoToastState
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.components.EchoTranscriptLine
import com.echoledger.mobile.ui.v2.components.formatClock
import com.echoledger.mobile.ui.v2.components.liftsToasts
import com.echoledger.mobile.ui.v2.components.startAlign
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.V2Text
import com.echoledger.mobile.ui.v2.shell.v2Text
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.util.AppClock
import kotlin.math.abs
import kotlinx.coroutines.launch

/** The transcript as the page shows it: loading, none yet, failed (with the server's plain sentence), or the lines. */
sealed interface TranscriptState {
    data object Loading : TranscriptState
    data object None : TranscriptState
    data object Unreachable : TranscriptState

    /** Failed, with its error code: the page words it in the phone's own words ([failureWords]), never the server's. */
    data class Failed(val errorCode: String?) : TranscriptState
    data class Lines(val segments: List<SegmentDto>) : TranscriptState
}

/** "You" and "Other side" for the call channels; any other speaker keeps its name. */
fun speakerName(speaker: String, text: V2Text): String = when (speaker) {
    Speakers.ME -> text.me
    Speakers.CLIENT -> text.client
    Speakers.SPEAKER -> text.speaker
    else -> speaker
}

fun transcriptState(item: LibraryItem, loaded: TranscriptDto?, tried: Boolean): TranscriptState {
    val summary = item.transcript ?: return TranscriptState.None
    if (summary.finalTranscriptId == null) return TranscriptState.None
    if (loaded == null) return if (tried) TranscriptState.Unreachable else TranscriptState.Loading
    return when {
        loaded.status == "failed" -> TranscriptState.Failed(loaded.errorCode)
        loaded.segments.isEmpty() -> TranscriptState.None
        else -> TranscriptState.Lines(loaded.segments)
    }
}

/**
 * A recording on the v2 components (behind `ui_v2.library`): the title (tap to rename), source and time, the action row
 * Share · Copy · ⋮, the tabs, then the transcript with speakers, or its designed empty, loading and error states, and the
 * player as one row at the bottom of the page. The
 * ⋮ menu has Rename, Move to project, Labels, Pin, Keep forever, Change language & re-transcribe, Skip silence (also
 * in the player's 1× menu), Export ▸ and Delete (asked, then Undo). Its logic is classic's recording page's ([RecordingPage]).
 * [startAtMs]: opened from a search match, it plays from there once ready; [backToSource]: a voice note shared from
 * another app goes back there.
 */
@Composable
fun V2RecordingScreen(
    vm: MainViewModel,
    item: LibraryItem,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    startAtMs: Long? = null,
    backToSource: Pair<String, () -> Unit>? = null,
    /** Opens on the Ask tab once it is there (a row's Ask about this recording). */
    startOnAsk: Boolean = false,
    /** No audio's Run capture test. */
    onCaptureTest: () -> Unit = {},
    /** Opens a Settings page by its id ("Check your key" opens the Transcription key page). */
    onOpenSettings: (String) -> Unit = {},
    /** Share's "Send a summary" (md_page); null while the switch is off. */
    onSummary: (() -> Unit)? = null
) {
    val text = v2Text
    val page = rememberRecordingPage(vm, item, startAtMs)
    // TalkBack hears an Improve start and end (and a Cancel that worked) once, on any tab, line drawn or not, and while a
    // screen is open over the page too.
    ImproveAnnouncer(improveLine(page), page.improver)
    var viewing by remember(item.id) { mutableStateOf<Int?>(null) }
    val segments = page.transcript?.segments.orEmpty()
    val library by vm.library.collectAsState()
    val toasts = LocalEchoToasts.current
    val scope = rememberCoroutineScope()
    val deletedWords = stringResource(R.string.v2_screens_deleted)
    // A picture whose signed link ran out while the page was open is loaded again from its new link.
    CompositionLocalProvider(
        LocalScreenPictures provides { link -> vm.screenImage(link) { page.freshScreenLink(link) } },
        LocalListenAgain provides { line -> page.player.listenAgain(line.startMs, line.endMs) }
    ) {
        viewing?.let { start ->
            V2ScreenViewer(
                // P-145: the speakers as the transcript names them (the server's names first, then You / Other side).
                moments = remember(page.screens, segments, text, page.speakerNames) {
                    ScreenAssets.moments(page.screens, segments) { speakerLabel(it, page.speakerNames, text) }
                },
                startIndex = start,
                onPlayFrom = if (page.playbackUrl != null && !page.noAudio) {
                    { at ->
                        page.playFrom(at)
                        viewing = null
                    }
                } else {
                    null
                },
                onClose = { viewing = null },
                modifier = modifier,
                transcriptReady = page.transcript != null,
                // Only the recording's owner deletes its screens, as the server allows.
                onDelete = if (library.any { it.id == item.id }) {
                    { screen ->
                        scope.launch {
                            if (vm.deleteScreen(item.id, screen.id)) {
                                viewing = null
                                page.screens = vm.screens(item.id).sortedBy { it.atMs }
                                toasts.show(deletedWords.format(screen.index))
                            }
                        }
                    }
                } else {
                    null
                }
            )
            return@CompositionLocalProvider
        }
        V2RecordingPage(
            vm,
            page,
            text,
            { viewing = it },
            onBack,
            modifier,
            backToSource,
            onCaptureTest,
            onOpenSettings,
            startOnAsk,
            onSummary
        )
    }
}

/** The sheet or dialog open above the page. */
private enum class RecordingSheet { Menu, Share, Rename, Move, Labels, Retranscribe, Improve, Versions, Delete }

/** A line's menu, with the transcript it was opened in: Improve can end while it is open. */
private class MenuOf(val line: LineUi, val transcript: TranscriptDto, val shown: List<String?>?, val checks: Map<Int, List<ViewCheckDto>>)

/** Edit line's sheet: [line] as it was opened, and the words typed in it that wait ([unsaved], their id; null while none do). */
@Stable
private class OpenLine(val line: LineEdit, unsaved: Long?) {
    var unsaved by mutableStateOf(unsaved)
}

/** Only a finished transcript can be edited. */
private fun isEditable(transcript: TranscriptDto) = transcript.kind == "final" && transcript.status == "completed"

@Composable
private fun V2RecordingPage(
    vm: MainViewModel,
    page: RecordingPage,
    text: V2Text,
    onOpenScreen: (Int) -> Unit,
    onBack: () -> Unit,
    modifier: Modifier,
    backToSource: Pair<String, () -> Unit>?,
    onCaptureTest: () -> Unit,
    onOpenSettings: (String) -> Unit,
    startOnAsk: Boolean,
    onSummary: (() -> Unit)?
) {
    val context = LocalContext.current
    val toasts = LocalEchoToasts.current
    val scope = rememberCoroutineScope()
    val undo = EchoV2.strings.undo
    val item = page.item
    val player = page.player
    val settings by vm.settings.collectAsState()
    val library by vm.library.collectAsState()
    val clients by vm.clients.collectAsState()
    var sheet by remember(item.id) { mutableStateOf<RecordingSheet?>(null) }
    // STO-C: audio Free up space sent to the Trash (or that a Transcribe found there) shows a line with Restore audio.
    val trashedIds by com.echoledger.mobile.net.StorageWatch.audioInTrash.collectAsState()
    // Of a recording somebody sent only its details know where the sound is: the Trash is the sender's, who can empty it or
    // bring the audio back, and nothing can be restored here.
    val sent = library.none { it.id == item.id }
    val inTrash = !sent && (item.audioDeletedAt != null || item.id in trashedIds)
    var audioGone by remember(item.id) { mutableStateOf(false) }
    var restoring by remember(item.id) { mutableStateOf(false) }
    val hasAudio = page.playbackUrl != null && !page.noAudio && !inTrash
    val noSound = page.sound.takeIf { sent && !hasAudio && !page.noAudio }
    // Its words came and its details did not: nothing is known of the sound yet.
    val detailProblem = page.detailProblem.takeIf { sent && page.transcript != null }
    // MOM-03: the call's screenshots; the added ones are read again with the recording's screens.
    val shots = rememberCallShots(
        item,
        own = library.any { it.id == item.id },
        here = recordedHere(item, settings.deviceId),
        allowed = settings.plan.allows("screen_moments")
    ) {
        page.screens = vm.screens(item.id).sortedBy { it.atMs }
    }
    val res = LocalContext.current.resources
    fun say(words: String) {
        scope.launch { toasts.show(words) }
    }
    fun copy(kind: CopyKind) {
        val t = page.transcript ?: return
        val copied = RecordingCopy.text(
            kind,
            item,
            t.segments,
            page.shown,
            settings,
            page.screens,
            page.speakerNames,
            page.viewKey,
            checks = page.checks
        )
        copyToClipboard(context, "EchoLedger transcript", copied)
        say(
            res.getString(
                when (kind) {
                    CopyKind.WithTimestamps -> R.string.v2_rec_copied_with
                    CopyKind.ForAi -> R.string.v2_rec_copied_ai
                    else -> R.string.v2_rec_copied
                }
            )
        )
    }
    val actions = object : RecordingMenuActions {
        override fun rename() {
            sheet = RecordingSheet.Rename
        }

        override fun move() {
            sheet = RecordingSheet.Move
        }

        override fun labels() {
            sheet = RecordingSheet.Labels
        }

        override fun pin(on: Boolean) {
            scope.launch {
                if (vm.organise(item.id, pinned = on)) say(res.getString(if (on) R.string.v2_rec_pinned else R.string.v2_rec_unpinned))
            }
        }

        override fun important(on: Boolean) {
            scope.launch {
                if (vm.organise(item.id, important = on)) {
                    say(res.getString(if (on) R.string.v2_rec_marked_important else R.string.v2_rec_unmarked_important))
                }
            }
        }

        override fun read(on: Boolean) {
            scope.launch {
                // "Marked as …" only once the server took it; otherwise the row is back as it was and the words say why.
                val failure = vm.markReadAs(item, on).exceptionOrNull()
                say(
                    failure?.let { openedProblem(res, it, on) }
                        ?: res.getString(if (on) R.string.v2_lib_marked_read_one else R.string.v2_lib_marked_unread_one)
                )
            }
        }

        override fun keep(on: Boolean) {
            scope.launch {
                if (vm.organise(item.id, keep = on)) say(res.getString(if (on) R.string.v2_rec_kept else R.string.v2_rec_not_kept))
            }
        }

        override fun retranscribe() {
            sheet = RecordingSheet.Retranscribe
        }

        override fun versions() {
            sheet = RecordingSheet.Versions
        }

        override fun skipSilences(on: Boolean) = player.changeSkipSilence(on)

        override fun export(format: ExportFormat) {
            if (format.ai) {
                val id = page.exportId ?: return
                scope.launch { shareExportForAi(vm, context, res, toasts, id, format.wire) }
                return
            }
            scope.launch {
                val file = if (format.pack) {
                    vm.meetingPack(item.id, format.wire, page.viewKey)
                } else {
                    val id = page.exportId ?: return@launch
                    vm.export(id, format.wire, page.viewKey)
                } ?: return@launch
                if (format.printed) printHtml(context, file) else shareFile(context, file)
            }
        }

        override fun delete() {
            sheet = RecordingSheet.Delete
        }
    }
    // The call's screenshots before any goes (MOM-03): one sheet for the line's Add and Moments' Add screenshots.
    shots?.review?.invoke()
    when (sheet) {
        RecordingSheet.Menu -> RecordingMenuSheet(
            item = item,
            hasAudio = hasAudio,
            skipSilence = player.skipSilence,
            canExport = page.exportId != null,
            canRetranscribe = item.transcript?.finalStatus != null && !page.noAudio,
            actions = actions,
            onDismiss = { if (sheet == RecordingSheet.Menu) sheet = null },
            backToSource = backToSource
        )

        RecordingSheet.Share -> RecordingShareSheet(
            vm,
            item,
            shareText = {
                val t = page.transcript
                if (t ==
                    null
                ) {
                    item.title.orEmpty()
                } else {
                    RecordingCopy.text(CopyKind.Text, item, t.segments, page.shown, settings, page.screens, checks = page.checks)
                }
            },
            transcriptId = page.exportId,
            hasAudio = hasAudio,
            view = page.viewKey,
            onDismiss = { sheet = null },
            onSummary = onSummary
        )

        RecordingSheet.Rename -> RenameSheet(page.shownTitle.orEmpty(), onRename = { title ->
            sheet = null
            scope.launch {
                if (vm.organise(item.id, title = title)) {
                    page.shownTitle = title.ifEmpty { null }
                    say(res.getString(R.string.v2_rec_renamed))
                }
            }
        }, onDismiss = { sheet = null })

        RecordingSheet.Move -> MoveSheet(
            item,
            com.echoledger.mobile.core.Organise.folders(library, clients),
            onMove = { project ->
                sheet = null
                scope.launch {
                    if (vm.organise(item.id, clientId = project?.id, clearClient = project == null)) {
                        say(project?.let { res.getString(R.string.v2_rec_moved, it.name) } ?: res.getString(R.string.v2_rec_moved_out))
                    }
                }
            },
            onCreate = { name ->
                sheet = null
                scope.launch {
                    vm.createClient(name)?.let { created ->
                        if (vm.organise(item.id, clientId = created.id)) say(res.getString(R.string.v2_rec_moved, created.name))
                    }
                }
            },
            onDismiss = { sheet = null }
        )

        RecordingSheet.Labels -> LabelsSheet(
            item.labels,
            com.echoledger.mobile.core.Organise.labels(library),
            onLabels = { labels -> scope.launch { vm.organise(item.id, labels = labels) } },
            onDismiss = { sheet = null }
        )

        // Improve (RTX-01): its banner says how far it is; no floating message.
        // The plan minutes and whether Speakers apply are the server's (estimate_minutes, speakers_supported).
        RecordingSheet.Retranscribe, RecordingSheet.Improve -> ImproveSheet(
            item,
            estimateMinutes = page.improver.estimateMinutes,
            speakersSupported = page.improver.speakersSupported,
            onImprove = { language, speakers ->
                sheet = null
                scope.launch { page.improver.start(language, speakers) }
            },
            onDismiss = { sheet = null },
            again = sheet == RecordingSheet.Retranscribe
        )

        RecordingSheet.Versions -> VersionsSheet(
            load = { vm.transcriptVersions(item.id) },
            onUse = { id ->
                vm.useTranscriptVersion(item.id, id).onSuccess {
                    vm.refreshQuietly().join()
                    page.retry()
                }
            },
            onDismiss = { sheet = null },
            // The server does not say which version is which: the finished Improve's run, and a transcript the page knows
            // a backup engine wrote.
            improvedId = page.improver.job?.takeIf { it.status == "done" }?.transcriptId,
            quickId = page.transcript?.takeIf { it.backupEngine && it.kind == "final" && it.status == "completed" }?.id
        )

        RecordingSheet.Delete -> DeleteRecordingDialog(onDelete = {
            sheet = null
            // The page goes at once; the delete, then its Undo, live on in the shell's toast host on the view model's
            // scope (the page's own scope is cancelled with it). Undo shows only once the server has it in Trash.
            val keep = vm.viewModelScope
            keep.launch {
                if (vm.deleteAndWait(item)) {
                    toasts.showUndo(text.deleted, undo) {
                        keep.launch {
                            if (vm.restore(item.id, quiet = true)) offerKeepForever(toasts, vm, res, listOf(item.id), text.restored)
                        }
                    }
                }
            }
            onBack()
        }, onDismiss = { sheet = null })

        null -> Unit
    }
    // Find in transcript: matches in the view on screen; the current one is tinted and scrolled to.
    var finding by remember(item.id) { mutableStateOf(false) }
    var findQuery by remember(item.id) { mutableStateOf("") }
    var findAt by remember(item.id) { mutableIntStateOf(0) }
    val t = page.transcript
    val segments = t?.segments.orEmpty()
    val shown = page.shown
    // The languages whose lines are skipped on this page (since 2.0.0-o), for as long as it is open.
    var skipped by remember(item.id) { mutableStateOf(emptySet<String>()) }
    // Find looks only in the lines on screen: a skipped language's lines are not matches.
    val findHits = remember(findQuery, shown, segments, skipped) {
        com.echoledger.mobile.ui.TranscriptFind.matches(segments.mapIndexed { i, s -> shown?.getOrNull(i) ?: s.text }, findQuery)
            .filter { i -> segments.getOrNull(i)?.language.let { it == null || it !in skipped } }
    }
    val found = if (finding) findHits.getOrNull(findAt.coerceIn(0, (findHits.size - 1).coerceAtLeast(0))) else null
    var lineActions by remember(item.id) { mutableStateOf<MenuOf?>(null) }
    // A finished transcript in the person's own Library can be edited line by line.
    val own = library.any { it.id == item.id }
    var editing by remember(item.id) { mutableStateOf<OpenLine?>(null) }
    // The words typed in this recording's lines that are not saved yet: closing the sheet or the page loses none of them. They
    // are kept letter by letter; here they stand without the words, so that the page isn't drawn anew with each letter.
    val unsavedLines = vm.unsavedLines.lines.collectAsState()
    val unsaved by remember(item.id) {
        derivedStateOf(structuralEqualityPolicy()) {
            unsavedLines.value.filter { it.recording == item.id }.map { it.copy(text = "") }
        }
    }
    fun openLine(line: LineEdit) {
        val waits = unsaved.firstOrNull { it.line.transcriptId == line.transcriptId && it.line.index == line.index }
        waits?.let { vm.unsavedLines.open(it.id) }
        editing = OpenLine(line, waits?.id)
    }
    var learn by remember(item.id) { mutableStateOf(emptyList<com.echoledger.mobile.data.LearnOfferDto>()) }
    var vocabulary by remember(item.id) { mutableStateOf(emptyList<String>()) }
    // UX-23: the speaker named from a line's menu (its key: "Me", "Client", "Speaker 2").
    var naming by remember(item.id) { mutableStateOf<LineUi?>(null) }
    // Details' "Filed by": which of the project's rules filed it, as the computer says (read only when a rule did).
    var filingRules by remember(item.client?.id) { mutableStateOf<List<com.echoledger.mobile.data.FilingRuleDto>?>(null) }
    LaunchedEffect(item.client?.id, item.filedBy) {
        val project = item.client?.id
        if (item.filedBy == "rule" && project != null) filingRules = vm.filingRulesQuietly(project)
    }
    // UX-23: the Ask tab's question, started from words selected in the transcript.
    var askAbout by remember(item.id) { mutableStateOf<String?>(null) }
    lineActions?.let { menu ->
        // The line as it was when its menu opened, whatever the page shows by now.
        val line = menu.line
        LineActionsSheet(
            line,
            player.ready,
            onCopy = { words ->
                copyToClipboard(context, "EchoLedger line", words)
                say(res.getString(R.string.v2_rec_line_copied))
            },
            onPlay = { page.playFrom(it) },
            onDismiss = { lineActions = null },
            onCopyTurn = {
                val turn = LineMenu.turnText(menu.transcript.segments, menu.shown, line.index, line.speaker, menu.checks)
                copyToClipboard(context, "EchoLedger paragraph", turn)
                say(res.getString(R.string.v2_rec_copied))
            },
            onRenameSpeaker = if (own) ({ naming = line }) else null,
            onEdit = ({ openLine(LineEdit(menu.transcript.id, line.index, line.segment)) }).takeIf { own && isEditable(menu.transcript) }
        )
    }
    // Edit line (the computer's Edit text), then "Always write X as Y" for the project, else new words for the vocabulary.
    val people by rememberUpdatedState(LocalPeopleNames.current)
    DisposableEffect(t?.id) {
        val id = t?.id
        vm.unsavedLines.shown = id
        onDispose { if (vm.unsavedLines.shown == id) vm.unsavedLines.shown = null }
    }
    // What waits belongs to the recording's text of now; a version that is only looked at changes nothing.
    val current = t?.takeIf { own && isEditable(it) && page.isOfNow }
    val typing = editing?.unsaved
    LaunchedEffect(current, unsaved.filterNot { it.saving }.map { it.id }, typing) {
        current?.let { vm.unsavedLines.bring(item.id, it, typing) }
    }
    LaunchedEffect(item.id) {
        vm.lineCame.collect { came ->
            if (!came.saved || came.line.recording != item.id) return@collect
            learn = came.now?.learn.orEmpty()
            val before = came.line.line.segment.text
            val offered = com.echoledger.mobile.core.VocabularyTerms.newTerms(before, came.line.text, neverNumbers = people)
            vocabulary = if (learn.isEmpty()) offered else emptyList()
            say(res.getString(R.string.v2_line_saved))
        }
    }
    editing?.let { open ->
        val kept = vm.unsavedLines[open.unsaved]
        if (open.unsaved != null && kept == null) {
            // Saved, or given up.
            LaunchedEffect(open) { editing = null }
        } else {
            val name = page.shownTitle?.takeIf { it.isNotBlank() } ?: text.sourceName(item.sourceApp)
            key(open) {
                EditLineSheet(
                    (kept?.line ?: open.line).segment.text,
                    saving = kept?.saving == true,
                    failed = kept?.takeIf { it.failed }?.let { stringResource(unsavedWords(it)) },
                    onSave = { words ->
                        val was = vm.unsavedLines[open.unsaved]
                        if (was?.saving != true) {
                            val sent = vm.unsavedLines.sending(item.id, name, was?.line ?: open.line, words, was)
                            open.unsaved = sent.id
                            vm.saveLine(sent)
                        }
                    },
                    onDismiss = {
                        open.unsaved?.let(vm.unsavedLines::leave)
                        editing = null
                    },
                    newer = kept?.newer == true,
                    typed = kept?.text,
                    onType = { words -> open.unsaved = vm.unsavedLines.typed(open.unsaved, item.id, name, open.line, words) },
                    onDiscard = kept?.takeUnless { it.saving }?.let { waits -> { vm.unsavedLines.drop(waits.id) } }
                )
            }
        }
    }
    // An answer can come while another line is open: what it offers waits until that one is closed.
    learn.firstOrNull()?.takeIf { editing == null }?.let { offer ->
        LearnOfferSheet(offer) { yes ->
            learn = learn.drop(1)
            if (yes) {
                scope.launch {
                    vm.addReplacement(offer.from, offer.to, offer.clientId)?.let { say(learnedLine(res, offer, it, people)) }
                }
            }
        }
    }
    if (learn.isEmpty() && vocabulary.isNotEmpty() && editing == null) {
        VocabularySheet(vocabulary, item.client?.name, onAdd = { term ->
            scope.launch {
                if (vm.addToVocabulary(term, item.client?.id)) {
                    vocabulary = vocabulary - term
                    say(if (people) keptLine(res, term, item.client?.name) else res.getString(R.string.v2_vocab_added, term))
                }
            }
        }, onDismiss = { vocabulary = emptyList() })
    }
    // Speakers (the computer's dialog): every speaker named at once, and kept for the project's next recordings if asked.
    var namingAll by remember(item.id) { mutableStateOf(false) }
    val speakerLabels = remember(segments) { segments.map { it.speaker }.filter { it.isNotBlank() }.distinct().take(SPEAKERS_MAX) }
    if (namingAll) {
        var saving by remember { mutableStateOf(false) }
        var failed by remember { mutableStateOf(false) }
        // A blank field takes a name away, so the fields come only once the names given before are known.
        val known = page.speakerNames.takeIf { page.namesKnown }
        SpeakersSheet(speakerLabels, known, page.namesFailed, inProject = item.client != null, saving, failed, onReadAgain = {
            scope.launch { page.readNamesAgain() }
        }, onSave = { names, keep ->
            // Nothing changed: closed, with nothing to send.
            namingAll = names.isNotEmpty()
            saving = names.isNotEmpty()
            failed = false
            if (names.isNotEmpty()) {
                scope.launch {
                    val now = vm.renameSpeakers(item.id, names, keep)
                    saving = false
                    if (now != null) {
                        namingAll = false
                        page.takeNames(now)
                        say(res.getString(R.string.v2_rec_speakers_saved))
                    } else {
                        failed = true
                        // Closed while it was saving: the sheet can't say it any more.
                        if (!namingAll) say(res.getString(R.string.v2_rec_speakers_failed))
                    }
                }
            }
        }, onDismiss = { namingAll = false })
    }
    naming?.let { line ->
        SpeakerNameSheet(line.speaker, onSave = { name ->
            naming = null
            scope.launch {
                val names = vm.renameSpeaker(item.id, line.segment.speaker, name)
                if (names != null) page.takeNames(names)
                say(res.getString(if (names != null) R.string.v2_line_speaker_renamed else R.string.v2_line_speaker_failed))
            }
        }, onDismiss = { naming = null })
    }
    // Views not in the plan: said, with the plans one tap away (classic's plan badge).
    val viewsLock = settings.plan.lockFor("views")
    // See plans opens the plans for what it is under: the views, or call notes (ai_notes).
    var upgrading by remember { mutableStateOf<String?>(null) }
    upgrading?.let { feature ->
        com.echoledger.mobile.ui.UpgradeSheet(vm, settings.plan, settings.plan.lockFor(feature)) { upgrading = null }
    }
    // Words that wait come back by themselves, their line's sheet opens with them, unless the person has closed it. Never over
    // what the person does elsewhere: nothing else is open, and they are at the transcript, not on another tab or in Find.
    val waiting = unsaved.filter { !it.saving && it.line.transcriptId == t?.id }
    var atTranscript by remember { mutableStateOf(false) }
    val searching = finding && page.canCopy
    val covered = editing != null || lineActions != null || sheet != null || naming != null || namingAll || learn.isNotEmpty() ||
        vocabulary.isNotEmpty() || upgrading != null || searching || !atTranscript
    LaunchedEffect(waiting, covered) {
        // As it is at this moment: a sheet that was just closed must not open again.
        val next = waiting.firstOrNull { vm.unsavedLines[it.id]?.closed == false }
        if (next != null && !covered) editing = OpenLine(next.line, next.id)
    }
    val finalReady = t?.let(::isEditable) == true
    val tools = TranscriptTools(
        names = page.speakerNames,
        skipped = skipped,
        onSkip = { language, skip -> skipped = if (skip) skipped + language else skipped - language },
        shown = shown,
        kept = page.views?.kept?.get(page.showAs.key).orEmpty().toSet(),
        checks = page.checks,
        available = if (finalReady && viewsLock == null) t?.views?.available.orEmpty() else emptyList(),
        viewsLocked = finalReady && viewsLock != null,
        showAs = page.showAs,
        views = page.views,
        onView = page::chooseView,
        onPlans = { upgrading = "views" },
        version = page.version to { v: TranscriptVersion -> page.version = v },
        final = t?.let { it.kind == "final" },
        activeIndex = page.activeIndex,
        canPlay = player.ready,
        onPlay = { player.seekTo(it) },
        onLineActions = { line -> t?.let { lineActions = MenuOf(line, it, shown, page.checks) } },
        // Two in one line (the newer text has fewer): the one that its button opens.
        unsaved = waiting.asReversed().associateBy { it.line.index },
        onUnsaved = { line -> t?.let { openLine(LineEdit(it.id, line.index, line.segment)) } },
        onShareWords = if (page.canCopy) ({ words -> shareText(context, words) }) else null,
        onAskAbout = { words -> askAbout = res.getString(R.string.v2_ask_about_words, words.take(ASK_WORDS_MAX)) + " " },
        onFind = if (page.canCopy) ({ finding = true }) else null,
        onSpeakers = if (library.any { it.id == item.id } && speakerLabels.isNotEmpty()) ({ namingAll = true }) else null,
        finding = searching,
        findQuery = findQuery,
        findAt = findAt,
        findTotal = findHits.size,
        foundIndex = found,
        onFindQuery = {
            findQuery = it
            findAt = 0
        },
        onFindStep = { step -> if (findHits.isNotEmpty()) findAt = Math.floorMod(findAt + step, findHits.size) },
        onFindClose = {
            finding = false
            findQuery = ""
        },
        top = transcriptTop(vm, page, scope) { sheet = RecordingSheet.Improve },
        instead = transcriptInstead(
            vm,
            page,
            settings,
            onCaptureTest,
            onOpenSettings,
            current = library.firstOrNull { it.id == item.id } ?: item,
            scope = scope
        ) { sheet = RecordingSheet.Delete }
    )

    // The page keeps showing the recording as the Library has it now (its labels, pin and project change here).
    val live = library.firstOrNull { it.id == item.id } ?: item
    V2RecordingContent(
        item = live.copy(title = page.shownTitle),
        transcript = transcriptState(item, page.transcript, page.loaded),
        // Opened at a moment (a search match, an answer's source): the player shows where it starts until it can play.
        positionMs = page.pendingSeek ?: player.positionMs,
        durationMs = player.totalMs.takeIf { it > 0 } ?: (item.durationMs ?: 0),
        playing = player.playing,
        speed = player.speed,
        onPlayPause = { player.toggle() },
        onSeek = { player.seekTo(it) },
        onSpeed = { player.changeSpeed(it) },
        onShare = { sheet = RecordingSheet.Share },
        onDelete = { sheet = RecordingSheet.Delete },
        onRetry = { page.retry() },
        onBack = onBack,
        modifier = modifier,
        screens = page.screens,
        onOpenScreen = onOpenScreen,
        onCopy = if (page.canCopy) ::copy else null,
        onMore = { sheet = RecordingSheet.Menu },
        onRename = { sheet = RecordingSheet.Rename },
        startOnAsk = startOnAsk,
        onTranscript = { atTranscript = it },
        tools = tools,
        // Ask about the person's own recordings with a finished transcript (a teammate's, opened from Shared with me, is
        // not theirs to ask about); a plan without AI notes gets Summary's lock and See plans.
        ask = if (library.any { it.id == item.id } && finalReady) {
            {
                if (settings.plan.aiNotes) {
                    com.echoledger.mobile.ui.v2.ask.V2AskRecording(vm, item.id, onPlayFrom = { page.playFrom(it) }, about = askAbout)
                } else {
                    AskLocked(onPlans = { upgrading = "ai_notes" })
                }
            }
        } else {
            null
        },
        summary = {
            SummaryPane(
                vm,
                live,
                ready = finalReady,
                notesOnPlan = settings.plan.aiNotes,
                onPlay = { page.playFrom(it) },
                onPlans = { upgrading = "ai_notes" }
            )
        },
        head = RecordingHead(
            device = item.sourceDeviceLabel ?: item.device?.name,
            filedBy = com.echoledger.mobile.core.FiledBy.reason(
                item.filedBy,
                item.client?.name,
                item.title,
                item.sourceApp,
                item.sourceAppLabel,
                filingRules
            ),
            engine = page.transcript?.providerLabel?.takeIf { it.isNotBlank() },
            bookmarks = page.bookmarks,
            onBookmark = if (hasAudio) ({ page.playFrom(it) }) else null,
            skipSilence = player.skipSilence,
            onSkipSilence = if (hasAudio) ({ player.changeSkipSilence(it) }) else null,
            showPlayer = hasAudio,
            showShare = !page.noAudio,
            fileBytes = page.fileBytes,
            savedAfterClose = savedAfterClose(item),
            callShots = shots?.line,
            addShots = shots?.add,
            noSound = when {
                noSound != null -> ({ com.echoledger.mobile.ui.v2.storage.NoSoundLine(noSound) })
                detailProblem != null -> ({ com.echoledger.mobile.ui.v2.storage.NoAnswerLine(detailProblem) { page.retry(words = false) } })
                else -> null
            },
            audioTrash = if (inTrash) {
                {
                    com.echoledger.mobile.ui.v2.storage.AudioTrashLine(audioGone, restoring, onRestore = {
                        restoring = true
                        scope.launch {
                            val restored = kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) {
                                com.echoledger.mobile.net.StorageWatch.restoreAudio(context, item.id)
                            }
                            restoring = false
                            when (restored) {
                                is com.echoledger.mobile.net.StorageWatch.Restored.Back -> {
                                    say(res.getString(R.string.sto_restored))
                                    page.retry()
                                }

                                com.echoledger.mobile.net.StorageWatch.Restored.Gone -> audioGone = true

                                com.echoledger.mobile.net.StorageWatch.Restored.Failed -> say(res.getString(R.string.sto_restore_failed))
                            }
                        }
                    })
                }
            } else {
                null
            }
        ),
        toasts = toasts
    )
}

/** Whether EchoLedger was closed in the middle of [item] on this phone ([com.echoledger.mobile.calls.SavedAfterClose]). */
@Composable
internal fun savedAfterClose(item: com.echoledger.mobile.data.LibraryItem): Boolean {
    val context = androidx.compose.ui.platform.LocalContext.current
    return androidx.compose.runtime.remember(item.id) {
        com.echoledger.mobile.calls.SavedAfterClose.has(context, item.id, item.clientRef)
    }
}

/** Classic's speeds (PLAYER_SPEEDS): 0.75× to 2×. */
private val SPEEDS = com.echoledger.mobile.ui.PLAYER_SPEEDS

fun speedLabel(speed: Float): String = java.math.BigDecimal(speed.toString()).stripTrailingZeros().toPlainString() + "×"

/** A quick transcript (a backup engine wrote it) offers Improve; a running, finished or failed Improve says so. */
private fun improveLine(page: RecordingPage): ImproveLines.Line? {
    val t = page.transcript ?: return null
    val quick =
        t.backupEngine && t.kind == "final" && t.status == "completed" && page.version == com.echoledger.mobile.ui.TranscriptVersion.CURRENT
    return page.improver.line(quick, t.id)
}

/** Above a readable transcript (classic's order): Improving…, Improve's line (RTX-01), suggested fixes. */
private fun transcriptTop(
    vm: MainViewModel,
    page: RecordingPage,
    scope: kotlinx.coroutines.CoroutineScope,
    onImprove: () -> Unit
): (@Composable () -> Unit)? {
    val t = page.transcript ?: return null
    val steps = page.steps
    // Converting to Roman Urdu… while the default view is made, unless the page shows it already (U19).
    val improving = steps != null && steps.onlyImproving && page.shown == null
    // Making it failed: say so with Try again, unless the page asked again and it is being made.
    val convertFailed =
        com.echoledger.mobile.core.RowProgress.of(page.item)?.step == com.echoledger.mobile.core.RowProgress.Step.VIEW_FAILED &&
            page.views?.status != "making" && page.shown == null
    // Asked again from here: the page's own views say how far it is until the Library hears of it.
    val retrying =
        !improving && page.views?.status == "making" && page.shown == null && page.showAs != com.echoledger.mobile.ui.ShowAs.ORIGINAL
    val improveLine = improveLine(page)
    // A version that is only looked at offers none: nothing is changed in it.
    val fixes = t.suggestions.takeIf { page.version == com.echoledger.mobile.ui.TranscriptVersion.CURRENT }.orEmpty()
    if (!improving && !convertFailed && !retrying && improveLine == null && fixes.isEmpty()) return null
    return {
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            if (improving && steps != null) ImprovingLine(page.item, t, steps)
            if (retrying) {
                val own = page.views?.progress?.get(page.showAs.key)
                ConvertingLine(page.showAs.key, own?.takeIf { it.total > 0 }?.let { (it.done * 100 / it.total).coerceIn(0, 100) })
            }
            if (convertFailed) {
                ConvertFailedLine(page.item) {
                    page.chooseView(com.echoledger.mobile.ui.ShowAs.of(page.item.transcript?.views?.default))
                }
            }
            if (improveLine != null) {
                ImproveBanner(
                    improveLine,
                    onImprove = onImprove,
                    onCancel = { page.improver.cancel() },
                    onTryAgain = { page.improver.again() },
                    cancelProblem = page.improver.cancelProblem
                )
            }
            if (fixes.isNotEmpty()) {
                SuggestedFixesCard(fixes, t.segments, onPlay = { page.playFrom(it) }) { id, accept ->
                    scope.launch { vm.decideSuggestion(t.id, id, accept)?.let { page.takeFix(t.id, it, accept) } }
                }
            }
        }
    }
}

/**
 * The transcript's state when there are no lines to read (classic's order): no audio, the steps on its way, a failure
 * (Retry, or Check your key), still being transcribed, or empty; null leaves it to the lines or the loading states.
 */
private fun transcriptInstead(
    vm: MainViewModel,
    page: RecordingPage,
    settings: com.echoledger.mobile.data.AppSettings,
    onCaptureTest: () -> Unit,
    onOpenSettings: (String) -> Unit,
    /** The recording as the Library has it now (audio only, then transcribing). */
    current: com.echoledger.mobile.data.LibraryItem = page.item,
    scope: kotlinx.coroutines.CoroutineScope? = null,
    onDelete: () -> Unit
): (@Composable () -> Unit)? {
    val t = page.transcript
    val steps = page.steps
    val item = page.item
    return when {
        page.noAudio -> ({ NoAudioCard(onCaptureTest, onDelete) })

        // Kept as audio (2.0.0-j): Transcribe starts it here, with what it uses.
        LibraryModel.audioOnly(current) && t == null && scope != null -> ({ AudioOnlyCard(vm, current, scope) { page.retry() } })

        !page.loaded -> null

        t == null && page.loadFailed -> null

        t == null && steps != null && steps.working -> ({ StepsBlock(item, null, steps) { vm.notifyWhenReady(item.id) } })

        t == null -> null

        t.status == "failed" -> (
            {
                val checkKey = t.errorCode == "own_key_rejected" &&
                    !com.echoledger.mobile.ui.KeyRetry.newerKey(settings.ownKeySavedAt, item.updatedAt)
                FailedBanner(
                    t,
                    checkKey,
                    // The recording's own language (null = Auto), never what the failed run came back in (RTX-01).
                    // Started: the Library and the page read it again, so the failure gives way to the steps.
                    onRetry = {
                        if (vm.retranscribe(item.id, item.language)) {
                            vm.refreshQuietly().join()
                            page.retry()
                        }
                    },
                    onCheckKey = { onOpenSettings(com.echoledger.mobile.ui.TRANSCRIPTION_KEY_PAGE) }
                )
            }
            )

        t.status in RecordingPage.IN_PROGRESS && steps != null && steps.working -> (
            {
                StepsBlock(item, t, steps) { vm.notifyWhenReady(item.id) }
            }
            )

        t.status in RecordingPage.IN_PROGRESS -> (
            {
                val res = androidx.compose.ui.platform.LocalContext.current.resources
                Text(
                    waitingWords(res, t) ?: transcribingLine(res, t.progress ?: item.transcript?.finalProgress),
                    style = EchoV2.type.body,
                    color = EchoV2.colors.textSecondary
                )
            }
            )

        t.status !in RecordingPage.IN_PROGRESS && t.segments.isEmpty() -> (
            {
                Text(stringResource(R.string.v2_rec_empty), style = EchoV2.type.body, color = EchoV2.colors.textSecondary)
            }
            )

        else -> null
    }
}

/**
 * The transcript's toolbar and lines on the recording page: the view switch (or the views locked on this plan), Current /
 * Previous, Final or Live captions, the find bar's state, the line playing and the found one, speaker names, and what
 * a tap or a long press on a line does. The defaults draw plain lines with nothing to switch.
 */
data class TranscriptTools(
    val names: Map<String, String> = emptyMap(),
    /** The languages whose lines are skipped (since 2.0.0-o, `segments[].language`); lines without one always show. */
    val skipped: Set<String> = emptySet(),
    /** Skip or show a language's lines; null hides the choice. */
    val onSkip: ((language: String, skip: Boolean) -> Unit)? = null,
    val shown: List<String?>? = null,
    val kept: Set<Int> = emptySet(),
    /** What to check in the lines shown ("Check amount"), by line. */
    val checks: Map<Int, List<ViewCheckDto>> = emptyMap(),
    val available: List<String> = emptyList(),
    val viewsLocked: Boolean = false,
    val showAs: ShowAs = ShowAs.ORIGINAL,
    val views: TranscriptViewsDto? = null,
    val onView: (ShowAs) -> Unit = {},
    val onPlans: () -> Unit = {},
    val version: Pair<TranscriptVersion, (TranscriptVersion) -> Unit>? = null,
    val final: Boolean? = null,
    val activeIndex: Int = -1,
    val canPlay: Boolean = false,
    val onPlay: (Long) -> Unit = {},
    val onLineActions: (LineUi) -> Unit = {},
    /** The lines whose typed words were not saved and wait, and what opens them. */
    val unsaved: Map<Int, UnsavedLine> = emptyMap(),
    val onUnsaved: (LineUi) -> Unit = {},
    /** Selected words' Share (UX-23); null: words can't be selected (the line's long press opens its menu). */
    val onShareWords: ((String) -> Unit)? = null,
    /** Selected words' Ask about this: the Ask tab, its question started with them. */
    val onAskAbout: ((String) -> Unit)? = null,
    val onFind: (() -> Unit)? = null,
    /** Speakers: every speaker of the recording named at once (in the person's own Library only). */
    val onSpeakers: (() -> Unit)? = null,
    val finding: Boolean = false,
    val findQuery: String = "",
    val findAt: Int = 0,
    val findTotal: Int = 0,
    val foundIndex: Int? = null,
    val onFindQuery: (String) -> Unit = {},
    val onFindStep: (Int) -> Unit = {},
    val onFindClose: () -> Unit = {},
    /** Above the lines: Improving…, the backup engine's offer, suggested fixes. */
    val top: (@Composable () -> Unit)? = null,
    /** In place of the transcript's own state: no audio, the steps on its way, a failure, an empty transcript. */
    val instead: (@Composable () -> Unit)? = null
)

/** The recording page without the view model or the player (tests). */
@Composable
fun V2RecordingContent(
    item: LibraryItem,
    transcript: TranscriptState,
    positionMs: Long,
    durationMs: Long,
    playing: Boolean,
    speed: Float,
    onPlayPause: () -> Unit,
    onSeek: (Long) -> Unit,
    /** A speed picked in the player's 1× menu. */
    onSpeed: (Float) -> Unit,
    onShare: () -> Unit,
    onDelete: () -> Unit,
    onRetry: () -> Unit,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    screens: List<ScreenDto> = emptyList(),
    onOpenScreen: (index: Int) -> Unit = {},
    /** Copy: a tap copies the text at once, its ▾ offers the other kinds (null while there is nothing to copy). */
    onCopy: ((CopyKind) -> Unit)? = null,
    /** The ⋮ menu; without it Move to trash… stays in the action row. */
    onMore: (() -> Unit)? = null,
    /** A tap on the title (Rename); null: the title is plain text. */
    onRename: (() -> Unit)? = null,
    /** The transcript's toolbar and lines (views, find, playing from a line, speaker names); defaults draw plain lines. */
    tools: TranscriptTools = TranscriptTools(),
    /** The head's extras: the device, bookmarks, skip silence. */
    head: RecordingHead = RecordingHead(),
    /** The Summary tab (call notes); null: says there is no summary here. */
    summary: (@Composable () -> Unit)? = null,
    /** The Ask tab (since 2.0.0-o, `POST /api/sessions/{id}/ask`); null: no Ask tab. */
    ask: (@Composable () -> Unit)? = null,
    /** The page's toasts: they sit above the player while it shows (null: a page drawn on its own). */
    toasts: EchoToastState? = null,
    /** Opens on the Ask tab once there is one (a row's Ask about this recording). */
    startOnAsk: Boolean = false,
    /** Whether the person is at the transcript, as they go from tab to tab; not while the page is still to open on Ask. */
    onTranscript: (Boolean) -> Unit = {}
) {
    val res = LocalContext.current.resources
    val c = EchoV2.colors
    val text = v2Text
    val locale = screenLocale()
    val row = remember(item, text, locale) { LibraryModel.row(item, AppClock.zonedNow(), text, locale) }
    var tab by remember { mutableIntStateOf(0) }
    // Asked for from a row's menu: the Ask tab once the page can ask (its transcript is in), and only that once.
    var askedFor by remember { mutableStateOf(startOnAsk) }
    LaunchedEffect(askedFor && ask != null) {
        if (askedFor && ask != null) {
            tab = TAB_ASK
            askedFor = false
        }
    }
    val tellTranscript by rememberUpdatedState(onTranscript)
    LaunchedEffect(tab, askedFor) { tellTranscript(tab == TAB_TRANSCRIPT && !askedFor) }
    Column(modifier.fillMaxSize().background(c.bgCanvas)) {
        val list = rememberLazyListState()
        // The title moves into the bar once the page's head has scrolled away (classic's collapsing title).
        val scrolled by remember { derivedStateOf { list.firstVisibleItemIndex > 0 } }
        EchoTopBar(title = if (scrolled) row.title else "", onBack = onBack) {
            tools.onFind?.takeIf { !tools.finding }?.let { EchoIconButton(EchoIcons.Search, stringResource(R.string.v2_rec_find), it) }
        }
        if (tools.finding) {
            FindBar(tools.findQuery, tools.onFindQuery, tools.findAt, tools.findTotal, tools.onFindStep, tools.onFindClose)
        }
        // The find match in view: the lines come after the head, the actions, the screens, the tabs and the toolbar.
        val firstLine = 4 + (if (screens.isNotEmpty()) 1 else 0) + (if (head.callShots != null) 1 else 0)
        // A line of a skipped language is not on screen: the match is scrolled to among the lines shown.
        val lineSegments = (transcript as? TranscriptState.Lines)?.segments.orEmpty()
        fun hidden(i: Int) = lineSegments.getOrNull(i)?.language.let { it != null && it in tools.skipped }
        LaunchedEffect(tools.foundIndex, tab, tools.skipped) {
            val found = tools.foundIndex
            if (found != null && tab == TAB_TRANSCRIPT && !hidden(found)) {
                list.animateScrollToItem(firstLine + (0 until found).count { !hidden(it) })
            }
        }
        // Follow (as on the desktop): while it plays, the line being played stays in view; the 1× menu turns it off.
        // A find match on screen keeps its place until Find closes.
        var follow by rememberSaveable { mutableStateOf(true) }
        LaunchedEffect(tools.activeIndex, follow, playing, tab, tools.skipped, tools.finding) {
            val active = tools.activeIndex
            val shown = transcript is TranscriptState.Lines && tools.instead == null && tab == TAB_TRANSCRIPT
            if (!follow || !playing || tools.finding || !shown || active < 0 || hidden(active)) return@LaunchedEffect
            val target = firstLine + (0 until active).count { !hidden(it) }
            val view = list.layoutInfo
            val seen = view.visibleItemsInfo.firstOrNull { it.index == target }
            val inView = seen != null && seen.offset >= view.viewportStartOffset && seen.offset + seen.size <= view.viewportEndOffset
            if (!inView) list.animateScrollToItem(target)
        }
        LazyColumn(Modifier.weight(1f), state = list) {
            item {
                Column(
                    Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
                    verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
                ) {
                    Text(
                        row.title,
                        style = EchoV2.type.content(row.title, EchoV2.type.titleL),
                        color = c.textPrimary,
                        // On the page's side, over its details and its buttons, as a row's title in the Library.
                        textAlign = startAlign(),
                        maxLines = 2,
                        overflow = TextOverflow.Ellipsis,
                        modifier = onRename?.let { rename ->
                            Modifier.clickable(onClickLabel = stringResource(R.string.v2_rec_rename), onClick = rename)
                        } ?: Modifier
                    )
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                        Text(
                            listOfNotNull(row.source, head.device, row.time, row.duration, item.client?.name)
                                .filter { it.isNotBlank() }.joinToString(" · "),
                            style = EchoV2.type.meta,
                            color = c.textSecondary,
                            modifier = Modifier.weight(1f, fill = false)
                        )
                        when (row.status) {
                            RowStatus.Done -> EchoStatus(text.transcribed, EchoStatusKind.Success)
                            RowStatus.Untranscribed -> EchoStatus(text.untranscribed, EchoStatusKind.Neutral)
                            RowStatus.Transcribing -> EchoStatus(text.transcribing, EchoStatusKind.Accent)
                            RowStatus.Failed -> EchoStatus(text.failed, EchoStatusKind.Danger)
                        }
                    }
                    // Audio kept without a transcript: how long it stays ("Audio · 18 days left"; it left the row, v2.1 UX-16).
                    if (row.status == RowStatus.Untranscribed) {
                        LibraryModel.daysLeft(item.expiresAt)?.let { days ->
                            Text(
                                androidx.compose.ui.res.pluralStringResource(R.plurals.v2_lib_audio_days_left, days, days),
                                style = EchoV2.type.meta,
                                color = c.textSecondary
                            )
                        }
                    }
                    if (head.bookmarks.isNotEmpty()) {
                        Row(
                            Modifier.horizontalScroll(rememberScrollState()),
                            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
                        ) {
                            head.bookmarks.forEach { b ->
                                val at = formatClock(b.atMs)
                                com.echoledger.mobile.ui.v2.components.EchoChip(
                                    listOfNotNull(at, b.tag).joinToString(" "),
                                    selected = false,
                                    onClick = { head.onBookmark?.invoke(b.atMs) },
                                    enabled = head.onBookmark != null,
                                    modifier = Modifier.semantics { contentDescription = res.getString(R.string.v2_rec_bookmark_at, at) }
                                )
                            }
                        }
                    }
                }
            }
            // One style for every action: its icon over its word. Ask is a tab, so it isn't here twice.
            item {
                Row(Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s8)) {
                    if (head.showShare) EchoActionItem(EchoIcons.Share, text.share, onClick = onShare, modifier = Modifier.weight(1f))
                    onCopy?.let { RecordingCopyAction(onCopy = it, modifier = Modifier.weight(1f)) }
                    if (onMore != null) {
                        EchoActionItem(
                            EchoIcons.More,
                            stringResource(R.string.v2_rec_more),
                            onClick = onMore,
                            modifier = Modifier.weight(1f)
                        )
                    } else {
                        EchoActionItem(
                            PhoneAction.MoveToTrash.icon()!!,
                            stringResource(PhoneAction.MoveToTrash.label),
                            onClick = onDelete,
                            modifier = Modifier.weight(1f).actionId(PhoneAction.MoveToTrash)
                        )
                    }
                }
            }
            if (head.savedAfterClose) {
                item {
                    Text(
                        stringResource(R.string.v2_rec_saved_after_close),
                        style = EchoV2.type.meta,
                        color = EchoV2.colors.textSecondary,
                        modifier = Modifier.fillMaxWidth()
                            .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
                    )
                }
            }
            head.callShots?.let { line -> item { line() } }
            if (screens.isNotEmpty()) {
                item { ScreensStrip(screens, onOpen = onOpenScreen, modifier = Modifier.padding(bottom = EchoTokens.Space.s8)) }
            }
            // Transcript · Summary · Ask · Moments · Details (plan 4); Ask where the page can ask.
            val tabs = listOfNotNull(TAB_TRANSCRIPT, TAB_SUMMARY, TAB_ASK.takeIf { ask != null }, TAB_MOMENTS, TAB_DETAILS)
            item {
                EchoTabs(
                    tabs.map {
                        when (it) {
                            TAB_TRANSCRIPT -> text.transcript
                            TAB_SUMMARY -> stringResource(R.string.v2_rec_tab_summary)
                            TAB_ASK -> stringResource(R.string.v2_rec_tab_ask)
                            TAB_MOMENTS -> stringResource(R.string.v2_rec_tab_moments)
                            else -> text.details
                        }
                    },
                    tabs.indexOf(tab).coerceAtLeast(0),
                    onSelect = { tab = tabs[it] }
                )
            }
            if (tab == TAB_SUMMARY) {
                item { summary?.invoke() ?: SummaryUnavailable() }
            } else if (tab == TAB_ASK && ask != null) {
                item { ask() }
            } else if (tab == TAB_MOMENTS) {
                head.addShots?.let { add -> item { add() } }
                item { MomentsPane(head.bookmarks, screens, head.onBookmark, onOpenScreen) }
            } else if (tab == TAB_DETAILS) {
                item { DetailRows(item, row, text, head) }
            } else if (tools.instead != null) {
                item {
                    Box(Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s12)) {
                        tools.instead.invoke()
                    }
                }
            } else {
                when (transcript) {
                    TranscriptState.Loading -> item { EchoSkeletonList(4, avatar = false) }

                    TranscriptState.None -> item {
                        EchoEmptyState(text.noTranscriptTitle, text.noTranscriptBody, icon = EchoIcons.Transcribe)
                    }

                    TranscriptState.Unreachable -> item {
                        EchoErrorState(text.failed, text.transcriptLoadingError, actionLabel = text.tryAgain, onAction = onRetry)
                    }

                    is TranscriptState.Failed -> item {
                        EchoErrorState(text.failed, failureWords(transcript.errorCode))
                    }

                    is TranscriptState.Lines -> {
                        item {
                            Column(
                                Modifier
                                    // The same stable tag as the classic page's transcript, for tests on either page.
                                    .semantics { testTagsAsResourceId = true }
                                    .testTag(com.echoledger.mobile.ui.TRANSCRIPT_TAG)
                                    .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
                                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
                            ) {
                                tools.version?.let { (version, onVersion) -> VersionSwitch(item, version, onVersion) }
                                when {
                                    tools.viewsLocked -> ViewsLocked(tools.onPlans)
                                    tools.available.isNotEmpty() -> ScriptMenu(tools.available, tools.showAs, tools.views, tools.onView)
                                }
                                tools.final?.let { TranscriptKind(it) }
                                tools.onSpeakers?.let {
                                    val words = stringResource(R.string.v2_rec_speakers)
                                    EchoButton(words, it, kind = EchoButtonKind.Quiet, icon = EchoIcons.Person)
                                }
                                tools.onSkip?.let { onSkip -> LanguageSkip(transcript.segments, tools.skipped, onSkip) }
                                tools.top?.invoke()
                            }
                        }
                        // Each screen sits after the last line that started at or before its moment.
                        val after = ScreenAssets.byLine(transcript.segments, screens)
                        val shownLines = lines(
                            transcript.segments,
                            tools.shown,
                            tools.names,
                            text,
                            tools.activeIndex,
                            positionMs,
                            tools.foundIndex,
                            tools.kept,
                            tools.checks,
                            tools.unsaved
                        )
                        // A skipped language's lines are left out; a line without a language always shows. Their screens
                        // stay: after the last line shown before them (or the first one shown, for the leading lines).
                        val kept = shownLines.filter { !hidden(it.index) }
                        val screensAfter = ScreenAssets.keptAfter(after, shownLines.map { it.index }, kept.map { it.index })
                        itemsIndexed(kept, key = { _, line -> "line-${line.index}" }) { _, line ->
                            val i = line.index
                            Column {
                                TranscriptRow(
                                    line,
                                    tools.canPlay,
                                    tools.onPlay,
                                    onActions = { tools.onLineActions(line) },
                                    words = tools.onShareWords?.let { share ->
                                        WordsActions(
                                            share = share,
                                            ask = tools.onAskAbout?.takeIf { ask != null }?.let { about ->
                                                { words: String ->
                                                    about(words)
                                                    tab = TAB_ASK
                                                }
                                            },
                                            playFrom = tools.onPlay.takeIf { tools.canPlay }
                                        )
                                    },
                                    onUnsaved = { tools.onUnsaved(line) }
                                )
                                screensAfter[i].orEmpty().forEach { screen ->
                                    ScreenInline(screen, onOpen = { onOpenScreen(screens.indexOf(screen)) })
                                }
                            }
                        }
                    }
                }
            }
            item { Spacer(Modifier.height(EchoTokens.Space.s24)) }
        }
        // The player: one row that stays at the bottom while the transcript is read (a podcast app's mini-player).
        val instead = head.audioTrash ?: head.noSound
        if (instead != null) {
            Box(Modifier.liftsToasts(toasts)) { instead() }
        } else if (head.showPlayer) {
            EchoMiniPlayer(
                positionMs = positionMs,
                durationMs = durationMs,
                playing = playing,
                speed = speedLabel(speed),
                labels = EchoPlayerLabels(text.play, text.pause, text.back10, text.forward10, text.position, text.speed),
                onPlayPause = onPlayPause,
                onSeek = onSeek,
                modifier = Modifier.liftsToasts(toasts),
                markers = head.bookmarks.map { it.atMs }
            ) { close -> SpeedMenu(speed, onSpeed, head, follow to { follow = it }, close) }
        }
    }
}

/** The player's 1× menu: the speeds (the one playing ticked), then Skip silence and Follow, each on or off. */
@Composable
private fun SpeedMenu(
    speed: Float,
    onSpeed: (Float) -> Unit,
    head: RecordingHead,
    follow: Pair<Boolean, (Boolean) -> Unit>,
    close: () -> Unit
) {
    val c = EchoV2.colors
    Text(
        stringResource(R.string.v2_speed),
        style = EchoV2.type.captionStrong,
        color = c.textSecondary,
        modifier = Modifier.padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s8).semantics { heading() }
    )
    SPEEDS.forEach { s ->
        val on = abs(s - speed) < SPEED_TOLERANCE
        DropdownMenuItem(
            // "1.5×" reads left to right in Urdu too, as on the player's chip ("×1.5" otherwise).
            text = { Text(speedLabel(s), style = EchoV2.type.mono.copy(textDirection = TextDirection.Ltr), color = c.textPrimary) },
            trailingIcon = if (on) ({ Icon(EchoIcons.Check, null, tint = c.accentText) }) else null,
            onClick = {
                close()
                onSpeed(s)
            },
            modifier = Modifier.semantics { selected = on }
        )
    }
    com.echoledger.mobile.ui.v2.components.EchoDivider()
    head.onSkipSilence?.let { onSkip ->
        com.echoledger.mobile.ui.v2.components.EchoSwitch(head.skipSilence, onSkip, label = stringResource(R.string.v2_rec_skip_silence))
    }
    com.echoledger.mobile.ui.v2.components.EchoSwitch(follow.first, follow.second, label = stringResource(R.string.v2_rec_follow))
}

/** Two speeds this close are the same one (a speed is a float). */
private const val SPEED_TOLERANCE = 0.01f

private const val TAB_TRANSCRIPT = 0
private const val TAB_SUMMARY = 1
private const val TAB_ASK = 2

/** At most this much of the selected words starts Ask's question (its box takes 500 characters). */
private const val ASK_WORDS_MAX = 300

/** The most speakers one Speakers sheet names: the server takes 1 to 20 names at once. */
private const val SPEAKERS_MAX = 20

/** The system's share sheet for [words] (selected words in the transcript). */
private fun shareText(context: android.content.Context, words: String) {
    val send = android.content.Intent(android.content.Intent.ACTION_SEND).setType("text/plain")
        .putExtra(android.content.Intent.EXTRA_TEXT, words)
    context.startActivity(
        android.content.Intent.createChooser(send, null).addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK)
    )
}
private const val TAB_MOMENTS = 3
private const val TAB_DETAILS = 4

/** A line language's name in the screen's language ("Urdu", "اردو"), from its code. */
fun languageName(code: String, locale: java.util.Locale): String =
    java.util.Locale.forLanguageTag(code).getDisplayLanguage(locale).takeIf { it.isNotBlank() && it != code }
        ?.replaceFirstChar { it.titlecase(locale) } ?: code

/**
 * Which languages' lines show (since 2.0.0-o): one chip per language the lines were heard in, on while it shows; a tap
 * skips its lines or brings them back. Shown only when the lines are in more than one language.
 */
@Composable
private fun LanguageSkip(segments: List<SegmentDto>, skipped: Set<String>, onSkip: (String, Boolean) -> Unit) {
    val languages = remember(segments) { segments.mapNotNull { it.language }.distinct() }
    if (languages.size < 2) return
    val locale = screenLocale()
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
        Text(stringResource(R.string.v2_rec_lines_in), style = EchoV2.type.label, color = EchoV2.colors.textSecondary)
        Row(Modifier.horizontalScroll(rememberScrollState()), horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            languages.forEach { code ->
                val shown = code !in skipped
                com.echoledger.mobile.ui.v2.components.EchoChip(
                    languageName(code, locale),
                    selected = shown,
                    onClick = { onSkip(code, shown) }
                )
            }
        }
    }
}

/** Ask on a plan without AI notes: the same words and See plans as Summary's lock. */
@Composable
private fun AskLocked(onPlans: () -> Unit) {
    Column(
        Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s12),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Text(stringResource(R.string.v2_rec_ask_locked), style = EchoV2.type.body, color = EchoV2.colors.textSecondary)
        EchoButton(stringResource(R.string.v2_rec_see_plans), onPlans, kind = EchoButtonKind.Secondary)
    }
}

@Composable
private fun SummaryUnavailable() = Text(
    stringResource(R.string.v2_rec_notes_need_project),
    style = EchoV2.type.body,
    color = EchoV2.colors.textSecondary,
    modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s12)
)

@Composable
private fun DetailRows(item: LibraryItem, row: V2Row, text: V2Text, head: RecordingHead) {
    Column {
        EchoSettingRow(text.detailSource, value = row.source)
        head.device?.let { EchoSettingRow(stringResource(R.string.v2_rec_detail_device), value = it) }
        if (row.duration.isNotEmpty()) EchoSettingRow(text.detailLength, value = row.duration)
        item.languageChip?.let { EchoSettingRow(text.detailLanguage, value = it) }
        row.time.takeIf { it.isNotBlank() }?.let { EchoSettingRow(stringResource(R.string.v2_rec_detail_created), value = it) }
        item.client?.name?.let { EchoSettingRow(text.detailProject, value = it) }
        head.filedBy?.let { EchoSettingRow(stringResource(R.string.v2_rec_detail_filed_by), value = filedByWords(it)) }
        head.engine?.let { EchoSettingRow(stringResource(R.string.v2_rec_detail_engine), value = it) }
        head.fileBytes?.let {
            EchoSettingRow(stringResource(R.string.v2_rec_detail_size), value = com.echoledger.mobile.core.StorageRules.size(it))
        }
        if (item.labels.isNotEmpty()) EchoSettingRow(stringResource(R.string.v2_rec_detail_labels), value = item.labels.joinToString(", "))
        EchoSettingRow(
            stringResource(R.string.v2_rec_detail_kept),
            value = stringResource(if (item.keep) R.string.v2_rec_detail_kept_forever else R.string.v2_rec_detail_kept_rules)
        )
        if (item.pinned) EchoSettingRow(stringResource(R.string.v2_rec_detail_pinned), value = stringResource(R.string.v2_rec_detail_yes))
        if (head.bookmarks.isNotEmpty()) {
            EchoSettingRow(stringResource(R.string.v2_rec_detail_bookmarks), value = head.bookmarks.size.toString())
        }
    }
}

@Composable
private fun filedByWords(reason: com.echoledger.mobile.core.FiledBy.Reason): String = when (reason) {
    is com.echoledger.mobile.core.FiledBy.Reason.Contact -> stringResource(R.string.v2_rec_filed_contact, reason.project)
    is com.echoledger.mobile.core.FiledBy.Reason.TitleRule -> stringResource(R.string.v2_rec_filed_title, reason.text)
    is com.echoledger.mobile.core.FiledBy.Reason.AppRule -> stringResource(R.string.v2_rec_filed_app, reason.app)
    com.echoledger.mobile.core.FiledBy.Reason.Rule -> stringResource(R.string.v2_rec_filed_rule)
}

/** The recording's device, bookmarks and skip silence for the page's head (defaults: none). */
data class RecordingHead(
    val device: String? = null,
    /** Details: why it is in its project when nobody moved it there (FiledBy); null: by hand or no project. */
    val filedBy: com.echoledger.mobile.core.FiledBy.Reason? = null,
    /** Details: the engine that wrote the transcript, as the server names it; null: not said. */
    val engine: String? = null,
    val bookmarks: List<com.echoledger.mobile.data.SessionMarkerDto> = emptyList(),
    /** Plays from a bookmark; null while there is no audio to play: the bookmarks are read then, not pressed. */
    val onBookmark: ((Long) -> Unit)? = {},
    val skipSilence: Boolean = false,
    /** Null while there is no audio to play. */
    val onSkipSilence: ((Boolean) -> Unit)? = null,
    /** The player shows only with audio to play (classic: a playback address, and not "no audio"). */
    val showPlayer: Boolean = true,
    /** Share shows unless nothing was heard (classic). */
    val showShare: Boolean = true,
    /** The recording file's size (Details), null until read. */
    val fileBytes: Long? = null,
    /** EchoLedger was closed in the middle of it: one plain line under the actions says why it may end early. */
    val savedAfterClose: Boolean = false,
    /** The call's screenshots under the actions, "2 screenshots from this call · Add" (MOM-03); null: none. */
    val callShots: (@Composable () -> Unit)? = null,
    /** Moments' Add screenshots (MOM-03); null: none. */
    val addShots: (@Composable () -> Unit)? = null,
    /** In the player's place while the audio is in the Trash (STO-C): the line with Restore audio; null: not in the Trash. */
    val audioTrash: (@Composable () -> Unit)? = null,
    /** In the player's place of a recording somebody sent: why there is nothing to play; null: nothing to say. */
    val noSound: (@Composable () -> Unit)? = null
)
