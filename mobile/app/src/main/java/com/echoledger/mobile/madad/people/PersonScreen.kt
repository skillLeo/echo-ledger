package com.echoledger.mobile.madad.people

import androidx.annotation.StringRes
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.HelpOutline
import androidx.compose.material.icons.outlined.Block
import androidx.compose.material.icons.outlined.ChatBubbleOutline
import androidx.compose.material.icons.outlined.Description
import androidx.compose.material.icons.outlined.DoneAll
import androidx.compose.material.icons.outlined.Edit
import androidx.compose.material.icons.outlined.Schedule
import androidx.compose.material.icons.outlined.Sync
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoEmptyState
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.components.LocalPageMargin
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.util.AppClock
import java.time.OffsetDateTime
import kotlinx.coroutines.launch

/** One person (picture 23): what waits for a tap first, then what counts now, promises, offers, and what else is known. */
@Composable
internal fun PersonScreen(
    id: String,
    look: ClientDto?,
    around: PeopleAround,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    /** Opens "Teach Madad"; without it there is no such button. */
    onTeach: (() -> Unit)? = null
) {
    val words = LocalPeopleWords.current
    val scope = rememberCoroutineScope()
    val reading = rememberReading { around.source.person(id) }
    val again: () -> Unit = { scope.launch { reading.again() } }
    val desk = rememberFactDesk(around.source) { reading.again() }
    val actions = desk.actions(around.viewer)
    val forms = rememberFormsDesk(around.source, id)
    val margin = LocalPageMargin.current
    val load = reading.now
    val here = (load as? Load.Here<PersonAnswer>)?.answer
    val page = remember(here) { here?.let(::PersonPage) }
    val now = remember(load) { AppClock.zonedNow().toOffsetDateTime() }
    val name = here?.project?.name ?: look?.name.orEmpty()
    Column(modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
        EchoTopBar(name, onBack = onBack)
        LazyColumn(
            Modifier.weight(1f).fillMaxWidth(),
            contentPadding = PaddingValues(start = margin, end = margin, bottom = EchoTokens.Space.s24),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            when {
                here != null && page != null -> {
                    if (load.old) item("stale") { Stale(R.string.md_pe_stale, again) }
                    item("head") { Head(here, now) }
                    forms.people?.takeIf { it.isNotEmpty() }?.let { people ->
                        item("forms") { ManOrWoman(people, around.viewer, forms::tell) }
                    }
                    if (onTeach != null && !page.isEmpty) {
                        item("teach") { EchoButton(words.of(R.string.md_pe_teach), onTeach, kind = EchoButtonKind.Secondary) }
                    }
                    items(page.twoWays, key = { "two ${it.id}" }) { TwoWaysCard(it, desk.busy, around, actions.heard) }
                    facts(page, words.short(name), desk.busy, actions)
                    if (page.isEmpty) {
                        item("empty") {
                            EchoEmptyState(
                                words.of(R.string.md_pe_knows_nothing),
                                words.of(R.string.md_pe_knows_nothing_about),
                                icon = EchoIcons.Ask,
                                actionLabel = onTeach?.let { words.of(R.string.md_pe_teach) },
                                onAction = { onTeach?.invoke() },
                                primary = true
                            )
                        }
                    }
                }

                load is Load.Broken -> item("broken") { NoAnswer(load.why, again) }

                // Never the key of a part: the list stays with the key it stood at, and would open the page below its head.
                else -> item("skeleton") { EchoSkeletonList(rows = 5, avatar = false) }
            }
            if ((load as? Load.Broken)?.why != Trouble.Gone) {
                item("more") { WayRow(words.of(R.string.md_pe_more), EchoIcons.Folder) { around.onProject(id) } }
            }
        }
    }
    desk.sheet?.let { FactSheet(it, words.short(name), desk.busy, around, actions.answer) { next -> desk.sheet = next } }
}

@StringRes
internal fun Trouble?.line(): Int = when (this) {
    null -> R.string.md_pe_saved
    Trouble.Changed, Trouble.Gone -> R.string.md_pe_meanwhile
    Trouble.ReadOnly -> R.string.md_pe_read_only
    Trouble.Offline, Trouble.Failed -> R.string.md_pe_not_saved
    Trouble.NeedsValue -> R.string.md_pe_needs_value
    Trouble.NeedsIncluded -> R.string.md_pe_needs_included
    Trouble.NeedsDay -> R.string.md_pe_needs_day
}

/** The words under the field where our user types what is right. */
internal fun PeopleWords.trouble(trouble: Trouble): String = of(trouble.line())

/** Under the name: the label and how much there is, the next or last call, and whether everything is read. */
@Composable
private fun Head(answer: PersonAnswer, now: OffsetDateTime) {
    val words = LocalPeopleWords.current
    val c = EchoV2.colors
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
        val counts = answer.counts
        val label = listOfNotNull(answer.project.kind?.let { words.label(it) })
        val sizes = label + words.sizes(counts.calls, counts.voiceNotes, counts.documents)
        if (sizes.isNotEmpty()) Line(sizes.joinToString(" · "), EchoV2.type.meta, color = c.textSecondary)
        CallDay(answer.nextCallAt, answer.lastCallAt, now)
        if (answer.read.done < answer.read.of) {
            Marked(
                Icons.Outlined.Sync,
                words.of(R.string.md_pe_read, "${answer.read.done}", "${answer.read.of}"),
                c.textSecondary
            )
        }
    }
}

private fun LazyListScope.facts(page: PersonPage, name: String, busy: Boolean, actions: FactActions) {
    part("waits", R.string.md_pe_waits, page.waits) { WaitingFact(it, name, busy, actions) }
    part("counts", R.string.md_pe_counts, page.counts) { FactCard(it, name, actions) }
    part("promises", R.string.md_pe_promises, page.promises) { FactCard(it, name, actions) }
    part("asked", R.string.md_pe_asked, page.asked) { FactCard(it, name, actions) }
    part("also", R.string.md_pe_also, page.also) { FactCard(it, name, actions) }
}

/** One part of the page under its name; a part with nothing in it is not there. */
private fun LazyListScope.part(key: String, @StringRes title: Int, facts: List<Fact>, row: @Composable (Fact) -> Unit) {
    if (facts.isEmpty()) return
    item(key) {
        Line(
            LocalPeopleWords.current.of(title),
            EchoV2.type.titleS,
            Modifier.padding(top = EchoTokens.Space.s12).semantics { heading() }
        )
    }
    items(facts, key = { "$key ${it.id}" }) { row(it) }
}

/** Somebody said yes: is that right? The value and its proof first, then the three answers. */
@Composable
internal fun WaitingFact(fact: Fact, name: String, busy: Boolean, actions: FactActions) {
    val words = LocalPeopleWords.current
    CardBox(onOpen = null, strong = true) {
        Column(
            Modifier
                .fillMaxWidth()
                .clickable(onClickLabel = words.of(R.string.md_pe_proof), role = Role.Button) { actions.open(fact, Step.Proof) },
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
        ) { FactBody(fact, name) }
        actions.answer?.let { answer ->
            Answers(fact, busy, onRight = { answer(fact, Verdict.Right, null) }, onStep = { actions.open(fact, it) })
        }
    }
}

/** Two engines heard it differently: the question, both readings with their words, and "Neither". One tap answers it. */
@Composable
internal fun TwoWaysCard(two: TwoWays, busy: Boolean, around: PeopleAround, heard: Heard?) {
    val words = LocalPeopleWords.current
    val type = EchoV2.type
    val c = EchoV2.colors
    CardBox(onOpen = null, strong = true) {
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
            two.topic?.names?.of(words.language)?.let { Line(it, type.meta, color = c.textSecondary) }
            Line(words.asks(two), type.bodyStrong)
        }
        Marked(Icons.AutoMirrored.Outlined.HelpOutline, words.of(R.string.md_pe_not_heard), c.warning)
        val values = words.values(two)
        val said = two.proof.first()
        two.readings.forEachIndexed { at, reading ->
            val which = if (at == 0) Verdict.First else Verdict.Second
            CardBox(
                onOpen = heard?.takeIf { !busy }?.let { { it(two, which) } },
                Modifier.heightIn(min = EchoTokens.Layout.controlTouchMin),
                openLabel = words.of(R.string.md_pe_right)
            ) {
                Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
                    values[at]?.let { Line(it, type.bodyStrong) }
                    val language = said.quoteLang?.ifBlank { null } ?: shownLanguage(reading.quote)
                    Line("“${reading.quote}”", type.body, Modifier.fillMaxWidth(), saidIn = language)
                }
            }
        }
        // The yes to it: it is the deal as soon as our user says which one is right.
        two.proof.getOrNull(1)?.let { ProofWords(it) }
        words.proof(said)?.let { Line(it, type.meta, color = c.textSecondary) }
        Buttons {
            heard?.let { EchoButton(words.of(R.string.md_pe_neither), { it(two, Verdict.Neither) }, kind = EchoButtonKind.Quiet, enabled = !busy) }
            Hear(said, around, around.onHear)
        }
    }
}

@Composable
private fun FactCard(fact: Fact, name: String, actions: FactActions) {
    CardBox({ actions.open(fact, Step.Proof) }, openLabel = LocalPeopleWords.current.of(R.string.md_pe_proof)) { FactBody(fact, name) }
}

/** What it is about, its value, where it stands, and the words it rests on. */
@Composable
internal fun FactBody(fact: Fact, name: String, whole: Boolean = false) {
    val words = LocalPeopleWords.current
    val type = EchoV2.type
    val c = EchoV2.colors
    val value = words.value(fact) ?: fact.due?.let(words::date)?.let { words.of(R.string.md_pe_by_day, it) }
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
        // The value is what they look for; without one the topic's name takes its place.
        val topic = words.topic(fact)
        if (topic != null && value != null) Line(topic, type.meta, color = c.textSecondary)
        (value ?: topic)?.let { Line(it, type.bodyStrong) }
        words.before(fact)?.let { Line(it, type.meta, color = c.textSecondary) }
    }
    val mark = markOf(fact)
    Marked(mark.icon, words.standing(fact, name), mark.ink)
    if (fact.late) Marked(EchoIcons.Warning, words.of(R.string.md_pe_late), c.warning)
    if (fact.times > 1) Line(words.count(R.plurals.md_pe_times, fact.times), type.meta, color = c.textSecondary)
    if (fact.state == "unsure" && whole) Line(words.of(R.string.md_pe_unsure_about), type.meta, color = c.textSecondary)
    if (!whole) fact.shownProofs.firstOrNull()?.let { ProofWords(it, short = true) }
}

private class Mark(val icon: ImageVector, val ink: Color)

@Composable
private fun markOf(fact: Fact): Mark {
    val c = EchoV2.colors
    return when (fact.what ?: fact.state) {
        "agreed" -> Mark(Icons.Outlined.DoneAll, c.success)
        "changed" -> Mark(Icons.Outlined.Sync, c.accentText)
        "unsure" -> Mark(Icons.Outlined.Schedule, c.warning)
        "cancelled" -> Mark(Icons.Outlined.Block, c.textSecondary)
        "document" -> Mark(Icons.Outlined.Description, c.textSecondary)
        "noted" -> Mark(Icons.Outlined.Edit, c.textSecondary)
        Fact.YES_WAITS -> Mark(Icons.Outlined.DoneAll, c.accentText)
        Fact.PROMISE -> if (fact.late) Mark(Icons.Outlined.Schedule, c.warning) else Mark(Icons.Outlined.Schedule, c.textSecondary)
        else -> Mark(Icons.Outlined.ChatBubbleOutline, c.textSecondary)
    }
}

/**
 * Where a fact stands. "Both agreed" only for a deal that is sure: one with a newer call behind it says when it was agreed,
 * and a yes that waits is a question.
 */
internal fun PeopleWords.standing(fact: Fact, name: String): String {
    val mine = fact.by == "me"
    val who = name.ifEmpty { of(R.string.md_pe_them) }
    return when (fact.what ?: fact.state) {
        "agreed" -> of(R.string.md_pe_agreed)
        "changed" -> of(R.string.md_pe_changed)
        "unsure" -> of(R.string.md_pe_unsure, fact.at?.let(::day).orEmpty())
        "cancelled" -> of(R.string.md_pe_cancelled)
        "document" -> of(R.string.md_pe_document)
        "noted" -> of(R.string.md_pe_noted)
        Fact.YES_WAITS -> if (fact.yesBy == "me") of(R.string.md_pe_yes_me) else of(R.string.md_pe_yes_them, who)
        Fact.PROMISE -> if (mine) of(R.string.md_pe_promised_me) else of(R.string.md_pe_promised_them, who)
        "offer" -> if (mine) of(R.string.md_pe_offered_me) else of(R.string.md_pe_offered_them, who)
        "said" -> outcomeOf(fact) ?: if (mine) of(R.string.md_pe_said_me) else of(R.string.md_pe_said_them, who)
        else -> of(R.string.md_pe_still_open)
    }
}

private fun PeopleWords.outcomeOf(fact: Fact): String? = when (fact.outcome) {
    "kept" -> of(R.string.md_pe_kept)
    "broken" -> of(R.string.md_pe_broken)
    else -> null
}
