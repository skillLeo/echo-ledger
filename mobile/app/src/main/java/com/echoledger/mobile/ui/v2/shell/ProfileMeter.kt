package com.echoledger.mobile.ui.v2.shell

import android.content.res.Resources
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.ProgressBarRangeInfo
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.progressBarRangeInfo
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.core.PlanFormat
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.util.AppClock
import java.text.NumberFormat
import java.time.LocalDate
import java.time.ZoneId
import java.util.Locale

/**
 * The profile card's meter (PR-H02): this month's minutes ([used] of [limit], null: unlimited), whether they are a Free
 * plan's, Live Assist's minutes when the plan sets a limit for them, and when the month's minutes start again.
 */
data class ProfileMeter(
    val used: Long,
    val limit: Long?,
    val free: Boolean,
    val assistUsedSeconds: Long? = null,
    val assistLimitSeconds: Long? = null,
    val resetsAt: String? = null,
    /** The server sent Live Assist with no limit: the super admin's "No time limit". */
    val assistNoLimit: Boolean = false
) {
    val left: Long? get() = limit?.let { (it - used).coerceAtLeast(0) }

    /** How full the bar is, 0..1; null without a limit (no bar). */
    val share: Float? get() = limit?.takeIf { it > 0 }?.let { (used.toFloat() / it).coerceIn(0f, 1f) }
}

/** What the profile card's meter says, from the server's entitlements (`monthly_minutes`, `assist_seconds`). */
object ProfileMeters {
    /** At this share of the month's minutes the bar turns to the warning colour. */
    const val WARN_SHARE = 0.9f

    /**
     * The meter, or null when there is nothing to count: before the server said, or a Free plan with no minutes of its
     * own (limit 0: it transcribes with the person's own key) and no Live Assist line. With minutes limit 0 and Live
     * Assist sent, only the Live Assist line shows, like the desktop card.
     */
    fun of(plan: PlanState): ProfileMeter? {
        val minutes = plan.limits["monthly_minutes"]
        val used = minutes?.used ?: plan.usedMinutes ?: return null
        val limit = if (minutes != null) minutes.limit else plan.monthlyMinutes
        val sent = plan.limits["assist_seconds"]
        val assist = sent?.takeIf { (it.limit ?: 0) > 0 }
        val assistNoLimit = sent != null && sent.limit == null
        if (limit == 0L && assist == null && !assistNoLimit) return null
        return ProfileMeter(
            used = used,
            limit = limit,
            free = plan.isFree,
            assistUsedSeconds = assist?.let { it.used ?: 0 },
            assistLimitSeconds = assist?.limit,
            resetsAt = minutes?.resetsAt,
            assistNoLimit = assistNoLimit
        )
    }

    private fun number(res: Resources, n: Long): String = NumberFormat.getIntegerInstance(localeOf(res)).format(n)

    private fun localeOf(res: Resources): Locale = res.configuration.locales[0] ?: Locale.ENGLISH

    /**
     * "52 of 120 free minutes left this month" on Free, without "free" on a paid plan, "Unlimited minutes · 68 used …";
     * null with no minutes of its own (limit 0).
     */
    fun minutesLine(res: Resources, m: ProfileMeter): String? {
        if (m.limit == 0L) return null
        val left = m.left ?: return res.getString(R.string.v2_meter_unlimited, number(res, m.used))
        val words = if (m.free) R.string.v2_meter_free_left else R.string.v2_meter_left
        return res.getString(words, number(res, left), number(res, m.limit!!))
    }

    /**
     * "Live Assist: 12 of 30 minutes left" (whole minutes, rounded down); "Live Assist: No time limit" when the server
     * sends no limit (the super admin); null when it is not in the plan (0) or not sent.
     */
    fun assistLine(res: Resources, m: ProfileMeter): String? {
        if (m.assistNoLimit) return res.getString(R.string.v2_meter_assist_no_limit)
        val limit = m.assistLimitSeconds?.takeIf { it > 0 } ?: return null
        val left = (limit - (m.assistUsedSeconds ?: 0)).coerceAtLeast(0) / 60
        return res.getString(R.string.v2_meter_assist, number(res, left), number(res, limit / 60))
    }

    /** "Resets 1 Jan" (the server's day, else the first of next month); null for unlimited minutes or none of its own. */
    fun resetsLine(res: Resources, m: ProfileMeter, zone: ZoneId = AppClock.zone(), today: LocalDate = AppClock.today(zone)): String? {
        if (m.limit == null || m.limit == 0L) return null
        val locale = localeOf(res)
        val day = PlanFormat.shortDate(m.resetsAt, zone, today, locale) ?: PlanFormat.nextReset(today, locale)
        return res.getString(R.string.v2_pl_resets, day)
    }
}

/** The meter's lines and a thin bar, in the brand's accent (the warning colour near the end of the month's minutes). */
@Composable
fun ProfileMeterLines(meter: ProfileMeter, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    val res = LocalContext.current.resources
    val minutes = ProfileMeters.minutesLine(res, meter)
    Column(modifier) {
        minutes?.let { Text(EchoV2.type.latinRuns(it), style = EchoV2.type.meta, color = c.textPrimary) }
        meter.share?.let { share ->
            Box(
                Modifier
                    .padding(top = EchoTokens.Space.s4, bottom = EchoTokens.Space.s4)
                    .fillMaxWidth()
                    .height(EchoTokens.Space.s4)
                    .background(c.bgSubtle, RoundedCornerShape(EchoTokens.Radius.full))
                    .semantics {
                        progressBarRangeInfo = ProgressBarRangeInfo(share, 0f..1f)
                        contentDescription = minutes.orEmpty()
                    }
            ) {
                Box(
                    Modifier
                        .fillMaxWidth(share)
                        .height(EchoTokens.Space.s4)
                        .background(
                            if (share >=
                                ProfileMeters.WARN_SHARE
                            ) {
                                c.warning
                            } else {
                                c.accent
                            },
                            RoundedCornerShape(EchoTokens.Radius.full)
                        )
                )
            }
        }
        ProfileMeters.assistLine(res, meter)?.let { Text(EchoV2.type.latinRuns(it), style = EchoV2.type.meta, color = c.textSecondary) }
        ProfileMeters.resetsLine(res, meter)?.let { Text(EchoV2.type.latinRuns(it), style = EchoV2.type.caption, color = c.textSecondary) }
    }
}
