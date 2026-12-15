package com.echoledger.mobile.ui.v2.library

import android.content.Context
import android.content.res.Resources
import com.echoledger.mobile.R
import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.net.AiExportException
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.shareFile
import com.echoledger.mobile.ui.v2.components.EchoToastState
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.launch

/**
 * Export ▸ For AI, with screens (AIX-01), from a recording's page or a row's Export: says it is being prepared while
 * the server makes the file (a long recording is made on its queue, which it says too), then offers the share sheet
 * with the ZIP or PDF, or says what went wrong.
 */
internal suspend fun shareExportForAi(
    vm: MainViewModel,
    context: Context,
    res: Resources,
    toasts: EchoToastState,
    transcriptId: String,
    format: String
): Unit = coroutineScope {
    var waiting = launch { toasts.show(res.getString(R.string.v2_rec_export_ai_preparing)) }
    val made = try {
        vm.exportForAi(transcriptId, format) {
            waiting.cancel()
            waiting = launch { toasts.show(res.getString(R.string.v2_rec_export_ai_queued)) }
        }
    } finally {
        waiting.cancel()
    }
    made.onSuccess { shareFile(context, it) }
        .onFailure { launch { toasts.show(aiExportProblem(res, it)) } }
}

/** What went wrong with an export for AI, in the page's language where the phone knows it. */
internal fun aiExportProblem(res: Resources, e: Throwable): String = when ((e as? AiExportException)?.reason) {
    AiExportException.Reason.Failed -> res.getString(R.string.v2_rec_export_ai_failed)
    AiExportException.Reason.TooSlow -> res.getString(R.string.v2_rec_export_ai_slow)
    AiExportException.Reason.OffServer -> res.getString(R.string.v2_rec_export_ai_off_server)
    null -> Problems.text(e, res.getString(R.string.v2_rec_export_ai_failed))
}
