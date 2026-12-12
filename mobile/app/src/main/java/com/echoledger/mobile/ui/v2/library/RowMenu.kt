package com.echoledger.mobile.ui.v2.library

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoDivider
import com.echoledger.mobile.ui.v2.components.EchoIcons

/**
 * A recording row's ⋮ (UX-23): the one-recording menu, with the desktop's items in the desktop's order (UX-22), so
 * nothing needs the long-press: Open · Transcribe (audio only) or Ask about this recording (once it has a transcript) |
 * Pin · Mark as important · Mark as unread · Labels · Move to project | Rename · Share · Export | Delete, in red. The
 * on/off lines say what a tap does (PIN-01).
 */
@Composable
internal fun RowMenuSheet(
    item: LibraryItem,
    title: String,
    folders: List<ClientDto>,
    labels: List<String>,
    canTranscribe: Boolean,
    onOpen: () -> Unit,
    onAction: (SelectionAction) -> Unit,
    onDismiss: () -> Unit,
    /** Ask about this recording; null: not offered (no transcript yet, or no Ask here). */
    onAsk: (() -> Unit)? = null,
    /**
     * Share…: the recording's own share sheet (the transcript as text, a link, Send, WhatsApp), as on its page; the
     * file formats stay under Export…. Null: Share… is not offered.
     */
    share: (@Composable (onDismiss: () -> Unit) -> Unit)? = null,
    /** Where it opens: the menu, or one of its steps straight away (TalkBack's Delete… opens the same question). */
    startPage: RowPage = RowPage.Menu
) {
    var page by remember(item.id) { mutableStateOf(startPage) }
    fun done(action: SelectionAction) {
        onDismiss()
        onAction(action)
    }
    when (page) {
        RowPage.Menu -> EchoBottomSheet(onDismiss = onDismiss, title = title) {
            RowMenuContent(
                item,
                canTranscribe,
                canShare = share != null,
                onOpen = {
                    onDismiss()
                    onOpen()
                },
                onAction = ::done,
                onPage = { page = it },
                onAsk = onAsk?.let { ask ->
                    {
                        onDismiss()
                        ask()
                    }
                }
            )
        }

        RowPage.Move -> MoveSheet(folders, onDismiss, ::done)

        RowPage.Labels -> LabelSheet(labels, onDismiss, ::done)

        RowPage.Rename -> SelectionRenameSheet(title, onDismiss) { done(SelectionAction.Rename(it)) }

        RowPage.Share -> share?.invoke(onDismiss)

        RowPage.Export -> EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_lib_export_header)) {
            ExportChoices(::done)
        }

        RowPage.Delete -> DeleteRecordingDialog(onDelete = { done(SelectionAction.Delete) }, onDismiss = onDismiss)
    }
}

/** The menu's second steps: a sheet or a question of its own. */
internal enum class RowPage { Menu, Move, Labels, Rename, Share, Export, Delete }

/** The menu's lines without the sheet (tests and pictures). */
@Composable
internal fun RowMenuContent(
    item: LibraryItem,
    canTranscribe: Boolean,
    canShare: Boolean = true,
    onOpen: () -> Unit,
    onAction: (SelectionAction) -> Unit,
    onPage: (RowPage) -> Unit,
    onAsk: (() -> Unit)? = null
) {
    // Every line is one of actions.json's commands (UX-21), in its words: the same names as the recording's ⋮ and the
    // selection's, and the desktop's.
    Column(Modifier.fillMaxWidth().verticalScroll(rememberScrollState())) {
        Line(RecordingIcons.Open, PhoneAction.Open, onClick = onOpen)
        if (canTranscribe) {
            Line(EchoIcons.Transcribe, PhoneAction.Transcribe) { onAction(SelectionAction.Transcribe) }
        } else {
            onAsk?.let { Line(EchoIcons.Ask, PhoneAction.Ask, onClick = it) }
        }
        EchoDivider()
        val (pin, important, reading) = rowTalkBack(item)
        OnOff(pin) { onAction(SelectionAction.Pin(!item.pinned)) }
        OnOff(important) { onAction(SelectionAction.Important(!item.important)) }
        OnOff(reading) { onAction(if (reading.stateOn) SelectionAction.MarkRead else SelectionAction.MarkUnread) }
        Line(RecordingIcons.Label, PhoneAction.Labels) { onPage(RowPage.Labels) }
        Line(RecordingIcons.Move, PhoneAction.MoveToProject) { onPage(RowPage.Move) }
        EchoDivider()
        Line(RecordingIcons.Rename, PhoneAction.Rename) { onPage(RowPage.Rename) }
        if (canShare) Line(EchoIcons.Share, PhoneAction.Share) { onPage(RowPage.Share) }
        Line(RecordingIcons.Export, PhoneAction.Export) { onPage(RowPage.Export) }
        EchoDivider()
        Line(EchoIcons.Delete, PhoneAction.MoveToTrash, danger = true) { onPage(RowPage.Delete) }
    }
}

/** A line of the row's ⋮: [action]'s words and its id. */
@Composable
private fun Line(icon: ImageVector, action: PhoneAction, danger: Boolean = false, onClick: () -> Unit) =
    MenuRow(icon, stringResource(action.label), onClick, danger = danger, action = action)

/** One side of an on/off line ([OnOffActions]): its words, its icon and its id. */
@Composable
private fun OnOff(side: OnOffAction, onClick: () -> Unit) = MenuRow(side.icon, stringResource(side.label), onClick, action = side.action)

/**
 * The row's on/off lines and Move to trash…, as its ⋮ says them: TalkBack's actions on the row are these too (and the
 * whole menu), so a row never has a second name for one command.
 */
internal fun rowTalkBack(item: LibraryItem): List<OnOffAction> = listOf(
    OnOffActions.pin(item.pinned),
    OnOffActions.important(item.important),
    OnOffActions.read(item.opened != false),
    OnOffAction(PhoneAction.MoveToTrash, stateOn = false, icon = EchoIcons.Delete)
)
