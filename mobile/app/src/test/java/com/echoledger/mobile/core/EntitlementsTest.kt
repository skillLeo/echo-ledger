package com.echoledger.mobile.core

import com.echoledger.mobile.data.EntitlementPlanDto
import com.echoledger.mobile.data.EntitlementsDto
import com.echoledger.mobile.data.FeatureDto
import com.echoledger.mobile.data.LimitDto
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.data.TranscriptionKeyDto
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** v1.6 P1: the server's entitlements on the phone, one badge style, and older servers keeping everything on. */
class EntitlementsTest {
    private val free = EntitlementsDto(
        plan = EntitlementPlanDto("free", "Free", "FREE", "#64748b"),
        features = mapOf(
            "record" to FeatureDto(true, "Record", cost = "free"),
            "views" to FeatureDto(false, "Roman Urdu and English views", "Read any call in Roman Urdu or English.", "paid", "pro"),
            "live_translate" to FeatureDto(false, "Live Translate", cost = "paid", lowestPlan = "business"),
            "platform_transcription" to FeatureDto(false, "Transcription on EchoLedger", cost = "paid", lowestPlan = "pro")
        ),
        limits = mapOf("devices" to LimitDto(2, 1), "monthly_minutes" to LimitDto(0, 0)),
        transcriptionKey = TranscriptionKeyDto(set = false),
        plans = listOf(
            PlanOfferDto("pro", "Pro", "PRO", "#7c3aed", "Rs 2,000 a month"),
            PlanOfferDto("business", "Business", "BUSINESS", "#0f766e")
        )
    )

    @Test
    fun `a Free plan locks paid features with the lowest plan's badge`() {
        val plan = PlanState.withEntitlements(PlanState(), free)
        val views = plan.lockFor("views")!!
        assertEquals("Pro", views.badge)
        assertEquals("pro", views.planKey)
        assertNull(views.color)
        assertEquals("Read any call in Roman Urdu or English.", views.description)
        // The server's name for the top plan, as the desktop and the web say it.
        assertEquals("Business", plan.lockFor("live_translate")!!.badge)
        assertNull(plan.lockFor("record"))
        assertFalse(plan.liveTranslate)
        assertTrue(plan.needsOwnKey)
        assertEquals("Free", plan.name)
    }

    @Test
    fun `an older server's plan keeps everything on and no badges`() {
        val plan = PlanState(name = "Personal")
        assertTrue(plan.allows("views"))
        assertNull(plan.lockFor("views"))
        assertFalse(plan.needsOwnKey)
    }

    @Test
    fun `limits read in plain words (v1_7)`() {
        assertEquals("1 of 2", PlanFormat.limit("devices", 1, 2))
        assertEquals("50 MB of 1 GB", PlanFormat.limit("storage_bytes", 50L shl 20, 1L shl 30))
        assertEquals("120 of 600 min", PlanFormat.limit("monthly_minutes", 120, 600))
        assertEquals("1,230 of 3,000 min", PlanFormat.limit("monthly_minutes", 1230, 3000))
        assertEquals("30 days", PlanFormat.limit("retention_days", null, 30))
        assertEquals("1 year", PlanFormat.limit("retention_days", null, 365))
        assertEquals("No limit", PlanFormat.limit("seats", 3, null))
        // Sizes as every app writes them (StorageRules.size, web/tests/Fixtures/sizes.json).
        assertEquals("1.4 GB of 2 GB", PlanFormat.limit("storage_bytes", (14L shl 30) / 10, 2L shl 30))
        assertEquals("0.6 MB of 1 GB", PlanFormat.limit("storage_bytes", 640L * 1024, 1L shl 30))
    }

    @Test
    fun `plan names are never keys, and Free shows no minutes line (v1_7)`() {
        assertEquals("Business", PlanState.planName("business"))
        assertEquals("Business", PlanState.planName("BUSINESS"))
        assertEquals("Business", PlanState.badgeText("Business"))
        // A name as the server wrote it, as the desktop and the web show it; only a key or a badge's capitals change.
        assertEquals("Pro Plus", PlanState.badgeText("Pro Plus"))
        assertEquals("Business AI", PlanState.badgeText(" Business AI "))
        assertEquals("Business", PlanState.badgeText("BUSINESS"))
        assertEquals("Business", PlanState.badgeText("business"))
        assertEquals("Pro", PlanState.planName("PRO"))
        assertNull(PlanState(name = "Free", monthlyMinutes = 0, usedMinutes = 0).summary())
        assertEquals("120 of 300 min this month", PlanState(name = "Pro", monthlyMinutes = 300, usedMinutes = 120).summary())
    }
}
