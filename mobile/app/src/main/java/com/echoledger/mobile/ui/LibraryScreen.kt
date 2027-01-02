package com.echoledger.mobile.ui

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.background
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.ArrowBack
import androidx.compose.material.icons.automirrored.rounded.KeyboardArrowRight
import androidx.compose.material.icons.automirrored.rounded.Sort
import androidx.compose.material.icons.rounded.Close
import androidx.compose.material.icons.rounded.Delete
import androidx.compose.material.icons.rounded.History
import androidx.compose.material.icons.rounded.KeyboardArrowDown
import androidx.compose.material.icons.rounded.MoreVert
import androidx.compose.material.icons.rounded.PushPin
import androidx.compose.material.icons.rounded.Search
import androidx.compose.material.icons.rounded.SearchOff
import androidx.compose.material.icons.rounded.VideoLibrary
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.SwipeToDismissBox
import androidx.compose.material3.SwipeToDismissBoxValue
import androidx.compose.material3.Text
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.material3.rememberSwipeToDismissBoxState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.core.Bookmarks
import com.echoledger.mobile.core.Density
import com.echoledger.mobile.core.ItemStatus
import com.echoledger.mobile.core.LibraryFilters
import com.echoledger.mobile.core.LibraryGrouping
import com.echoledger.mobile.core.LibraryQuery
import com.echoledger.mobile.core.LibraryViewChoice
import com.echoledger.mobile.core.Organise
import com.echoledger.mobile.core.Readiness
import com.echoledger.mobile.core.ReadyChip
import com.echoledger.mobile.core.ServerBanners
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.data.SearchItemDto
import com.echoledger.mobile.data.isReadableBy
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.ui.design.BannerKind
import com.echoledger.mobile.ui.design.BarIcon
import com.echoledger.mobile.ui.design.DropdownMenu
import com.echoledger.mobile.ui.design.EchoEmptyState
import com.echoledger.mobile.ui.design.EchoTopBar
import com.echoledger.mobile.ui.design.InlineBanner
import com.echoledger.mobile.ui.design.LibraryItemRow
import com.echoledger.mobile.ui.design.ListPadding
import com.echoledger.mobile.ui.design.RecordingRow
import com.echoledger.mobile.ui.design.SearchPill
import com.echoledger.mobile.ui.design.SectionHeader
import com.echoledger.mobile.ui.design.SelectionBar
import com.echoledger.mobile.ui.design.SkeletonRow
import com.echoledger.mobile.ui.design.SourceAppTile
import com.echoledger.mobile.ui.design.Spinner
import com.echoledger.mobile.ui.design.UndoSnackbar
import com.echoledger.mobile.ui.design.dateGroup
import com.echoledger.mobile.ui.design.rowTime
import java.time.LocalDate
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/**
 * The Library (since v1.3): a search pill, filter chips, calls waiting for Keep or Discard, then every recording under
 * sticky date headers. Long-press a row or tap its icon to select; swipe right to pin, left to delete (with Undo); pull
 * down to sync. While searching, titles and transcript matches are listed instead.
 */
@OptIn(ExperimentalFoundationApi::class, ExperimentalMaterial3Api::class)
@Composable
fun LibraryScreen(
    vm: MainViewModel,
    readiness: Readiness,
    onReady: () -> Unit,
    onOpenAt: (LibraryItem, Long) -> Unit = { _, _ -> },
    waiting: List<LocalRecording> = emptyList(),
    onOpenWaiting: () -> Unit = {},
    onSelecting: (Boolean) -> Unit = {},
    scrollToTop: Int = 0,
    today: LocalDate = LocalDate.now(),
    /** Privacy & data at the account's switch (the one-time "Private during calls is now on" notice's Settings). */
    onPrivacy: () -> Unit = {},
    onOpen: (LibraryItem) -> Unit
) {
    val items by vm.library.collectAsState()
    val pendingLocal by vm.pending.collectAsState()
    val uploading = pendingLocal.filter { it.state in UPLOADING_STATES }
    // Live status (since 1.3.2): while something is uploading or being transcribed, the list asks again every 5 s,
    // and stops by itself once all is done.
    // Since v1.5 (Phase 1C) also while views are being made, so "Improving… 60%" moves and goes.
    val busy = uploading.any { it.state in MOVING_STATES } ||
        items.any { ItemStatus.of(it) == ItemStatus.PROCESSING || it.transcript?.views?.status == "making" }
    val sending by com.echoledger.mobile.core.RowProgress.uploads.collectAsState()
    LaunchedEffect(busy) {
        while (busy) {
            kotlinx.coroutines.delay(LIVE_REFRESH_MS)
            vm.reloadLocal()
            vm.refreshQuietly()
        }
    }
    val syncing by vm.syncing.collectAsState()
    val offline by vm.offline.collectAsState()
    val clients by vm.clients.collectAsState()
    var filters by remember { mutableStateOf(LibraryFilters()) }
    // Since v1.6 (Phase 1C D1/D4): Group by, Sort by and Density from the View sheet, remembered per view on this phone.
    val appSettings by vm.settings.collectAsState()
    val viewKey = LibraryGrouping.viewKey(filters)
    val choice = appSettings.libraryViews[viewKey] ?: LibraryViewChoice.DEFAULT
    val sort = choice.sortBy
    val opened = appSettings.libraryOpened
    var viewOpen by remember { mutableStateOf(false) }
    if (viewOpen) {
        LibraryViewSheet(choice, onChoose = { change ->
            vm.updateSettings {
                it.copy(
                    libraryViews =
                        it.libraryViews + (viewKey to change(it.libraryViews[viewKey] ?: LibraryViewChoice.DEFAULT))
                )
            }
        }, onDismiss = { viewOpen = false })
    }
    var binOpen by remember { mutableStateOf(false) }
    var menuOpen by remember { mutableStateOf(false) }
    var picked by remember { mutableStateOf<Set<String>>(emptySet()) }
    var selecting by remember { mutableStateOf(false) }
    // Since v1.6 (P5.1): groups folded away by their name or arrow (this visit only).
    var folded by rememberSaveable { mutableStateOf(emptySet<String>()) }
    var query by rememberSaveable { mutableStateOf("") }
    var searching by rememberSaveable { mutableStateOf(false) }
    // The last five searches, kept on this phone across restarts (never in a settings export).
    val recent = appSettings.recentSearches
    fun keepSearch(words: String) {
        vm.updateSettings { s ->
            s.copy(recentSearches = (listOf(words) + s.recentSearches.filterNot { it.equals(words, ignoreCase = true) }).take(5))
        }
    }
    var deleted by remember { mutableStateOf<LibraryItem?>(null) }
    val scope = rememberCoroutineScope()
    val context = LocalContext.current
    val focus = LocalFocusManager.current
    val list = rememberLazyListState()
    LaunchedEffect(scrollToTop) { if (scrollToTop > 0) list.animateScrollToItem(0) }
    val q = query.trim().lowercase()
    var found by remember { mutableStateOf<List<SearchItemDto>>(emptyList()) }
    // Two characters search every transcript on the server too (titles are matched on the phone).
    LaunchedEffect(q) {
        if (q.length < 2) {
            found = emptyList()
        } else {
            delay(350)
            found = vm.search(q)
        }
    }
    LaunchedEffect(deleted) { if (deleted != null) delay(5_000).also { deleted = null } }
    // Worked out again only when what they depend on changes, not on every recomposition (since 1.3.2: less lag).
    val folders = remember(items, clients) { Organise.folders(items, clients) }
    val labels = remember(items) { Organise.labels(items) }
    val visible = remember(items, filters, query, sort, opened) { LibraryQuery.apply(items, filters, query, sort, opened = opened) }
    val grouped = remember(visible, choice.groupBy, sort, today) {
        LibraryGrouping.groups(visible, choice.groupBy, sort) { dateGroup(it.startedAt, today) }
    }
    val compact = choice.densityOf == Density.COMPACT
    val ticked = remember(picked, visible) { visible.mapTo(HashSet()) { it.id }.let { ids -> picked.filter { it in ids }.toSet() } }
    val inSelection = selecting && ticked.isNotEmpty()
    LaunchedEffect(inSelection) { onSelecting(inSelection) }
    LaunchedEffect(ticked.isEmpty()) { if (ticked.isEmpty()) selecting = false }
    fun toggle(item: LibraryItem) {
        selecting = true
        picked = if (item.id in picked) picked - item.id else picked + item.id
    }
    fun leaveSearch() {
        if (q.isNotEmpty()) keepSearch(query.trim())
        query = ""
        searching = false
        focus.clearFocus(force = true)
    }
    BackHandler(enabled = inSelection) { picked = emptySet() }
    BackHandler(enabled = searching && !inSelection) { leaveSearch() }
    fun run(ids: List<String>, action: String, clientId: String? = null, label: String? = null) = scope.launch {
        if (vm.bulk(ids, action, clientId, label) != null && action == "delete") picked = emptySet()
    }
    var renaming by remember { mutableStateOf<LibraryItem?>(null) }
    renaming?.let { item ->
        RenameDialog(item.title.orEmpty(), own = ownTitle(item), onRename = { title ->
            renaming = null
            scope.launch {
                if (vm.organise(item.id, title = title)) {
                    picked = emptySet()
                    vm.showMessage(if (title.isEmpty()) "Back to the title EchoLedger gives it" else "Renamed")
                }
            }
        }, onDismiss = { renaming = null })
    }
    // Since v1.8.1 (bug P-002): a recording that never reached the server is deleted only after this question.
    var deletingUpload by remember { mutableStateOf<String?>(null) }
    deletingUpload?.let { id ->
        ConfirmDialog(DELETE_NOT_UPLOADED, "Delete", onConfirm = {
            deletingUpload = null
            vm.deleteNotUploaded(id)
        }, onDismiss = { deletingUpload = null })
    }

    Box(Modifier.fillMaxSize()) {
        Column(Modifier.fillMaxSize()) {
            if (inSelection) {
                val ids = ticked.toList()
                SelectionBar(ids.size, onClose = { picked = emptySet() }) {
                    SelectionActions(
                        count = ids.size,
                        folders = folders,
                        labels = labels,
                        onSelectAll = { picked = visible.map { it.id }.toSet() },
                        onMove = { run(ids, "move", clientId = it) },
                        onCreateClient = { name -> scope.launch { vm.createClient(name)?.let { run(ids, "move", clientId = it.id) } } },
                        onLabel = { label, add -> run(ids, if (add) "label" else "unlabel", label = label) },
                        onPin = { run(ids, if (it) "pin" else "unpin") },
                        onKeep = { run(ids, if (it) "keep" else "unkeep") },
                        onExport = { format -> scope.launch { vm.exportSelected(ids, format)?.let { shareFile(context, it) } } },
                        onDelete = { run(ids, "delete") },
                        onRename = { renaming = items.firstOrNull { it.id == ids.singleOrNull() } },
                        // Contract 2.0.0-y: what wasn't done stays selected, and the message says how many.
                        onRead = { read ->
                            scope.launch {
                                val done = vm.setOpened(ids, read)
                                // Only what was done or is gone leaves: a tick changed meanwhile, or one a filter hides, stays.
                                picked = picked - done.done - done.notFound
                                vm.showMessage(classicOpenedWords(context.resources, done, read))
                            }
                        },
                        keepHours = appSettings.trashKeepHours
                    )
                }
            } else if (!searching) {
                EchoTopBar("Library", actions = {
                    ReadyChipView(readiness.chip, onReady, Modifier.padding(end = Space.s1))
                    Box {
                        BarIcon(Icons.Rounded.MoreVert, "More", { menuOpen = true })
                        DropdownMenu(expanded = menuOpen, onDismissRequest = { menuOpen = false }) {
                            DropdownMenuItem(text = { Text("Select") }, onClick = {
                                menuOpen = false
                                selecting = true
                                visible.firstOrNull()?.let { picked = setOf(it.id) }
                            })
                            DropdownMenuItem(text = { Text("Sync now") }, onClick = {
                                menuOpen = false
                                vm.refresh()
                            })
                            DropdownMenuItem(text = { Text("Trash") }, onClick = {
                                menuOpen = false
                                binOpen = !binOpen
                            })
                        }
                    }
                })
            }
            if (!inSelection) {
                SearchField(
                    query = query,
                    onQuery = {
                        query = it
                        if (it.isNotEmpty()) searching = true
                    },
                    searching = searching,
                    onOpen = { searching = true },
                    onLeave = { leaveSearch() },
                    onSubmit = {
                        if (q.isNotEmpty()) {
                            keepSearch(query.trim())
                        }
                    },
                    trailing = {
                        BarIcon(Icons.AutoMirrored.Rounded.Sort, "View: group, sort and density", { viewOpen = true })
                    }
                )
                if (!searching && items.any { !it.deleted }) {
                    Spacer(Modifier.height(Space.s3))
                    FilterChips(
                        filters,
                        { filters = it },
                        items,
                        folders,
                        labels,
                        remember(items) { Bookmarks.tags(items) },
                        remember(items) { Organise.counts(items) }
                    )
                    Spacer(Modifier.height(Space.s1))
                }
            }
            PullToRefreshBox(isRefreshing = syncing && vm.hasSynced(), onRefresh = { vm.refresh() }, modifier = Modifier.weight(1f)) {
                LazyColumn(Modifier.fillMaxSize(), state = list, contentPadding = ListPadding) {
                    // What is on its way to the server, also above an empty Library (since v1.8.1, bug P-077): a waiting
                    // or failed upload is this phone's only copy and must always be seen.
                    fun androidx.compose.foundation.lazy.LazyListScope.uploadRows() {
                        if (uploading.isEmpty() || filters.count > 0) return
                        item(key = "h-uploading") { SectionHeader("Uploading") }
                        itemsIndexed(uploading, key = { _, it -> "u-${it.id}" }) { i, rec ->
                            val someoneElses = !rec.isReadableBy(appSettings.reader)
                            UploadingRow(
                                rec = rec,
                                title = rec.title ?: Notifications.decisionText(rec, null).substringBefore(" · "),
                                time = rowTime(rec.startedAt, today),
                                meta = UploadRow.meta(rec.state, sending[rec.id]),
                                divider = i < uploading.lastIndex && !someoneElses,
                                onRetry = { vm.retryUpload(rec.id) },
                                onDismiss = { vm.dismissLocal(rec.id) },
                                onDelete = { deletingUpload = rec.id }
                            )
                            if (someoneElses) {
                                Text(
                                    SOMEONE_ELSES,
                                    style = LocalEchoType.current.labelM,
                                    color = LocalEchoColors.current.textMuted,
                                    // Where the row's own words begin: after its tile.
                                    modifier = Modifier.padding(
                                        start = Space.screen + 44.dp + Space.s3,
                                        end = Space.screen,
                                        bottom = Space.s3
                                    )
                                )
                            }
                        }
                    }
                    if (offline) {
                        item(key = "offline") {
                            InlineBanner(
                                "You're offline. Showing the last synced library.",
                                Modifier.padding(horizontal = Space.screen, vertical = Space.s2),
                                kind = BannerKind.Warning,
                                action = "Retry",
                                onAction = { vm.refresh() }
                            )
                        }
                    }
                    // Since v1.6 (P2.7): an update the server asks for, maintenance, and the admin's announcement.
                    ServerBanners.of(appSettings.serverNotices, appSettings.closedAnnouncements).forEach { banner ->
                        item(key = "server-${banner.kind}") {
                            InlineBanner(
                                banner.text,
                                Modifier.padding(horizontal = Space.screen, vertical = Space.s2),
                                kind = if (banner.warning) BannerKind.Warning else BannerKind.Info,
                                action = if (banner.kind == ServerBanners.Kind.UPDATE) "Update" else null,
                                onAction = {
                                    // The website build updates itself from the server; the store build opens the page.
                                    val url = appSettings.serverNotices.appUpdate?.url
                                    if (com.echoledger.mobile.BuildConfig.CAPTURE_HELPER || url.isNullOrBlank()) {
                                        vm.checkForUpdates()
                                    } else {
                                        runCatching {
                                            context.startActivity(
                                                android.content.Intent(android.content.Intent.ACTION_VIEW, android.net.Uri.parse(url))
                                                    .addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK)
                                            )
                                        }
                                    }
                                },
                                onDismiss = banner.key?.let { key -> { vm.closeAnnouncement(key) } }
                            )
                        }
                    }
                    // V23-12: once, after the account's switch was turned on for someone whose live words were shown.
                    if (appSettings.privateCallsNotice && appSettings.accountPrivateCalls != null && !searching) {
                        item(key = "private-calls") {
                            InlineBanner(
                                androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.share_now_on_home),
                                Modifier.padding(horizontal = Space.screen, vertical = Space.s2),
                                kind = BannerKind.Info,
                                action = androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_settings),
                                onAction = onPrivacy,
                                onDismiss = { vm.updateSettings { it.copy(privateCallsNotice = false) } }
                            )
                        }
                    }
                    // Since v1.5 (Phase 1C): what stops calls being recorded, in its own words ("The helper stopped when the
                    // phone restarted"), never "one-time setup" for a phone that was set up.
                    val blocking = readiness.problems.firstOrNull { it.blocking }
                    if (readiness.chip == ReadyChip.NOT_READY && blocking != null && !searching) {
                        item(key = "call-setup") {
                            InlineBanner(
                                "Calls are not being recorded: ${blocking.title.replaceFirstChar { it.lowercase() }}.",
                                Modifier.padding(horizontal = Space.screen, vertical = Space.s2),
                                kind = BannerKind.Warning,
                                action = "Fix",
                                onAction = onReady
                            )
                        }
                    }
                    if (binOpen) {
                        item(key = "bin") {
                            Box(Modifier.padding(horizontal = Space.screen, vertical = Space.s2)) {
                                BinSection(
                                    load = { vm.binOrError() },
                                    restore = { vm.restore(it) },
                                    erase = { vm.eraseNow(it) },
                                    onClose = { binOpen = false },
                                    keepHours = appSettings.trashKeepHours
                                )
                            }
                        }
                    }
                    when {
                        searching -> searchResults(q, recent, visible, found, today, onRecent = {
                            query = it
                        }, onOpen = onOpen, onOpenAt = onOpenAt)

                        visible.isEmpty() && items.isEmpty() && syncing && !vm.hasSynced() -> items(6, key = {
                            "skeleton-$it"
                        }) { SkeletonRow() }

                        visible.isEmpty() -> {
                            uploadRows()
                            item(key = "empty") { EmptyLibrary(filters.count > 0, onClear = { filters = LibraryFilters() }) }
                        }

                        else -> {
                            // One card for every call waiting for a decision (since 1.3.2), then what is on its way
                            // to the server: a new voice note shows here at once, before the server has it.
                            if (waiting.isNotEmpty() && filters.count == 0) {
                                item(key = "waiting") { WaitingSummaryCard(waiting, onReview = onOpenWaiting) }
                            }
                            uploadRows()
                            grouped.forEach { g ->
                                // Since v1.6 (P5.1): the box only selects the group (in selection, or a long press);
                                // the name and the arrow only fold it. Group by None has no header.
                                val group = g.key
                                val all = g.items
                                val ids = all.map { it.id }
                                if (g.label.isNotEmpty()) {
                                    stickyHeader(key = "h-$group") {
                                        GroupHeader(
                                            name = g.label,
                                            count = all.size,
                                            folded = group in folded,
                                            selection = if (inSelection) GroupSelection.of(ids, ticked) else null,
                                            onFold = { folded = if (group in folded) folded - group else folded + group },
                                            onSelect = {
                                                selecting = true
                                                picked = GroupSelection.toggle(ids, picked)
                                            }
                                        )
                                    }
                                }
                                val rows = if (group in folded) emptyList() else all
                                itemsIndexed(rows, key = { _, it -> it.id }, contentType = { _, _ -> "recording" }) { i, item ->
                                    SwipeRow(
                                        item = item,
                                        enabled = !inSelection,
                                        onPin = { run(listOf(item.id), if (item.pinned) "unpin" else "pin") },
                                        onDelete = {
                                            run(listOf(item.id), "delete")
                                            deleted = item
                                        }
                                    ) {
                                        LibraryItemRow(
                                            item,
                                            today,
                                            onOpen = { onOpen(item) },
                                            onToggle = { toggle(item) },
                                            selecting = inSelection,
                                            selected = item.id in ticked,
                                            divider = i < rows.lastIndex,
                                            compact = compact
                                        )
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        deleted?.let { gone ->
            UndoSnackbar(
                "Recording deleted",
                onUndo = {
                    deleted = null
                    scope.launch { if (vm.restore(gone.id)) vm.refresh() }
                },
                modifier = Modifier.align(Alignment.BottomCenter).padding(bottom = Space.s4),
                onDismiss = { deleted = null }
            )
        }
    }
}

/**
 * The search pill. Not searching: a button that opens search. Searching: a field with the keyboard up, a back arrow
 * (or Back) to leave, and ✕ to clear the words.
 */
@Composable
private fun SearchField(
    query: String,
    onQuery: (String) -> Unit,
    searching: Boolean,
    onOpen: () -> Unit,
    onLeave: () -> Unit,
    onSubmit: () -> Unit,
    trailing: @Composable () -> Unit
) {
    if (!searching) {
        SearchPill(
            "Search recordings and transcripts",
            onClick = onOpen,
            modifier = Modifier.padding(horizontal = Space.screen),
            trailing = trailing
        )
        return
    }
    val type = LocalEchoType.current
    val focus = remember { FocusRequester() }
    LaunchedEffect(Unit) { runCatching { focus.requestFocus() } }
    Row(
        Modifier.fillMaxWidth().padding(horizontal = Space.screen).height(48.dp).clip(CircleShape).background(Brand.SurfaceAlt)
            .padding(start = Space.s0, end = Space.s1),
        verticalAlignment = Alignment.CenterVertically
    ) {
        BarIcon(Icons.AutoMirrored.Rounded.ArrowBack, "Leave search", onLeave, tint = Brand.Text)
        Box(Modifier.weight(1f)) {
            if (query.isEmpty()) Text("Search recordings and transcripts", style = type.bodyM, color = Brand.Muted, maxLines = 1)
            BasicTextField(
                value = query,
                onValueChange = onQuery,
                singleLine = true,
                textStyle = type.bodyM.copy(color = Brand.Text),
                cursorBrush = SolidColor(Brand.AccentText),
                keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                keyboardActions = KeyboardActions(onSearch = { onSubmit() }),
                modifier = Modifier.fillMaxWidth().focusRequester(focus).semantics { contentDescription = "Search words" }
            )
        }
        if (query.isNotEmpty()) BarIcon(Icons.Rounded.Close, "Clear search", { onQuery("") })
    }
}

/** While searching: recent searches (nothing typed yet), then Titles and Transcripts. */
private fun androidx.compose.foundation.lazy.LazyListScope.searchResults(
    q: String,
    recent: List<String>,
    titles: List<LibraryItem>,
    found: List<SearchItemDto>,
    today: LocalDate,
    onRecent: (String) -> Unit,
    onOpen: (LibraryItem) -> Unit,
    onOpenAt: (LibraryItem, Long) -> Unit
) {
    if (q.isEmpty()) {
        if (recent.isNotEmpty()) {
            item(key = "h-recent") { SectionHeader("Recent searches") }
            items(recent, key = { "r-$it" }) { r ->
                RecordingRow(
                    title = r,
                    time = "",
                    meta = "",
                    tile = { com.echoledger.mobile.ui.design.IconTile(Icons.Rounded.History, Brand.Muted, size = 32.dp) },
                    onClick = { onRecent(r) },
                    onLongClick = { onRecent(r) },
                    divider = false
                )
            }
        }
        return
    }
    if (titles.isEmpty() && found.isEmpty()) {
        item(key = "nothing") { EchoEmptyState(Icons.Rounded.SearchOff, "Nothing matches", body = "Try a different search or filter.") }
        return
    }
    if (titles.isNotEmpty()) {
        item(key = "h-titles") { SectionHeader("Titles") }
        itemsIndexed(titles, key = { _, it -> "t-${it.id}" }) { i, item ->
            LibraryItemRow(item, today, onOpen = { onOpen(item) }, onToggle = { onOpen(item) }, divider = i < titles.lastIndex)
        }
    }
    if (found.isNotEmpty()) {
        item(key = "h-transcripts") { SectionHeader("Transcripts") }
        item(key = "hits") {
            Box(Modifier.padding(horizontal = Space.screen)) { SearchResultsSection(found) { result, ms -> onOpenAt(result.session, ms) } }
        }
    }
}

/** Swipe right to pin (or unpin), left to delete; the row springs back after a pin. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun SwipeRow(item: LibraryItem, enabled: Boolean, onPin: () -> Unit, onDelete: () -> Unit, content: @Composable () -> Unit) {
    val state = rememberSwipeToDismissBoxState()
    LaunchedEffect(state.currentValue) {
        when (state.currentValue) {
            SwipeToDismissBoxValue.StartToEnd -> {
                onPin()
                state.reset()
            }

            SwipeToDismissBoxValue.EndToStart -> onDelete()

            SwipeToDismissBoxValue.Settled -> Unit
        }
    }
    val c = LocalEchoColors.current
    SwipeToDismissBox(
        state = state,
        enableDismissFromStartToEnd = enabled,
        enableDismissFromEndToStart = enabled,
        backgroundContent = {
            val toPin = state.dismissDirection == SwipeToDismissBoxValue.StartToEnd
            Row(
                Modifier.fillMaxSize().background(if (toPin) c.accentSoft else c.dangerSoft).padding(horizontal = Space.s5),
                verticalAlignment = Alignment.CenterVertically
            ) {
                if (!toPin) Spacer(Modifier.weight(1f))
                Icon(
                    if (toPin) Icons.Rounded.PushPin else Icons.Rounded.Delete,
                    contentDescription = null,
                    tint = if (toPin) c.accentText else c.danger
                )
                Text(
                    if (toPin) (if (item.pinned) " Unpin" else " Pin") else " Delete",
                    style = LocalEchoType.current.labelL,
                    color = if (toPin) c.accentText else c.danger
                )
            }
        }
    ) { Box(Modifier.background(Brand.Background)) { content() } }
}

/** The Library with nothing to list: no recordings yet, or nothing that matches the filters. */
@Composable
private fun EmptyLibrary(narrowed: Boolean, onClear: () -> Unit) {
    if (narrowed) {
        EchoEmptyState(
            Icons.Rounded.SearchOff,
            "Nothing matches",
            body = "Try a different search or filter.",
            action = "Clear filters",
            onAction = onClear
        )
    } else {
        EchoEmptyState(
            Icons.Rounded.VideoLibrary,
            "No recordings yet",
            body = "Calls, meetings and voice notes you capture will appear here."
        )
    }
}

/** Local recordings on their way to the server, shown in the Library until the server has them. */
private val UPLOADING_STATES = setOf("queued", "uploading", "failed", "duplicate")
private val MOVING_STATES = setOf("queued", "uploading")

/** The line under a recording on its way to the server. */
object UploadRow {
    /** [sent]: chunks sent of all chunks while it uploads (since v1.5): "Uploading 40%". */
    fun meta(state: String, sent: Pair<Int, Int>? = null): String = when (state) {
        "failed" -> "Upload failed · Tap to retry"
        "duplicate" -> "Already in your Library · Tap to dismiss"
        "queued" -> "Waiting to upload"
        else -> sent?.let { com.echoledger.mobile.core.RowProgress.uploading(it.first, it.second).text } ?: "Uploading…"
    }

    /** Which uploads can be deleted (from their menu, after a question): not one being sent right now. */
    fun deletable(state: String): Boolean = state == "queued" || state == "failed"
}

/**
 * A recording on its way to the server. A tap retries a failed upload (or dismisses one the Library already has); its
 * ⋮, or a long press, opens Retry and Delete. Since v1.8.1 (bug P-002) no touch deletes it at once: it was never
 * uploaded, so Delete asks first ([DELETE_NOT_UPLOADED]).
 */
@Composable
private fun UploadingRow(
    rec: LocalRecording,
    title: String,
    time: String,
    meta: String,
    divider: Boolean,
    onRetry: () -> Unit,
    onDismiss: () -> Unit,
    onDelete: () -> Unit
) {
    val failed = rec.state == "failed"
    val deletable = UploadRow.deletable(rec.state)
    var menu by remember { mutableStateOf(false) }
    val tap = {
        when (rec.state) {
            "failed" -> onRetry()
            "duplicate" -> onDismiss()
        }
    }
    RecordingRow(
        title = title,
        time = time,
        meta = meta,
        tile = { SourceAppTile(SourceApp.from(rec.sourceApp)) },
        onClick = tap,
        onLongClick = { if (deletable) menu = true },
        onTileClick = tap,
        metaColor = if (failed) LocalEchoColors.current.danger else LocalEchoColors.current.textMuted,
        status = if (rec.state in MOVING_STATES) ({ Spinner(14.dp) }) else null,
        divider = divider,
        trailing = if (!deletable) {
            null
        } else {
            {
                Box {
                    BarIcon(Icons.Rounded.MoreVert, "More for $title", { menu = true })
                    DropdownMenu(expanded = menu, onDismissRequest = { menu = false }) {
                        if (failed) {
                            DropdownMenuItem(text = { Text("Retry upload") }, onClick = {
                                menu = false
                                onRetry()
                            })
                        }
                        DropdownMenuItem(text = { Text("Delete recording…", color = LocalEchoColors.current.danger) }, onClick = {
                            menu = false
                            onDelete()
                        })
                    }
                }
            }
        }
    )
}

/** Asked before deleting a recording that never reached the server (P-002, P-004): this phone has its only copy. */
internal const val DELETE_NOT_UPLOADED =
    "Delete this recording? It was never uploaded, so this phone has the only copy. It can't be brought back."

/** How often the Library asks again while something is uploading or being transcribed. */
private const val LIVE_REFRESH_MS = 5_000L

/** The Library's sections when sorted by date (since 1.4.0). */
object LibraryGroups {
    /**
     * Pinned recordings first under "Pinned", then the rest by day. A pinned old recording no longer pulls its day
     * ("This week") above newer days such as Today and Yesterday.
     */
    fun <T : com.echoledger.mobile.data.LibraryItem> byDate(items: List<T>, day: (T) -> String): Map<String, List<T>> {
        val out = LinkedHashMap<String, List<T>>()
        items.filter { it.pinned }.takeIf { it.isNotEmpty() }?.let { out[PINNED] = it }
        out.putAll(items.filterNot { it.pinned }.groupBy(day))
        return out
    }

    const val PINNED = "Pinned"
}

/** A group's box (since v1.6, P5.1): none, some or all of its recordings selected. Pure; unit-tested. */
enum class GroupSelection {
    NONE,
    SOME,
    ALL;

    companion object {
        fun of(ids: List<String>, selected: Set<String>): GroupSelection {
            val n = ids.count { it in selected }
            return when {
                n == 0 -> NONE
                n == ids.size -> ALL
                else -> SOME
            }
        }

        /** A tap on the box: all of the group selected, unless all already were, then none of it. */
        fun toggle(ids: List<String>, selected: Set<String>): Set<String> =
            if (of(ids, selected) == ALL) selected - ids.toSet() else selected + ids
    }
}

/**
 * A Library group's sticky header (since v1.6, P5.1): its name and count, an arrow that folds it, and while selecting a
 * tri-state box that selects the whole group. A long press on the header starts selecting with that group.
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
fun GroupHeader(name: String, count: Int, folded: Boolean, selection: GroupSelection?, onFold: () -> Unit, onSelect: () -> Unit) {
    val c = LocalEchoColors.current
    Row(
        Modifier.fillMaxWidth().background(Brand.Background)
            .combinedClickable(onClick = onFold, onLongClick = onSelect, onClickLabel = if (folded) "Show $name" else "Hide $name")
            .padding(horizontal = Space.screen).padding(top = Space.s3, bottom = Space.s1),
        verticalAlignment = Alignment.CenterVertically
    ) {
        if (selection != null) {
            androidx.compose.material3.TriStateCheckbox(
                state = when (selection) {
                    GroupSelection.ALL -> androidx.compose.ui.state.ToggleableState.On
                    GroupSelection.SOME -> androidx.compose.ui.state.ToggleableState.Indeterminate
                    GroupSelection.NONE -> androidx.compose.ui.state.ToggleableState.Off
                },
                onClick = onSelect,
                modifier = Modifier.semantics { contentDescription = "Select all in $name" }
            )
        }
        Text(
            "$name · $count",
            style = LocalEchoType.current.labelM.copy(fontWeight = androidx.compose.ui.text.font.FontWeight.SemiBold),
            color = Brand.Muted,
            modifier = Modifier.weight(1f)
        )
        androidx.compose.material3.Icon(
            if (folded) Icons.AutoMirrored.Rounded.KeyboardArrowRight else Icons.Rounded.KeyboardArrowDown,
            contentDescription = null,
            tint = c.textMuted
        )
    }
}

/**
 * Classic's words for marking many read or unread (contract 2.0.0-y): v2's, from the same strings, so they are in the
 * app's language (Urdu too) and say the same on both designs.
 */
internal fun classicOpenedWords(res: android.content.res.Resources, run: MainViewModel.OpenedRun, read: Boolean): String =
    com.echoledger.mobile.ui.v2.library.openedWords(res, run, read)
