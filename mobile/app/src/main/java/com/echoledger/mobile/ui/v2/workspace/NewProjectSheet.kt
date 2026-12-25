package com.echoledger.mobile.ui.v2.workspace

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.ProjectLookEdit
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** What the redesigned New project makes: its name, its look (each part only when chosen) and the calls to file into it. */
data class NewProject(val name: String, val look: ProjectLookEdit, val autoFileFrom: String?)

/**
 * New project in the redesigned Projects (projects_v2, PROJECTS_REDESIGN 4), as on the computer and the website: the
 * name, the tile as it will look (its initials on the colour the name gives it, until a colour or an icon is picked),
 * the colours and icons of Change icon, one line on what it is, and a contact whose calls go into it by themselves.
 * Create project always looks ready: with no name it says so under the field. After it, the project opens on its Overview.
 */
@Composable
internal fun NewProjectSheetV2(onDismiss: () -> Unit, onCreate: (NewProject) -> Unit) {
    var name by remember { mutableStateOf("") }
    var icon by remember { mutableStateOf<String?>(null) }
    var colour by remember { mutableStateOf<String?>(null) }
    var description by remember { mutableStateOf("") }
    var from by remember { mutableStateOf("") }
    var nameNeeded by remember { mutableStateOf(false) }
    val c = EchoV2.colors
    val shown = name.trim().ifEmpty { stringResource(R.string.v2_ws_new_project) }
    val preview = ClientDto(id = "", name = shown, icon = icon, colorToken = colour ?: ProjectLook.defaultColour(name.trim()))
    val create = {
        if (name.isBlank()) {
            nameNeeded = true
        } else {
            val look = ProjectLookEdit(icon, colour, description.trim().ifEmpty { null })
            onCreate(NewProject(name.trim(), look, from.trim().ifEmpty { null }))
        }
    }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_ws_new_project)) {
        Column(
            Modifier.fillMaxWidth().verticalScroll(rememberScrollState()).padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
                ProjectTile(preview, size = 56.dp)
                Text(shown, style = EchoV2.type.content(shown, EchoV2.type.bodyStrong), color = c.textPrimary)
            }
            EchoTextField(
                name,
                {
                    name = it.take(NAME_MAX)
                    if (it.isNotBlank()) nameNeeded = false
                },
                label = stringResource(R.string.v2_ws_name),
                error = stringResource(R.string.v2_pj_name_needed).takeIf { nameNeeded },
                keyboardOptions = KeyboardOptions(imeAction = ImeAction.Done),
                keyboardActions = KeyboardActions(onDone = { create() })
            )
            ProjectLookPicker(name.trim(), icon, colour, onIcon = { icon = it }, onColour = { colour = it })
            EchoTextField(
                description,
                { description = it.replace('\n', ' ').take(ProjectLook.DESCRIPTION_MAX) },
                label = stringResource(R.string.v2_pj_what),
                supportingText = stringResource(R.string.v2_pj_one_line)
            )
            EchoTextField(
                from,
                { from = it },
                label = stringResource(R.string.v2_pj_auto_file),
                supportingText = stringResource(R.string.v2_pj_auto_file_hint),
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Email)
            )
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                EchoButton(stringResource(R.string.v2_pj_create), { create() })
                EchoButton(stringResource(R.string.v2_ws_cancel), onDismiss, kind = EchoButtonKind.Quiet)
            }
        }
    }
}

/** A project's name: at most this many characters, as the classic New project. */
private const val NAME_MAX = 120
