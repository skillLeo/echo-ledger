package com.echoledger.mobile.ui.v2.library

import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.unit.IntOffset
import com.echoledger.mobile.core.ItemStatus
import com.echoledger.mobile.core.Organise
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import kotlinx.coroutines.launch

/** A recording row's menu, open: the recording, its title as the row shows it, and where the press was (window pixels). */
internal data class RowMenuAt(val item: LibraryItem, val title: String, val press: IntOffset)

/**
 * A recording row's long-press menu (row_menu_v2) for a list outside the Library, such as a project's Recordings: the
 * Library's menu, with its sheets (Rename…, Share ›, New label…, New project…), Transcribe's question and Move to Trash
 * with Undo, all run as the Library runs them ([runRowAction]). Select is the Library's alone, as only it chooses
 * several. [at] null: closed.
 */
@Composable
internal fun RecordingRowMenu(vm: MainViewModel, at: RowMenuAt?, onClose: () -> Unit, onOpen: (LibraryItem) -> Unit) {
    val library by vm.library.collectAsState()
    val clients by vm.clients.collectAsState()
    val settings by vm.settings.collectAsState()
    val folders = remember(library, clients) { Organise.folders(library, clients) }
    val labels = remember(library) { Organise.labels(library) }
    val toasts = LocalEchoToasts.current
    val scope = rememberCoroutineScope()
    val context = LocalContext.current
    var sheet by remember { mutableStateOf<Pair<RowMenuAt, RowPage>?>(null) }
    var asking by remember { mutableStateOf<TranscribeAsk?>(null) }
    fun trash(items: List<LibraryItem>) {
        scope.launch { trashWithUndo(vm, context, toasts, scope, items) }
    }
    fun act(action: SelectionAction, item: LibraryItem) {
        scope.launch {
            runRowAction(action, listOf(item.id), listOf(item), vm, context, toasts, settings, scope, onAsk = { asking = it }, onTrash = ::trash)
        }
    }
    at?.let { open ->
        RowPopupMenu(
            open.item,
            open.press,
            folders,
            labels,
            onOpen = { onOpen(open.item) },
            onAction = { act(it, open.item) },
            onSheet = { page -> sheet = open to page },
            onSelect = null,
            onTrash = { trash(listOf(open.item)) },
            onDismiss = onClose
        )
    }
    sheet?.let { (open, page) ->
        RowMenuSheet(
            open.item,
            open.title,
            folders,
            labels,
            canTranscribe = LibraryModel.audioOnly(open.item),
            onOpen = { onOpen(open.item) },
            onAction = { act(it, open.item) },
            onDismiss = { sheet = null },
            startPage = page,
            share = { dismiss -> RowShareSheet(vm, open.item, open.title, dismiss) }
        )
    }
    asking?.let { ask ->
        TranscribeDialog(ask, onDismiss = { asking = null }) {
            asking = null
            scope.launch { toasts.show(transcribeWords(context.resources, vm.transcribeMany(ask.ids))) }
        }
    }
}

/**
 * A row's Share: the recording's own share sheet, as on its page; the transcript's text is read when asked for, in its
 * default view as Copy gives it (null, said, when it could not be read).
 */
@Composable
internal fun RowShareSheet(vm: MainViewModel, item: LibraryItem, title: String, onDismiss: () -> Unit) {
    val transcriptId = item.transcript?.finalTranscriptId?.takeIf { item.transcript?.finalStatus == "completed" }
    RecordingShareSheet(
        vm,
        item,
        shareText = { if (transcriptId == null) title else transcriptPart(vm, item, vm.settings.value, CopyKind.Text) },
        transcriptId = transcriptId,
        hasAudio = ItemStatus.of(item) != ItemStatus.NO_AUDIO,
        view = null,
        onDismiss = onDismiss
    )
}
