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
 * storage now ([info], `GET /api/v1/storage`) and how long this person's recordings are kept: the answer's
 * `retention_days` (2.0.0-ao), else, from an older server, [profile]'s; "kept forever" when nothing is deleted. From an
 * older server, the recordings' size line of the profile card. Null while nothing is known: the row says what is
 * inside instead.
 */
fun storageRowLine(res: Resources, info: StorageInfoDto?, profile: Profile?): StorageRowLine? {
    val bytes = profile?.storageBytes
    val count = profile?.recordings
    val used = when {
        info != null -> info.totalBytes?.let {
            res.getString(R.string.sto_used_of, StorageRules.sizeOnScreen(info.usedBytes), StorageRules.sizeOnScreen(it))
        } ?: res.getString(R.string.sto_used, StorageRules.sizeOnScreen(info.usedBytes))

        bytes != null && count != null -> res.getString(R.string.v2_storage_used, StorageRules.sizeOnScreen(bytes), count)

        else -> return null
    }
    // How long recordings are kept: the storage answer's own days (2.0.0-ao; null is never deleted), else, from an
    // older server, GET /api/storage's (0 there is never). Unknown says nothing.
    val days: Int? = when {
        info != null && info.retentionDays != StorageInfoDto.RETENTION_UNSAID -> info.retentionDays?.takeIf { it > 0 } ?: 0
        profile?.retentionDays != null && profile.retentionDays > 0 -> profile.retentionDays
        profile?.retentionNever == true -> 0
        else -> null
    }
    val tone = when (StorageRules.Level.of(info?.level)) {
        StorageRules.Level.WARNING, StorageRules.Level.URGENT -> StorageRowTone.WARNING
        StorageRules.Level.FULL -> StorageRowTone.DANGER
        else -> StorageRowTone.NORMAL
    }
    val text = when {
        days == null -> used
        days == 0 -> res.getString(R.string.sto_row_kept_forever, used)
        else -> res.getString(R.string.sto_row_kept, used, daysWords(res, days))
    }
    return StorageRowLine(text, tone)
}

/**
 * Whether the Storage page offers Change plan (up or down, on Plan & usage): signed in, on a server with plans, and the
 * plan is the person's to change (the workspace's owner or an admin, contract 2.0.0-ap).
 */
fun canChangePlan(plan: com.echoledger.mobile.core.PlanState, signedIn: Boolean): Boolean =
    signedIn && plan.offers.isNotEmpty() && plan.mayChangePlan
