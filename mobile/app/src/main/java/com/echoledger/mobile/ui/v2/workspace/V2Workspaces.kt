package com.echoledger.mobile.ui.v2.workspace

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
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
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.madad.people.PeopleAround
import com.echoledger.mobile.madad.people.PeoplePlace
import com.echoledger.mobile.madad.people.ServerPeople
import com.echoledger.mobile.madad.people.ServerTeach
import com.echoledger.mobile.ui.LocalPeopleNames
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.PlaceNames
import com.echoledger.mobile.ui.SmartFolder
import com.echoledger.mobile.ui.placeText
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoEmptyState
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoRadio
import com.echoledger.mobile.ui.v2.components.EchoSearchField
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.components.LocalPageMargin
import com.echoledger.mobile.ui.v2.library.LibraryModel
import com.echoledger.mobile.ui.v2.shell.AccountButton
import com.echoledger.mobile.ui.v2.shell.v2Text
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.util.AppClock
import kotlinx.coroutines.launch

/**
 * The Projects tab (Workspaces, behind `ui_v2.ask`; UX-09, as the desktop's Projects panel and All projects page): All
 * projects is the page's title. With no project, one empty state that says how to start (New project, Request files
 * from a client). Otherwise the project list as a chat app's channels: Pinned first, then the rest under Projects
 * (sorted by Name or Recent, each account's own), then Archived, folded, at the bottom (a server of 2.0.0-ai or later);
 * a search box from 11 projects. Then the smart folders (No project, each app, Imported, Shared with me) with their
 * counts. New project and Request files are in the top bar once there is a project (before, in the empty state only).
 */
@Composable
fun V2WorkspacesScreen(
    vm: MainViewModel,
    onOpen: (String) -> Unit,
    onFolder: (SmartFolder) -> Unit,
    onRequests: () -> Unit,
    onBack: (() -> Unit)?,
    modifier: Modifier = Modifier,
    /** Request files from a client (the empty state): a new request link; the list of links when not given. */
    onRequestNew: () -> Unit = onRequests,
    /** The Library's Submissions (request messages with no project), listed with the flag request_messages on. */
    onSubmissions: (() -> Unit)? = null,
    /** A recording a teammate sent, opened from All projects' Shared with me tab (projects_v2). */
    onOpenShared: (LibraryItem) -> Unit = {},
    /** Request files into one project, from its card's menu (projects_v2). */
    onRequestFor: ((String) -> Unit)? = null,
    /** A recording at the moment that proves a fact, from a person's page (md_people). */
    onHear: (String, Long) -> Unit = { _, _ -> }
) {
    val all by vm.clients.collectAsState()
    val archived by vm.archivedClients.collectAsState()
    val library by vm.library.collectAsState()
    val settings by vm.settings.collectAsState()
    val sortNow by vm.projectSortNow.collectAsState()
    val recentNow by vm.recentProjectsNow.collectAsState()
    val scope = rememberCoroutineScope()
    var naming by remember { mutableStateOf(false) }
    var menuFor by remember { mutableStateOf<ClientDto?>(null) }
    var cardMenu by remember { mutableStateOf<Pair<ClientDto, androidx.compose.ui.unit.IntOffset>?>(null) }
    val canArchive by vm.archiveSupported.collectAsState()
    // The server's folder counts (imported, shared), read once as the list opens; this phone's folders follow the Library.
    var serverCounts by remember { mutableStateOf<Map<String, Int>?>(null) }
    LaunchedEffect(Unit) { vm.folderCounts()?.let { serverCounts = it } }
    // The Library's Submissions under the folders (request_messages), in either list of projects.
    val submissions = onSubmissions.takeIf { settings.uiFlags[com.echoledger.mobile.ui.v2.shell.UiFlags.REQUEST_MESSAGES] == true }
    // People & projects stands in front (md_people); today's page is one row away in it.
    var asBefore by rememberSaveable { mutableStateOf(false) }
    val people = LocalPeopleNames.current
    val back = if (people) ({ asBefore = false }) else onBack
    BackHandler(people && asBefore) { asBefore = false }
    if (people && !asBefore) {
        val app = LocalContext.current.applicationContext as EchoLedgerApp
        val source = remember(app) { ServerPeople { app.graph.api() } }
        val tries = settings.uiFlags[ServerTeach.CHECKS] == true
        val teach = remember(app, tries) { ServerTeach(app, tries) { app.graph.api() } }
        PeoplePlace(
            all,
            PeopleAround(
                source,
                viewer = settings.plan.viewer,
                hears = { id -> library.any { it.id == id && !it.deleted } },
                onHear = onHear,
                onProject = onOpen,
                onAdd = { naming = true },
                onRest = { asBefore = true },
                onLoose = { onFolder(SmartFolder.INBOX) },
                languageChosen = if (settings.paired) settings.accountLanguage != null else settings.appLanguage != "system",
                teach = teach
            ),
            modifier,
            onBack
        )
    } else if (settings.uiFlags[com.echoledger.mobile.ui.v2.shell.UiFlags.PROJECTS_V2] == true) {
        // The redesigned All projects (plans/PROJECTS_REDESIGN.md §5): cards, a tap opens, a long-press the menu.
        V2ProjectCards(
            projects = all,
            archived = archived,
            library = library,
            actions = CardsActions(
                onOpen = onOpen,
                onNew = { naming = true },
                onRequests = onRequests,
                onFolder = onFolder,
                onMenu = { project, at -> cardMenu = project to at }
            ),
            modifier = modifier,
            onBack = back,
            folders = { Folders(library, serverCounts, onFolder, submissions) },
            shared = { SharedWithMeTab(vm, onOpenShared) }
        )
    } else {
        V2WorkspacesContent(
            all,
            library,
            onOpen,
            onNew = { naming = true },
            onBack = back,
            modifier = modifier,
            serverCounts = serverCounts,
            onFolder = onFolder,
            onRequests = onRequests,
            archived = archived,
            sort = ProjectList.sort(settings) ?: sortNow,
            recent = ProjectList.recent(settings) ?: recentNow,
            onSort = vm::setProjectSort,
            onRequestNew = onRequestNew,
            onProjectMenu = { menuFor = it },
            onSubmissions = submissions
        )
    }
    cardMenu?.let { (project, at) ->
        ProjectRowMenu(
            project,
            at,
            ProjectActions(
                open = { onOpen(it.id) },
                pin = { p, on -> scope.launch { vm.pinProject(p.id, on) } },
                rename = { p, name -> scope.launch { vm.renameProject(p.id, name) } },
                delete = { p -> scope.launch { vm.deleteProject(p.id) } }
            ),
            ProjectMoreActions(
                look = { p, edit -> scope.launch { vm.setProjectLook(p.id, edit) } },
                request = onRequestFor?.let { request -> { p -> request(p.id) } },
                archive = if (canArchive && !settings.plan.viewer) { p, on -> scope.launch { vm.setProjectArchived(p.id, on) } } else null
            ),
            onDismiss = { cardMenu = null },
            pinnable = project.archivedAt == null && !settings.plan.viewer
        )
    }
    menuFor?.let { project ->
        ProjectMenuSheet(
            project,
            ProjectActions(
                open = { onOpen(it.id) },
                pin = { p, on -> scope.launch { vm.pinProject(p.id, on) } },
                rename = { p, name -> scope.launch { vm.renameProject(p.id, name) } },
                delete = { p -> scope.launch { vm.deleteProject(p.id) } }
            ),
            onDismiss = { menuFor = null },
            // An archived project is unarchived before it is pinned; a viewer pins nothing.
            pinnable = project.archivedAt == null && !settings.plan.viewer
        )
    }
    if (naming && settings.uiFlags[com.echoledger.mobile.ui.v2.shell.UiFlags.PROJECTS_V2] == true) {
        // The redesigned New project: its look and line in the same call, then the contact's filing rule; it opens on Overview.
        NewProjectSheetV2(onDismiss = { naming = false }) { new ->
            naming = false
            scope.launch {
                vm.createProject(new.name, null, new.look)?.let { made ->
                    new.autoFileFrom?.let { vm.addFilingRule(made.id, "contact", it) }
                    onOpen(made.id)
                }
            }
        }
    } else if (naming) {
        NewProjectSheet(onDismiss = { naming = false }) { name ->
            naming = false
            scope.launch { vm.createProject(name, null)?.let { onOpen(it.id) } }
        }
    }
}

/** The list without the view model (tests and screenshots). */
@Composable
fun V2WorkspacesContent(
    all: List<ClientDto>,
    library: List<LibraryItem>,
    onOpen: (String) -> Unit,
    onNew: () -> Unit,
    onBack: (() -> Unit)?,
    modifier: Modifier = Modifier,
    /** The server's smart-folder counts; null offline or from an older server (Shared with me is then not listed). */
    serverCounts: Map<String, Int>? = null,
    onFolder: (SmartFolder) -> Unit = {},
    onRequests: () -> Unit = {},
    /** The archived projects and their subprojects (2.0.0-ai); none from an older server. */
    archived: List<ClientDto> = emptyList(),
    sort: ProjectSort = ProjectSort.Name,
    /** The projects opened lately, newest first (Recent). */
    recent: List<String> = emptyList(),
    onSort: (ProjectSort) -> Unit = {},
    onRequestNew: () -> Unit = onRequests,
    /** A project's ⋮ and long-press (UX-23); null: none. */
    onProjectMenu: ((ClientDto) -> Unit)? = null,
    /** Opens the Library's Submissions, listed under the folders once the server counts one; null: not listed. */
    onSubmissions: (() -> Unit)? = null
) {
    var query by rememberSaveable { mutableStateOf("") }
    var archivedOpen by rememberSaveable { mutableStateOf(false) }
    var sorting by remember { mutableStateOf(false) }
    val everything = remember(all, archived) { all + archived }
    val order = remember(sort, recent) { ProjectList.order(sort, recent) }
    val sections = remember(all, archived, order) { ProjectList.sections(all, archived, order) }
    val searchable = ProjectList.searchable(all, archived)
    val find = if (searchable) query.trim() else ""
    val text = v2Text
    val locale = screenLocale()
    val now = remember(library) { AppClock.zonedNow() }
    // Every row's count, last call and folders, worked out once for the list (not by each row).
    val lines = remember(everything, library) { ProjectList.lines(everything, library) }
    val row: @Composable (ClientDto) -> Unit = { project ->
        val line = lines[project.id] ?: ProjectLine()
        ProjectRow(
            project,
            recordings = if (line.recordings > 0) line.recordings else project.sessionCount,
            folders = line.folders,
            onOpen = { onOpen(project.id) },
            // As classic: when the project's last call was ("Last call 10:42", "Yesterday", "Oct 20").
            lastCall = line.last?.let { LibraryModel.time(it, now, text, locale) }?.takeIf { it.isNotEmpty() },
            onMenu = onProjectMenu?.let { menu -> { menu(project) } }
        )
    }
    Column(modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
        EchoTopBar(stringResource(R.string.v2_ws_all_projects), onBack = onBack, large = onBack == null) {
            // With no project, the empty state has both ways to start: the bar doesn't say them twice.
            if (everything.isNotEmpty()) {
                EchoIconButton(EchoIcons.RequestFiles, stringResource(R.string.v2_req_title), onRequests)
                EchoIconButton(EchoIcons.Add, stringResource(R.string.v2_ws_new_project), onNew)
            }
            if (onBack == null) AccountButton()
        }
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState())) {
            if (searchable) {
                EchoSearchField(
                    query,
                    { query = it },
                    stringResource(R.string.v2_ws_search_projects),
                    Modifier.padding(horizontal = LocalPageMargin.current, vertical = EchoTokens.Space.s8)
                )
            }
            when {
                find.isNotEmpty() -> {
                    val matches = remember(find, all, archived, order) { ProjectList.matches(all, archived, find, order) }
                    if (matches.isEmpty()) {
                        Text(
                            stringResource(R.string.v2_ws_no_match),
                            style = EchoV2.type.meta,
                            color = EchoV2.colors.textSecondary,
                            modifier = Modifier.padding(horizontal = LocalPageMargin.current, vertical = EchoTokens.Space.s16)
                        )
                    }
                    matches.forEach { row(it) }
                }

                everything.isEmpty() -> {
                    // One empty state with the two ways to start (UX-09); the smart folders stay under it.
                    EchoEmptyState(
                        stringResource(R.string.v2_ws_empty_title),
                        body = null,
                        icon = EchoIcons.Folder,
                        actionLabel = stringResource(R.string.v2_ws_new_project),
                        onAction = onNew,
                        primary = true,
                        secondLabel = stringResource(R.string.v2_ws_request_from_client),
                        onSecond = onRequestNew
                    )
                    Folders(library, serverCounts, onFolder, onSubmissions)
                }

                else -> {
                    if (sections.pinned.isNotEmpty()) {
                        EchoSectionHeader(stringResource(R.string.v2_ws_pinned))
                        sections.pinned.forEach { row(it) }
                    }
                    // Projects and its sort only while something is left under it (every project may be pinned).
                    if (sections.rest.isNotEmpty()) {
                        ProjectsHeader(sort) { sorting = true }
                        sections.rest.forEach { row(it) }
                    }
                    if (sections.archived.isNotEmpty()) {
                        // Counted as on the desktop and the web: every archived project, its subfolders too.
                        ArchivedHeader(archived.count { it.archivedAt != null }, archivedOpen) { archivedOpen = !archivedOpen }
                        if (archivedOpen) sections.archived.forEach { row(it) }
                    }
                    Folders(library, serverCounts, onFolder, onSubmissions)
                }
            }
        }
    }
    if (sorting) {
        SortSheet(sort, onPick = {
            sorting = false
            onSort(it)
        }, onDismiss = { sorting = false })
    }
}

/** The smart folders under their heading (classic's rule, [SmartFolder.listed]). */
@Composable
private fun Folders(
    library: List<LibraryItem>,
    serverCounts: Map<String, Int>?,
    onFolder: (SmartFolder) -> Unit,
    onSubmissions: (() -> Unit)? = null
) {
    val live = remember(library) { library.filter { !it.deleted } }
    val folders = remember(live, serverCounts) { SmartFolder.listed(serverCounts) { f -> live.count(f::matches) } }
    EchoSectionHeader(stringResource(R.string.v2_ws_folders))
    FolderRows(folders, onFolder)
    // What came through a request link with no project (2.0.0-cc `folders.submissions`), once there is one.
    val submissions = serverCounts?.get(SUBMISSIONS_KEY) ?: 0
    if (onSubmissions != null && submissions > 0) {
        com.echoledger.mobile.ui.v2.components.EchoListRow(
            title = stringResource(R.string.v2_sub_list_title),
            meta = androidx.compose.ui.res.pluralStringResource(R.plurals.v2_req_submissions, submissions, submissions),
            leading = {
                com.echoledger.mobile.ui.v2.components.EchoAvatar(icon = com.echoledger.mobile.ui.v2.components.EchoIcons.RequestFiles)
            },
            onClick = onSubmissions
        )
    }
}

/** The Library's Submissions in `GET /api/library/views` `folders` (2.0.0-cc). */
internal const val SUBMISSIONS_KEY = "submissions"

/** The Projects heading with the sort on its end ("Sort: Name"), as the desktop panel's. */
@Composable
private fun ProjectsHeader(sort: ProjectSort, onSort: () -> Unit) {
    Row(
        Modifier.fillMaxWidth().padding(start = LocalPageMargin.current, end = EchoTokens.Space.s4, top = EchoTokens.Space.s16),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Text(
            placeText(PlaceNames.Line.Heading),
            style = EchoV2.type.section,
            color = EchoV2.colors.textSecondary,
            modifier = Modifier.weight(1f).semantics { heading() }
        )
        EchoButton(
            stringResource(R.string.v2_ws_sort_label, stringResource(sort.label)),
            onSort,
            kind = EchoButtonKind.Quiet,
            icon = EchoIcons.Sort
        )
    }
}

/** Archived and how many, folded until tapped (a heading that folds, as a Library group's). */
@Composable
private fun ArchivedHeader(count: Int, open: Boolean, onToggle: () -> Unit) {
    val c = EchoV2.colors
    val strings = EchoV2.strings
    val label = stringResource(if (open) R.string.v2_ws_hide_archived else R.string.v2_ws_show_archived)
    Row(
        Modifier
            .fillMaxWidth()
            .padding(top = EchoTokens.Space.s16)
            .heightIn(min = EchoTokens.Layout.controlTouchMin)
            .clickable(onClickLabel = label, role = Role.Button, onClick = onToggle)
            .semantics {
                heading()
                stateDescription = if (open) strings.expanded else strings.collapsed
            }
            .padding(horizontal = LocalPageMargin.current),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Text(
            stringResource(R.string.v2_lib_with_count, stringResource(R.string.v2_ws_archived), count),
            style = EchoV2.type.section,
            color = c.textSecondary,
            modifier = Modifier.weight(1f)
        )
        Icon(if (open) EchoIcons.Collapse else EchoIcons.Expand, null, Modifier.size(EchoTokens.Icon.md), tint = c.textSecondary)
    }
}

/** Sort projects: Name or Recent, one choice for the account. */
@Composable
private fun SortSheet(sort: ProjectSort, onPick: (ProjectSort) -> Unit, onDismiss: () -> Unit) {
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_ws_sort_projects)) {
        Column(Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile)) {
            ProjectSort.entries.forEach { option ->
                EchoRadio(option == sort, { onPick(option) }, stringResource(option.label))
            }
        }
    }
}

/** New project: a name, then Create. */
@Composable
private fun NewProjectSheet(onDismiss: () -> Unit, onCreate: (String) -> Unit) {
    var name by remember { mutableStateOf("") }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_ws_new_project)) {
        Column(
            Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            EchoTextField(name, { name = it.take(NAME_LIMIT) }, label = stringResource(R.string.v2_ws_name))
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                EchoButton(stringResource(R.string.v2_ws_create), { onCreate(name.trim()) }, enabled = name.isNotBlank())
                EchoButton(stringResource(R.string.v2_ws_cancel), onDismiss, kind = EchoButtonKind.Quiet)
            }
        }
    }
}

private const val NAME_LIMIT = 120
