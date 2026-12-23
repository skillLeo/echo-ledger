package com.echoledger.mobile.ui.v2.plan

import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.FeatureDto
import com.echoledger.mobile.data.PlanChangeDto
import com.echoledger.mobile.data.PlanChangeResponse
import com.echoledger.mobile.data.PlanNextDto
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.data.UpgradeRequestDto

/**
 * A workspace on Business, the top plan, with Pro and Free below it (contract 2.0.0-ap), one on Pro between Business and
 * Free, and the server's previews of moving down.
 */
object PlanDownFixtures {
    const val STARTS = "2027-02-01T12:00:00+05:00"

    val pro = PlanOfferDto("pro", "Pro", pricePkr = 2999, priceText = "Rs 2,999 a month", change = "lower")
    val free = PlanOfferDto("free", "Free", description = "Transcripts use your own free Groq key.", change = "lower")

    /** Free as the server sends it to a person whose app speaks Urdu (its description in Urdu). */
    val freeUrdu = free.copy(description = "ٹرانسکرپٹس آپ کی اپنی مفت Groq کلید سے بنتے ہیں۔")

    fun free(urdu: Boolean) = if (urdu) freeUrdu else free

    /** The feature names in the person's app language, as the entitlements send them. */
    private fun names(urdu: Boolean) = if (urdu) {
        listOf("ٹیم ورک اسپیس", "پریمیم انجن", "لائیو ترجمہ", "اے آئی نوٹس", "EchoLedger پر ٹرانسکرپشن")
    } else {
        listOf("Team workspace", "Premium engines", "Live Translate", "AI notes", "Transcription on EchoLedger")
    }

    fun business(role: String = "owner", next: PlanNextDto? = null, urdu: Boolean = false) = PlanState(
        name = "Business",
        key = "business",
        role = role,
        workspace = "Bilal Traders",
        expiresAt = STARTS,
        next = next,
        features = listOf("team", "premium_engines", "live_translate", "ai_notes", "platform_transcription")
            .zip(names(urdu)) { key, name -> key to FeatureDto(true, name) }.toMap(),
        offers = listOf(
            free(urdu),
            pro,
            PlanOfferDto("business", "Business", pricePkr = 12499, priceText = "Rs 12,499 a month", change = "current")
        )
    )

    /** A workspace on Pro: Business above it, Free below; the team, Live Translate and AI notes come with Business. */
    fun onPro(role: String = "owner", next: PlanNextDto? = null) = business(role, next).let { b ->
        b.copy(
            name = "Pro",
            key = "pro",
            features = b.features.mapValues { (key, f) ->
                if (key in setOf("team", "live_translate", "ai_notes")) f.copy(enabled = false, lowestPlan = "business") else f
            },
            offers = listOf(
                free,
                pro.copy(change = "current"),
                PlanOfferDto("business", "Business", pricePkr = 12499, priceText = "Rs 12,499 a month", change = "higher")
            )
        )
    }

    private fun read(json: String): PlanChangeDto = ApiJson.decodeFromString(PlanChangeResponse.serializer(), json).data

    /** Business → Pro: over the new storage, minutes and seats; shorter keeping, so the box to tick. */
    fun toPro(allowed: Boolean = true, waiting: Boolean = false) = read(
        """{"data": {"plan": {"key":"pro","name":"Pro","change":"lower"}, "change": "lower",
       "current": {"key": "business", "name": "Business", "expires_at": "$STARTS"},
       "allowed": $allowed, "payment": true, "starts_at": "$STARTS",
       "waiting": ${if (waiting) """{"key":"free","name":"Free","starts_at":"$STARTS","until":null}""" else "null"},
       "storage": {"used_bytes": 32212254720, "total_bytes": 21474836480, "over": true, "over_bytes": 10737418240, "addons_lost": true},
       "monthly_minutes": {"used": 820, "limit": 600, "over": true},
       "devices": {"used": 3, "limit": 5, "over": false},
       "seats": {"used": 4, "limit": 1, "over": true},
       "retention_days": {"now": 365, "new": 30, "shorter": true, "scope": "all", "recordings": 12,
         "bytes": 1503238553, "warn_days": 3, "trash_days": 7,
         "message": "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 12 recordings, 1.4 GB."},
       "needs_confirm": true,
       "features_lost": ["team", "premium_engines", "live_translate", "ai_notes"]}}"""
    )

    /** Business → Free: nothing to pay, keeping no shorter, within the devices. */
    fun toFree() = read(
        """{"data": {"plan": {"key":"free","name":"Free","change":"lower"}, "change": "lower",
       "allowed": true, "payment": false, "starts_at": "$STARTS", "waiting": null,
       "storage": {"used_bytes": 1073741824, "total_bytes": 2147483648, "over": false, "over_bytes": 0},
       "monthly_minutes": {"used": 120, "limit": 0, "over": false},
       "devices": {"used": 2, "limit": 2, "over": false},
       "seats": {"used": 1, "limit": 1, "over": false},
       "retention_days": {"now": 365, "new": 365, "shorter": false, "message": null},
       "needs_confirm": false,
       "features_lost": ["platform_transcription", "team"]}}"""
    )

    /** The Urdu sentence the server sends to a person whose app speaks Urdu. */
    const val URDU_KEEPING = "30 دن سے پرانی ریکارڈنگز ردی میں چلی جائیں گی (ہم 3 دن پہلے بتا دیں گے)۔ آج یہ 12 ریکارڈنگز ہیں، 1.4 GB۔"

    fun approvedFree() =
        UpgradeRequestDto(id = "r2", plan = "free", status = "approved", approvedPlan = "free", change = "lower", startsAt = STARTS)

    fun waitingFree() =
        UpgradeRequestDto(id = "r3", plan = "free", status = "approved", approvedPlan = "free", change = "lower", startsAt = STARTS)

    fun cancelledPro(reply: String? = "Cancelled by you") =
        UpgradeRequestDto(id = "r4", plan = "pro", status = "declined", change = "lower", startsAt = STARTS, reply = reply)

    fun pendingPro() = UpgradeRequestDto(id = "r1", plan = "pro", status = "pending", change = "lower", amountDuePkr = 2999)
}
