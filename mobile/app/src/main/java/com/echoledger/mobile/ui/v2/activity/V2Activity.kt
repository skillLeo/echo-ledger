package com.echoledger.mobile.ui.v2.activity

import android.content.res.Resources
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.focusable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.SwipeToDismissBox
import androidx.compose.material3.SwipeToDismissBoxValue
import androidx.compose.material3.Text
import androidx.compose.material3.rememberSwipeToDismissBoxState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.rotate
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.collapse
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.expand
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.IntOffset
import com.echoledger.mobile.R
import com.echoledger.mobile.calls.MissedFix
import com.echoledger.mobile.calls.MissedItem
import com.echoledger.mobile.calls.MissedReason
import com.echoledger.mobile.calls.SkippedCalls
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.data.ActivityResponse
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.data.isReadableBy
import com.echoledger.mobile.ui.ActivityBadge
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.design.saysItsYear
import com.echoledger.mobile.ui.isProblem
import com.echoledger.mobile.ui.v2.components.EchoAvatar
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoDivider
import com.echoledger.mobile.ui.v2.components.EchoEmptyState
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoListRow
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.components.LocalRowAvatar
import com.echoledger.mobile.ui.v2.components.formatClock
import com.echoledger.mobile.ui.v2.components.timeGoesBelow
import com.echoledger.mobile.ui.v2.home.DiscardBatch
import com.echoledger.mobile.ui.v2.home.DiscardWords
import com.echoledger.mobile.ui.v2.library.LibraryModel
import com.echoledger.mobile.ui.v2.library.MenuRow
import com.echoledger.mobile.ui.v2.library.PhoneAction
import com.echoledger.mobile.ui.v2.library.RowMenuPopup
import com.echoledger.mobile.ui.v2.library.RowStatus
import com.echoledger.mobile.ui.v2.library.rememberRowPress
import com.echoledger.mobile.ui.v2.live.afterCallTitle
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.sourceName
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.util.AppClock
import java.time.LocalDate
import kotlinx.coroutines.launch

/**
 * What a Retry all did (UX-08): the server's time for it (null when the other devices couldn't be asked), how many of
 * this phone's uploads were sent again, and whether that was because the phone is offline.
 */
data class RetryAllOutcome(val requestedAt: String?, val here: Int, val offline: Boolean)

/**
 * What Retry all says it did: here and on the person's other devices; only here, offline (the connection failed) or with
 * the server not answering as it should; and never "trying again on this phone" when nothing here was sent again.
 */
fun retryAllWords(res: Resources, outcome: RetryAllOutcome): String = res.getString(
    when {
        outcome.requestedAt == null && outcome.offline ->
            if (outcome.here > 0) R.string.v2_act_retry_all_offline else R.string.v2_act_retry_all_offline_none

        outcome.requestedAt == null ->
            if (outcome.here > 0) R.string.v2_act_retry_all_unreached else R.string.v2_act_retry_all_unreached_none

        outcome.here > 0 -> R.string.v2_act_retry_all_done

        else -> R.string.v2_act_retry_all_asked
    }
)

/** The only group (2.0.0-r): uploads that didn't finish. */
const val UPLOADS_GROUP = "upload_failed"

/** Where Activity's rows and buttons lead; the shell decides the screens. */
class ActivityActions(
    val onOpenRecording: (String) -> Unit,
    val onFix: (MissedFix) -> Unit,
    val onOpenUntranscribed: () -> Unit,
    /** What needs the person changed: the bell's badge follows it. */
    val onUnread: (Int) -> Unit = {},
    val onBack: (() -> Unit)? = null,
    /** A storage alert (STO-C) opens Settings › Storage. */
    val onOpenStorage: () -> Unit = {},
    /** Something sent through a request link (`request_received`, 2.0.0-cc) opens its submission. */
    val onOpenSubmission: (String) -> Unit = {},
    /** The page after a call that was answered or that waits (md_page); null while the switch is off. */
    val onOpenPage: ((String) -> Unit)? = null
)

/**
 * Activity v2 (the bell in Library's header; classic's Activity tab): Needs action (calls waiting for Keep or Discard,
 * each with Keep and Discard and, for several, Keep all and Discard all; recordings that didn't upload, with Retry;
 * missed recordings with why in plain words and their fix; the server's unread problems; untranscribed and failed
 * ones), In progress (uploads and transcripts on their way, as on the computer), "Skipped 3 short calls" with Show and
 * Restore, then Today and Earlier. A tap marks a row read and opens its
 * recording; Mark all as read; a swipe either way dismisses a row; "You're all caught up", and "Couldn't load activity"
 * with Retry.
 */
@Composable
fun V2ActivityScreen(vm: MainViewModel, actions: ActivityActions, modifier: Modifier = Modifier, scrollToTop: Int = 0) {
    val pending by vm.pending.collectAsState()
    val missed by vm.missed.collectAsState()
    val library by vm.library.collectAsState()
    val toasts = LocalEchoToasts.current
    val scope = rememberCoroutineScope()
    val context = LocalContext.current
    val res = context.resources
    val batch = remember(toasts) { DiscardBatch(context.applicationContext, vm, toasts, scope) }
    batch.words = DiscardWords(
        one = stringResource(R.string.v2_home_discarded),
        many = { n -> res.getString(R.string.v2_home_discarded_many, n) },
        undo = EchoV2.strings.undo,
        alreadyOne = stringResource(R.string.v2_home_already_deleted),
        alreadySome = stringResource(R.string.v2_home_some_already_deleted)
    )
    val shown = library.filter { !it.deleted }
    val clients by vm.clients.collectAsState()
    val sending by com.echoledger.mobile.core.RowProgress.uploads.collectAsState()
    val text = com.echoledger.mobile.ui.v2.shell.v2Text
    val transcribingWords = stringResource(R.string.v2_lib_state_transcribing)
    val settings by vm.settings.collectAsState()
    val someoneElses = { rec: LocalRecording -> !rec.isReadableBy(settings.reader) }
    val someoneElsesLine = stringResource(R.string.v2_someone_elses)
    V2ActivityContent(
        load = { vm.activity() },
        markRead = { vm.markActivityRead(it) },
        waiting = pending.filter { it.state == "pending_decision" }.sortedByDescending { it.startedAt },
        // What Retry touches: a recording of somebody else is retried on its own row in the Library.
        failedUploads = pending.filter { it.state == "failed" && !someoneElses(it) }.map { it.id },
        untranscribed = shown.count { LibraryModel.status(it) == RowStatus.Untranscribed },
        failedTranscripts = shown.count { LibraryModel.status(it) == RowStatus.Failed },
        skipped = pending.filter { it.state == SkippedCalls.STATE },
        missed = missed,
        actions = actions,
        onKeep = { vm.decide(it.id, keep = true) },
        onSaveAudio = { vm.decide(it.id, keep = true, transcribe = false) },
        onDiscard = { batch.discard(it.id) },
        clients = clients,
        onRename = { rec, title -> vm.setPendingTitle(rec.id, title) },
        onProject = { rec, clientId -> vm.setPendingClient(rec.id, clientId) },
        failedSessions = pending.filter { it.state == "failed" && !someoneElses(it) }.mapNotNull { it.serverSessionId }.toSet(),
        // Classic's Retry: each upload that failed, sent again (retryPending only nudges the queued ones).
        onRetryUploads = { pending.filter { it.state == "failed" && !someoneElses(it) }.forEach { vm.retryUpload(it.id) } },
        loadGroups = { vm.activityGroups() },
        loadGroup = { vm.activityGroup(it) },
        onRetryAll = { vm.retryAll() },
        onRestore = { vm.restoreSkipped(it) },
        onMissedRead = { vm.readMissed(it) },
        onMissedDismiss = { vm.dismissMissed(it) },
        modifier = modifier,
        scrollToTop = scrollToTop,
        inProgress = inProgressRows(
            pending,
            shown,
            text,
            transcribingWords,
            { res.getString(R.string.v2_lib_uploading_pct, it) },
            sending,
            someoneElsesLine,
            someoneElses
        ),
        rowMenu = settings.uiFlags[com.echoledger.mobile.ui.v2.shell.UiFlags.ROW_MENU_V2] == true,
        someoneElses = someoneElses
    )
}

/** Activity without the view model (tests and pictures). */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun V2ActivityContent(
    load: suspend () -> ActivityResponse?,
    markRead: suspend (List<String>?) -> Int?,
    waiting: List<LocalRecording>,
    failedUploads: List<String>,
    untranscribed: Int,
    failedTranscripts: Int,
    skipped: List<LocalRecording>,
    missed: List<MissedItem>,
    actions: ActivityActions,
    onKeep: (LocalRecording) -> Unit,
    onDiscard: (LocalRecording) -> Unit,
    onRetryUploads: () -> Unit,
    /** Save all as audio only (2.0.5, the copy deck's bulk choice): each waiting call kept without a transcript. */
    onSaveAudio: (LocalRecording) -> Unit = onKeep,
    onRestore: (String) -> Unit,
    onMissedRead: (String) -> Unit,
    onMissedDismiss: (String) -> Unit,
    modifier: Modifier = Modifier,
    today: LocalDate = AppClock.today(),
    scrollToTop: Int = 0,
    /** The projects a waiting call can be filed under before Keep. */
    clients: List<com.echoledger.mobile.data.ClientDto> = emptyList(),
    /** A waiting call's title, typed before Keep (blank: the server names it). */
    onRename: (LocalRecording, String) -> Unit = { _, _ -> },
    /** A waiting call's project before Keep (null: no project). */
    onProject: (LocalRecording, String?) -> Unit = { _, _ -> },
    /** The server sessions of this phone's failed uploads (to tell which are in the server's group). */
    failedSessions: Set<String> = emptySet(),
    /** The server's groups (2.0.0-r); null when they can't be read (offline, an older server): no group line then. */
    loadGroups: suspend () -> List<com.echoledger.mobile.data.ActivityGroupDto>? = { null },
    /** A group's items, read when its line opens; null: those of the list read here. */
    loadGroup: suspend (String) -> List<com.echoledger.mobile.data.ActivityItemDto>? = { null },
    /** Retry all (UX-08): here and on the person's other devices; null: only this phone's Retry. */
    onRetryAll: (suspend () -> RetryAllOutcome)? = null,
    /** In progress: what is on its way ([inProgressRows]); a row with a recording opens it. */
    inProgress: List<InProgressRow> = emptyList(),
    /** The row menu (plans/ROW_MENU.md, flag row_menu_v2): a long press on a row opens its menu where the finger is. */
    rowMenu: Boolean = false,
    /** A waiting call that somebody else made on this phone: decided on its own row alone, and nothing of it is changed. */
    someoneElses: (LocalRecording) -> Boolean = { false }
) {
    val c = EchoV2.colors
    val res = LocalContext.current.resources
    val locale = screenLocale()
    var items by remember { mutableStateOf<List<com.echoledger.mobile.data.ActivityItemDto>?>(null) }
    var failed by remember { mutableStateOf(false) }
    var attempt by remember { mutableIntStateOf(0) }
    var unread by remember { mutableIntStateOf(0) }
    var seenMarked by remember { mutableStateOf(setOf<String>()) }
    var dismissed by remember { mutableStateOf(setOf<String>()) }
    val scope = rememberCoroutineScope()
    val list = rememberLazyListState()
    val toasts = LocalEchoToasts.current
    var groups by remember { mutableStateOf<List<com.echoledger.mobile.data.ActivityGroupDto>?>(null) }
    var groupOpen by rememberSaveable { mutableStateOf(false) }
    var groupItems by remember { mutableStateOf<List<com.echoledger.mobile.data.ActivityItemDto>?>(null) }
    var retrying by remember { mutableStateOf(false) }
    // Retry all emptied the group: its line (and the button that had focus) went, so focus goes to the section's heading.
    val needsHeading = remember { FocusRequester() }
    var focusHeading by remember { mutableStateOf(false) }
    val view = androidx.compose.ui.platform.LocalView.current
    val needsWords = stringResource(R.string.v2_act_needs)
    LaunchedEffect(scrollToTop) { if (scrollToTop > 0) list.animateScrollToItem(0) }
    LaunchedEffect(attempt) { groups = loadGroups() }
    LaunchedEffect(attempt) {
        val answer = load()
        failed = answer == null
        items = answer?.data.orEmpty()
        unread = answer?.unreadCount ?: 0
        actions.onUnread(ActivityBadge.server(items, missed))
        // As classic: informational items count as read once this list has shown them.
        ActivityBadge.seen(items).takeIf { it.isNotEmpty() }?.let { seen ->
            markRead(seen)?.let {
                unread = it
                seenMarked = seen.toSet()
            }
        }
    }

    fun markOne(id: String) {
        scope.launch {
            markRead(listOf(id))?.let { unread = it }
            items = items?.map { i -> if (i.id == id) i.copy(read = true) else i }
            actions.onUnread(ActivityBadge.server(items, missed))
        }
    }

    fun open(item: com.echoledger.mobile.data.ActivityItemDto) {
        if (!item.read && item.id !in seenMarked) markOne(item.id)
        val submission = item.requestSubmissionId?.takeIf { item.kind == ActivityWords.REQUEST_RECEIVED }
        when {
            item.kind == com.echoledger.mobile.notify.ActivityWorker.STORAGE_ALERT -> actions.onOpenStorage()
            submission != null -> actions.onOpenSubmission(submission)
            item.agreementId != null && actions.onOpenPage != null -> actions.onOpenPage.invoke(item.agreementId)
            else -> item.sessionId?.let(actions.onOpenRecording)
        }
    }

    fun dismiss(item: com.echoledger.mobile.data.ActivityItemDto) {
        dismissed = dismissed + item.id
        if (!item.read && item.id !in seenMarked) markOne(item.id)
    }

    // The row menu (row_menu_v2), as the computer's: Open where the row leads somewhere, Mark as read while it is
    // unread, Try again for an upload that didn't finish; a row with none of these has no menu.
    val press = rememberRowPress()
    var rowMenuAt by remember { mutableStateOf<Pair<com.echoledger.mobile.data.ActivityItemDto, IntOffset>?>(null) }
    fun menuOf(item: com.echoledger.mobile.data.ActivityItemDto) = ActivityRowMenu(
        open = item.sessionId != null || item.kind == com.echoledger.mobile.notify.ActivityWorker.STORAGE_ALERT ||
            (item.agreementId != null && actions.onOpenPage != null),
        markRead = !item.read && item.id !in seenMarked,
        retry = item.kind == "upload_failed" && !item.resolved
    )
    fun longPress(item: com.echoledger.mobile.data.ActivityItemDto): (() -> Unit)? =
        if (rowMenu && menuOf(item).any) ({ rowMenuAt = item to press.at() }) else null

    fun settleMissed(item: MissedItem, dismiss: Boolean) {
        if (dismiss) onMissedDismiss(item.ref) else onMissedRead(item.ref)
        val after = missed.map { if (it.ref == item.ref) it.copy(read = true, dismissed = it.dismissed || dismiss) else it }
        actions.onUnread(ActivityBadge.server(items, after))
        items?.firstOrNull { it.missedRecordingId != null && it.missedRecordingId == item.serverId && !it.read }?.let { markOne(it.id) }
    }
    val mine = missed.mapNotNull { it.serverId }.toSet()
    // Uploads that didn't finish, as one line (UX-08) while the server has one unresolved: its items are inside it.
    val uploads = groups?.firstOrNull { it.group == UPLOADS_GROUP && it.count > 0 }
    fun inGroup(i: com.echoledger.mobile.data.ActivityItemDto) = uploads != null && i.group == UPLOADS_GROUP && !i.resolved
    val loaded = items.orEmpty().filterNot { it.id in dismissed || it.missedRecordingId in mine }
    val problems = loaded.filter { !it.read && it.isProblem() && !inGroup(it) }
    val rest = loaded.filterNot { it in problems || inGroup(it) }
    // This phone's failed uploads the server lists in the group are retried by its Retry all; the others keep their line.
    val localOutside = if (uploads == null) failedUploads.size else failedUploads.size - failedSessions.count { it in uploads.sessionIds }
    val shownInGroup = groupItems ?: loaded.filter(::inGroup)
    fun retryAll() {
        val action = onRetryAll ?: return
        if (retrying) return
        retrying = true
        scope.launch {
            val words = try {
                val outcome = try {
                    action()
                } catch (e: kotlinx.coroutines.CancellationException) {
                    throw e
                } catch (e: Exception) {
                    // Never a spinner left turning or a crash: said as other devices not reached.
                    RetryAllOutcome(requestedAt = null, here = 0, offline = false)
                }
                groupItems = null
                groups = loadGroups()
                if (groups?.none { it.group == UPLOADS_GROUP && it.count > 0 } != false) {
                    groupOpen = false
                    focusHeading = true
                }
                retryAllWords(res, outcome)
            } finally {
                retrying = false
            }
            // The toast waits until it goes: the button is back first.
            toasts.show(words)
        }
    }
    val local = missed.filterNot { it.dismissed }
    val localNeeds = local.filter { !it.read }
    val later: List<Any> = (rest + local.filter { it.read }).sortedByDescending { row ->
        when (row) {
            is MissedItem -> row.startedAtMs

            else -> runCatching {
                java.time.OffsetDateTime.parse((row as com.echoledger.mobile.data.ActivityItemDto).at).toInstant().toEpochMilli()
            }.getOrDefault(0L)
        }
    }
    val needs = waiting.isNotEmpty() || uploads != null || localOutside > 0 || problems.isNotEmpty() || localNeeds.isNotEmpty() ||
        untranscribed > 0 || failedTranscripts > 0
    val needsNow by rememberUpdatedState(needs)
    LaunchedEffect(focusHeading) {
        if (focusHeading) {
            // With nothing left that needs the person there is no heading: the list stays where it is, focus stays, and
            // nothing is said. Otherwise the heading, near the top of the list, is brought on screen and drawn first, so
            // it can take focus.
            val moved = needsNow && run {
                list.scrollToItem(0)
                androidx.compose.runtime.withFrameNanos { }
                runCatching { needsHeading.requestFocus(androidx.compose.ui.focus.FocusDirection.Enter) }.getOrDefault(false)
            }
            // TalkBack doesn't always follow input focus, and its place went with the line: it is told where focus is now.
            val talkBack = view.context.getSystemService(android.view.accessibility.AccessibilityManager::class.java)
            if (moved && talkBack?.isTouchExplorationEnabled == true) view.announceForAccessibility(needsWords)
            focusHeading = false
        }
    }
    Column(modifier.fillMaxSize().background(c.bgCanvas)) {
        // As a tab of the person's bottom bar (the shell gives More's dots only there) a main screen: its large title, as
        // the other tabs'. Elsewhere as before.
        val barTab = actions.onBack == null && com.echoledger.mobile.ui.v2.shell.LocalMoreEntry.current != null
        EchoTopBar(stringResource(R.string.v2_act_title), onBack = actions.onBack, large = barTab) {
            if (unread > 0 || localNeeds.isNotEmpty()) {
                EchoButton(stringResource(R.string.v2_act_mark_all), {
                    scope.launch {
                        markRead(null)?.let {
                            unread = it
                            items = items?.map { i -> i.copy(read = true) }
                            actions.onUnread(0)
                        }
                        missed.filter { !it.read }.forEach { onMissedRead(it.ref) }
                    }
                }, kind = EchoButtonKind.Quiet)
            }
            // A tab of the bottom bar (sidebar_custom): a main screen, with More's dots and the avatar at the end; the dots
            // never carry Activity's own number here.
            if (actions.onBack == null) com.echoledger.mobile.ui.v2.shell.AccountButton(counted = false)
        }
        Box(Modifier.weight(1f)) {
            LazyColumn(Modifier.fillMaxSize().then(if (rowMenu) press.modifier else Modifier), state = list) {
                when {
                    failed -> item(key = "failed") {
                        EchoBanner(
                            stringResource(R.string.v2_act_error),
                            EchoBannerKind.Error,
                            Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
                            actionLabel = stringResource(R.string.v2_act_retry),
                            onAction = {
                                failed = false
                                items = null
                                attempt++
                            }
                        )
                    }

                    items == null -> item(key = "loading") { EchoSkeletonList(4) }

                    !needs && loaded.isEmpty() && local.isEmpty() && skipped.isEmpty() && inProgress.isEmpty() -> item(key = "empty") {
                        EchoEmptyState(
                            stringResource(R.string.v2_act_empty_title),
                            stringResource(R.string.v2_act_empty_body),
                            icon = EchoIcons.Bell
                        )
                    }
                }
                if (needs) {
                    item(key = "h-needs") {
                        EchoSectionHeader(stringResource(R.string.v2_act_needs), Modifier.focusRequester(needsHeading).focusable())
                    }
                    val own = waiting.filterNot(someoneElses)
                    if (own.size > 1) {
                        item(key = "waiting-all") {
                            Row(
                                Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
                                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8, Alignment.End)
                            ) {
                                EchoButton(stringResource(R.string.v2_act_discard_all), {
                                    own.forEach(onDiscard)
                                }, kind = EchoButtonKind.Plain, icon = EchoIcons.Delete)
                                EchoButton(stringResource(R.string.cc_save_audio_all), {
                                    own.forEach(onSaveAudio)
                                }, kind = EchoButtonKind.Secondary)
                            }
                        }
                    }
                    items(waiting, key = { "w-" + it.id }) { rec ->
                        WaitingCall(rec, res, onKeep, onDiscard, clients, onRename, onProject, someoneElses(rec))
                    }
                    if (uploads != null) {
                        item(key = "upload-group") {
                            val title = pluralStringResource(R.plurals.v2_act_group_uploads, uploads.count, uploads.count)
                            val toggle = {
                                if (!groupOpen && groupItems == null) scope.launch { groupItems = loadGroup(UPLOADS_GROUP) }
                                groupOpen = !groupOpen
                            }
                            val state = stringResource(if (groupOpen) R.string.v2_expanded else R.string.v2_collapsed)
                            // As the desktop's: the newest one's time, bold with the dot while any is unread. At the
                            // largest text the time goes under the words, which are never cut.
                            val at = uploads.at?.let { time(it, today, locale) }
                            val large = com.echoledger.mobile.ui.v2.theme.largeText()
                            UnreadListRow(
                                title = title,
                                meta = at.takeIf { large },
                                titleEnd = at.takeUnless { large }.orEmpty(),
                                leading = { EchoAvatar(icon = EchoIcons.Error) },
                                unread = uploads.unread > 0,
                                bold = uploads.unread > 0,
                                titleLines = if (large) Int.MAX_VALUE else 2,
                                modifier = Modifier.semantics {
                                    stateDescription = state
                                    if (groupOpen) {
                                        collapse {
                                            toggle()
                                            true
                                        }
                                    } else {
                                        expand {
                                            toggle()
                                            true
                                        }
                                    }
                                },
                                // It opens to show each one: the arrow says so (turned up while open).
                                trailing = {
                                    androidx.compose.material3.Icon(
                                        EchoIcons.Expand,
                                        contentDescription = null,
                                        tint = c.textSecondary,
                                        modifier = Modifier.rotate(if (groupOpen) 180f else 0f)
                                    )
                                },
                                onClick = { toggle() }
                            )
                        }
                        // Retry all uploads on its own line under it, at the end (as a waiting call's buttons): a long
                        // label ("تمام اپ لوڈ دوبارہ کریں" at the largest text) never squeezes the line beside it.
                        item(key = "upload-group-retry") {
                            Row(
                                Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
                                horizontalArrangement = Arrangement.End
                            ) {
                                EchoButton(
                                    stringResource(if (uploads.count == 1) R.string.v2_act_retry else R.string.v2_act_retry_all),
                                    { if (onRetryAll != null) retryAll() else onRetryUploads() },
                                    kind = EchoButtonKind.Secondary,
                                    loading = retrying,
                                    loadingText = stringResource(R.string.v2_act_retrying)
                                )
                            }
                        }
                        if (groupOpen) {
                            items(shownInGroup, key = { "g-" + it.id }) { row ->
                                ActivityRow(row, today, locale, longPress(row)) { open(row) }
                            }
                        }
                    }
                    if (localOutside > 0) {
                        item(key = "uploads") {
                            // The group's words (one verb for both lines on this screen); "safe on this phone" says whose.
                            EchoSettingRow(
                                pluralStringResource(R.plurals.v2_act_group_uploads, localOutside, localOutside),
                                subtitle = stringResource(R.string.v2_home_failed_uploads_detail),
                                icon = EchoIcons.Error,
                                trailing = {
                                    EchoButton(stringResource(R.string.v2_home_retry), onRetryUploads, kind = EchoButtonKind.Secondary)
                                }
                            )
                        }
                    }
                    items(localNeeds, key = { "m-" + it.ref }) { row ->
                        Dismissible({ settleMissed(row, dismiss = true) }) {
                            MissedRow(row, today, locale, onClick = { settleMissed(row, dismiss = false) }) {
                                settleMissed(row, dismiss = false)
                                actions.onFix(row.button)
                            }
                        }
                    }
                    items(problems, key = { "a-" + it.id }) { row ->
                        Dismissible({ dismiss(row) }) { ActivityRow(row, today, locale, longPress(row)) { open(row) } }
                    }
                    if (untranscribed > 0) {
                        item(key = "untranscribed") {
                            EchoSettingRow(
                                if (untranscribed == 1) {
                                    stringResource(R.string.v2_home_untranscribed_one)
                                } else {
                                    stringResource(R.string.v2_home_untranscribed, untranscribed)
                                },
                                icon = EchoIcons.Transcribe,
                                onClick = actions.onOpenUntranscribed
                            )
                        }
                    }
                    if (failedTranscripts > 0) {
                        item(key = "failed-transcripts") {
                            EchoSettingRow(
                                if (failedTranscripts == 1) {
                                    stringResource(R.string.v2_home_failed_transcript_one)
                                } else {
                                    stringResource(R.string.v2_home_failed_transcripts, failedTranscripts)
                                },
                                icon = EchoIcons.Error,
                                onClick = actions.onOpenUntranscribed
                            )
                        }
                    }
                }
                if (inProgress.isNotEmpty()) {
                    item(key = "h-moving") { EchoSectionHeader(stringResource(R.string.v2_act_in_progress)) }
                    items(inProgress, key = { "p-" + it.id }) { row ->
                        EchoSettingRow(
                            row.title,
                            subtitle = row.line,
                            icon = if (row.recordingId == null) EchoIcons.Upload else EchoIcons.Transcribe,
                            onClick = row.recordingId?.let { id -> { actions.onOpenRecording(id) } }
                        )
                    }
                }
                if (skipped.isNotEmpty()) item(key = "skipped") { SkippedLine(skipped, onRestore) }
                later.groupBy { row ->
                    val at = if (row is MissedItem) {
                        java.time.Instant.ofEpochMilli(row.startedAtMs).toString()
                    } else {
                        (row as com.echoledger.mobile.data.ActivityItemDto).at
                    }
                    com.echoledger.mobile.ui.design.dateGroup(at, today) == "Today"
                }.toSortedMap(compareBy { !it }).forEach { (isToday, rows) ->
                    item(key = "h-$isToday") {
                        EchoSectionHeader(stringResource(if (isToday) R.string.v2_act_today else R.string.v2_act_earlier))
                    }
                    items(rows, key = {
                        if (it is MissedItem) "m-" + it.ref else "a-" + (it as com.echoledger.mobile.data.ActivityItemDto).id
                    }) { row ->
                        if (row is MissedItem) {
                            Dismissible({ settleMissed(row, dismiss = true) }) {
                                MissedRow(row, today, locale, onClick = null) { actions.onFix(row.button) }
                            }
                        } else {
                            val item = row as com.echoledger.mobile.data.ActivityItemDto
                            Dismissible({ dismiss(item) }) { ActivityRow(item, today, locale, longPress(item)) { open(item) } }
                        }
                    }
                }
                item { Box(Modifier.padding(bottom = EchoTokens.Space.s24)) }
            }
            // Back to top (UX-25).
            com.echoledger.mobile.ui.v2.components.EchoBackToTop(list, Modifier.align(Alignment.BottomEnd))
        }
    }
    rowMenuAt?.let { (item, at) ->
        val menu = menuOf(item)
        val close = { rowMenuAt = null }
        RowMenuPopup(at, close) {
            if (menu.open) {
                MenuRow(PhoneAction.OpenPlace, {
                    close()
                    open(item)
                })
            }
            if (menu.markRead) {
                MenuRow(PhoneAction.MarkRead, {
                    close()
                    markOne(item.id)
                })
            }
            if (menu.retry) {
                if (menu.open || menu.markRead) EchoDivider()
                MenuRow(PhoneAction.Retry, {
                    close()
                    if (onRetryAll != null) retryAll() else onRetryUploads()
                })
            }
        }
    }
}

/** What an Activity row's menu offers (row_menu_v2); [any] false: the row has no menu. */
internal data class ActivityRowMenu(val open: Boolean, val markRead: Boolean, val retry: Boolean) {
    val any get() = open || markRead || retry
}

/** A row that a swipe either way dismisses ("Dismiss" behind it). */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun Dismissible(onDismiss: () -> Unit, content: @Composable () -> Unit) {
    val state = rememberSwipeToDismissBoxState()
    LaunchedEffect(state.currentValue) { if (state.currentValue != SwipeToDismissBoxValue.Settled) onDismiss() }
    SwipeToDismissBox(
        state = state,
        backgroundContent = {
            Box(
                Modifier.fillMaxSize().background(EchoV2.colors.bgSubtle).padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
                contentAlignment = Alignment.CenterEnd
            ) { Text(stringResource(R.string.v2_act_dismiss), style = EchoV2.type.label, color = EchoV2.colors.textSecondary) }
        }
    ) { Box(Modifier.background(EchoV2.colors.bgCanvas)) { content() } }
}

/** The row's time ("8:00 AM", "Mon", "10 Nov"), kept left to right inside Urdu so "AM" stays after the hour. */
private fun time(at: String?, today: LocalDate, locale: java.util.Locale): String =
    "\u2066" + LibraryModel.latinDigits(com.echoledger.mobile.ui.design.rowTime(at, today, locale = locale)) + "\u2069"

@Composable
private fun ActivityRow(
    item: com.echoledger.mobile.data.ActivityItemDto,
    today: LocalDate,
    locale: java.util.Locale,
    onLongClick: (() -> Unit)? = null,
    onClick: () -> Unit
) {
    val res = LocalContext.current.resources
    val title = ActivityWords.title(res, item, locale)
    UnreadListRow(
        title = title,
        meta = ActivityWords.meta(res, item),
        titleEnd = time(item.at, today, locale),
        // 2.0.0-aa: the person the item is about, for the kinds that show a face (ActivityPeople.KINDS).
        leading = { ActivityPeople.shownPerson(item)?.let { ActorAvatar(it) } ?: EchoAvatar(icon = ActivityWords.icon(item)) },
        unread = !item.read,
        onClick = onClick,
        onLongClick = onLongClick,
        onLongClickLabel = onLongClick?.let { stringResource(R.string.v2_row_menu, title) }
    )
}

/** An Activity row's icon and title, as classic has them, the title in the screen's language for the kinds it knows. */
object ActivityWords {
    /**
     * The kind's icon: the check of a problem that is over (UX-08), the missed call, the server's own problem
     * (server_problem) as a server, a problem, a warning (unusual use: the only sign of what it is, as the web's
     * triangle), a device, the check of a transcript done, else the neutral bell (as the web and the desktop; never a
     * check for something that isn't done).
     */
    fun icon(item: com.echoledger.mobile.data.ActivityItemDto): androidx.compose.ui.graphics.vector.ImageVector {
        val kind = item.kind.orEmpty()
        return when {
            item.resolved -> EchoIcons.Check
            kind == com.echoledger.mobile.notify.ActivityWorker.STORAGE_ALERT -> EchoIcons.Storage
            kind == "missed_recording" -> EchoIcons.Missed
            kind == SERVER_PROBLEM -> EchoIcons.Server
            item.isProblem() -> EchoIcons.Error
            kind == "unusual_usage" -> EchoIcons.Warning
            kind.contains("device") -> EchoIcons.Devices
            kind == "transcript_ready" -> EchoIcons.Check
            kind == REQUEST_RECEIVED -> EchoIcons.RequestFiles
            else -> EchoIcons.Bell
        }
    }

    /** The server lacks what uploads need (2.0.0-v, super admins only). */
    const val SERVER_PROBLEM = "server_problem"

    /** Something came through a request link (2.0.0-cc): a message, voice notes, files. */
    const val REQUEST_RECEIVED = "request_received"

    /** The row's line under the title: the server's body, then how often it happened ("3 times", 2.0.0-r). */
    fun meta(res: Resources, item: com.echoledger.mobile.data.ActivityItemDto): String? = listOfNotNull(
        item.body.ifBlank { null },
        item.repeatCount.takeIf { it > 1 }?.let { res.getQuantityString(R.plurals.v2_act_times, it, it) }
    ).joinToString(" · ").ifBlank { null }

    private fun known(item: com.echoledger.mobile.data.ActivityItemDto): Int? = known(item.kind.orEmpty(), item.resolved)

    private fun known(kind: String, resolved: Boolean): Int? = when {
        kind == "upload_failed" && resolved -> R.string.v2_act_k_uploaded
        kind == SERVER_PROBLEM && resolved -> R.string.v2_act_k_server_fixed
        kind == SERVER_PROBLEM -> R.string.v2_act_k_server_problem
        kind == "upload_failed" -> R.string.v2_act_k_upload_failed
        kind == "transcript_ready" -> R.string.v2_act_k_transcript_ready
        kind == "transcript_failed" -> R.string.v2_act_k_transcript_failed
        kind.contains("device") -> R.string.v2_act_k_device
        else -> null
    }

    /**
     * The server writes its titles in English ("Upload failed — retry", "Pixel 9 signed in"); English shows them as
     * they are, another language shows the phone's own words for the kinds it knows (the server's title otherwise).
     */
    fun title(res: Resources, item: com.echoledger.mobile.data.ActivityItemDto, locale: java.util.Locale): String {
        val server = item.title.ifBlank { res.getString(R.string.v2_act_update) }
        if (locale.language == "en") return server
        return known(item)?.let(res::getString) ?: server
    }
}

/**
 * A row as [EchoListRow] lays it out (72 dp, the avatar, the title and time, one meta line), with the unread dot just
 * before the title, as classic has it.
 */
// TODO-DS: an unread mark on EchoListRow's title; until then this row copies its layout.
@Composable
private fun UnreadListRow(
    title: String,
    meta: String?,
    titleEnd: String,
    leading: @Composable () -> Unit,
    unread: Boolean,
    onClick: (() -> Unit)?,
    bold: Boolean = true,
    modifier: Modifier = Modifier,
    /** The title's lines at the phone's text size (two at the largest either way). */
    titleLines: Int = 1,
    trailing: (@Composable () -> Unit)? = null,
    /** The row menu's long press (row_menu_v2), with a light vibration; null: none. */
    onLongClick: (() -> Unit)? = null,
    onLongClickLabel: String? = null
) {
    val c = EchoV2.colors
    val type = EchoV2.type
    // A time with its year is longer: beside it the title has a second line, and with larger text the time goes under it.
    val twoLines = com.echoledger.mobile.ui.v2.theme.largeText() || saysItsYear(titleEnd)
    val timeBelow = timeGoesBelow(titleEnd)
    Row(
        modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = EchoTokens.Component.listRowHeightMobileTall)
            .then(
                when {
                    onLongClick != null -> Modifier.combinedClickable(
                        onLongClickLabel = onLongClickLabel,
                        onLongClick = onLongClick,
                        onClick = onClick ?: {}
                    )

                    onClick != null -> Modifier.clickable(onClick = onClick)

                    else -> Modifier
                }
            )
            .semantics(mergeDescendants = true) {}
            .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
    ) {
        leading()
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                if (unread) UnreadDot()
                Text(
                    title,
                    style = type.content(title, if (bold) type.bodyStrong else type.body),
                    color = c.textPrimary,
                    maxLines = if (twoLines) maxOf(2, titleLines) else titleLines,
                    overflow = TextOverflow.Ellipsis,
                    textAlign = com.echoledger.mobile.ui.v2.components.startAlign(),
                    modifier = Modifier.weight(1f)
                )
                if (titleEnd.isNotEmpty() && !timeBelow) TitleEnd(titleEnd)
            }
            if (timeBelow) TitleEnd(titleEnd)
            meta?.let {
                Text(
                    it,
                    style = type.content(it, type.meta),
                    color = c.textSecondary,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                    textAlign = com.echoledger.mobile.ui.v2.components.startAlign(),
                    modifier = Modifier.fillMaxWidth()
                )
            }
        }
        trailing?.invoke()
    }
}

@Composable
private fun TitleEnd(time: String) = Text(time, style = EchoV2.type.mono, color = EchoV2.colors.textSecondary, maxLines = 1)

@Composable
private fun UnreadDot() = Box(
    Modifier
        .size(EchoTokens.Component.statusDotSize)
        .background(EchoV2.colors.accent, androidx.compose.foundation.shape.CircleShape)
)

/** A missed recording: "Missed recording", the call and its length, why in plain words, and the fix. */
@Composable
private fun MissedRow(item: MissedItem, today: LocalDate, locale: java.util.Locale, onClick: (() -> Unit)?, onFix: () -> Unit) {
    val res = LocalContext.current.resources
    val app = SourceApp.from(item.app)
    val call = listOfNotNull(
        if (app == SourceApp.PHONE_CALL) {
            stringResource(R.string.v2_act_phone_call)
        } else {
            stringResource(R.string.v2_act_app_call, sourceName(res, item.app))
        },
        item.durationS?.let { formatClock(it * 1000) }
    ).joinToString(" · ")
    Column {
        UnreadListRow(
            title = stringResource(R.string.v2_act_missed),
            meta = call,
            titleEnd = time(java.time.Instant.ofEpochMilli(item.startedAtMs).toString(), today, locale),
            leading = { EchoAvatar(icon = EchoIcons.Missed) },
            unread = !item.read,
            onClick = onClick
        )
        // Why and the fix start under the row's text, after the avatar column.
        val textStart = EchoTokens.Layout.pagePaddingMobile + EchoTokens.Component.avatarSize + EchoTokens.Space.s16
        Text(
            MissedWords.why(res, item),
            style = EchoV2.type.caption,
            color = EchoV2.colors.textSecondary,
            modifier = Modifier.padding(start = textStart, end = EchoTokens.Layout.pagePaddingMobile)
        )
        EchoButton(
            MissedWords.fix(res, item.button),
            onFix,
            Modifier.padding(
                start = textStart,
                end = EchoTokens.Layout.pagePaddingMobile,
                top = EchoTokens.Space.s8,
                bottom = EchoTokens.Space.s8
            ),
            kind = EchoButtonKind.Secondary
        )
    }
}

/** A missed recording's reason and fix in the screen's language (the phone's own sentences, never free text). */
object MissedWords {
    private val sentences = mapOf(
        MissedReason.PHONE_LINE to R.string.v2_act_why_line,
        "Android did not let auto-record start in the background." to R.string.v2_act_why_background,
        "Auto-record was not running when the call started." to R.string.v2_act_why_not_running
    ) + MissedReason.entries.associate { it.detail to whyOf(it) }

    private fun whyOf(reason: MissedReason): Int = when (reason) {
        MissedReason.HELPER_NOT_ARMED -> R.string.v2_act_why_helper
        MissedReason.PERMISSION -> R.string.v2_act_why_permission
        MissedReason.DETECTION -> R.string.v2_act_why_detection
        MissedReason.MIC_BUSY -> R.string.v2_act_why_mic_busy
        MissedReason.CRASH -> R.string.v2_act_why_crash
        MissedReason.PLAN -> R.string.v2_act_why_plan
        MissedReason.UNKNOWN -> R.string.v2_act_why_unknown
    }

    fun why(res: Resources, item: MissedItem): String = sentences[item.detail]?.let(res::getString)
        ?: item.detail.ifBlank { res.getString(whyOf(MissedReason.of(item.reason))) }

    fun fix(res: Resources, fix: MissedFix): String = res.getString(
        when (fix) {
            MissedFix.START_HELPER -> R.string.v2_act_fix_start_helper
            MissedFix.PERMISSIONS -> R.string.v2_act_fix_permissions
            MissedFix.TEST -> R.string.v2_act_fix_test
            MissedFix.CHECK -> R.string.v2_act_fix_check
            MissedFix.PLANS -> R.string.v2_act_fix_plans
            MissedFix.TURN_ON -> R.string.v2_act_fix_turn_on
        }
    )
}

/** "Skipped 3 short calls" with Show and Hide; each with what it was and Restore. */
@Composable
private fun SkippedLine(skipped: List<LocalRecording>, onRestore: (String) -> Unit) {
    val c = EchoV2.colors
    val res = LocalContext.current.resources
    var open by remember { mutableStateOf(false) }
    Column(Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s4)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text(
                if (skipped.size ==
                    1
                ) {
                    stringResource(R.string.v2_act_skipped_one)
                } else {
                    stringResource(R.string.v2_act_skipped, skipped.size)
                },
                style = EchoV2.type.caption,
                color = c.textSecondary,
                modifier = Modifier.weight(1f)
            )
            EchoButton(stringResource(if (open) R.string.v2_act_hide else R.string.v2_act_show), {
                open = !open
            }, kind = EchoButtonKind.Quiet)
        }
        if (open) {
            skipped.sortedByDescending { it.startedAt }.forEach { rec ->
                Row(verticalAlignment = Alignment.CenterVertically) {
                    val reason = when (SkippedCalls.reasonOf(rec)) {
                        SkippedCalls.Reason.NOT_ANSWERED -> R.string.v2_act_skip_not_answered
                        SkippedCalls.Reason.TOO_SHORT -> R.string.v2_act_skip_too_short
                        SkippedCalls.Reason.NO_SPEECH -> R.string.v2_act_skip_no_speech
                        null -> R.string.v2_act_skip_other
                    }
                    Text(
                        listOf(sourceName(res, rec.sourceApp), formatClock(rec.durationMs), stringResource(reason)).joinToString(" · "),
                        style = EchoV2.type.body,
                        color = c.textPrimary,
                        maxLines = 1,
                        overflow = androidx.compose.ui.text.style.TextOverflow.Ellipsis,
                        modifier = Modifier.weight(1f)
                    )
                    EchoButton(stringResource(R.string.v2_act_restore), { onRestore(rec.id) }, kind = EchoButtonKind.Quiet)
                }
            }
        }
    }
}

/**
 * A call waiting for Keep or Discard (classic's card): who and how long; a tap on it renames it (Rename), Project ▾ files
 * it, then Discard and Keep. The title and project are kept on the phone and go with the upload. One of [someoneElses] says
 * only that, with its app and its length: there is nothing to name or to file, only Discard and Keep.
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun WaitingCall(
    rec: LocalRecording,
    res: Resources,
    onKeep: (LocalRecording) -> Unit,
    onDiscard: (LocalRecording) -> Unit,
    clients: List<com.echoledger.mobile.data.ClientDto>,
    onRename: (LocalRecording, String) -> Unit,
    onProject: (LocalRecording, String?) -> Unit,
    someoneElses: Boolean = false
) {
    val c = EchoV2.colors
    var renaming by remember { mutableStateOf(false) }
    var filing by remember { mutableStateOf(false) }
    val project = clients.firstOrNull { it.id == rec.clientId }?.name
    val title = afterCallTitle(res, rec)
    if (renaming && !someoneElses) {
        var words by remember { mutableStateOf(rec.title.orEmpty()) }
        com.echoledger.mobile.ui.v2.components.EchoBottomSheet(onDismiss = {
            renaming = false
        }, title = stringResource(R.string.v2_lib_rename)) {
            Column(
                Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
            ) {
                com.echoledger.mobile.ui.v2.components.EchoTextField(
                    words,
                    { words = it.take(200) },
                    stringResource(R.string.v2_lib_title),
                    placeholder = title
                )
                EchoButton(stringResource(R.string.v2_lib_save), {
                    renaming = false
                    onRename(rec, words.trim())
                }, Modifier.fillMaxWidth())
            }
        }
    }
    if (filing && !someoneElses) {
        com.echoledger.mobile.ui.v2.components.EchoBottomSheet(onDismiss = {
            filing = false
        }, title = stringResource(R.string.v2_lib_project)) {
            com.echoledger.mobile.ui.v2.components.EchoRadio(rec.clientId == null, {
                filing = false
                onProject(rec, null)
            }, stringResource(R.string.v2_lib_no_project))
            clients.forEach { p ->
                com.echoledger.mobile.ui.v2.components.EchoRadio(rec.clientId == p.id, {
                    filing = false
                    onProject(rec, p.id)
                }, p.name)
            }
        }
    }
    Column {
        EchoListRow(
            title = title,
            // A Delete lost when EchoLedger closed says so (2.0.5): the call is back to choose again. One EchoLedger was
            // closed in says that too.
            meta = listOfNotNull(
                stringResource(com.echoledger.mobile.ui.v2.live.waitingWords(LocalContext.current, rec, someoneElses)),
                project
            ).joinToString(" · "),
            metaEnd = { Text(formatClock(rec.durationMs + 500), style = EchoV2.type.mono, color = c.textSecondary) },
            leading = { LocalRowAvatar(rec.sourceApp, com.echoledger.mobile.ui.v2.live.localPerson(rec)) },
            tall = true,
            onClickLabel = stringResource(R.string.v2_lib_rename).takeUnless { someoneElses },
            onClick = { renaming = true }.takeUnless { someoneElses }
        )
        if (someoneElses) com.echoledger.mobile.ui.v2.library.SomeoneElsesLine()
        FlowRow(
            Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8, Alignment.End)
        ) {
            if (clients.isNotEmpty() && !someoneElses) {
                // TalkBack hears "Project: Acme Holdings" (or "Project" before one is chosen), not the name alone.
                val projectWords =
                    project?.let { stringResource(R.string.v2_act_project_named, it) } ?: stringResource(R.string.v2_lib_project)
                EchoButton(
                    project ?: stringResource(R.string.v2_lib_project),
                    { filing = true },
                    Modifier.semantics { contentDescription = projectWords },
                    kind = EchoButtonKind.Quiet,
                    icon = EchoIcons.Folder
                )
            }
            EchoButton(stringResource(R.string.v2_home_discard), { onDiscard(rec) }, kind = EchoButtonKind.Plain, icon = EchoIcons.Delete)
            EchoButton(stringResource(R.string.v2_home_keep), { onKeep(rec) }, kind = EchoButtonKind.Secondary)
        }
    }
}
