package com.echoledger.mobile.madad.people

import androidx.annotation.PluralsRes
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.DoneAll
import androidx.compose.material.icons.outlined.Schedule
import androidx.compose.material3.Icon
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.madad.own
import com.echoledger.mobile.ui.PlaceNames
import com.echoledger.mobile.ui.placeText
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoEmptyState
import com.echoledger.mobile.ui.v2.components.EchoErrorState
import com.echoledger.mobile.ui.v2.components.EchoFilter
import com.echoledger.mobile.ui.v2.components.EchoFilterBar
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSearchField
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.components.LocalPageMargin
import com.echoledger.mobile.ui.v2.shell.AccountButton
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.largeText
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.ui.v2.workspace.PROJECT_TILE_CARD
import com.echoledger.mobile.ui.v2.workspace.ProjectTile
import com.echoledger.mobile.util.AppClock
import java.time.OffsetDateTime
import kotlinx.coroutines.launch

/** Everybody our user talks with, and what waits for a yes. Until the answer is there, the names the phone has. */
@Composable
internal fun PeopleListPage(
    names: List<ClientDto>,
    around: PeopleAround,
    onOpen: (String) -> Unit,
    modifier: Modifier = Modifier,
    onBack: (() -> Unit)? = null
) {
    val words = LocalPeopleWords.current
    val reading = rememberReading { around.source.people() }
    val scope = rememberCoroutineScope()
    val again: () -> Unit = { scope.launch { reading.again() } }
    var query by remember { mutableStateOf("") }
    var kind by rememberSaveable { mutableStateOf("") }
    val margin = LocalPageMargin.current
    val load = reading.now
    val answer = (load as? Load.Here<PeopleAnswer>)?.answer
    val now = remember(load) { AppClock.zonedNow().toOffsetDateTime() }
    Column(modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
        EchoTopBar(placeTitle(), onBack = onBack, large = onBack == null) { if (onBack == null) AccountButton() }
        LazyColumn(
            Modifier.weight(1f).fillMaxWidth(),
            contentPadding = PaddingValues(start = margin, end = margin, bottom = EchoTokens.Space.s24),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            item("about") { Line(words.of(R.string.md_pe_about), EchoV2.type.body, color = EchoV2.colors.textSecondary) }
            when {
                answer != null && answer.projects.isEmpty() -> item("nobody") {
                    EchoEmptyState(
                        words.of(R.string.md_pe_nobody),
                        words.of(R.string.md_pe_nobody_about),
                        icon = EchoIcons.Folder,
                        actionLabel = words.of(R.string.md_pe_add).takeIf { !around.viewer },
                        onAction = around.onAdd,
                        primary = true
                    )
                }

                answer != null -> {
                    if (load.old) item("stale") { Stale(R.string.md_pe_stale, again) }
                    item("find") { Find(answer.projects, query, { query = it }, kind) { kind = if (it == kind) "" else it } }
                    val shown = answer.projects.filter { row ->
                        (kind.isEmpty() || row.kind == kind) && (query.isBlank() || PeopleRules.matches(words.found(row), query))
                    }
                    if (shown.isEmpty()) {
                        item("none") { EchoEmptyState(words.of(R.string.md_pe_none_found), words.of(R.string.md_pe_none_found_about)) }
                    }
                    items(shown, key = { it.id }) { row ->
                        val parent = answer.projects.firstOrNull { it.id == row.parentId }?.name
                        PersonCard(row, names.firstOrNull { it.id == row.id }, parent, now) { onOpen(row.id) }
                    }
                    if (!around.viewer) item("add") { EchoButton(words.of(R.string.md_pe_add), around.onAdd, icon = EchoIcons.Add) }
                }

                // The phone has the names anyway: they stand there at once, and stay without a connection.
                names.isNotEmpty() && (load is Load.Waits || (load as? Load.Broken)?.why in NAMES_ALONE) -> {
                    (load as? Load.Broken)?.let { broken ->
                        val line = if (broken.why == Trouble.Offline) R.string.md_pe_names_only else R.string.md_pe_names_only_failed
                        item("names") { Stale(line, again) }
                    }
                    items(names, key = { it.id }) { person -> NameCard(person) { onOpen(person.id) } }
                }

                load is Load.Broken -> item("broken") { NoAnswer(load.why, again) }

                else -> item("waits") { EchoSkeletonList(rows = 4) }
            }
            answer?.loose?.count?.takeIf { it > 0 }?.let { n ->
                item("loose") { WayRow(words.count(R.plurals.md_pe_loose, n), EchoIcons.PhoneCall, around.onLoose) }
            }
            item("rest") { WayRow(words.of(R.string.md_pe_rest), EchoIcons.Folder, around.onRest) }
        }
    }
}

/** The page's name: the shell's own words, and Arabic from here. */
@Composable
private fun placeTitle(): String = if (LocalPeopleWords.current.arabic) "الأشخاص والمشاريع" else placeText(PlaceNames.Line.Title)

/** What the search looks through: the name and the two lines of the card. */
private fun PeopleWords.found(row: PersonRow): String {
    val facts = row.lastAgreed + row.toSettle
    return (listOf(row.name) + facts.map(::line)).joinToString("\n")
}

/** "Website 5,000 SAR": a fact in one short line. */
internal fun PeopleWords.line(fact: Fact): String = listOfNotNull(topic(fact), value(fact)).joinToString(" ")

@Composable
private fun Find(rows: List<PersonRow>, query: String, onQuery: (String) -> Unit, kind: String, onKind: (String) -> Unit) {
    val words = LocalPeopleWords.current
    val kinds = PeopleRules.kinds(rows)
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
        EchoSearchField(query, onQuery, words.of(R.string.md_pe_search))
        if (kinds.size > 1) {
            val all = EchoFilter("", words.of(R.string.md_pe_all, "${rows.size}"))
            EchoFilterBar(
                listOf(all) + kinds.map { (key, n) -> EchoFilter(key, words.of(LABELS.getValue(key).second, "$n")) },
                selected = setOf(kind),
                onToggle = onKind,
                contentPadding = EchoTokens.Space.s2
            )
        }
    }
}

/** One of them (picture 22): who, the next or the last call, what waits for a yes, what was agreed and what is to settle. */
@Composable
internal fun PersonCard(row: PersonRow, look: ClientDto?, parent: String?, now: OffsetDateTime, onOpen: () -> Unit) {
    val words = LocalPeopleWords.current
    val c = EchoV2.colors
    val waits = row.waits
    val settle = row.toSettle.filter { it.what != Fact.YES_WAITS }
    CardBox(onOpen, Modifier.testTag(PERSON_CARD_TAG + row.id), strong = waits.isNotEmpty()) {
        PersonHead(row.name, look, row.id) {
            val inside = parent?.let { words.of(R.string.md_pe_inside, own(it)) }
            val parts = listOfNotNull(row.kind?.let { words.label(it) }, inside) + words.sizes(row.calls, row.voiceNotes, row.documents)
            if (parts.isNotEmpty()) Line(parts.joinToString(" · "), EchoV2.type.meta, color = c.textSecondary)
        }
        CallDay(row.nextCallAt, row.lastCallAt, now)
        if (waits.isNotEmpty()) {
            Told(words.of(R.string.md_pe_waits), waits.joinToString("\n") { words.line(it) }, ink = c.accentText)
        }
        if (row.lastAgreed.isNotEmpty()) Told(words.of(R.string.md_pe_last_agreed), row.lastAgreed.joinToString("\n") { words.line(it) })
        if (settle.isNotEmpty()) Told(words.of(R.string.md_pe_to_settle), settle.joinToString("\n") { words.line(it) })
        Box(Modifier.fillMaxWidth().height(EchoTokens.Border.hairline).background(c.borderDefault))
        Counts(row.agreed, row.open)
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun Counts(agreed: Int, open: Int) {
    val c = EchoV2.colors
    val words = LocalPeopleWords.current
    FlowRow(
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s24),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        if (agreed > 0) Counted(Icons.Outlined.DoneAll, R.plurals.md_pe_n_agreed, agreed, c.success)
        if (open > 0) {
            Counted(Icons.Outlined.Schedule, R.plurals.md_pe_n_open, open, c.warning)
        } else {
            Marked(EchoIcons.Check, words.of(R.string.md_pe_nothing_open), c.textSecondary)
        }
    }
}

@Composable
private fun Counted(icon: ImageVector, @PluralsRes line: Int, n: Int, ink: Color) =
    Marked(icon, LocalPeopleWords.current.count(line, n), ink)

/** A small sign and its word in one colour; the word alone says it too. */
@Composable
internal fun Marked(icon: ImageVector, text: String, ink: Color, modifier: Modifier = Modifier) = Row(
    modifier,
    verticalAlignment = Alignment.CenterVertically,
    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
) {
    Icon(icon, null, Modifier.size(EchoTokens.Icon.sm), tint = ink)
    Line(text, EchoV2.type.meta, color = ink)
}

/** A quiet name and what stands under it, side by side; with large letters one under the other. */
@Composable
private fun Told(name: String, what: String, ink: Color = EchoV2.colors.textSecondary) {
    val value: @Composable (Modifier) -> Unit = { Line(what, EchoV2.type.meta, it) }
    if (largeText()) {
        Column {
            Line(name, EchoV2.type.meta, color = ink)
            value(Modifier)
        }
    } else {
        Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
            Line(name, EchoV2.type.meta, Modifier.weight(NAME_SHARE), color = ink)
            value(Modifier.weight(1f - NAME_SHARE))
        }
    }
}

/** When the next call is, or when the last one was. */
@Composable
internal fun CallDay(next: String?, last: String?, now: OffsetDateTime) {
    val words = LocalPeopleWords.current
    val c = EchoV2.colors
    val coming = next?.let { words.around(it, now) }
    val past = last?.let { words.around(it, now) }
    when {
        coming != null -> Marked(EchoIcons.PhoneCall, words.of(R.string.md_pe_next, coming), c.accentText)
        past != null -> Marked(EchoIcons.PhoneCall, words.of(R.string.md_pe_last, past), c.textSecondary)
        else -> Marked(EchoIcons.PhoneCall, words.of(R.string.md_pe_no_call), c.textSecondary)
    }
}

/** The square with the letters or the sign, the name, and a line under it. */
@Composable
internal fun PersonHead(name: String, look: ClientDto?, id: String, under: @Composable () -> Unit) = Row(
    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12),
    verticalAlignment = Alignment.CenterVertically
) {
    ProjectTile(look ?: ClientDto(id = id, name = name), size = PROJECT_TILE_CARD)
    Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
        // "James · Harbor Foods" is one name, also in a row that is read from the right.
        Line(own(name), EchoV2.type.bodyStrong, maxLines = 2)
        under()
    }
}

/** A name alone, while nothing else is known. */
@Composable
private fun NameCard(person: ClientDto, onOpen: () -> Unit) =
    CardBox(onOpen, Modifier.testTag(PERSON_CARD_TAG + person.id)) { PersonHead(person.name, person, person.id) {} }

/** The card of these pages; [strong] when something in it waits for our user. */
@Composable
internal fun CardBox(
    onOpen: (() -> Unit)?,
    modifier: Modifier = Modifier,
    strong: Boolean = false,
    openLabel: String? = null,
    content: @Composable () -> Unit
) {
    val c = EchoV2.colors
    val shape = RoundedCornerShape(EchoTokens.Phone.cardRadius)
    Column(
        modifier
            .fillMaxWidth()
            .clip(shape)
            .background(c.bgSurface)
            .border(EchoTokens.Border.hairline, if (strong) c.accentText else c.borderDefault, shape)
            .then(if (onOpen == null) Modifier else Modifier.clickable(onClickLabel = openLabel, role = Role.Button, onClick = onOpen))
            .padding(EchoTokens.Space.s12),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) { content() }
}

/** A row that leads to a page of today. */
@Composable
internal fun WayRow(text: String, icon: ImageVector, onOpen: () -> Unit) {
    val c = EchoV2.colors
    Row(
        Modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(EchoTokens.Phone.rowRadius))
            .clickable(role = Role.Button, onClick = onOpen)
            .heightIn(min = EchoTokens.Layout.controlTouchMin)
            .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s8),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
    ) {
        Icon(icon, null, Modifier.size(EchoTokens.Icon.md), tint = c.textSecondary)
        Line(text, EchoV2.type.body, Modifier.weight(1f))
        Icon(EchoIcons.Next, null, Modifier.size(EchoTokens.Icon.md), tint = c.textSecondary)
    }
}

@Composable
internal fun Stale(line: Int, again: () -> Unit) {
    val words = LocalPeopleWords.current
    EchoBanner(words.of(line), EchoBannerKind.Info, actionLabel = words.of(R.string.md_pe_again), onAction = again)
}

/** Why there is nothing to show, and one way on. */
@Composable
internal fun NoAnswer(why: Trouble, again: () -> Unit) {
    val words = LocalPeopleWords.current
    val (title, about) = when (why) {
        Trouble.Offline -> R.string.md_pe_offline to R.string.md_pe_offline_about
        Trouble.Gone -> R.string.md_pe_gone to R.string.md_pe_gone_about
        else -> R.string.md_pe_failed to R.string.md_pe_failed_about
    }
    EchoErrorState(words.of(title), words.of(about), actionLabel = words.of(R.string.md_pe_again), onAction = again)
}

/** The word of a label for one, and for many with their number. */
internal val LABELS = mapOf(
    "client" to (R.string.md_pe_label_client to R.string.md_pe_labels_client),
    "supplier" to (R.string.md_pe_label_supplier to R.string.md_pe_labels_supplier),
    "developer" to (R.string.md_pe_label_developer to R.string.md_pe_labels_developer),
    "team" to (R.string.md_pe_label_team to R.string.md_pe_labels_team),
    "project" to (R.string.md_pe_label_project to R.string.md_pe_labels_project),
    "interview" to (R.string.md_pe_label_interview to R.string.md_pe_labels_interview)
)

/** A label this version does not know is not shown. */
internal fun PeopleWords.label(kind: String): String? = LABELS[kind]?.let { of(it.first) }

/** "3 calls", "1 document": only what is there. */
internal fun PeopleWords.sizes(calls: Int, notes: Int, documents: Int): List<String> = listOfNotNull(
    count(R.plurals.md_pe_calls, calls).takeIf { calls > 0 },
    count(R.plurals.md_pe_notes, notes).takeIf { notes > 0 },
    count(R.plurals.md_pe_documents, documents).takeIf { documents > 0 }
)

/** Why the server did not answer, where the names the phone has still help. */
private val NAMES_ALONE = setOf(Trouble.Offline, Trouble.Failed)

/** How much of a card's width the quiet names take. */
private const val NAME_SHARE = 0.34f

internal const val PERSON_CARD_TAG = "person-card-"
