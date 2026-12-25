package com.echoledger.mobile.ui.v2.workspace

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.IntOffset
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.ProjectLookEdit
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.components.EchoDivider
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.library.MenuRow
import com.echoledger.mobile.ui.v2.library.OnOffActions
import com.echoledger.mobile.ui.v2.library.RecordingIcons
import com.echoledger.mobile.ui.v2.library.RenameSheet
import com.echoledger.mobile.ui.v2.library.RowMenuPopup
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** What a project's menu does (UX-23). */
internal class ProjectActions(
    val open: (ClientDto) -> Unit,
    val pin: (ClientDto, Boolean) -> Unit,
    val rename: (ClientDto, String) -> Unit,
    val delete: (ClientDto) -> Unit
)

/**
 * A project's ⋮, and its long-press (UX-23), in the desktop's order (UX-22), the items the phone has: Open · Pin |
 * Rename… | Delete project…, which asks first (its recordings go to No project). No Pin when [pinnable] is false (an
 * archived project, a viewer), as on the project's page.
 */
@Composable
internal fun ProjectMenuSheet(project: ClientDto, actions: ProjectActions, onDismiss: () -> Unit, pinnable: Boolean) {
    var step by remember(project.id) { mutableStateOf(0) }
    when (step) {
        0 -> EchoBottomSheet(onDismiss = onDismiss, title = project.name) {
            Column(Modifier.fillMaxWidth()) {
                MenuRow(RecordingIcons.Open, stringResource(R.string.v2_row_open), {
                    onDismiss()
                    actions.open(project)
                })
                if (pinnable) {
                    val pin = OnOffActions.pin(project.pinned)
                    MenuRow(pin.icon, stringResource(pin.label), {
                        onDismiss()
                        actions.pin(project, !project.pinned)
                    })
                }
                EchoDivider()
                MenuRow(RecordingIcons.Rename, stringResource(R.string.v2_row_rename), { step = 1 })
                EchoDivider()
                MenuRow(EchoIcons.Delete, stringResource(R.string.v2_proj_delete), { step = 2 }, danger = true)
            }
        }

        1 -> RenameSheet(project.name, onRename = {
            onDismiss()
            actions.rename(project, it)
        }, onDismiss = onDismiss)

        else -> EchoDialog(
            title = stringResource(R.string.v2_proj_delete_title, project.name),
            text = stringResource(R.string.v2_proj_delete_body),
            confirmLabel = stringResource(R.string.v2_delete),
            onConfirm = {
                onDismiss()
                actions.delete(project)
            },
            dismissLabel = stringResource(R.string.v2_ws_cancel),
            onDismiss = onDismiss,
            destructive = true
        )
    }
}

/** What the redesigned menu adds (projects_v2): its look, Request files into it, and Archive or Unarchive. */
internal class ProjectMoreActions(
    val look: (ClientDto, ProjectLookEdit) -> Unit,
    val request: ((ClientDto) -> Unit)? = null,
    val archive: ((ClientDto, Boolean) -> Unit)? = null
)

/**
 * A card's long-press with projects_v2 (plans/PROJECTS_REDESIGN.md §1 and PD4): the row menu's frame where the finger
 * is, Open · Pin | Rename… · Change icon… · Request files | Archive | Delete project…, in red, which asks first. No Pin
 * for an archived project or a viewer ([pinnable]); Archive only where the server has it ([more].archive).
 */
@Composable
internal fun ProjectRowMenu(
    project: ClientDto,
    at: IntOffset,
    actions: ProjectActions,
    more: ProjectMoreActions,
    onDismiss: () -> Unit,
    pinnable: Boolean
) {
    var step by remember(project.id) { mutableStateOf(MenuStep.Menu) }
    when (step) {
        MenuStep.Menu -> RowMenuPopup(at, onDismiss) {
            fun then(run: () -> Unit) {
                onDismiss()
                run()
            }
            MenuRow(RecordingIcons.Open, stringResource(R.string.v2_row_open), { then { actions.open(project) } })
            if (pinnable) {
                val pin = OnOffActions.pin(project.pinned)
                MenuRow(pin.icon, stringResource(pin.label), { then { actions.pin(project, !project.pinned) } })
            }
            EchoDivider()
            MenuRow(RecordingIcons.Rename, stringResource(R.string.v2_row_rename), { step = MenuStep.Rename })
            MenuRow(EchoIcons.Palette, stringResource(R.string.v2_pj_change_icon), { step = MenuStep.Look })
            more.request?.takeIf { project.archivedAt == null }?.let { request ->
                MenuRow(EchoIcons.RequestFiles, stringResource(R.string.v2_req_title), { then { request(project) } })
            }
            more.archive?.let { archive ->
                EchoDivider()
                val archived = project.archivedAt != null
                MenuRow(
                    if (archived) EchoIcons.Unarchive else EchoIcons.Archive,
                    stringResource(if (archived) R.string.v2_ws_m_unarchive else R.string.v2_ws_m_archive),
                    { then { archive(project, !archived) } }
                )
            }
            EchoDivider()
            MenuRow(EchoIcons.Delete, stringResource(R.string.v2_proj_delete), { step = MenuStep.Delete }, danger = true)
        }

        MenuStep.Rename -> RenameSheet(project.name, onRename = {
            onDismiss()
            actions.rename(project, it)
        }, onDismiss = onDismiss)

        MenuStep.Look -> ProjectLookSheet(project, onSave = {
            onDismiss()
            more.look(project, it)
        }, onDismiss = onDismiss)

        MenuStep.Delete -> EchoDialog(
            title = stringResource(R.string.v2_proj_delete_title, project.name),
            text = stringResource(R.string.v2_proj_delete_body),
            confirmLabel = stringResource(R.string.v2_delete),
            onConfirm = {
                onDismiss()
                actions.delete(project)
            },
            dismissLabel = stringResource(R.string.v2_ws_cancel),
            onDismiss = onDismiss,
            destructive = true
        )
    }
}

private enum class MenuStep { Menu, Rename, Look, Delete }

/**
 * Change icon (projects_v2): the tile as it will look, the initials or one of the 30 icons, one of the 8 colours (the
 * name's own first, as "Automatic"), and a one-line description (140 characters); Save keeps all three.
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
internal fun ProjectLookSheet(project: ClientDto, onSave: (ProjectLookEdit) -> Unit, onDismiss: () -> Unit) {
    var icon by remember(project.id) { mutableStateOf(project.icon?.takeIf { it in ProjectLook.ICONS }) }
    // Null: the name's default, as long as the person has not picked one.
    var colour by remember(project.id) {
        mutableStateOf(project.colorToken?.takeIf { project.colorTokenChosen && it in ProjectLook.COLOURS })
    }
    var description by remember(project.id) { mutableStateOf(project.description.orEmpty()) }
    val c = EchoV2.colors
    val preview = project.copy(icon = icon, colorToken = colour ?: ProjectLook.defaultColour(project.name), description = description)
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_pj_change_icon)) {
        Column(
            Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
                ProjectTile(preview, size = PROJECT_TILE_PREVIEW)
                Text(project.name, style = EchoV2.type.content(project.name, EchoV2.type.bodyStrong), color = c.textPrimary)
            }
            ProjectLookPicker(project.name, icon, colour, onIcon = { icon = it }, onColour = { colour = it })
            EchoTextField(
                description,
                { description = it.replace('\n', ' ').take(ProjectLook.DESCRIPTION_MAX) },
                stringResource(R.string.v2_pj_description)
            )
            EchoButton(
                stringResource(R.string.v2_rec_save),
                { onSave(ProjectLookEdit(icon, colour, description.trim().ifEmpty { null })) },
                modifier = Modifier.fillMaxWidth()
            )
        }
    }
}

/**
 * The colours (the name's own first, as "Automatic"; null) and the icons (the initials first; null) of a project, as
 * Change icon and the redesigned New project show them.
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
internal fun ProjectLookPicker(name: String, icon: String?, colour: String?, onIcon: (String?) -> Unit, onColour: (String?) -> Unit) {
    val c = EchoV2.colors
    Text(stringResource(R.string.v2_pj_colour), style = EchoV2.type.label, color = c.textSecondary)
    FlowRow(
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Swatch(ProjectLook.defaultColour(name), stringResource(R.string.v2_pj_colour_auto), "auto", colour == null) { onColour(null) }
        ProjectLook.COLOURS.forEach { token ->
            Swatch(token, stringResource(colourWords(token)), token, colour == token) { onColour(token) }
        }
    }
    Text(stringResource(R.string.v2_pj_icon), style = EchoV2.type.label, color = c.textSecondary)
    FlowRow(
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        IconChoice(null, stringResource(R.string.v2_pj_icon_initials), icon == null) { onIcon(null) }
        ProjectLook.ICONS.keys.forEach { key ->
            IconChoice(key, key.replace('-', ' '), icon == key) { onIcon(key) }
        }
    }
}

/** One colour to pick: a round swatch, ringed when chosen; TalkBack reads its name and whether it is chosen. */
@Composable
private fun Swatch(colour: String, words: String, tag: String, selected: Boolean, onPick: () -> Unit) {
    val c = EchoV2.colors
    val look = ProjectLook.tile(colour, c.isDark, c.bgCanvas)
    Box(
        Modifier
            .size(EchoTokens.Layout.controlTouchMin)
            .clip(CircleShape)
            .selectable(selected, role = Role.RadioButton, onClick = onPick)
            .semantics { contentDescription = words }
            .testTag(LOOK_COLOUR_TAG + tag),
        contentAlignment = Alignment.Center
    ) {
        Box(
            Modifier
                .size(EchoTokens.Space.s32)
                .border(
                    if (selected) EchoTokens.Border.strong else EchoTokens.Space.s0,
                    if (selected) c.textPrimary else c.clear,
                    CircleShape
                )
                .padding(EchoTokens.Border.hairline * 3)
                .background(look.content, CircleShape)
        )
    }
}

/** One icon to pick (null: the initials), outlined when chosen. */
@Composable
private fun IconChoice(name: String?, words: String, selected: Boolean, onPick: () -> Unit) {
    val c = EchoV2.colors
    Box(
        Modifier
            .size(EchoTokens.Layout.controlTouchMin)
            .clip(RoundedCornerShape(EchoTokens.Radius.md))
            .background(if (selected) c.accentSoft else c.clear)
            .selectable(selected, role = Role.RadioButton, onClick = onPick)
            .semantics { contentDescription = words }
            .testTag(LOOK_ICON_TAG + (name ?: "initials")),
        contentAlignment = Alignment.Center
    ) {
        val vector = name?.let { ProjectLook.ICONS[it] }
        if (vector != null) {
            Icon(vector, null, Modifier.size(EchoTokens.Icon.md), tint = if (selected) c.accentText else c.textSecondary)
        } else {
            Text("Aa", style = EchoV2.type.label, color = if (selected) c.accentText else c.textSecondary)
        }
    }
}

private fun colourWords(name: String): Int = when (name) {
    "teal" -> R.string.v2_colour_teal
    "blue" -> R.string.v2_colour_blue
    "indigo" -> R.string.v2_pj_c_indigo
    "purple" -> R.string.v2_pj_c_purple
    "pink" -> R.string.v2_colour_pink
    "red" -> R.string.v2_colour_red
    "amber" -> R.string.v2_colour_amber
    else -> R.string.v2_colour_green
}

internal const val LOOK_COLOUR_TAG = "look-colour-"
internal const val LOOK_ICON_TAG = "look-icon-"
