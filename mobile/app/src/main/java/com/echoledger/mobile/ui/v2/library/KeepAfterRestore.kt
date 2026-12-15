package com.echoledger.mobile.ui.v2.library

import android.content.res.Resources
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.v2.components.EchoToastResult
import com.echoledger.mobile.ui.v2.components.EchoToastState

/**
 * After a restore from Trash: [message] ("Restored") with Keep forever. The clean-up skips a recording restored in the
 * last 7 days and may take it again after that; Keep forever (the library's own `keep`) keeps [ids] for good.
 */
internal suspend fun offerKeepForever(toasts: EchoToastState, vm: MainViewModel, res: Resources, ids: List<String>, message: String) {
    if (ids.isEmpty()) return
    if (toasts.show(message, res.getString(R.string.v2_lib_keep)) != EchoToastResult.Action) return
    val kept = ids.count { vm.organise(it, keep = true) }
    if (kept > 0) toasts.show(res.getString(R.string.v2_rec_kept))
}
