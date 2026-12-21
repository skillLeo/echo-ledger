package com.echoledger.mobile.ui.v2.assistant

import android.content.res.Resources
import androidx.compose.foundation.layout.Column
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.LimitDto
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSettingRow

/** One of Call Assistant's rows on the plan pages. */
data class AssistantPlanRow(val id: String, val title: String, val value: String, val sub: String?)

/**
 * Call Assistant's rows on the plan pages (V23-24, behind `ca_tiers`, as the desktop's planRows.ts): Get ready, Go
 * deeper, Screen help, Best model and Project folder, from the entitlements (V23-15: `limits.get_ready`,
 * `limits.go_deeper`, `call_assistant`). The plan in use says its counts this month; the plan being looked at
 * ([chosen]) adds its own count when its card carries one. A row the server says nothing about is left out: no number is
 * the app's own.
 */
object PlanRows {
    private val COUNTED = listOf("get_ready" to R.string.ca_plan_get_ready, "go_deeper" to R.string.ca_plan_go_deeper)

    fun of(
        res: Resources,
        plan: PlanState,
        chosen: PlanOfferDto? = null,
        planName: (PlanOfferDto) -> String = {
            it.name
        }
    ): List<AssistantPlanRow> {
        val rows = mutableListOf<AssistantPlanRow>()
        for ((id, title) in COUNTED) {
            val value = counted(res, plan.limits[id]) ?: continue
            val other = chosen?.limits?.get(id)?.takeIf { it >= 0 }
            val sub = if (chosen != null && other != null) res.getString(R.string.ca_plan_on, planName(chosen), other.toString()) else null
            rows += AssistantPlanRow(id, res.getString(title), value, sub)
        }
        plan.callAssistant?.let { ca ->
            fun included(on: Boolean) = res.getString(if (on) R.string.ca_plan_included else R.string.ca_plan_not_included)
            rows +=
                AssistantPlanRow("screen_help", res.getString(R.string.ca_plan_screen_help), included("screen_help" in ca.features), null)
            rows += AssistantPlanRow("best", res.getString(R.string.ca_plan_best), included("best" in ca.tiers), null)
            rows +=
                AssistantPlanRow(
                    "project_folder",
                    res.getString(R.string.ca_plan_project_folder),
                    included("project_folder" in ca.features),
                    null
                )
        }
        return rows
    }

    /** "3 of 30 used", "2.5 of 30 used", "No limit" (the server's null limit); null when it sent nothing usable. */
    private fun counted(res: Resources, limit: LimitDto?): String? {
        if (limit == null) return null
        val most = limit.limit ?: return res.getString(R.string.ca_plan_no_limit)
        if (most < 0) return null
        val used = limit.usedUnits?.let(::units) ?: (limit.used ?: 0).coerceAtLeast(0).toString()
        return res.getString(R.string.ca_plan_used, used, most.toString())
    }

    /** A count in units as people write it: 2.5, 3. */
    private fun units(n: Double): String = if (n == Math.floor(n)) n.toLong().toString() else "%.1f".format(java.util.Locale.ROOT, n)
}

/** The rows under "Call Assistant on your plan", only while `ca_tiers` is on and the server sent any. */
@Composable
fun AssistantPlanSection(plan: PlanState, on: Boolean, modifier: Modifier = Modifier, chosen: PlanOfferDto? = null) {
    if (!on) return
    val res = LocalContext.current.resources
    val rows = PlanRows.of(res, plan, chosen)
    if (rows.isEmpty()) return
    Column(modifier.testTag(PLAN_ROWS_TAG)) {
        EchoSectionHeader(stringResource(R.string.ca_plan_section))
        rows.forEach { row -> EchoSettingRow(row.title, value = row.value, subtitle = row.sub) }
    }
}

/** The plan rows, for tests. */
const val PLAN_ROWS_TAG = "assistant-plan-rows"
