package com.echoledger.mobile.ui.v2.workspace

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.components.EchoDivider
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.library.MenuRow
import com.echoledger.mobile.ui.v2.library.OnOffActions
import com.echoledger.mobile.ui.v2.library.RecordingIcons
import com.echoledger.mobile.ui.v2.library.RenameSheet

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
internal fun ProjectMenuSheet(project: ClientDto, actions: ProjectActions, onDismiss: () -> Unit, pinnable: Boolean = true) {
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
