package com.echoledger.mobile.core

import com.echoledger.mobile.data.PlanChangeDto
import com.echoledger.mobile.data.UpgradeRequestDto
import com.echoledger.mobile.net.ApiException
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive

/**
 * What changing plan would do (contract 2.0.0-ap, `GET /api/v1/plan-change`), as the rows the phone shows before the
 * person asks, the web's rows in the web's order: when it starts, storage, transcription minutes, devices, team members, how long
 * recordings are kept, and the features the plan does not have. A limit the new plan doesn't have, or keeping that is
 * not shorter, has no row. Nothing is deleted by a change; the rows say what happens instead.
 */
object PlanChangeRules {
    sealed interface Row {
        /** [at] null: once approved (or now, when there is nothing to pay). */
        data class Starts(val at: String?, val payment: Boolean) : Row
        data class Storage(val used: Long, val total: Long, val over: Boolean) : Row
        data class Minutes(val used: Long, val limit: Long, val over: Boolean) : Row
        data class Devices(val used: Long, val limit: Long, val over: Boolean) : Row
        data class Seats(val used: Long, val limit: Long, val over: Boolean) : Row

        /** Recordings kept for [days] on the new plan; [message] is the server's sentence, shown as it is. */
        data class Keep(val days: Long, val message: String?) : Row

        /** The features the plan does not have, and [addons]: it takes no storage add-ons. */
        data class Lost(val names: List<String>, val addons: Boolean = false) : Row
    }

    fun rows(p: PlanChangeDto, featureNames: Map<String, String>): List<Row> = buildList {
        add(Row.Starts(p.startsAt, p.payment))
        p.storage.totalBytes?.let { add(Row.Storage(p.storage.usedBytes, it, p.storage.over)) }
        // A plan with no minutes of its own (Free: the person's own key) says so under the features it does not have.
        p.monthlyMinutes.limit?.takeIf { it > 0 }?.let { add(Row.Minutes(p.monthlyMinutes.used, it, p.monthlyMinutes.over)) }
        p.devices.limit?.let { add(Row.Devices(p.devices.used, it, p.devices.over)) }
        p.seats.limit?.takeIf { it > 1 || p.seats.used > 1 }?.let { add(Row.Seats(p.seats.used, it, p.seats.over)) }
        val keep = p.retentionDays
        keep.new?.takeIf { keep.shorter }?.let { add(Row.Keep(it, keep.message?.takeIf { m -> m.isNotBlank() })) }
        if (p.featuresLost.isNotEmpty() || p.storage.addonsLost) {
            add(Row.Lost(p.featuresLost.map { featureNames[it]?.takeIf { n -> n.isNotBlank() } ?: words(it) }, p.storage.addonsLost))
        }
    }

    /** "premium_engines" → "Premium engines": a feature the entitlements don't name. */
    private fun words(key: String): String = key.replace('_', ' ').trim().replaceFirstChar { it.titlecase() }
}

/** The answer to asking for a plan (`POST /api/upgrade-requests`, contract 2.0.0-ap). */
sealed interface PlanAsk {
    data class Asked(val request: UpgradeRequestDto) : PlanAsk

    /** `403 not_allowed`: only the workspace's owner or an admin changes its plan. */
    data object NotAllowed : PlanAsk

    /** `409 plan_change_waiting`: a change to [plan] already waits to start on [startsAt]. */
    data class Waiting(val plan: String?, val startsAt: String?) : PlanAsk

    /** `422 needs_confirm`: the shorter keeping was not confirmed; [message] is the server's sentence for it. */
    data class NeedsConfirm(val message: String?) : PlanAsk

    data class Failed(val text: String) : PlanAsk

    companion object {
        /** The plan change's own answers; null for any other failure (the usual words). */
        fun of(e: ApiException): PlanAsk? = when (e.code) {
            "not_allowed" -> NotAllowed
            "plan_change_waiting" -> Waiting(e.planKey ?: e.body.text("plan"), e.body.text("starts_at"))
            "needs_confirm" -> NeedsConfirm((e.body?.get("retention_days") as? JsonObject).text("message"))
            else -> null
        }

        private fun JsonObject?.text(key: String): String? = (this?.get(key) as? JsonPrimitive)?.takeIf { it.isString }?.content
    }
}

/** The answer to Cancel this change (`POST /api/v1/plan-change/cancel`, contract 2.0.0-ap). */
sealed interface PlanCancel {
    data class Done(val request: UpgradeRequestDto?) : PlanCancel

    /** `409 plan_change_started`: the change started already. */
    data object Started : PlanCancel

    /** `404 not_found`: no change waits (or an older server). */
    data object NoneWaiting : PlanCancel

    /** `403 not_allowed`: only the owner or an admin. */
    data object NotAllowed : PlanCancel

    data class Failed(val text: String) : PlanCancel

    companion object {
        fun of(e: ApiException): PlanCancel? = when {
            e.code == "plan_change_started" -> Started
            e.code == "not_allowed" -> NotAllowed
            e.status == 404 -> NoneWaiting
            else -> null
        }
    }
}
