package com.echoledger.mobile.madad.people

import android.net.Uri
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.annotation.StringRes
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.ChatBubbleOutline
import androidx.compose.material.icons.outlined.DoneAll
import androidx.compose.material.icons.outlined.Schedule
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.sp
import androidx.lifecycle.compose.LifecycleResumeEffect
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.madad.SideBySide
import com.echoledger.mobile.madad.own
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.components.LocalPageMargin
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.largeText
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import java.io.IOException
import kotlin.math.roundToInt
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.async
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/** What the page is drawn from: the person, whose facts wait for a yes, and what the file was taught from ([sources]). */
private class Teaching(val person: PersonAnswer, val sources: SourcesAnswer?) {
    val page = PersonPage(person)

    val reading: Boolean get() = sources?.reading == true

    /** Everything that was added is read. */
    val ready: Boolean get() = sources?.allRead == true

    /** Something was added; without the list of sources the server's own number says it. */
    val taught: Boolean get() = if (sources != null) sources.data.isNotEmpty() else person.read.of > 0
}

/**
 * Teach Madad about one person (picture 24, its three columns one under the other): add files, text and earlier calls;
 * check what was found, a few facts at a time; try what a call will show. What the server or this account does not have
 * is not drawn. What is typed here is kept nowhere: with the page it is gone.
 */
@Composable
internal fun TeachScreen(
    id: String,
    look: ClientDto?,
    around: PeopleAround,
    teach: TeachSource,
    onBack: () -> Unit,
    modifier: Modifier = Modifier
) {
    val words = LocalPeopleWords.current
    val scope = rememberCoroutineScope()
    val reading = rememberReading {
        coroutineScope {
            val sources = async { teach.sources(id) }
            Teaching(around.source.person(id), sources.await())
        }
    }
    val again: () -> Unit = { scope.launch { reading.again() } }
    val load = reading.now
    val here = (load as? Load.Here<Teaching>)?.answer
    LookAgain(load, here?.reading == true, reading)
    val desk = rememberFactDesk(around.source) { reading.again() }
    val old = remember { OldCallsNow(teach, id, again) }
    LifecycleResumeEffect(old) {
        val job = scope.launch { old.follow() }
        onPauseOrDispose { job.cancel() }
    }
    val adding = rememberAdding(teach, id, again)
    val press = rememberPress()
    val trial = remember { Trial { teach.trySentence(id, it) } }
    val waiting = here?.page?.waits?.map { it.id }
    LaunchedEffect(waiting) { if (waiting != null) scope.launch { trial.counts(waiting) } }
    val name = words.short(here?.person?.project?.name ?: look?.name.orEmpty())
    val margin = LocalPageMargin.current
    Column(modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
        EchoTopBar(words.of(R.string.md_pe_teach_about, name), onBack = onBack)
        LazyColumn(
            Modifier.weight(1f).fillMaxWidth(),
            contentPadding = PaddingValues(start = margin, end = margin, bottom = EchoTokens.Space.s24),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            when {
                here != null -> {
                    if (load.old) item("stale") { Stale(R.string.md_pe_stale, again) }
                    item("once") { Line(words.of(R.string.md_pe_teach_once), EchoV2.type.meta, color = EchoV2.colors.textSecondary) }
                    addStep(here.sources, adding, old, press)
                    checkStep(here, name, desk, around, old, press)
                    if (teach.tries) {
                        item("try") { StepHead(3, R.string.md_pe_step_try, R.string.md_pe_step_try_about) }
                        item("sentence") { TryIt(trial, name) { scope.launch { trial.go() } } }
                    }
                    if (here.reading || here.ready) item("ready") { Readiness(here.reading, name) }
                }

                load is Load.Broken -> item("broken") { NoAnswer(load.why, again) }

                else -> item("skeleton") { EchoSkeletonList(rows = 5, avatar = false) }
            }
        }
    }
    desk.sheet?.let { FactSheet(it, name, desk.busy, around, desk.actions(around.viewer).answer) { next -> desk.sheet = next } }
    if (adding.pasting) PasteSheet(adding, name)
}

/** While something is still read the page looks again by itself, for some minutes at most and only while it is open. */
@Composable
private fun LookAgain(load: Load<Teaching>, waits: Boolean, reading: Reading<Teaching>) {
    val scope = rememberCoroutineScope()
    var looks by remember { mutableIntStateOf(0) }
    LifecycleResumeEffect(load) {
        if (!waits) looks = 0
        val job = if (waits && looks < LOOKS) {
            scope.launch {
                delay(OldCallsNow.LOOK_MS)
                looks++
                reading.again()
            }
        } else {
            null
        }
        onPauseOrDispose { job?.cancel() }
    }
}

/** What our user adds: one thing at a time, and the page is read again after it. */
private class Adding(val choose: () -> Unit) {
    var busy by mutableStateOf(false)

    /** The sheet for a text is open. */
    var pasting by mutableStateOf(false)

    /** Why the text was not taken; it stays in its field. */
    var refused by mutableStateOf<WhyNot?>(null)

    var addText: (String) -> Unit = {}
}

@Composable
private fun rememberAdding(teach: TeachSource, id: String, again: () -> Unit): Adding {
    val words = LocalPeopleWords.current
    val toasts = LocalEchoToasts.current
    val scope = rememberCoroutineScope()
    val holder = remember { arrayOfNulls<Adding>(1) }
    val pick = rememberLauncherForActivityResult(ActivityResultContracts.OpenMultipleDocuments()) { picked ->
        val adding = holder[0]
        if (adding == null || adding.busy || picked.isEmpty()) return@rememberLauncherForActivityResult
        adding.busy = true
        scope.launch {
            // They arrive also when the page closes meanwhile.
            val refused = withContext(NonCancellable) { picked.mapNotNull { teach.refuses(id, it) } }
            adding.busy = false
            // Of several files some can be in already when one is refused.
            again()
            val why = refused.take(FILES_NAMED).joinToString("\n") { "${own(it.name)}: ${words.of(it.why.line)}" }
            toasts.show(why.ifEmpty { words.of(R.string.md_pe_saved) })
        }
    }
    return remember {
        Adding { pick.launch(ServerTeach.FILE_KINDS.toTypedArray()) }.also { holder[0] = it }
    }.apply {
        addText = { text ->
            if (!busy) {
                busy = true
                scope.launch {
                    val why = try {
                        withContext(NonCancellable) { teach.addText(id, text) }
                        null
                    } catch (e: IOException) {
                        WhyNot.of(e)
                    }
                    // The sheet says why; when it was closed meanwhile, the page does.
                    val open = pasting
                    refused = why
                    busy = false
                    if (why == null) {
                        pasting = false
                        again()
                    }
                    if (why == null || !open) toasts.show(words.of(why?.line ?: R.string.md_pe_saved))
                }
            }
        }
    }
}

/** Null when it was taken. One that is refused does not stop the others. */
private suspend fun TeachSource.refuses(id: String, file: Uri): FileRefused? = try {
    addFile(id, file)
    null
} catch (e: FileRefused) {
    e
}

/** A column of the picture: its number, its name and what it is for. */
@Composable
internal fun StepHead(n: Int, @StringRes title: Int, @StringRes about: Int) {
    val words = LocalPeopleWords.current
    val c = EchoV2.colors
    Row(
        Modifier.fillMaxWidth().padding(top = EchoTokens.Space.s16),
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12),
        verticalAlignment = Alignment.CenterVertically
    ) {
        // As large as its letters are.
        val size = with(LocalDensity.current) { EchoTokens.Space.s32.value.sp.toDp() }
        Box(Modifier.size(size).background(c.accent, CircleShape).clearAndSetSemantics {}, contentAlignment = Alignment.Center) {
            Text("$n", style = EchoV2.type.label.copy(fontFamily = EchoV2.type.latin), color = c.textOnAccent)
        }
        Column(Modifier.weight(1f)) {
            Line(words.of(title), EchoV2.type.titleS, Modifier.semantics { heading() })
            Line(words.of(about), EchoV2.type.meta, color = c.textSecondary)
        }
    }
}

private fun LazyListScope.addStep(sources: SourcesAnswer?, adding: Adding, old: OldCallsNow, press: Press) {
    val about = if (sources != null) R.string.md_pe_step_add_about else R.string.md_pe_step_add_few
    item("add") { StepHead(1, R.string.md_pe_step_add, about) }
    item("ways") { Ways(adding, paste = sources != null) }
    if (old.speaks) item("old") { OldCallsOffer(old, press) }
    if (sources != null && sources.data.isNotEmpty()) item("sources") { Sources(sources.data) }
}

private class Way(val icon: ImageVector, @StringRes val word: Int, val go: () -> Unit)

/** The ways to add something. A server without the list of sources takes no pasted text. */
@Composable
private fun Ways(adding: Adding, paste: Boolean) {
    val words = LocalPeopleWords.current
    val c = EchoV2.colors
    val upload = Way(EchoIcons.SettingsTranscription, if (adding.busy) R.string.md_pe_adding else R.string.md_pe_upload, adding.choose)
    val text = Way(Icons.Outlined.ChatBubbleOutline, R.string.md_pe_paste) {
        adding.refused = null
        adding.pasting = true
    }
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        SideBySide(if (paste) listOf(upload, text) else listOf(upload)) { way, place ->
            val shape = RoundedCornerShape(EchoTokens.Phone.rowRadius)
            val ink = if (adding.busy) c.textDisabled else c.textPrimary
            Column(
                place
                    .clip(shape)
                    .background(c.bgSurface)
                    .border(EchoTokens.Border.hairline, c.borderDefault, shape)
                    .clickable(enabled = !adding.busy, role = Role.Button, onClick = way.go)
                    .heightIn(min = EchoTokens.Space.s64)
                    .padding(EchoTokens.Space.s12),
                horizontalAlignment = Alignment.CenterHorizontally,
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4, Alignment.CenterVertically)
            ) {
                Icon(way.icon, null, Modifier.size(EchoTokens.Icon.md), tint = ink)
                Line(words.of(way.word), EchoV2.type.label.copy(textAlign = TextAlign.Center), color = ink)
            }
        }
        Line(words.of(R.string.md_pe_file_kinds), EchoV2.type.meta, color = c.textSecondary)
    }
}

/** The newest of them stand there at once; a long file shows the rest at one press. */
@Composable
private fun Sources(sources: List<SourceRow>) {
    val words = LocalPeopleWords.current
    var all by remember { mutableStateOf(false) }
    val shown = if (all || sources.size <= SOURCES_AT_ONCE) sources else sources.take(SOURCES_AT_ONCE - 1)
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        for (source in shown) SourceLine(source)
        if (shown.size < sources.size) {
            EchoButton(words.of(R.string.md_pe_show_all, "${sources.size}"), { all = true }, kind = EchoButtonKind.Quiet)
        }
    }
}

@Composable
private fun SourceLine(source: SourceRow) {
    val words = LocalPeopleWords.current
    val c = EchoV2.colors
    val icon = when (source.kind) {
        "call" -> EchoIcons.PhoneCall
        "voice_note" -> EchoIcons.VoiceNote
        "text" -> Icons.Outlined.ChatBubbleOutline
        else -> EchoIcons.SettingsTranscription
    }
    val under = largeText()
    CardBox(onOpen = null, modifier = Modifier.semantics(mergeDescendants = true) {}) {
        Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12), verticalAlignment = Alignment.CenterVertically) {
            Icon(icon, null, Modifier.size(EchoTokens.Icon.md), tint = c.textSecondary)
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
                Line(own(source.name?.ifBlank { null } ?: words.of(R.string.md_pe_source_call)), EchoV2.type.bodyStrong, maxLines = 2)
                val about = words.about(source)
                if (about.isNotEmpty()) Line(about, EchoV2.type.meta, color = c.textSecondary)
                if (under) ReadMark(source.state)
            }
            if (!under) ReadMark(source.state)
        }
    }
}

/** "3 pages", "1 Dec · 31 min", "Pasted text · 1 Dec": only what is known. */
private fun PeopleWords.about(source: SourceRow): String {
    val day = source.at?.let(::day)
    val minutes = source.ms?.let { count(R.plurals.md_pe_minutes, (it / MINUTE).roundToInt().coerceAtLeast(1)) }
    val parts = when (source.kind) {
        "call" -> listOf(day, minutes)
        "voice_note" -> listOf(of(R.string.md_pe_source_note), day, minutes)
        "text" -> listOf(of(R.string.md_pe_source_text), day)
        else -> listOf(source.pages?.let { count(R.plurals.md_pe_pages, it) }, day)
    }
    return parts.filterNotNull().joinToString(" · ")
}

/** How far a source is read. Nothing stands there while nobody has begun with it. */
@Composable
private fun ReadMark(state: String?) {
    val words = LocalPeopleWords.current
    val c = EchoV2.colors
    when (state) {
        SourceRow.READ -> Marked(EchoIcons.Check, words.of(R.string.md_pe_state_read), c.success)
        SourceRow.READING -> Marked(Icons.Outlined.Schedule, words.of(R.string.md_pe_state_reading), c.textSecondary)
        SourceRow.UNREAD -> Marked(EchoIcons.Warning, words.of(R.string.md_pe_state_unread), c.warning)
        else -> Unit
    }
}

/** One field for a chat, an email or notes. A text that was not taken stays in it. */
@Composable
private fun PasteSheet(adding: Adding, name: String) =
    EchoBottomSheet({ adding.pasting = false }, LocalPeopleWords.current.of(R.string.md_pe_paste)) {
        PasteContent(name, adding.busy, adding.refused, adding.addText) { adding.pasting = false }
    }

@Composable
internal fun PasteContent(name: String, busy: Boolean, refused: WhyNot?, onAdd: (String) -> Unit, onCancel: () -> Unit) {
    val words = LocalPeopleWords.current
    var typed by remember { mutableStateOf("") }
    // As the server counts them: a sign outside the first plane is one letter.
    val long = typed.length > LONGEST_TEXT && typed.codePointCount(0, typed.length) > LONGEST_TEXT
    Column(
        Modifier.fillMaxWidth().verticalScroll(rememberScrollState()).padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
    ) {
        Line(words.of(R.string.md_pe_paste_about, name), EchoV2.type.meta, color = EchoV2.colors.textSecondary)
        EchoTextField(
            typed,
            { typed = it },
            words.of(R.string.md_pe_your_text),
            Modifier.heightIn(max = EchoTokens.Space.s64 * PASTE_LINES),
            enabled = !busy,
            singleLine = false,
            invalid = long
        )
        val wrong = if (long) R.string.md_pe_text_too_long else refused?.line
        wrong?.let { EchoBanner(words.of(it), EchoBannerKind.Error) }
        Buttons {
            EchoButton(
                words.of(R.string.md_pe_step_add),
                { onAdd(typed) },
                enabled = typed.isNotBlank() && !long,
                loading = busy,
                loadingText = words.of(R.string.md_pe_adding)
            )
            EchoButton(words.of(R.string.md_pe_cancel), onCancel, kind = EchoButtonKind.Quiet, enabled = !busy)
        }
    }
}

private fun LazyListScope.checkStep(
    teaching: Teaching,
    name: String,
    desk: FactDesk,
    around: PeopleAround,
    old: OldCallsNow,
    press: Press
) {
    val asked = old.calls?.asks
    item("check") { StepHead(2, R.string.md_pe_step_check, R.string.md_pe_step_check_about) }
    if (asked != null) item("which ${asked.recordingId}") { WhichOneIsYou(asked, old, press) }
    val shown = teaching.page.waits.take(CHECK_AT_ONCE)
    items(shown, key = { "waits ${it.id}" }) { WaitingFact(it, name, desk.busy, desk.actions(around.viewer)) }
    // While something is read, the last line of the page says that; "all checked" would be too early.
    if (asked == null && shown.isEmpty() && !teaching.reading) item("checked") { NothingToCheck(teaching.taught) }
}

@Composable
private fun NothingToCheck(taught: Boolean) {
    val words = LocalPeopleWords.current
    val c = EchoV2.colors
    if (taught) {
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
            Line(words.of(R.string.md_pe_all_checked), EchoV2.type.bodyStrong)
            Line(words.of(R.string.md_pe_all_checked_about), EchoV2.type.meta, color = c.textSecondary)
        }
    } else {
        Line(words.of(R.string.md_pe_nothing_found), EchoV2.type.meta, color = c.textSecondary)
    }
}

/** Whether everything that was added is read. The page has this line only when it knows that. */
@Composable
private fun Readiness(reading: Boolean, name: String) {
    val words = LocalPeopleWords.current
    val c = EchoV2.colors
    if (reading) {
        ToneBox(c.bgSurface, c.borderDefault) {
            Marked(Icons.Outlined.Schedule, words.of(R.string.md_pe_is_reading), c.textSecondary)
        }
    } else {
        ToneBox(c.successSoft, c.success) { Marked(Icons.Outlined.DoneAll, words.of(R.string.md_pe_ready, name), c.success) }
    }
}

/** A box in the colour of what it says; its words say it too, and a screen reader hears when it comes. */
@Composable
internal fun ToneBox(ground: Color, line: Color, modifier: Modifier = Modifier, content: @Composable () -> Unit) {
    val shape = RoundedCornerShape(EchoTokens.Phone.cardRadius)
    Column(
        modifier
            .fillMaxWidth()
            .semantics { liveRegion = LiveRegionMode.Polite }
            .background(ground, shape)
            .border(EchoTokens.Border.hairline, line, shape)
            .padding(EchoTokens.Space.s12),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) { content() }
}

/** At most this many facts wait at a time, so Check never becomes a long list. */
private const val CHECK_AT_ONCE = 5
private const val SOURCES_AT_ONCE = 8

/** As the server takes it. */
private const val LONGEST_TEXT = 100_000
private const val PASTE_LINES = 4

/** More of them do not fit into one message; the list shows what was taken. */
private const val FILES_NAMED = 3
private const val LOOKS = 30
private const val MINUTE = 60_000.0
