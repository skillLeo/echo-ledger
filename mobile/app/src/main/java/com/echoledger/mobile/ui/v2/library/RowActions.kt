package com.echoledger.mobile.ui.v2.library

import android.content.Context
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.v2.components.EchoToastState
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch

/**
 * What a recording row's actions do, the same for every list that offers them: the Library's selection, a row's ⋮ and
 * its long-press menu, and a project's Recordings rows (row_menu_v2). Transcribe asks first through [onAsk]; Move to
 * Trash goes through [onTrash] (at once, with Undo: [trashWithUndo]). Mark as read's or unread's outcome (what was done,
 * contract 2.0.0-y) goes to [onMarked] as soon as it is known, before it is said: a toast waits until it is gone.
 */
internal suspend fun runRowAction(
    action: SelectionAction,
    ids: List<String>,
    items: List<LibraryItem>,
    vm: MainViewModel,
    context: Context,
    toasts: EchoToastState,
    settings: AppSettings,
    scope: CoroutineScope,
    onAsk: (TranscribeAsk) -> Unit,
    onTrash: (List<LibraryItem>) -> Unit,
    onMarked: (MainViewModel.OpenedRun) -> Unit = {}
) {
    val res = context.resources
    when (action) {
        is SelectionAction.Move -> vm.bulk(ids, "move", clientId = action.clientId ?: "")

        is SelectionAction.NewProject -> vm.createClient(action.name)?.let { vm.bulk(ids, "move", clientId = it.id) }

        is SelectionAction.Label -> vm.bulk(ids, if (action.add) "label" else "unlabel", label = action.label)

        is SelectionAction.Pin -> vm.bulk(ids, if (action.on) "pin" else "unpin")

        is SelectionAction.Keep -> vm.bulk(ids, if (action.on) "keep" else "unkeep")

        is SelectionAction.Important -> vm.bulk(ids, if (action.on) "important" else "unimportant")

        is SelectionAction.Export -> vm.exportSelected(ids, action.format)?.let { com.echoledger.mobile.ui.shareFile(context, it) }

        is SelectionAction.ExportForAi -> {
            val transcriptId = items.singleOrNull()?.transcript?.takeIf { it.finalStatus == "completed" }?.finalTranscriptId
            if (transcriptId == null) {
                toasts.show(res.getString(R.string.v2_rec_export_not_ready))
            } else {
                shareExportForAi(vm, context, res, toasts, transcriptId, action.format)
            }
        }

        is SelectionAction.Rename -> ids.singleOrNull()?.let { vm.organise(it, title = action.title) }

        SelectionAction.Transcribe -> {
            val audio = items.filter { LibraryModel.audioOnly(it) }.map { it.id }
            val estimate = vm.transcribeEstimate(audio)
            when {
                estimate == null -> toasts.show(res.getString(R.string.v2_tx_failed))
                estimate.items.isEmpty() -> toasts.show(res.getString(R.string.v2_tx_none))
                else -> onAsk(TranscribeAsk(estimate.items.map { it.id }, estimate))
            }
        }

        SelectionAction.CopyForAi -> {
            // "Copying…" while the transcripts are read; it gives way to the outcome.
            val copying = if (items.size > 1) scope.launch { toasts.show(res.getString(R.string.v2_lib_copying)) } else null
            val copied = try {
                copyForAi(vm, context, items, settings)
            } finally {
                copying?.cancel()
            }
            toasts.show(
                when {
                    copied == 0 -> res.getString(R.string.v2_lib_copy_ai_none)
                    copied == items.size -> res.getString(R.string.v2_rec_copied_ai)
                    else -> res.getQuantityString(R.plurals.v2_lib_copy_ai_some, copied, copied, items.size)
                }
            )
        }

        SelectionAction.Delete -> onTrash(items)

        // Contract 2.0.0-y: the words say how many were done.
        SelectionAction.MarkRead, SelectionAction.MarkUnread -> {
            val run = vm.setOpened(ids, action == SelectionAction.MarkRead)
            onMarked(run)
            toasts.show(openedWords(res, run, action == SelectionAction.MarkRead))
        }
    }
}

/**
 * Move to Trash for one recording or many (classic's path: bulk "delete"): said at once, and Undo shows only once they
 * went, bringing back exactly those.
 */
internal suspend fun trashWithUndo(
    vm: MainViewModel,
    context: Context,
    toasts: EchoToastState,
    scope: CoroutineScope,
    items: List<LibraryItem>
) {
    val res = context.resources
    val outcome = vm.deleteMany(items.map { it.id }) ?: return
    val went = outcome.went
    fun moved(n: Int) = if (n == 1) res.getString(R.string.v2_lib_one_moved) else res.getString(R.string.v2_lib_n_moved, n)
    if (went.isEmpty()) {
        // Some went, but the sync after it failed, so which is not known: say how many, without Undo.
        if (outcome.changed > 0) toasts.show(moved(outcome.changed))
        return
    }
    toasts.showUndo(moved(went.size), res.getString(R.string.v2_undo)) {
        scope.launch {
            val back = vm.restoreManyIds(went)
            offerKeepForever(toasts, vm, res, back, res.getString(R.string.v2_lib_n_restored, back.size))
        }
    }
}
