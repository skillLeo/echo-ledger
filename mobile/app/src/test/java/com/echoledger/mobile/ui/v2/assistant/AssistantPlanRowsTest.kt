package com.echoledger.mobile.ui.v2.assistant

import android.content.Context
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.R
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.EntitlementsDto
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.testsupport.EndsTheApp
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * Call Assistant's rows on the plan pages (V23-24, V23-15's contract): Get ready and Go deeper as the server counts them
 * (a fraction as it came, "No limit" for none), Screen help, Best model and Project folder from `call_assistant`;
 * a row the server says nothing about is left out, and no number is the app's own.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class AssistantPlanRowsTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private val res = ApplicationProvider.getApplicationContext<Context>().resources

    private fun plan(json: String): PlanState =
        PlanState.withEntitlements(PlanState(), ApiJson.decodeFromString(EntitlementsDto.serializer(), json))

    @Test
    fun `a fractional count is read whole and shown as it came`() {
        val e = ApiJson.decodeFromString(
            EntitlementsDto.serializer(),
            """{"plan":{"key":"pro","name":"Pro"},"limits":{"get_ready":{"limit":30,"used":2.5,"resets_at":"2027-01-01T00:00:00Z"},"go_deeper":{"limit":null,"used":4}}}"""
        )
        val ready = e.limits.getValue("get_ready")
        assertEquals(2L, ready.used)
        assertEquals(2.5, ready.usedUnits!!, 0.0)
        assertEquals(30L, ready.limit)
        assertNull(e.limits.getValue("go_deeper").limit)
        assertNull(e.limits.getValue("go_deeper").usedUnits)
    }

    @Test
    fun `the counted rows, used of the plan's, or No limit`() {
        val rows = PlanRows.of(
            res,
            plan(
                """{"plan":{"key":"pro","name":"Pro"},"limits":{"get_ready":{"limit":30,"used":2.5},"go_deeper":{"limit":null,"used":4}}}"""
            )
        )
        assertEquals(listOf("get_ready", "go_deeper"), rows.map { it.id })
        assertEquals(res.getString(R.string.ca_plan_used, "2.5", "30"), rows[0].value)
        assertEquals(res.getString(R.string.ca_plan_no_limit), rows[1].value)
        assertNull(rows[0].sub)
    }

    @Test
    fun `rows the server didn't send are left out`() {
        assertTrue(PlanRows.of(res, plan("""{"plan":{"key":"free","name":"Free"},"limits":{"minutes":{"limit":60,"used":3}}}""")).isEmpty())
    }

    @Test
    fun `call_assistant gives Screen help, Best model and Project folder`() {
        val rows = PlanRows.of(
            res,
            plan(
                """{"plan":{"key":"pro","name":"Pro"},"call_assistant":{"tiers":["light","standard"],"features":["screen_help"],"trial":false}}"""
            )
        )
        assertEquals(listOf("screen_help", "best", "project_folder"), rows.map { it.id })
        assertEquals(
            listOf(R.string.ca_plan_included, R.string.ca_plan_not_included, R.string.ca_plan_not_included).map(res::getString),
            rows.map { it.value }
        )
    }

    @Test
    fun `the plan being looked at adds its own count`() {
        val chosen = PlanOfferDto("business", "Business", limits = mapOf("get_ready" to 100L))
        val rows = PlanRows.of(res, plan("""{"plan":{"key":"pro","name":"Pro"},"limits":{"get_ready":{"limit":30,"used":3}}}"""), chosen)
        assertEquals(res.getString(R.string.ca_plan_used, "3", "30"), rows.single().value)
        assertEquals(res.getString(R.string.ca_plan_on, "Business", "100"), rows.single().sub)
    }
}
