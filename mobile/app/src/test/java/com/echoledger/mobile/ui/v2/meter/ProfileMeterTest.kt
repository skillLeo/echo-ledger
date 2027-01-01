package com.echoledger.mobile.ui.v2.meter

import android.app.Application
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.EntitlementsDto
import com.echoledger.mobile.data.LimitDto
import com.echoledger.mobile.ui.v2.V2Testing
import com.echoledger.mobile.ui.v2.shell.ProfileMeter
import com.echoledger.mobile.ui.v2.shell.ProfileMeters
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import java.time.LocalDate
import java.time.ZoneId
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * The profile card's meter: the month's minutes left (free ones on Free), Live Assist's minutes left when the plan has a
 * limit for it, and when they start again; in English and Urdu.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], application = Application::class)
class ProfileMeterTest {
    private val en = V2Testing.resources(EchoLanguage.English)
    private val ur = V2Testing.resources(EchoLanguage.Urdu)
    private val zone = ZoneId.of("Asia/Karachi")
    private val today = LocalDate.of(2026, 12, 18)

    private fun plan(key: String, minutes: LimitDto?, assist: LimitDto? = null) = PlanState(
        name = key.replaceFirstChar { it.uppercase() },
        key = key,
        limits = buildMap {
            minutes?.let { put("monthly_minutes", it) }
            assist?.let { put("assist_seconds", it) }
        }
    )

    private fun meter(plan: PlanState): ProfileMeter = ProfileMeters.of(plan) ?: error("no meter for $plan")

    @Test
    fun freeSaysFreeMinutesLeft() {
        val m = meter(plan("free", LimitDto(120, 68, "2027-01-01T00:00:00+05:00")))
        assertEquals("52 of 120 free minutes left this month", ProfileMeters.minutesLine(en, m))
        assertEquals("اس مہینے 120 میں سے 52 مفت منٹ باقی ہیں", ProfileMeters.minutesLine(ur, m))
        assertEquals(68f / 120f, m.share!!, 0.0001f)
    }

    @Test
    fun aPaidPlanSaysMinutesLeftWithoutFree() {
        val m = meter(plan("pro", LimitDto(3000, 500)))
        assertEquals("2,500 of 3,000 minutes left this month", ProfileMeters.minutesLine(en, m))
        assertEquals("اس مہینے 3,000 میں سے 2,500 منٹ باقی ہیں", ProfileMeters.minutesLine(ur, m))
    }

    @Test
    fun unlimitedSaysWhatWasUsedAndHasNoBar() {
        val m = meter(plan("business", LimitDto(null, 68)))
        assertEquals("Unlimited minutes · 68 used this month", ProfileMeters.minutesLine(en, m))
        assertEquals("لامحدود منٹ · اس مہینے 68 استعمال ہوئے", ProfileMeters.minutesLine(ur, m))
        assertNull(m.share)
    }

    @Test
    fun overTheLimitSaysNoneLeft() {
        val m = meter(plan("free", LimitDto(120, 130)))
        assertEquals("0 of 120 free minutes left this month", ProfileMeters.minutesLine(en, m))
        assertEquals(1f, m.share!!, 0f)
    }

    @Test
    fun liveAssistShowsOnlyWhenThePlanSetsALimit() {
        val withAssist = meter(plan("free", LimitDto(120, 68), LimitDto(1800, 1080)))
        assertEquals("Call Assistant: 12 of 30 min left", ProfileMeters.assistLine(en, withAssist))
        assertEquals("کال اسسٹنٹ: 30 میں سے 12 منٹ باقی ہیں", ProfileMeters.assistLine(ur, withAssist))
        // Part of a minute used still leaves the whole minute's floor: 1,799 s left is 29 minutes.
        assertEquals(
            "Call Assistant: 29 of 30 min left",
            ProfileMeters.assistLine(en, meter(plan("free", LimitDto(120, 0), LimitDto(1800, 1))))
        )
        assertNull(ProfileMeters.assistLine(en, meter(plan("free", LimitDto(120, 68)))))
        assertNull(ProfileMeters.assistLine(en, meter(plan("free", LimitDto(120, 68), LimitDto(0, 0)))))
    }

    @Test
    fun theSuperAdminsLiveAssistHasNoTimeLimit() {
        // The server sends no limit for the super admin: the words of Live Assist › Sessions, and no bar.
        val m = meter(plan("pro", LimitDto(3000, 68), LimitDto(null, 11700)))
        assertEquals("Call Assistant: No time limit", ProfileMeters.assistLine(en, m))
        assertEquals("کال اسسٹنٹ: وقت کی کوئی حد نہیں", ProfileMeters.assistLine(ur, m))
        assertEquals(true, m.assistNoLimit)
        assertEquals(false, meter(plan("free", LimitDto(120, 68), LimitDto(1800, 1080))).assistNoLimit)
    }

    @Test
    fun withNoMinutesOfItsOwnTheMeterStillShowsLiveAssist() {
        // Free on the person's own key (minutes limit 0): no minutes line, no bar, no reset day; Live Assist still shows,
        // like the desktop card.
        val admin = meter(plan("free", LimitDto(0, 0), LimitDto(null, 11700)))
        assertNull(ProfileMeters.minutesLine(en, admin))
        assertNull(admin.share)
        assertNull(ProfileMeters.resetsLine(en, admin, zone, today))
        assertEquals("Call Assistant: No time limit", ProfileMeters.assistLine(en, admin))
        assertEquals("کال اسسٹنٹ: وقت کی کوئی حد نہیں", ProfileMeters.assistLine(ur, admin))
        val customer = meter(plan("free", LimitDto(0, 0), LimitDto(1800, 1080)))
        assertNull(ProfileMeters.minutesLine(en, customer))
        assertEquals("Call Assistant: 12 of 30 min left", ProfileMeters.assistLine(en, customer))
    }

    @Test
    fun theResetsLineNamesTheDay() {
        val m = meter(plan("free", LimitDto(120, 68, "2027-01-01T00:00:00+05:00")))
        assertEquals("Resets 1 Jan 2027", ProfileMeters.resetsLine(en, m, zone, today))
        assertEquals(true, ProfileMeters.resetsLine(ur, m, zone, today)!!.contains("کو دوبارہ شروع"))
        // Without the server's day: the first of next month.
        val unsaid = meter(plan("free", LimitDto(120, 68)))
        assertEquals("Resets 1 Jan 2027", ProfileMeters.resetsLine(en, unsaid, zone, today))
        assertEquals("in January it is of this year", "Resets 1 Feb", ProfileMeters.resetsLine(en, unsaid, zone, LocalDate.of(2027, 1, 1)))
    }

    @Test
    fun noMeterBeforeTheServerSaysOrWhenFreeHasNoMinutes() {
        assertNull(ProfileMeters.of(PlanState()))
        assertNull(ProfileMeters.of(plan("free", null)))
        // An older Free plan transcribes with the person's own key: limit 0, nothing to count.
        assertNull(ProfileMeters.of(plan("free", LimitDto(0, 0))))
        assertNull(ProfileMeters.of(plan("free", LimitDto(0, 0), LimitDto(0, 0))))
        assertNull(ProfileMeters.of(plan("free", LimitDto(120, null))))
    }

    @Test
    fun theEntitlementsAnswerCarriesTheLiveAssistLimit() {
        val e = ApiJson.decodeFromString(
            EntitlementsDto.serializer(),
            """{"plan":{"key":"free","name":"Free"},"limits":{
               "monthly_minutes":{"limit":120,"used":68,"resets_at":"2027-01-01T00:00:00+05:00"},
               "assist_seconds":{"limit":1800,"used":1080,"resets_at":"2027-01-01T00:00:00+05:00"}}}"""
        )
        assertEquals(LimitDto(1800, 1080, "2027-01-01T00:00:00+05:00"), e.limits["assist_seconds"])
        val m = meter(PlanState.withEntitlements(PlanState(), e))
        assertEquals("52 of 120 free minutes left this month", ProfileMeters.minutesLine(en, m))
        assertEquals("Call Assistant: 12 of 30 min left", ProfileMeters.assistLine(en, m))
        // Unlimited Live Assist is a null limit.
        val open = ApiJson.decodeFromString(EntitlementsDto.serializer(), """{"limits":{"assist_seconds":{"limit":null,"used":30}}}""")
        assertEquals(LimitDto(null, 30, null), open.limits["assist_seconds"])
    }
}
