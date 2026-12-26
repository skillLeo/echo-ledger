package com.echoledger.mobile.core

import com.echoledger.mobile.data.ConfigWorkspaceDto
import com.echoledger.mobile.data.PlanDto
import kotlinx.serialization.Serializable

/**
 * What the workspace's plan allows and this person's role there (since v1.5, docs/API.md "Plans and features" and
 * "Workspaces, roles and privacy"), kept on this phone from the server's config. An older server sends nothing:
 * everything on, no limits, role unknown (a member).
 */
@Serializable
data class PlanState(
    val name: String? = null,
    val liveTranslate: Boolean = true,
    val aiNotes: Boolean = true,
    val workspace: String? = null,
    /** The workspace's id (the config's `workspace.id`): what this phone keeps per workspace is keyed by it, never its name. */
    val workspaceId: Long? = null,
    val role: String? = null,
    val monthlyMinutes: Long? = null,
    val usedMinutes: Long? = null,
    /** Since v1.6 (`GET /api/me/entitlements`): the plan's badge and colour, every feature, the limits and the offers. */
    val key: String? = null,
    val badge: String? = null,
    val color: String? = null,
    val expiresAt: String? = null,
    val features: Map<String, com.echoledger.mobile.data.FeatureDto> = emptyMap(),
    val limits: Map<String, com.echoledger.mobile.data.LimitDto> = emptyMap(),
    val offers: List<com.echoledger.mobile.data.PlanOfferDto> = emptyList(),
    val transcriptionKey: com.echoledger.mobile.data.TranscriptionKeyDto? = null,
    val upgrade: com.echoledger.mobile.data.UpgradeRequestDto? = null,
    /** Since 2.0.0-ap (`plan.next`): the plan approved to start when this one ends, or null. */
    val next: com.echoledger.mobile.data.PlanNextDto? = null,
    /** Since 2.2 (`plan.trial`): the free Pro trial's days left while it runs, else null. */
    val trialDaysLeft: Int? = null,
    /** Since v1.6 (`plan.trial_minutes_left`): minutes of the server's transcription left to try on a plan without it; 0 when none. */
    val trialMinutesLeft: Long = 0,
    /** Since 2.0.0-cw (`plan.own_key_after_minutes`): the person's own key is used once the month's minutes are used up. */
    val ownKeyAfterMinutes: Boolean = false,
    /** Since 2.0.0-bt (`plan.trial_offer`): the free trial this account may still start, else null. */
    val trialOffer: TrialOffer? = null,
    /** Since 1.9.0-v (V23-15): Call Assistant's tiers and features on this plan; null before the server said. */
    val callAssistant: com.echoledger.mobile.data.CallAssistantDto? = null
) {
    /** Every feature in the server's order (since v1.6.2, "All features"): included ones and locked ones alike. */
    val allFeatures: List<Pair<String, com.echoledger.mobile.data.FeatureDto>> get() = features.entries.map { it.key to it.value }

    /** How many of [allFeatures] this plan has. */
    val includedCount: Int get() = features.values.count { it.enabled }

    /** Whether the plan includes [feature]; a server older than v1.6 says nothing, so everything is on. */
    fun allows(feature: String): Boolean = features[feature]?.enabled ?: true

    /** The free trial on offer (2.0.0-bt): how many days and which plan, by name. */
    @Serializable
    data class TrialOffer(val days: Int, val plan: String)

    /** The badge of the cheapest plan with [feature] (its name and [PLAN_MARK]), or null when this plan has it. */
    fun lockFor(feature: String): Lock? {
        val f = features[feature] ?: return null
        if (f.enabled) return null
        val offer = offers.firstOrNull { it.key == f.lowestPlan }
        return Lock(
            feature = feature,
            featureName = f.name.ifBlank { feature },
            description = f.description,
            planKey = f.lowestPlan ?: offer?.key.orEmpty(),
            badge = badgeText(offer?.name?.ifBlank { null } ?: planName(f.lowestPlan)),
            color = null
        )
    }

    /** A plan without included transcription uses the person's own key (or a computer): true when the platform's engines are not in it. */
    val needsOwnKey: Boolean get() = features["platform_transcription"]?.enabled == false

    /**
     * A free plan's included transcription minutes a month, as the web's free line says them ("120 transcription minutes
     * a month, free."); null when the plan has no transcription of its own (then the person's own key is its line).
     */
    val freeMinutes: Long? get() = monthlyMinutes?.takeIf { features["platform_transcription"]?.enabled == true && it > 0 }

    /**
     * The minutes a month after which the person's own key is used ("120 minutes a month, then your own Groq key"); null on
     * a plan that never uses it by itself, or always ([needsOwnKey]).
     */
    val keyAfterMinutes: Long? get() = freeMinutes?.takeIf { ownKeyAfterMinutes }

    /** Whether recordings go on with that key once the minutes are used up: such a plan, and a key saved. */
    val goesOnWithOwnKey: Boolean get() = keyAfterMinutes != null && transcriptionKey?.set == true

    /** Settings has the Transcription key page: the plan uses the person's key, always or after the minutes, or one is saved. */
    val hasKeyPage: Boolean get() = needsOwnKey || keyAfterMinutes != null || transcriptionKey?.set == true

    data class Lock(
        val feature: String,
        val featureName: String,
        val description: String,
        val planKey: String,
        val badge: String,
        val color: String?
    )

    /** A viewer opens what is shared with them and records nothing. */
    val viewer: Boolean get() = role == "viewer"

    /**
     * The line next to the plan on the Settings card (since v1.7): "120 of 300 min this month" when the plan has
     * minutes, nothing on Free (its limit is 0: it transcribes with the person's own key), null before the server said.
     */
    fun summary(): String? {
        name?.takeIf { it.isNotBlank() } ?: return null
        val limit = monthlyMinutes ?: return null
        if (limit <= 0) return null
        return "${usedMinutes ?: 0} of ${"%,d".format(limit)} min this month"
    }

    /** The plan's display name, the server's ("Free", "Pro", "Business"), never its key. */
    val displayName: String get() = name?.takeIf { it.isNotBlank() } ?: planName(key)

    /** Whether the server marks each plan `current`, `higher` or `lower` (since 2.0.0-ap): then those marks alone rank. */
    private val marked: Boolean get() = offers.any { it.change != null }

    /**
     * The plans above this one, cheapest first (the upgrade flow offers these). Since 2.0.0-ap the server's `higher`
     * mark; an older server's order otherwise. Free, or a plan that costs nothing, is never offered as an upgrade.
     */
    val higherPlans: List<com.echoledger.mobile.data.PlanOfferDto>
        get() {
            val above = if (marked) {
                offers.filter { it.change == "higher" }
            } else {
                val mine = offers.indexOfFirst { it.key == key }
                offers.filterIndexed { i, _ -> i > mine }
            }
            return above.filter { it.key != "free" && (it.pricePkr ?: 1) > 0 }
        }

    /** The plans below this one, the nearest first (since 2.0.0-ap, the server's `lower` mark); none on an older server. */
    val lowerPlans: List<com.echoledger.mobile.data.PlanOfferDto>
        get() = if (marked) offers.filter { it.change == "lower" }.asReversed() else emptyList()

    /**
     * Whether this person may change the workspace's plan (contract 2.0.0-ap): its owner or an admin. A role the server
     * did not say (an older server) leaves it to the server, as before.
     */
    val mayChangePlan: Boolean get() = role == null || role == "owner" || role == "admin"

    /** Free with the platform's engines off: the person transcribes with their own Groq key. */
    val isFree: Boolean get() = key == "free" || (key == null && name.equals("Free", ignoreCase = true))

    /** The top plan: nothing to upgrade to. */
    val isTop: Boolean get() = offers.isNotEmpty() && higherPlans.isEmpty()

    /** "Acme team · Viewer", or null when the server did not say. */
    fun membership(): String? = listOfNotNull(workspace?.takeIf { it.isNotBlank() }, roleLabel(role)).joinToString(" · ").ifEmpty { null }

    companion object {
        const val NO_LIVE_TRANSLATE = "Live Translate is not in your plan."
        const val NO_AI_NOTES = "AI notes, memory and Ask are not in your plan."

        /** [keep]: the plan known so far; what only the entitlements answer says (the trial's days) stays until it comes again. */
        fun from(plan: PlanDto?, workspace: ConfigWorkspaceDto?, keep: PlanState? = null): PlanState = PlanState(
            name = plan?.name,
            liveTranslate = plan?.features?.liveTranslate ?: true,
            aiNotes = plan?.features?.aiNotes ?: true,
            workspace = workspace?.name,
            workspaceId = workspace?.id,
            role = workspace?.role,
            monthlyMinutes = plan?.limits?.monthlyMinutes,
            usedMinutes = plan?.used?.minutes,
            trialDaysLeft = keep?.trialDaysLeft,
            trialMinutesLeft = keep?.trialMinutesLeft ?: 0,
            ownKeyAfterMinutes = keep?.ownKeyAfterMinutes ?: false
        )

        /**
         * A plan tag's text (since v1.7): the plan's name as the server wrote it ("Pro", "Pro Plus"), as the desktop and
         * the web show it, with no mark (docs/DESIGN_SYSTEM.md "Settings"). Only a key ("business") or a badge's
         * capitals ("BUSINESS") is put in sentence case.
         */
        fun badgeText(name: String): String {
            val t = name.trim()
            return if (t == t.lowercase() || t == t.uppercase()) planName(t) else t
        }

        /**
         * A plan's name where only its key or name is known, in sentence case as the desktop and the web say it:
         * "business" or "BUSINESS" → "Business", "PRO" → "Pro"; null or blank → "Pro".
         */
        fun planName(keyOrName: String?): String {
            val t = keyOrName?.trim().orEmpty()
            if (t.isEmpty()) return "Pro"
            return t.lowercase().replaceFirstChar { it.titlecase() }
        }

        /**
         * The free trial this account may still start (2.0.0-bt): its days and the plan's name from the plans on offer;
         * none while a trial runs, after one, or from an older server.
         */
        fun trialOfferOf(e: com.echoledger.mobile.data.EntitlementsDto): TrialOffer? {
            val offer = e.plan.trialOffer ?: return null
            if (e.plan.trial != null || offer.days <= 0 || offer.plan.isBlank()) return null
            val name = e.plans.firstOrNull { it.key == offer.plan }?.name?.takeIf { it.isNotBlank() } ?: planName(offer.plan)
            return TrialOffer(offer.days, name)
        }

        /** The console's trial page on this phone's server, where the trial starts; null before sign-in. */
        fun trialPage(serverUrl: String?): String? = serverUrl?.trim()?.trimEnd('/')?.takeIf { it.isNotBlank() }?.let { "$it/app/trial" }

        /** The v1.6 entitlements on top of what the config said (an older server's answer keeps [base]). */
        fun withEntitlements(base: PlanState, e: com.echoledger.mobile.data.EntitlementsDto): PlanState {
            fun on(feature: String, default: Boolean) = e.features[feature]?.enabled ?: default
            return base.copy(
                name = e.plan.name.ifBlank { base.name ?: "" }.ifBlank { null },
                key = e.plan.key.ifBlank { null },
                badge = e.plan.badge.ifBlank { null },
                color = e.plan.color,
                expiresAt = e.plan.expiresAt,
                trialDaysLeft = e.plan.trial?.daysLeft?.coerceAtLeast(0),
                trialMinutesLeft = e.plan.trialMinutesLeft.coerceAtLeast(0),
                ownKeyAfterMinutes = e.plan.ownKeyAfterMinutes,
                trialOffer = trialOfferOf(e),
                liveTranslate = on("live_translate", base.liveTranslate),
                aiNotes = on("ai_notes", base.aiNotes),
                monthlyMinutes = e.limits["monthly_minutes"]?.limit ?: base.monthlyMinutes,
                usedMinutes = e.limits["monthly_minutes"]?.used ?: base.usedMinutes,
                features = e.features,
                limits = e.limits,
                offers = e.plans,
                transcriptionKey = e.transcriptionKey,
                upgrade = e.upgradeRequest,
                next = e.plan.next,
                callAssistant = e.callAssistant
            )
        }

        fun viewerText(workspace: String?): String {
            val where = workspace?.takeIf { it.isNotBlank() } ?: "this workspace"
            return "You are a viewer in $where: you can open what is shared with you, not record."
        }

        fun roleLabel(role: String?): String? = when (role) {
            "owner" -> "Owner"
            "admin" -> "Admin"
            "member" -> "Member"
            "viewer" -> "Viewer"
            else -> null
        }
    }
}
