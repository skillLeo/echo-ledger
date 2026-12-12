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
    Column(Modifier.fillMaxWidth().verticalScroll(rememberScrollState())) {
        MenuRow(RecordingIcons.Open, stringResource(R.string.v2_row_open), onOpen)
        if (canTranscribe) {
            MenuRow(EchoIcons.Transcribe, stringResource(R.string.v2_tx_menu), { onAction(SelectionAction.Transcribe) })
        } else {
            onAsk?.let { MenuRow(EchoIcons.Ask, stringResource(R.string.v2_row_ask), it) }
        }
        EchoDivider()
        val pin = OnOffActions.pin(item.pinned)
        MenuRow(pin.icon, stringResource(pin.label), { onAction(SelectionAction.Pin(!item.pinned)) })
        val important = OnOffActions.important(item.important)
        MenuRow(important.icon, stringResource(important.label), { onAction(SelectionAction.Important(!item.important)) })
        val read = item.opened != false
        val reading = OnOffActions.read(read)
        MenuRow(reading.icon, stringResource(reading.label), {
            onAction(if (read) SelectionAction.MarkUnread else SelectionAction.MarkRead)
        })
        MenuRow(RecordingIcons.Label, stringResource(R.string.v2_row_labels), { onPage(RowPage.Labels) })
        MenuRow(RecordingIcons.Move, stringResource(R.string.v2_row_move), { onPage(RowPage.Move) })
        EchoDivider()
        MenuRow(RecordingIcons.Rename, stringResource(R.string.v2_row_rename), { onPage(RowPage.Rename) })
        if (canShare) MenuRow(EchoIcons.Share, stringResource(R.string.v2_row_share), { onPage(RowPage.Share) })
        MenuRow(RecordingIcons.Export, stringResource(R.string.v2_row_export), { onPage(RowPage.Export) })
        EchoDivider()
        MenuRow(EchoIcons.Delete, stringResource(R.string.v2_row_delete), { onPage(RowPage.Delete) }, danger = true)
    }
}
