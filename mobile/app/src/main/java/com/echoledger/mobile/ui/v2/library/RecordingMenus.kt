package com.echoledger.mobile.ui.v2.library

import android.content.ClipData
import android.content.Context
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.DriveFileMove
import androidx.compose.material.icons.automirrored.outlined.KeyboardArrowRight
import androidx.compose.material.icons.automirrored.outlined.Label
import androidx.compose.material.icons.automirrored.outlined.Send
import androidx.compose.material.icons.outlined.ContentCopy
import androidx.compose.material.icons.outlined.DriveFileRenameOutline
import androidx.compose.material.icons.outlined.FastForward
import androidx.compose.material.icons.outlined.FileDownload
import androidx.compose.material.icons.outlined.History
import androidx.compose.material.icons.outlined.Link
import androidx.compose.material.icons.outlined.Translate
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
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.disabled
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.core.Languages
import com.echoledger.mobile.core.Organise
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.ui.ProjectTree
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoChip
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.util.AppClock
import kotlinx.coroutines.launch

/** The icons the recording page adds to the v2 set, from the same family (Material Symbols, outlined). */
object RecordingIcons {
    val Rename: ImageVector get() = Icons.Outlined.DriveFileRenameOutline
    val Move: ImageVector get() = Icons.AutoMirrored.Outlined.DriveFileMove
    val Label: ImageVector get() = Icons.AutoMirrored.Outlined.Label
    val Language: ImageVector get() = Icons.Outlined.Translate
    val Versions: ImageVector get() = Icons.Outlined.History
    val SkipSilence: ImageVector get() = Icons.Outlined.FastForward
    val Export: ImageVector get() = Icons.Outlined.FileDownload
    val Copy: ImageVector get() = Icons.Outlined.ContentCopy
    val Link: ImageVector get() = Icons.Outlined.Link
    val Send: ImageVector get() = Icons.AutoMirrored.Outlined.Send
    val Open: ImageVector get() = Icons.AutoMirrored.Outlined.KeyboardArrowRight
}

/**
 * The export choices, in the menu's order: what each asks the server for, and its words (a format's name is the
 * Library's and the desktop's, one name per format).
 */
enum class ExportFormat(val label: Int, val pack: Boolean = false, val ai: Boolean = false) {
    Pdf(R.string.v2_rec_export_pdf),
    Docx(R.string.v2_lib_fmt_docx),
    Txt(R.string.v2_lib_fmt_txt),
    Md(R.string.v2_lib_fmt_md),
    Srt(R.string.v2_lib_fmt_srt),
    Vtt(R.string.v2_lib_fmt_vtt),
    Json(R.string.v2_lib_fmt_json),
    Html(R.string.v2_rec_export_html),
    PackPdf(R.string.v2_rec_export_pack_pdf, pack = true),
    PackZip(R.string.v2_rec_export_pack_zip, pack = true),

    // For AI, with screens (AIX-01): the transcript and its screens as one file for an AI tool, shared as it is.
    AiZip(R.string.v2_rec_export_ai_zip, ai = true),
    AiPdf(R.string.v2_rec_export_ai_pdf, ai = true);

    /** The format the server writes ([Pdf] and the PDF meeting pack are its print page, printed on the phone). */
    val wire: String get() = when (this) {
        Pdf, Html, PackPdf -> "html"
        Docx -> "docx"
        Txt -> "txt"
        Md -> "md"
        Srt -> "srt"
        Vtt -> "vtt"
        Json -> "json"
        PackZip -> "zip"
        AiZip -> "ai_zip"
        AiPdf -> "ai_pdf"
    }

    /** Printed with the system print dialog ("Save as PDF" keeps Urdu shaping right), not shared as a file. */
    val printed: Boolean get() = this == Pdf || this == PackPdf
}

/**
 * One line of a menu, the phone's own (a line that is a command of actions.json takes the [PhoneAction] overload): its
 * icon and words, 48 dp or more; [danger] draws it in the danger colour. While [busy] (the task in words: "Saving the
 * voice…") those words replace the label and the row waits, like a loading button. [enabled] false (another row is
 * working) keeps its look but says disabled; a tap still reaches [onClick] (to say "wait").
 */
@Composable
internal fun MenuRow(
    icon: ImageVector?,
    label: String,
    onClick: () -> Unit,
    danger: Boolean = false,
    trailing: ImageVector? = null,
    busy: String? = null,
    enabled: Boolean = true
) = MenuLine(icon, label, onClick, danger, trailing, busy, enabled, Modifier)

@Composable
private fun MenuLine(
    icon: ImageVector?,
    label: String,
    onClick: () -> Unit,
    danger: Boolean,
    trailing: ImageVector?,
    busy: String?,
    enabled: Boolean,
    modifier: Modifier
) {
    val c = EchoV2.colors
    val tint = if (danger) c.danger else c.textPrimary
    Row(
        modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = EchoTokens.Layout.controlTouchMin)
            .clickable(enabled = busy == null, role = Role.Button, onClick = onClick)
            .semantics { if (!enabled) disabled() }
            .actionIcon(icon)
            .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
    ) {
        icon?.let { Icon(it, null, Modifier.size(EchoTokens.Icon.lg), tint = if (danger) c.danger else c.textSecondary) }
        Text(busy ?: label, style = EchoV2.type.body, color = if (busy != null) c.textSecondary else tint, modifier = Modifier.weight(1f))
        trailing?.let { Icon(it, null, Modifier.size(EchoTokens.Icon.lg), tint = c.textSecondary) }
    }
}

/**
 * A menu line that is [action] (UX-21): its words and its icon for the state now, and its id, all the action's, so no
 * line pairs an id with words or an icon of its own.
 */
@Composable
internal fun MenuRow(
    action: PhoneAction,
    onClick: () -> Unit,
    stateOn: Boolean = false,
    danger: Boolean = false,
    trailing: ImageVector? = null,
    busy: String? = null,
    enabled: Boolean = true
) = MenuLine(
    action.icon(stateOn),
    stringResource(action.words(stateOn)),
    onClick,
    danger,
    trailing,
    busy,
    enabled,
    Modifier.actionId(action)
)

/** A small group header inside a menu (Organise, Transcript, Export). */
@Composable
private fun MenuGroup(title: String) = EchoSectionHeader(title, Modifier.semantics { heading() })

/** What the ⋮ menu can ask the page to do. */
interface RecordingMenuActions {
    fun rename()
    fun move()
    fun labels()
    fun pin(on: Boolean)
    fun keep(on: Boolean)
    fun important(on: Boolean)
    fun retranscribe()

    /** ⋯ › Versions (RTX-01): the transcript's earlier versions. */
    fun versions() = Unit
    fun skipSilences(on: Boolean)
    fun export(format: ExportFormat)
    fun delete()

    /** Mark as read or Mark as unread (contract 2.0.0-t); nothing where the menu can't. */
    fun read(on: Boolean) {}
}

/**
 * The recording's ⋮ menu (parity plan 4 and 7): Organise (Rename, Move to project, Labels, Pin, Keep forever), Transcript
 * (Change language & re-transcribe, Skip silence or Stop skipping silence), Export ▸ (a second page: every format), Back
 * to the app a voice note came from, and Delete last, in red. Grouped with small headers, nothing deeper than two taps.
 */
@Composable
fun RecordingMenuSheet(
    item: LibraryItem,
    hasAudio: Boolean,
    skipSilence: Boolean,
    canExport: Boolean,
    actions: RecordingMenuActions,
    onDismiss: () -> Unit,
    backToSource: Pair<String, () -> Unit>? = null,
    canRetranscribe: Boolean = true
) {
    var exporting by remember { mutableStateOf(false) }
    EchoBottomSheet(onDismiss = onDismiss) {
        RecordingMenuContent(item, hasAudio, skipSilence, canExport, exporting, {
            exporting = it
        }, actions, onDismiss, backToSource, canRetranscribe)
    }
}

/** The menu's two pages (the main one, and Export ▸), without the sheet (screenshots and tests). */
@Composable
fun RecordingMenuContent(
    item: LibraryItem,
    hasAudio: Boolean,
    skipSilence: Boolean,
    canExport: Boolean,
    exporting: Boolean,
    onExporting: (Boolean) -> Unit,
    actions: RecordingMenuActions,
    onDone: () -> Unit,
    backToSource: Pair<String, () -> Unit>? = null,
    /** Change language & re-transcribe: only for a recording with a final transcript and audio (classic). */
    canRetranscribe: Boolean = true
) {
    fun pick(action: () -> Unit) {
        onDone()
        action()
    }
    Column(Modifier.fillMaxWidth().verticalScroll(rememberScrollState())) {
        if (exporting) {
            MenuRow(EchoIcons.Back, stringResource(R.string.v2_rec_menu_export), { onExporting(false) })
            if (!canExport) {
                Text(
                    stringResource(R.string.v2_rec_export_not_ready),
                    style = EchoV2.type.meta,
                    color = EchoV2.colors.textSecondary,
                    modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
                )
            } else {
                ExportFormat.entries.filterNot { it.ai }.forEach { f ->
                    MenuRow(null, stringResource(f.label), { pick { actions.export(f) } })
                }
                // For AI, with screens ▸ (AIX-01): the desktop's sub-menu, as a group of its own.
                EchoSectionHeader(
                    stringResource(PhoneAction.ExportForAi.label),
                    Modifier.semantics { heading() }.actionId(PhoneAction.ExportForAi)
                )
                ExportFormat.entries.filter { it.ai }.forEach { f ->
                    MenuRow(null, stringResource(f.label), { pick { actions.export(f) } })
                }
            }
            return@Column
        }
        MenuGroup(stringResource(R.string.v2_rec_menu_organise))
        // UX-21: each line is a command of actions.json, in its words and with its icon (PhoneAction).
        Line(PhoneAction.Rename) { pick(actions::rename) }
        Line(PhoneAction.MoveToProject) { pick(actions::move) }
        Line(PhoneAction.Labels) { pick(actions::labels) }
        // PIN-01: each on/off line says what a tap does; the side that undoes a state has the crossed-out icon.
        OnOffLine(OnOffActions.pin(item.pinned)) { pick { actions.pin(!item.pinned) } }
        OnOffLine(OnOffActions.keep(item.keep)) { pick { actions.keep(!item.keep) } }
        OnOffLine(OnOffActions.important(item.important)) { pick { actions.important(!item.important) } }
        val read = item.opened != false
        OnOffLine(OnOffActions.read(read)) { pick { actions.read(!read) } }
        if (canRetranscribe || hasAudio) MenuGroup(stringResource(R.string.v2_rec_menu_transcript))
        // Transcribe again… (the transcript there, so Transcribe's on side): another language or engine.
        if (canRetranscribe) Line(PhoneAction.Transcribe, stateOn = true) { pick(actions::retranscribe) }
        // RTX-01: switch back to the transcript an Improve replaced (the server keeps it for a month).
        if (canRetranscribe && com.echoledger.mobile.ui.previousVersionId(item) != null) {
            MenuRow(RecordingIcons.Versions, stringResource(R.string.v2_rec_versions), { pick(actions::versions) })
        }
        if (hasAudio) {
            Line(PhoneAction.SkipSilence, stateOn = skipSilence) { pick { actions.skipSilences(!skipSilence) } }
        }
        MenuGroup(stringResource(R.string.v2_rec_menu_export))
        MenuRow(PhoneAction.Export, { onExporting(true) }, trailing = RecordingIcons.Open)
        backToSource?.let { (label, go) ->
            MenuRow(EchoIcons.Back, stringResource(R.string.v2_rec_back_to, label), { pick(go) })
        }
        Line(PhoneAction.MoveToTrash, danger = true) { pick(actions::delete) }
    }
}

/** A line that is [action] (UX-21): its words and its icon for the state now, and its id for the tests. */
@Composable
private fun Line(action: PhoneAction, stateOn: Boolean = false, danger: Boolean = false, onClick: () -> Unit) =
    MenuRow(action, onClick, stateOn = stateOn, danger = danger)

/** One side of an on/off action ([OnOffActions]): its words and its icon. */
@Composable
private fun OnOffLine(side: OnOffAction, onClick: () -> Unit) = Line(side.action, side.stateOn, onClick = onClick)

/** Delete, asked first (the same question as classic's): it goes to Trash on every device. */
@Composable
fun DeleteRecordingDialog(onDelete: () -> Unit, onDismiss: () -> Unit) = EchoDialog(
    title = stringResource(R.string.v2_rec_delete_title),
    text = stringResource(R.string.v2_rec_delete_body),
    confirmLabel = stringResource(PhoneAction.SwipeToTrash.label),
    onConfirm = onDelete,
    dismissLabel = stringResource(R.string.v2_rec_cancel),
    onDismiss = onDismiss,
    destructive = true,
    confirmModifier = Modifier.actionId(PhoneAction.SwipeToTrash)
)

/** Rename: the title as it is, Save (an empty title clears it, as in classic). */
@Composable
fun RenameSheet(current: String, onRename: (String) -> Unit, onDismiss: () -> Unit) {
    var title by remember { mutableStateOf(current) }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_rec_rename)) {
        Column(
            Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            EchoTextField(title, { title = it.take(MAX_TITLE) }, stringResource(R.string.v2_rec_title_hint))
            EchoButton(stringResource(R.string.v2_rec_save), { onRename(title.trim()) }, Modifier.fillMaxWidth())
        }
    }
}

/** Move to project: No project, every project as a tree (subfolders indented), and New project (name, Create). */
@Composable
fun MoveSheet(
    item: LibraryItem,
    projects: List<ClientDto>,
    onMove: (ClientDto?) -> Unit,
    onCreate: (String) -> Unit,
    onDismiss: () -> Unit
) {
    var creating by remember { mutableStateOf<String?>(null) }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_rec_move)) {
        Column(Modifier.fillMaxWidth().verticalScroll(rememberScrollState())) {
            MenuRow(
                EchoIcons.Folder,
                stringResource(R.string.v2_rec_no_project),
                { onMove(null) },
                trailing = EchoIcons.Check.takeIf { item.client == null }
            )
            ProjectTree.flatten(projects).forEach { (project, depth) ->
                Row(Modifier.padding(start = EchoTokens.Space.s16 * depth)) {
                    MenuRow(
                        EchoIcons.Folder,
                        project.name,
                        { onMove(project) },
                        trailing = EchoIcons.Check.takeIf { item.client?.id == project.id }
                    )
                }
            }
            val name = creating
            if (name == null) {
                MenuRow(PhoneAction.NewProject, { creating = "" })
            } else {
                Column(
                    Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
                    verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
                ) {
                    EchoTextField(name, { creating = it.take(MAX_PROJECT_NAME) }, stringResource(R.string.v2_rec_project_name))
                    EchoButton(stringResource(R.string.v2_rec_create), { onCreate(name.trim()) }, enabled = name.isNotBlank())
                }
            }
        }
    }
}

/** Labels: the recording's labels (each one removable), a field to add one, and the labels used elsewhere to pick. */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun LabelsSheet(labels: List<String>, known: List<String>, onLabels: (List<String>) -> Unit, onDismiss: () -> Unit) {
    var typed by remember { mutableStateOf("") }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_rec_labels)) {
        Column(
            Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            if (labels.isEmpty()) {
                Text(stringResource(R.string.v2_rec_no_labels), style = EchoV2.type.meta, color = EchoV2.colors.textSecondary)
            }
            FlowRow(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                labels.forEach { l ->
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Text(l, style = EchoV2.type.content(l, EchoV2.type.body), color = EchoV2.colors.textPrimary)
                        EchoIconButton(EchoIcons.Close, stringResource(R.string.v2_rec_remove_label, l), { onLabels(labels - l) })
                    }
                }
            }
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                EchoTextField(typed, {
                    typed = it.take(Organise.MAX_LABEL_CHARS)
                }, stringResource(R.string.v2_rec_add_label), Modifier.weight(1f))
                val clean = Organise.cleanLabel(typed)
                EchoButton(stringResource(R.string.v2_rec_add), {
                    if (clean != null && clean !in labels) onLabels(labels + clean)
                    typed = ""
                }, kind = EchoButtonKind.Secondary, enabled = clean != null && labels.size < Organise.MAX_LABELS)
            }
            val suggestions = known.filter { it !in labels && (typed.isBlank() || it.contains(typed.trim(), ignoreCase = true)) }.take(8)
            if (suggestions.isNotEmpty()) {
                FlowRow(
                    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
                    verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
                ) {
                    suggestions.forEach { l -> EchoChip("+ $l", selected = false, onClick = { onLabels(labels + l) }) }
                }
            }
        }
    }
}

/**
 * Improve transcript (RTX-01; also ⋯ › Transcribe again…, then named so): Language — Auto (recommended) or one picked, starting at the
 * recording's own language, never English by itself, with the warning when English only would translate the Urdu (said
 * once, then "Improve anyway"); Speakers — Auto · 2 · 3 or more, when the engine takes the hint; and the plan minutes it
 * uses, as the server counts them (none when nothing is billed).
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun ImproveSheet(
    item: LibraryItem,
    /** The plan minutes it would use, as the server counts them; null = nothing is billed, and the sheet says nothing. */
    estimateMinutes: Int?,
    /** Whether the engine it would run on takes a speakers hint; Speakers is hidden when not. */
    speakersSupported: Boolean,
    onImprove: (language: String?, speakers: Int?) -> Unit,
    onDismiss: () -> Unit,
    /** Opened from ⋯ › Transcribe again…: the sheet and its button say that, as the line did. */
    again: Boolean = false
) {
    var chosen by remember(item.id) { mutableStateOf(Languages.canonical(item.language)) }
    var speakers by remember(item.id) { mutableStateOf<Int?>(null) }
    var warned by remember(item.id) { mutableStateOf(false) }
    var more by remember(item.id) { mutableStateOf(Languages.MORE.any { it.code == chosen }) }
    val risk = chosen == "en" && Languages.englishOnlyRisk(item.transcript?.finalLanguage, item.transcript?.preview)
    val c = EchoV2.colors
    EchoBottomSheet(
        onDismiss = onDismiss,
        title = stringResource(if (again) R.string.v2_rec_retranscribe_title else R.string.v2_rec_improve_title)
    ) {
        Column(
            Modifier.fillMaxWidth().verticalScroll(rememberScrollState())
                .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            Text(stringResource(R.string.v2_rec_improve_language), style = EchoV2.type.bodyStrong, color = c.textPrimary)
            FlowRow(
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
            ) {
                Languages.MAIN.forEach { option ->
                    val words = if (option.code == null) stringResource(R.string.v2_rec_improve_auto) else languageWords(option.code)
                    EchoChip(words, selected = chosen == option.code, onClick = {
                        chosen = option.code
                        warned = false
                    })
                }
                EchoChip(stringResource(R.string.v2_rec_more_languages), selected = more, onClick = { more = !more })
            }
            if (chosen == null) {
                Text(stringResource(R.string.v2_rec_improve_auto_help), style = EchoV2.type.meta, color = c.textSecondary)
            }
            if (more) {
                FlowRow(
                    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
                    verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
                ) {
                    Languages.MORE.forEach { option ->
                        EchoChip(option.menu, selected = chosen == option.code, onClick = { chosen = option.code })
                    }
                }
            }
            if (risk && warned) {
                Text(stringResource(R.string.v2_rec_english_only_warning), style = EchoV2.type.meta, color = c.warning)
            }
            if (speakersSupported) {
                Text(stringResource(R.string.v2_rec_improve_speakers), style = EchoV2.type.bodyStrong, color = c.textPrimary)
                FlowRow(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                    listOf(null to R.string.v2_rec_speakers_auto, 2 to R.string.v2_rec_speakers_two, 3 to R.string.v2_rec_speakers_more)
                        .forEach { (value, words) ->
                            EchoChip(stringResource(words), selected = speakers == value, onClick = { speakers = value })
                        }
                }
            }
            estimateMinutes?.let { minutes ->
                Text(
                    pluralStringResource(R.plurals.v2_rec_improve_uses, minutes, minutes),
                    style = EchoV2.type.meta,
                    color = c.textSecondary
                )
            }
            EchoButton(
                stringResource(
                    when {
                        risk && warned -> R.string.v2_rec_improve_anyway
                        again -> R.string.v2_rec_retranscribe_go
                        else -> R.string.v2_rec_improve
                    }
                ),
                {
                    if (risk && !warned) {
                        warned = true
                    } else {
                        onImprove(chosen, speakers.takeIf { speakersSupported })
                    }
                },
                Modifier.fillMaxWidth()
            )
        }
    }
}

/**
 * ⋯ › Versions (RTX-01): the transcript and its earlier versions (kept for a month after an Improve replaced them); "Use this
 * version" makes one the transcript again. The server does not say what each one is, so the phone does where it knows:
 * [improvedId] (the run of the Improve that finished) reads "Improved", [quickId] (a transcript the page knows a backup
 * engine wrote) "Quick", each with the day it was made; any other its language and day. While the list loads, when it
 * cannot, and when a switch fails, the sheet says so; a version no longer kept (404) reloads the list.
 */
@Composable
fun VersionsSheet(
    load: suspend () -> List<com.echoledger.mobile.data.TranscriptVersionDto>?,
    onUse: suspend (String) -> Result<Unit>,
    onDismiss: () -> Unit,
    improvedId: String? = null,
    quickId: String? = null
) {
    val c = EchoV2.colors
    val scope = rememberCoroutineScope()
    var versions by remember { mutableStateOf<List<com.echoledger.mobile.data.TranscriptVersionDto>?>(null) }
    var loading by remember { mutableStateOf(true) }
    var attempt by remember { mutableIntStateOf(0) }
    var busy by remember { mutableStateOf(false) }
    var useProblem by remember { mutableStateOf<String?>(null) }
    LaunchedEffect(attempt) {
        loading = true
        versions = load()
        loading = false
    }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_rec_versions)) {
        Column(
            Modifier.fillMaxWidth().verticalScroll(rememberScrollState())
                .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            val list = versions
            if (!loading) useProblem?.let { Text(versionUseWords(it), style = EchoV2.type.meta, color = c.danger) }
            when {
                loading -> Text(stringResource(R.string.v2_rec_versions_loading), style = EchoV2.type.body, color = c.textSecondary)

                list == null -> {
                    Text(stringResource(R.string.v2_rec_versions_error), style = EchoV2.type.body, color = c.textPrimary)
                    EchoButton(stringResource(R.string.v2_try_again), { attempt++ }, kind = EchoButtonKind.Secondary)
                }

                list.none {
                    !it.current
                } -> Text(stringResource(R.string.v2_rec_versions_none), style = EchoV2.type.body, color = c.textSecondary)

                else -> list.forEach { v ->
                    val kind = when (v.transcriptId) {
                        improvedId -> stringResource(R.string.v2_rec_versions_improved)
                        quickId -> stringResource(R.string.v2_rec_versions_quick)
                        else -> null
                    }
                    VersionRow(v, kind) {
                        if (!busy) {
                            busy = true
                            useProblem = null
                            scope.launch {
                                onUse(v.transcriptId).onFailure { problem ->
                                    val gone = (problem as? com.echoledger.mobile.net.ApiException)?.status == 404
                                    useProblem = if (gone) VERSION_GONE else ImproveTracker.codeOf(problem)
                                    // No longer kept: the list as the server has it now.
                                    if (gone) attempt++
                                }.onSuccess { onDismiss() }
                                busy = false
                            }
                        }
                    }
                }
            }
        }
    }
}

/** "Use this version" of a version the server no longer keeps (404). */
private const val VERSION_GONE = "gone"

/**
 * One version: "Improved · 11 Dec" ([kind]) over its language and Current or how long it is kept; with no kind, its
 * language over the day and how long it is kept ("10 Dec · Kept until 10 Jan").
 */
@Composable
private fun VersionRow(v: com.echoledger.mobile.data.TranscriptVersionDto, kind: String?, onUse: () -> Unit) {
    val c = EchoV2.colors
    val locale = screenLocale()
    val made = versionDay(v.completedAt, locale).takeIf { it.isNotEmpty() }
    val title = if (kind != null) listOfNotNull(kind, made).joinToString(" · ") else languageWords(v.language)
    val about = listOfNotNull(
        if (kind != null) languageWords(v.language) else made,
        when {
            v.current -> stringResource(R.string.v2_rec_versions_current)

            !v.keptUntil.isNullOrEmpty() -> versionDay(v.keptUntil, locale).takeIf { it.isNotEmpty() }?.let {
                stringResource(R.string.v2_rec_versions_kept, it)
            }

            else -> null
        }
    ).joinToString(" · ")
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        Column(Modifier.weight(1f)) {
            Text(title, style = EchoV2.type.body, color = c.textPrimary)
            if (about.isNotEmpty()) Text(about, style = EchoV2.type.meta, color = c.textSecondary)
        }
        if (!v.current) EchoButton(stringResource(R.string.v2_rec_versions_use), onUse, kind = EchoButtonKind.Quiet)
    }
}

/**
 * Why "Use this version" did not switch: another change to the recording is under way (an Improve, a stop or a switch),
 * the version is no longer kept, no connection, or later.
 */
@Composable
private fun versionUseWords(code: String): String = stringResource(R.string.v2_rec_versions_use_failed) + " " + stringResource(
    when (code) {
        "busy" -> R.string.v2_rec_improve_busy
        VERSION_GONE -> R.string.v2_rec_versions_gone
        ImproveTracker.OFFLINE -> R.string.v2_rec_improve_offline
        else -> R.string.v2_rec_improve_later
    }
)

/** "12 Jan" ("12 Jan 2026" in another year) for a time as it is in the phone's time zone; empty when there is none. */
internal fun versionDay(iso: String?, locale: java.util.Locale, zone: java.time.ZoneId = AppClock.zone()): String = runCatching {
    val at = java.time.OffsetDateTime.parse(iso).atZoneSameInstant(zone)
    at.format(java.time.format.DateTimeFormatter.ofPattern(AppClock.withYear("d MMM", at), locale))
}.getOrDefault("")

/** A main language choice in the screen's language (the v2 Language page's words). */
@Composable
internal fun languageWords(code: String?): String = when (code) {
    null -> stringResource(R.string.v2_tr_lang_auto)
    "en" -> stringResource(R.string.v2_tr_lang_en)
    "ur" -> stringResource(R.string.v2_tr_lang_ur)
    "ar" -> stringResource(R.string.v2_tr_lang_ar)
    else -> Languages.menu(code)
}

/** Puts [text] on the clipboard under [label] (classic's copy, as plain text). */
internal fun copyToClipboard(context: Context, label: String, text: String) {
    context.getSystemService(android.content.ClipboardManager::class.java)?.setPrimaryClip(ClipData.newPlainText(label, text))
}

private const val MAX_TITLE = 200
private const val MAX_PROJECT_NAME = 120
