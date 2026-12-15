package com.echoledger.mobile.ui.v2.storage

import android.content.res.Resources
import com.echoledger.mobile.R
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.StorageInfoDto
import com.echoledger.mobile.ui.v2.library.daysWords
import com.echoledger.mobile.ui.v2.shell.Profile

/** The colour of Settings' Storage line: plain, the warning colour at warning and urgent, the danger colour at full. */
enum class StorageRowTone { NORMAL, WARNING, DANGER }

data class StorageRowLine(val text: String, val tone: StorageRowTone)

/**
 * Settings' Storage row's line (as WhatsApp's "Storage and data"): "1.2 GB of 10 GB used · kept 90 days", from the
 * storage now ([info], `GET /api/v1/storage`) and how long recordings are kept ([profile]'s retention days; none said
 * when nothing is deleted). From an older server, the recordings' size line of the profile card. Null while nothing is
 * known: the row says what is inside instead.
 */
fun storageRowLine(res: Resources, info: StorageInfoDto?, profile: Profile?): StorageRowLine? {
    val bytes = profile?.storageBytes
    val count = profile?.recordings
    val used = when {
        info != null -> info.totalBytes?.let {
            res.getString(R.string.sto_used_of, StorageRules.size(info.usedBytes), StorageRules.size(it))
        } ?: res.getString(R.string.sto_used, StorageRules.size(info.usedBytes))

        bytes != null && count != null -> res.getString(R.string.v2_storage_used, StorageRules.size(bytes), count)

        else -> return null
    }
    val days = profile?.retentionDays?.takeIf { it > 0 }
    val tone = when (StorageRules.Level.of(info?.level)) {
        StorageRules.Level.WARNING, StorageRules.Level.URGENT -> StorageRowTone.WARNING
        StorageRules.Level.FULL -> StorageRowTone.DANGER
        else -> StorageRowTone.NORMAL
    }
    return StorageRowLine(days?.let { res.getString(R.string.sto_row_kept, used, daysWords(res, it)) } ?: used, tone)
}

/**
 * Whether the Storage page offers Change plan (up or down, on Plan & usage): signed in, on a server with plans, and the
 * plan is the person's own to change (a workspace's member or viewer can't).
 */
fun canChangePlan(plan: com.echoledger.mobile.core.PlanState, signedIn: Boolean): Boolean =
    signedIn && plan.offers.isNotEmpty() && plan.role != "member" && plan.role != "viewer"
