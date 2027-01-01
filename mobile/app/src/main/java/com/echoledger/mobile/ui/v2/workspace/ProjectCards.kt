package com.echoledger.mobile.ui.v2.workspace

import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.CustomAccessibilityAction
import androidx.compose.ui.semantics.customActions
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.IntOffset
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.ui.PlaceNames
import com.echoledger.mobile.ui.SmartFolder
import com.echoledger.mobile.ui.design.saysItsYear
import com.echoledger.mobile.ui.placeText
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoEmptyState
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoRadio
import com.echoledger.mobile.ui.v2.components.EchoSearchField
import com.echoledger.mobile.ui.v2.components.EchoTabs
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.components.LocalPageMargin
import com.echoledger.mobile.ui.v2.library.LibraryModel
import com.echoledger.mobile.ui.v2.library.rememberRowPress
import com.echoledger.mobile.ui.v2.shell.AccountButton
import com.echoledger.mobile.ui.v2.shell.V2Text
import com.echoledger.mobile.ui.v2.shell.v2Text
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.util.AppClock
import java.time.Instant
import java.time.OffsetDateTime
import java.time.ZonedDateTime
import java.time.format.DateTimeFormatter
import java.time.temporal.ChronoUnit
import java.util.Locale

/** The tabs of All projects (projects_v2): the person's projects, the archived ones, and what teammates sent. */
enum class CardsTab(val label: Int) {
    Yours(R.string.v2_pj_tab_yours),
    Archived(R.string.v2_ws_archived),
    Shared(R.string.v2_pj_tab_shared)
}

/** How the cards are ordered, pinned first in each: Last activity (the default), Name, or Created (newest first). */
enum class CardSort(val label: Int) {
    Activity(R.string.v2_pj_sort_activity),
    Name(R.string.v2_ws_sort_name),
    Created(R.string.v2_pj_sort_created)
}

/** The cards' rules, pure: which projects a tab shows, the search, the order and when each was last busy. */
object ProjectCards {
    /** The projects at the top of their tree in [list] (a subproject is shown on its project's page). */
    fun top(list: List<ClientDto>): List<ClientDto> {
        val ids = list.map { it.id }.toSet()
        return list.filter { it.parentId == null || it.parentId !in ids }
    }

    /**
     * When [project] was last busy (epoch ms): the server's `last_activity_at` (2.0.0-cd), else its newest recording
     * on this phone ([localLast], an older server), else null.
     */
    fun lastActivity(project: ClientDto, localLast: LibraryItem?): Long? =
        epoch(project.lastActivityAt) ?: localLast?.let { epoch(it.startedAt) }

    /**
     * Pinned first, then by [sort]: Last activity newest first (never-busy ones last, by name), Name, or Created newest
     * first (a project's id is a ULID, which starts with when it was made).
     */
    fun sorted(list: List<ClientDto>, sort: CardSort, last: (ClientDto) -> Long?): List<ClientDto> {
        val byName = compareBy<ClientDto, String>(String.CASE_INSENSITIVE_ORDER) { it.name }
        val order = when (sort) {
            CardSort.Activity -> compareByDescending<ClientDto> { last(it) ?: Long.MIN_VALUE }.then(byName)
            CardSort.Name -> byName
            CardSort.Created -> compareByDescending<ClientDto> { it.id }
        }
        return list.sortedWith(compareByDescending<ClientDto> { it.pinned }.then(order))
    }

    /** The projects whose name or description has [query] in it (case and accents as typed). */
    fun matches(list: List<ClientDto>, query: String): List<ClientDto> {
        val q = query.trim()
        if (q.isEmpty()) return list
        return list.filter { it.name.contains(q, ignoreCase = true) || it.description?.contains(q, ignoreCase = true) == true }
    }

    /** The day words of [at]: the time today, Yesterday, the weekday this week, else the date (and another year's). */
    fun dayWords(at: Long, now: ZonedDateTime, text: V2Text, locale: Locale): String {
        val then = Instant.ofEpochMilli(at).atZone(now.zone)
        val days = ChronoUnit.DAYS.between(then.toLocalDate(), now.toLocalDate())
        val words = when {
            days <= 0L -> then.format(DateTimeFormatter.ofPattern("HH:mm", Locale.ROOT))
            days == 1L -> text.yesterday
            days < 7L -> then.format(DateTimeFormatter.ofPattern("EEE", locale))
            then.year == now.year -> then.format(DateTimeFormatter.ofPattern("d MMM", locale))
            else -> then.format(DateTimeFormatter.ofPattern("d MMM yyyy", locale))
        }
        return LibraryModel.latinDigits(words)
    }

    private fun epoch(iso: String?): Long? = iso?.let { runCatching { OffsetDateTime.parse(it).toInstant().toEpochMilli() }.getOrNull() }
}

/** What the cards page does: open a project or a folder, make one, request files, and a project's menu. */
class CardsActions(
    val onOpen: (String) -> Unit,
    val onNew: () -> Unit,
    val onRequests: () -> Unit,
    val onFolder: (SmartFolder) -> Unit = {},
    /** A card's long-press: the project's menu, where the finger is (window pixels). */
    val onMenu: ((ClientDto, IntOffset) -> Unit)? = null
)

/**
 * All projects with projects_v2 (plans/PROJECTS_REDESIGN.md §2 and §5): "Projects" and what they are for, New project
 * and Request files, Your projects / Archived / Shared with me, a search, the sort (Last activity first), and a card for
 * each project: its tile, name, pin, one-line description and "3 recordings · 1 file · Last activity Tue". A tap opens
 * it, a long-press opens its menu. The smart folders stay under Your projects; [shared] is drawn by the caller.
 */
@Composable
fun V2ProjectCards(
    projects: List<ClientDto>,
    archived: List<ClientDto>,
    library: List<LibraryItem>,
    actions: CardsActions,
    modifier: Modifier = Modifier,
    onBack: (() -> Unit)? = null,
    /** Under Your projects: the smart folders (No project, each app, Imported…). */
    folders: @Composable () -> Unit = {},
    /** The Shared with me tab's list. */
    shared: @Composable () -> Unit = {}
) {
    var tab by rememberSaveable { mutableStateOf(CardsTab.Yours) }
    var sort by rememberSaveable { mutableStateOf(CardSort.Activity) }
    var query by rememberSaveable { mutableStateOf("") }
    var sorting by remember { mutableStateOf(false) }
    val text = v2Text
    val locale = screenLocale()
    val now = remember(library) { AppClock.zonedNow() }
    val lines = remember(projects, archived, library) { ProjectList.lines(projects + archived, library) }
    val last: (ClientDto) -> Long? = { ProjectCards.lastActivity(it, lines[it.id]?.last) }
    val margin = LocalPageMargin.current
    val press = rememberRowPress()
    Column(modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
        EchoTopBar(placeText(PlaceNames.Line.Title), onBack = onBack, large = onBack == null) {
            if (onBack == null) AccountButton()
        }
        Column(Modifier.weight(1f).then(press.modifier).verticalScroll(rememberScrollState())) {
            Text(
                stringResource(R.string.v2_pj_intro),
                style = EchoV2.type.body,
                color = EchoV2.colors.textSecondary,
                modifier = Modifier.padding(horizontal = margin)
            )
            Row(
                Modifier.padding(horizontal = margin, vertical = EchoTokens.Space.s12),
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
            ) {
                EchoButton(stringResource(R.string.v2_ws_new_project), actions.onNew, icon = EchoIcons.Add)
                EchoButton(
                    stringResource(R.string.v2_req_title),
                    actions.onRequests,
                    kind = EchoButtonKind.Secondary,
                    icon = EchoIcons.RequestFiles
                )
            }
            EchoTabs(CardsTab.entries.map { stringResource(it.label) }, tab.ordinal, onSelect = { tab = CardsTab.entries[it] })
            if (tab != CardsTab.Shared) {
                Row(
                    Modifier.fillMaxWidth().padding(start = margin, end = EchoTokens.Space.s4, top = EchoTokens.Space.s8),
                    verticalAlignment = Alignment.CenterVertically
                ) {
                    EchoSearchField(query, { query = it }, stringResource(R.string.v2_ws_search_projects), Modifier.weight(1f))
                    EchoButton(
                        stringResource(R.string.v2_ws_sort_label, stringResource(sort.label)),
                        { sorting = true },
                        kind = EchoButtonKind.Quiet,
                        icon = EchoIcons.Sort
                    )
                }
            }
            when (tab) {
                CardsTab.Shared -> shared()

                else -> {
                    val source = ProjectCards.top(if (tab == CardsTab.Yours) projects else archived)
                    val shown = remember(source, sort, query, lines) {
                        ProjectCards.sorted(ProjectCards.matches(source, query), sort, last)
                    }
                    when {
                        source.isEmpty() && tab == CardsTab.Yours -> FirstProject(actions.onNew)

                        source.isEmpty() -> EchoEmptyState(
                            stringResource(R.string.v2_pj_archived_empty_title),
                            placeText(PlaceNames.Line.ArchivedEmpty),
                            icon = EchoIcons.Folder
                        )

                        shown.isEmpty() -> Text(
                            stringResource(R.string.v2_ws_no_match),
                            style = EchoV2.type.meta,
                            color = EchoV2.colors.textSecondary,
                            modifier = Modifier.padding(horizontal = margin, vertical = EchoTokens.Space.s16)
                        )

                        else -> Column(
                            Modifier.padding(horizontal = margin, vertical = EchoTokens.Space.s8),
                            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
                        ) {
                            shown.forEach { project ->
                                val line = lines[project.id]
                                val recordings = project.nestedSessionCount ?: project.sessionCount.coerceAtLeast(line?.recordings ?: 0)
                                ProjectCard(
                                    project,
                                    recordings = recordings,
                                    lastWords = last(project)?.let { ProjectCards.dayWords(it, now, text, locale) },
                                    onOpen = { actions.onOpen(project.id) },
                                    onMenu = actions.onMenu?.let { menu -> { menu(project, press.at()) } }
                                )
                            }
                        }
                    }
                    if (tab == CardsTab.Yours) folders()
                }
            }
        }
    }
    if (sorting) {
        EchoBottomSheet(onDismiss = { sorting = false }, title = stringResource(R.string.v2_ws_sort_projects)) {
            Column(Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile)) {
                CardSort.entries.forEach { option ->
                    EchoRadio(option == sort, {
                        sort = option
                        sorting = false
                    }, stringResource(option.label))
                }
            }
        }
    }
}

/** One project's card: tile, name with its pin, the description, and its counts with when it was last busy. */
@OptIn(ExperimentalFoundationApi::class)
@Composable
fun ProjectCard(project: ClientDto, recordings: Int, lastWords: String?, onOpen: () -> Unit, onMenu: (() -> Unit)?) {
    val c = EchoV2.colors
    val shape = RoundedCornerShape(EchoTokens.Phone.cardRadius)
    val menuLabel = stringResource(R.string.v2_row_menu, project.name)
    val stats = listOfNotNull(
        recordingsCount(recordings),
        project.fileCount.takeIf { it > 0 }?.let { pluralStringResource(R.plurals.v2_pj_files, it, it) },
        lastWords?.let { stringResource(R.string.v2_pj_last, it) }
    ).joinToString(" · ")
    Row(
        Modifier
            .fillMaxWidth()
            .clip(shape)
            .background(c.bgSurface)
            .border(EchoTokens.Border.hairline, c.borderDefault, shape)
            .combinedClickable(
                onClick = onOpen,
                onLongClick = onMenu,
                onLongClickLabel = onMenu?.let { menuLabel }
            )
            .semantics {
                if (onMenu != null) {
                    customActions = listOf(
                        CustomAccessibilityAction(menuLabel) {
                            onMenu()
                            true
                        }
                    )
                }
            }
            .testTag(PROJECT_CARD_TAG + project.id)
            .padding(EchoTokens.Space.s12),
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12),
        verticalAlignment = Alignment.CenterVertically
    ) {
        ProjectTile(project, size = PROJECT_TILE_CARD)
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                Text(
                    project.name,
                    style = EchoV2.type.content(project.name, EchoV2.type.bodyStrong),
                    color = c.textPrimary,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                    modifier = Modifier.weight(1f, fill = false)
                )
                if (project.pinned) {
                    Icon(EchoIcons.Pin, stringResource(R.string.v2_ws_pinned), Modifier.size(EchoTokens.Icon.sm), tint = c.textSecondary)
                }
            }
            project.description?.takeIf { it.isNotBlank() }?.let { words ->
                Text(
                    words,
                    style = EchoV2.type.content(words, EchoV2.type.meta),
                    color = c.textSecondary,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis
                )
            }
            Text(
                stats,
                style = EchoV2.type.meta,
                color = c.textSecondary,
                // A day with its year is never cut off.
                maxLines = if (saysItsYear(lastWords)) Int.MAX_VALUE else 1,
                overflow = TextOverflow.Ellipsis
            )
        }
    }
}

/** No project yet: what a project is, in three short lines, and one way to make the first (never a dialog by itself). */
@Composable
private fun FirstProject(onNew: () -> Unit) {
    val margin = LocalPageMargin.current
    Column(
        Modifier.fillMaxWidth().padding(horizontal = margin, vertical = EchoTokens.Space.s24),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
    ) {
        Text(stringResource(R.string.v2_pj_first_title), style = EchoV2.type.titleM, color = EchoV2.colors.textPrimary)
        listOf(R.string.v2_pj_first_1, R.string.v2_pj_first_2, R.string.v2_pj_first_3).forEach { line ->
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                Icon(EchoIcons.Check, null, Modifier.size(EchoTokens.Icon.md), tint = EchoV2.colors.accentText)
                Text(stringResource(line), style = EchoV2.type.body, color = EchoV2.colors.textSecondary)
            }
        }
        EchoButton(stringResource(R.string.v2_pj_first_make), onNew, icon = EchoIcons.Add)
    }
}

internal const val PROJECT_CARD_TAG = "project-card-"
