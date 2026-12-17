package com.echoledger.mobile.net

import android.app.Activity
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.net.Uri
import com.echoledger.mobile.BuildConfig
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.data.StorageInfoDto

/**
 * Get more storage (STO-D, contract 2.0.0-an): the website's page from `GET /api/v1/storage` (`get_more_url`, kept only
 * on the signed-in server by [ApiClient]) opens in the browser; without one, the app's own upgrade as before.
 *
 * The Google Play build never leads to a payment outside Google Play (Play's Payments policy): it has no page, so the
 * banner and the notification open the app's plans, which show no prices there ([BuildConfig.MANUAL_PAYMENTS]).
 */
object GetMoreStorage {
    /** The page for [info] in the browser, or null for the app's own upgrade (always null in the Google Play build). */
    fun link(info: StorageInfoDto?, sellsOutsidePlay: Boolean = BuildConfig.MANUAL_PAYMENTS): String? =
        if (sellsOutsidePlay) info?.getMoreUrl else null

    /** The browser, never this app (an App Link for the server's pages would only come back here). */
    fun browser(context: Context, link: String): Intent {
        val view = Intent(Intent.ACTION_VIEW, Uri.parse(link)).addCategory(Intent.CATEGORY_BROWSABLE)
        return Intent.createChooser(view, null)
            .putExtra(Intent.EXTRA_EXCLUDE_COMPONENTS, arrayOf(ComponentName(context, MainActivity::class.java)))
            .apply { if (context !is Activity) addFlags(Intent.FLAG_ACTIVITY_NEW_TASK) }
    }

    /** Opens [info]'s page in the browser; false when there is none (or no browser), so the caller runs its own upgrade. */
    fun open(context: Context, info: StorageInfoDto?): Boolean {
        val page = link(info) ?: return false
        return runCatching { context.startActivity(browser(context, page)) }.isSuccess
    }
}
