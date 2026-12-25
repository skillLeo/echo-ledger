package com.echoledger.mobile.ui.v2.library

import androidx.annotation.StringRes
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.Icon
import androidx.compose.material3.SwipeToDismissBox
import androidx.compose.material3.SwipeToDismissBoxValue
import androidx.compose.material3.Text
import androidx.compose.material3.rememberSwipeToDismissBoxState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.hideFromAccessibility
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.core.Bookmarks
import com.echoledger.mobile.core.Density
import com.echoledger.mobile.core.GroupBy
import com.echoledger.mobile.core.LibraryFilters
import com.echoledger.mobile.core.LibraryFilters.Companion.toggle
import com.echoledger.mobile.core.LibrarySort
import com.echoledger.mobile.core.LibraryViewChoice
import com.echoledger.mobile.core.Organise
import com.echoledger.mobile.core.SmartView
import com.echoledger.mobile.core.SourceDevice
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.ui.design.DropdownMenu
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCheckbox
import com.echoledger.mobile.ui.v2.components.EchoChip
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.ProvidePageLook
import com.echoledger.mobile.ui.v2.theme.rememberPageLook
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlin.math.abs

/** The actions of Library's selection mode (docs/PLAN_V2_PARITY.md section 3), the same as classic's selection bar. */
sealed interface SelectionAction {
    data class Move(val clientId: String?) : SelectionAction
    data class NewProject(val name: String) : SelectionAction
    data class Label(val label: String, val add: Boolean) : SelectionAction
    data class Pin(val on: Boolean) : SelectionAction
    data class Keep(val on: Boolean) : SelectionAction
    data class Important(val on: Boolean) : SelectionAction
    data class Export(val format: String) : SelectionAction

    /** Export ▸ For AI, with screens (AIX-01): one recording's transcript and screens as `ai_zip` or `ai_pdf`. */
    data class ExportForAi(val format: String) : SelectionAction

    /** Copy for AI: every selected recording's transcript for an AI chat, the note once. */
    data object CopyForAi : SelectionAction

    /** Transcribe the audio-only ones (2.0.0-j): the minutes are shown first. */
    data object Transcribe : SelectionAction
    data class Rename(val title: String) : SelectionAction
    data object Delete : SelectionAction

    /** Mark as read and Mark as unread for the selection (contract 2.0.0-y). */
    data object MarkRead : SelectionAction
    data object MarkUnread : SelectionAction
}

/** The selection's export formats: classic's (Organise.EXPORT_FORMATS, in its order), then a Web page (.html). */
val SELECTION_EXPORTS: List<String> = Organise.EXPORT_FORMATS.map { it.first } + "html"

/**
 * An export format's name, one per format wherever it is offered (the recording's Export ▸ too): the desktop's
 * (desktop/src/v2/library/organise.tsx) and the website's.
 */
@StringRes
fun exportWords(format: String): Int = when (format) {
    "html" -> R.string.v2_rec_export_html
    "docx" -> R.string.v2_lib_fmt_docx
    "txt" -> R.string.v2_lib_fmt_txt
    "md" -> R.string.v2_lib_fmt_md
    "srt" -> R.string.v2_lib_fmt_srt
    "vtt" -> R.string.v2_lib_fmt_vtt
    "ai_zip" -> R.string.v2_rec_export_ai_zip
    "ai_pdf" -> R.string.v2_rec_export_ai_pdf
    else -> R.string.v2_lib_fmt_json
}

/** The export formats, in classic's order (Organise.EXPORT_FORMATS), with their names ([exportWords]). */
@Composable
fun exportName(format: String): String = stringResource(exportWords(format))

/**
 * Which of Pin / Unpin and Keep forever / Delete with plan the selection's ⋮ offers: only the one that applies, both
 * only when the selection is mixed (some pinned and some not).
 */
data class OrganiseChoices(
    val pin: Boolean,
    val unpin: Boolean,
    val keep: Boolean,
    val unkeep: Boolean,
    /** Mark as important unless all are, Not important unless none is (both when mixed). */
    val important: Boolean = false,
    val unimportant: Boolean = false
) {
    companion object {
        /** Every action, for a selection whose recordings are not known. */
        val ALL = OrganiseChoices(pin = true, unpin = true, keep = true, unkeep = true, important = true, unimportant = true)

        fun of(items: List<com.echoledger.mobile.data.LibraryItem>): OrganiseChoices {
            if (items.isEmpty()) return ALL
            return OrganiseChoices(
                pin = items.any { !it.pinned },
                unpin = items.any { it.pinned },
                keep = items.any { !it.keep },
                unkeep = items.any { it.keep },
                important = items.any { !it.important },
                unimportant = items.any { it.important }
            )
        }
    }
}

/**
 * Selection mode's top bar: ✕, "3 selected" on one line, three actions as icons (Move to project, Label, Delete) and
 * the rest in ⋮: Select all or Unselect all, Share; Organise (Pin or Unpin, Keep forever or Delete with plan, as
 * [choices] says, and Rename for one); Export ▸ with each format; Delete last.
 */
@Composable
fun SelectionBar(
    count: Int,
    allSelected: Boolean,
    oneTitle: String?,
    folders: List<ClientDto>,
    labels: List<String>,
    keepHours: Int,
    onClose: () -> Unit,
    onSelectAll: (Boolean) -> Unit,
    onAction: (SelectionAction) -> Unit,
    choices: OrganiseChoices = OrganiseChoices.ALL,
    /** Mark as read and Mark as unread: only what applies to the selection. */
    reads: ReadChoices = ReadChoices.BOTH,
    /** ⋮ › Add to list (D14 §3), when the person's lists are known. */
    onAddToList: (() -> Unit)? = null,
    /** ⋮ › Transcribe…, when some of the selection is kept as audio only. */
    canTranscribe: Boolean = false,
    /** The row menu is on (row_menu_v2): Export joins Move, Labels and Trash in the bar, as on the computer. */
    rowMenu: Boolean = false,
    /** labels_v2: Labels opens the labels sheet of [onAddToList] (icons, search, ticks for all the selection). */
    labelsV2: Boolean = false
) {
    val c = EchoV2.colors
    var sheet by remember { mutableStateOf<String?>(null) }
    var menu by remember { mutableStateOf(false) }
    var exportOpen by remember { mutableStateOf(false) }
    fun close() {
        menu = false
        exportOpen = false
    }
    Row(
        Modifier.fillMaxWidth().background(c.bgSurface).padding(horizontal = EchoTokens.Space.s4, vertical = EchoTokens.Space.s4),
        verticalAlignment = Alignment.CenterVertically
    ) {
        EchoIconButton(EchoIcons.Close, stringResource(R.string.v2_lib_close_selection), onClose)
        Text(
            stringResource(R.string.v2_lib_selected, count),
            style = EchoV2.type.titleS,
            color = c.textPrimary,
            maxLines = 1,
            overflow = androidx.compose.ui.text.style.TextOverflow.Ellipsis,
            modifier = Modifier.weight(1f).semantics { heading() }
        )
        // UX-21: each button is a command of actions.json, in its words.
        ActionButton(PhoneAction.MoveToProject) { sheet = "move" }
        ActionButton(PhoneAction.Labels) { if (labelsV2 && onAddToList != null) onAddToList() else sheet = "label" }
        if (rowMenu) {
            // Its formats, the ⋮'s own Export sub-menu, opened straight away.
            ActionButton(PhoneAction.Export) {
                exportOpen = true
                menu = true
            }
        }
        ActionButton(PhoneAction.MoveToTrash) { sheet = "delete" }
        Box {
            EchoIconButton(EchoIcons.More, stringResource(R.string.v2_lib_more), {
                exportOpen = false
                menu = true
            })
            val look = rememberPageLook()
            DropdownMenu(expanded = menu, onDismissRequest = ::close) {
                ProvidePageLook(look) {
                    if (exportOpen) {
                        // TODO-DS: a sub-menu in the shared menu component; until then Export ▸ swaps the menu for its formats.
                        SubMenuHeader(stringResource(R.string.v2_lib_export_header)) { exportOpen = false }
                        SELECTION_EXPORTS.forEach { format ->
                            MenuItem(EchoIcons.Export, exportName(format)) {
                                close()
                                onAction(SelectionAction.Export(format))
                            }
                        }
                        MenuItem(RecordingIcons.Copy, stringResource(R.string.v2_rec_copy_ai)) {
                            close()
                            onAction(SelectionAction.CopyForAi)
                        }
                        return@ProvidePageLook
                    }
                    // Unselect all is the phone's own: Select all once every row is picked.
                    if (allSelected) {
                        MenuItem(EchoIcons.SelectAll, stringResource(R.string.v2_lib_unselect_all)) {
                            close()
                            onSelectAll(false)
                        }
                    } else {
                        ActionItem(PhoneAction.SelectAll) {
                            close()
                            onSelectAll(true)
                        }
                    }
                    if (canTranscribe) {
                        ActionItem(PhoneAction.Transcribe) {
                            close()
                            onAction(SelectionAction.Transcribe)
                        }
                    }
                    MenuHeader(stringResource(R.string.v2_lib_organise))
                    // PIN-01: only the side that applies; both when the selection is mixed, each with its own icon.
                    if (reads.read) {
                        OnOffItem(OnOffActions.read(read = false)) {
                            close()
                            onAction(SelectionAction.MarkRead)
                        }
                    }
                    if (reads.unread) {
                        OnOffItem(OnOffActions.read(read = true)) {
                            close()
                            onAction(SelectionAction.MarkUnread)
                        }
                    }
                    onAddToList?.let { add ->
                        MenuItem(EchoIcons.Label, stringResource(R.string.v2_lists_add_to)) {
                            close()
                            add()
                        }
                    }
                    if (choices.pin) {
                        OnOffItem(OnOffActions.pin(pinned = false)) {
                            close()
                            onAction(SelectionAction.Pin(true))
                        }
                    }
                    if (choices.unpin) {
                        OnOffItem(OnOffActions.pin(pinned = true)) {
                            close()
                            onAction(SelectionAction.Pin(false))
                        }
                    }
                    if (choices.important) {
                        OnOffItem(OnOffActions.important(important = false)) {
                            close()
                            onAction(SelectionAction.Important(true))
                        }
                    }
                    if (choices.unimportant) {
                        OnOffItem(OnOffActions.important(important = true)) {
                            close()
                            onAction(SelectionAction.Important(false))
                        }
                    }
                    if (choices.keep) {
                        OnOffItem(OnOffActions.keep(kept = false)) {
                            close()
                            onAction(SelectionAction.Keep(true))
                        }
                    }
                    if (choices.unkeep) {
                        OnOffItem(OnOffActions.keep(kept = true)) {
                            close()
                            onAction(SelectionAction.Keep(false))
                        }
                    }
                    if (oneTitle != null) {
                        ActionItem(PhoneAction.Rename) {
                            close()
                            sheet = "rename"
                        }
                    }
                    SubMenuItem(PhoneAction.Export) { exportOpen = true }
                    ActionItem(PhoneAction.MoveToTrash, danger = true) {
                        close()
                        sheet = "delete"
                    }
                }
            }
        }
    }
    when (sheet) {
        "move" -> MoveSheet(folders, { sheet = null }) {
            sheet = null
            onAction(it)
        }

        "label" -> LabelSheet(labels, { sheet = null }) {
            sheet = null
            onAction(it)
        }

        "rename" -> SelectionRenameSheet(oneTitle.orEmpty(), { sheet = null }) {
            sheet = null
            onAction(SelectionAction.Rename(it))
        }

        "delete" -> EchoDialog(
            title = if (count ==
                1
            ) {
                stringResource(R.string.v2_lib_delete_one_title)
            } else {
                stringResource(R.string.v2_lib_delete_title, count)
            },
            text = stringResource(
                R.string.v2_lib_delete_body,
                keepWords(androidx.compose.ui.platform.LocalContext.current.resources, keepHours)
            ),
            confirmLabel = stringResource(PhoneAction.SwipeToTrash.label),
            onConfirm = {
                sheet = null
                onAction(SelectionAction.Delete)
            },
            dismissLabel = stringResource(R.string.v2_lib_cancel),
            onDismiss = { sheet = null },
            destructive = true,
            confirmModifier = Modifier.actionId(PhoneAction.SwipeToTrash)
        )
    }
}

@Composable
private fun MenuHeader(words: String) = Text(
    words,
    style = EchoV2.type.captionStrong,
    color = EchoV2.colors.textSecondary,
    modifier = Modifier.padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s8).semantics { heading() }
)

@Composable
private fun MenuItem(icon: ImageVector, words: String, danger: Boolean = false, modifier: Modifier = Modifier, onClick: () -> Unit) {
    val tint = if (danger) EchoV2.colors.danger else EchoV2.colors.textPrimary
    DropdownMenuItem(
        text = { Text(words, style = EchoV2.type.body, color = tint) },
        leadingIcon = { Icon(icon, null, tint = tint) },
        onClick = onClick,
        modifier = modifier.actionIcon(icon)
    )
}

/** A bar button that is [action] (UX-21): its icon, its words (read by TalkBack) and its id, all the action's. */
@Composable
private fun ActionButton(action: PhoneAction, onClick: () -> Unit) {
    val icon = action.icon()!!
    EchoIconButton(icon, stringResource(action.label), onClick, Modifier.actionId(action).actionIcon(icon))
}

/** A line that is [action] (UX-21): its words and its icon for the state now, and its id, all the action's. */
@Composable
private fun ActionItem(action: PhoneAction, stateOn: Boolean = false, danger: Boolean = false, onClick: () -> Unit) =
    MenuItem(action.icon(stateOn)!!, stringResource(action.words(stateOn)), danger, Modifier.actionId(action), onClick)

/** One side of an on/off action ([OnOffActions]): its words and its icon. */
@Composable
private fun OnOffItem(side: OnOffAction, onClick: () -> Unit) = ActionItem(side.action, side.stateOn, onClick = onClick)

/** A menu row that is [action] and opens a sub-menu: its icon, its words and ▸ (mirrored in right-to-left). */
// TODO-DS: belongs with the shared menu component.
@Composable
private fun SubMenuItem(action: PhoneAction, onClick: () -> Unit) {
    val tint = EchoV2.colors.textPrimary
    val icon = action.icon()!!
    DropdownMenuItem(
        text = { Text(stringResource(action.label), style = EchoV2.type.body, color = tint) },
        leadingIcon = { Icon(icon, null, tint = tint) },
        trailingIcon = { Icon(EchoIcons.Next, null, tint = EchoV2.colors.textSecondary) },
        onClick = onClick,
        modifier = Modifier.actionId(action).actionIcon(icon)
    )
}

/** A sub-menu's first row: back (‹, mirrored in right-to-left) and the sub-menu's name; it goes back to the menu. */
// TODO-DS: belongs with the shared menu component.
@Composable
private fun SubMenuHeader(words: String, onBack: () -> Unit) {
    val back = stringResource(R.string.v2_back)
    DropdownMenuItem(
        text = { Text(words, style = EchoV2.type.captionStrong, color = EchoV2.colors.textSecondary) },
        leadingIcon = { Icon(EchoIcons.Previous, null, tint = EchoV2.colors.textSecondary) },
        onClick = onBack,
        modifier = Modifier.semantics { contentDescription = "$back, $words" }
    )
}

@Composable
internal fun MoveSheet(folders: List<ClientDto>, onDismiss: () -> Unit, onAction: (SelectionAction) -> Unit) {
    var naming by remember { mutableStateOf(false) }
    var name by remember { mutableStateOf("") }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_lib_move_to)) {
        EchoSettingRow(stringResource(R.string.v2_lib_no_project), icon = EchoIcons.Library, onClick = {
            onAction(SelectionAction.Move(null))
        })
        folders.forEach { f ->
            EchoSettingRow(f.name, icon = EchoIcons.Folder, content = true, onClick = { onAction(SelectionAction.Move(f.id)) })
        }
        if (!naming) {
            ActionSettingRow(PhoneAction.NewProject) { naming = true }
        } else {
            Row(
                Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
                verticalAlignment = Alignment.Bottom,
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
            ) {
                EchoTextField(name, { name = it.take(80) }, stringResource(R.string.v2_lib_project_name), Modifier.weight(1f))
                EchoButton(stringResource(R.string.v2_lib_create), {
                    onAction(SelectionAction.NewProject(name.trim()))
                }, enabled = name.isNotBlank())
            }
        }
    }
}

@Composable
internal fun LabelSheet(labels: List<String>, onDismiss: () -> Unit, onAction: (SelectionAction) -> Unit) {
    var label by remember { mutableStateOf("") }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_lib_labels)) {
        Row(
            Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalAlignment = Alignment.Bottom,
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            EchoTextField(label, {
                label = it.take(Organise.MAX_LABEL_CHARS)
            }, stringResource(R.string.v2_lib_new_label), Modifier.weight(1f))
            EchoButton(stringResource(R.string.v2_lib_add), {
                onAction(SelectionAction.Label(label.trim(), true))
            }, enabled = label.isNotBlank())
        }
        labels.forEach { l ->
            Row(
                Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
                verticalAlignment = Alignment.CenterVertically
            ) {
                Text(l, style = EchoV2.type.content(l, EchoV2.type.body), color = EchoV2.colors.textPrimary, modifier = Modifier.weight(1f))
                val add = stringResource(R.string.v2_lib_add_label, l)
                val remove = stringResource(R.string.v2_lib_remove_label, l)
                EchoButton(
                    stringResource(R.string.v2_lib_add),
                    { onAction(SelectionAction.Label(l, true)) },
                    Modifier.semantics { contentDescription = add },
                    kind = EchoButtonKind.Quiet
                )
                EchoButton(
                    stringResource(R.string.v2_lib_remove),
                    { onAction(SelectionAction.Label(l, false)) },
                    Modifier.semantics { contentDescription = remove },
                    kind = EchoButtonKind.Quiet
                )
            }
        }
    }
}

@Composable
internal fun SelectionRenameSheet(title: String, onDismiss: () -> Unit, onSave: (String) -> Unit) {
    var words by remember { mutableStateOf(title) }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_lib_rename)) {
        Column(
            Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            EchoTextField(words, { words = it.take(200) }, stringResource(R.string.v2_lib_title))
            EchoButton(stringResource(R.string.v2_lib_save), {
                onSave(words.trim())
            }, Modifier.fillMaxWidth(), enabled = words.isNotBlank())
        }
    }
}

@Composable
fun deviceName(d: SourceDevice): String = stringResource(
    when (d) {
        SourceDevice.PHONE -> R.string.v2_lib_phone
        SourceDevice.DESKTOP -> R.string.v2_lib_desktop
        SourceDevice.WEB -> R.string.v2_lib_web
    }
)

/**
 * Sort & display (Library's ⋮): Group by, Sort by and Density as chip groups (as classic has them), so all three fit on
 * one screen; remembered per place on this phone. One chip of each group is on.
 */
@Composable
fun SortGroupSheet(choice: LibraryViewChoice, onDismiss: () -> Unit, onChoose: (LibraryViewChoice) -> Unit) {
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_lf_sort_display)) {
        Column(Modifier.padding(bottom = EchoTokens.Space.s16)) {
            ChoiceGroup(stringResource(R.string.v2_lib_group_by), GroupBy.entries, choice.groupBy, { groupName(it) }) {
                onChoose(choice.copy(group = it.key))
            }
            ChoiceGroup(stringResource(R.string.v2_lib_sort_by), LibrarySort.entries, choice.sortBy, { sortName(it) }) {
                onChoose(choice.copy(sort = it.key))
            }
            ChoiceGroup(stringResource(R.string.v2_lib_density), Density.entries, choice.densityOf, { densityName(it) }) {
                onChoose(choice.copy(density = it.key))
            }
        }
    }
}

/** One group of the sheet: its heading and its choices as chips that wrap, the chosen one on. */
@OptIn(androidx.compose.foundation.layout.ExperimentalLayoutApi::class)
@Composable
private fun <T> ChoiceGroup(title: String, all: List<T>, chosen: T, name: @Composable (T) -> String, onPick: (T) -> Unit) {
    EchoSectionHeader(title)
    androidx.compose.foundation.layout.FlowRow(
        Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        all.forEach { option -> EchoChip(name(option), option == chosen, { onPick(option) }) }
    }
}

@Composable
private fun groupName(g: GroupBy): String = stringResource(
    when (g) {
        GroupBy.DATE -> R.string.v2_lib_g_date
        GroupBy.APP -> R.string.v2_lib_g_app
        GroupBy.PROJECT -> R.string.v2_lib_g_project
        GroupBy.LANGUAGE -> R.string.v2_lib_g_language
        GroupBy.STATUS -> R.string.v2_lib_g_status
        GroupBy.DEVICE -> R.string.v2_lib_g_device
        GroupBy.NONE -> R.string.v2_lib_g_none
    }
)

@Composable
private fun sortName(s: LibrarySort): String = stringResource(
    when (s) {
        LibrarySort.NEWEST -> R.string.v2_lib_s_newest
        LibrarySort.OLDEST -> R.string.v2_lib_s_oldest
        LibrarySort.LONGEST -> R.string.v2_lib_s_longest
        LibrarySort.SHORTEST -> R.string.v2_lib_s_shortest
        LibrarySort.TITLE -> R.string.v2_lib_s_name
        LibrarySort.OPENED -> R.string.v2_lib_s_opened
    }
)

@Composable
private fun densityName(d: Density): String = stringResource(
    if (d ==
        Density.COMPACT
    ) {
        R.string.v2_lib_d_compact
    } else {
        R.string.v2_lib_d_comfortable
    }
)

/** The fixed English group names of LibraryGrouping, in the screen's language; other names (apps, projects) stay. */
@Composable
fun groupLabel(label: String): String = when (label) {
    "Pinned" -> stringResource(R.string.v2_lib_pinned)
    "No project" -> stringResource(R.string.v2_lib_no_project)
    "Other" -> stringResource(R.string.v2_lib_other)
    "Voice notes" -> stringResource(R.string.v2_lib_voice_notes)
    "Unknown device" -> stringResource(R.string.v2_lib_unknown_device)
    "Automatic" -> stringResource(R.string.v2_lib_automatic)
    "Ready" -> stringResource(R.string.v2_lib_ready)
    "Transcribing" -> stringResource(R.string.v2_lib_transcribing)
    "Needs you" -> stringResource(R.string.v2_lib_needs_you)
    else -> label
}

/**
 * A section's header: its name and count; tapping it folds or unfolds the section. In selection mode its box selects
 * the whole section (or long-press the header).
 */
@Composable
fun SectionHeader(
    name: String,
    count: Int,
    folded: Boolean,
    selecting: Boolean,
    allSelected: Boolean,
    onFold: () -> Unit,
    onSelect: () -> Unit
) {
    val c = EchoV2.colors
    val fold = stringResource(if (folded) R.string.v2_lib_unfold else R.string.v2_lib_fold, name)
    Row(
        Modifier.fillMaxWidth().background(c.bgCanvas)
            .heightIn(min = EchoTokens.Layout.controlTouchMin)
            .clickable(onClickLabel = fold, role = Role.Button, onClick = onFold)
            .semantics { heading() }
            .padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Icon(if (folded) EchoIcons.Unfold else EchoIcons.Expand, null, Modifier.size(EchoTokens.Icon.md), tint = c.textSecondary)
        Text(
            stringResource(R.string.v2_lib_with_count, name, count),
            style = EchoV2.type.captionStrong,
            color = c.textSecondary,
            modifier = Modifier.weight(1f)
        )
        if (selecting) {
            val select = stringResource(R.string.v2_lib_select_group, name)
            androidx.compose.material3.Checkbox(allSelected, { onSelect() }, Modifier.semantics { contentDescription = select })
        }
    }
}

/** Swipe right to pin or unpin (it springs back), swipe left to delete (with Undo); off while selecting. */
@Composable
fun SwipeRow(pinned: Boolean, enabled: Boolean, onPin: () -> Unit, onDelete: () -> Unit, content: @Composable () -> Unit) {
    val state = rememberSwipeToDismissBoxState()
    LaunchedEffect(state.currentValue) {
        when (state.currentValue) {
            SwipeToDismissBoxValue.StartToEnd -> {
                onPin()
                state.reset()
            }

            SwipeToDismissBoxValue.EndToStart -> {
                onDelete()
                state.reset()
            }

            SwipeToDismissBoxValue.Settled -> Unit
        }
    }
    val c = EchoV2.colors
    SwipeToDismissBox(
        state = state,
        enableDismissFromStartToEnd = enabled,
        enableDismissFromEndToStart = enabled,
        backgroundContent = {
            val toPin = state.dismissDirection == SwipeToDismissBoxValue.StartToEnd
            // The words need this much of the row (with the icon and the row's sides): until the row has moved that far
            // they would show cut off, so only the icon shows at first and the words fade in once all of them fit.
            var need by remember { mutableIntStateOf(Int.MAX_VALUE) }
            val fits by remember { derivedStateOf { abs(runCatching { state.requireOffset() }.getOrDefault(0f)) >= need } }
            val shown by animateFloatAsState(if (fits) 1f else 0f, label = "swipe words")
            val sides = with(LocalDensity.current) { (EchoTokens.Space.s16 * 2 + EchoTokens.Icon.lg).roundToPx() }
            Row(
                Modifier.fillMaxSize().background(if (toPin) c.accentSoft else c.dangerSoft).padding(horizontal = EchoTokens.Space.s16),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = if (toPin) Arrangement.Start else Arrangement.End
            ) {
                val ink = if (toPin) c.accentText else c.danger
                // UX-21: Pin or Unpin (the crossed-out pin, PIN-01), or Move to trash (at once, with Undo after): the
                // action's words and icon. The icon is at the edge the row leaves, so it shows first.
                val side = if (toPin) OnOffActions.pin(pinned) else OnOffAction(PhoneAction.SwipeToTrash, stateOn = false)
                val gap = if (toPin) Modifier.padding(start = EchoTokens.Space.s8) else Modifier.padding(end = EchoTokens.Space.s8)
                val words = @Composable {
                    Text(
                        stringResource(side.label),
                        style = EchoV2.type.label,
                        color = ink,
                        maxLines = 1,
                        softWrap = false,
                        modifier = Modifier
                            .onSizeChanged { need = it.width + sides }
                            .then(gap)
                            .graphicsLayer { alpha = shown }
                            .semantics { if (!fits) hideFromAccessibility() }
                            .actionId(side.action)
                    )
                }
                if (!toPin) words()
                side.icon?.let { Icon(it, null, Modifier.size(EchoTokens.Icon.lg).actionIcon(it), tint = ink) }
                if (toPin) words()
            }
        }
    ) { Box(Modifier.background(c.bgCanvas)) { content() } }
}

/** Every export format, then Copy for AI: a row's Export (UX-23); the selection's Export ▸ lists the same formats. */
@Composable
internal fun ExportChoices(onAction: (SelectionAction) -> Unit) {
    SELECTION_EXPORTS.forEach { format ->
        EchoSettingRow(exportName(format), icon = EchoIcons.Export, onClick = { onAction(SelectionAction.Export(format)) })
    }
    EchoSettingRow(stringResource(R.string.v2_rec_copy_ai), icon = RecordingIcons.Copy, onClick = { onAction(SelectionAction.CopyForAi) })
    // For AI, with screens ▸ (AIX-01): the desktop's sub-menu, as a group of its own.
    EchoSectionHeader(
        stringResource(PhoneAction.ExportForAi.label),
        Modifier.semantics { heading() }.actionId(PhoneAction.ExportForAi)
    )
    ExportFormat.entries.filter { it.ai }.forEach { f ->
        EchoSettingRow(stringResource(f.label), icon = EchoIcons.Export, onClick = { onAction(SelectionAction.ExportForAi(f.wire)) })
    }
}
