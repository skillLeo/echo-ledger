package com.echoledger.mobile.core

import com.echoledger.mobile.core.PlanChangeRules.Row
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.PlanChangeResponse
import com.echoledger.mobile.net.ApiException
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The preview of a plan change (contract 2.0.0-ap, `GET /api/v1/plan-change`) as the rows the phone shows, and the
 * answers to asking for it: `403 not_allowed`, `409 plan_change_waiting`, `422 needs_confirm`.
 */
class PlanChangeRulesTest {
    private val sample = """{"data": {"plan": {"key":"pro","name":"Pro","change":"lower"}, "change": "lower",
       "current": {"key": "business", "name": "Business", "expires_at": "2027-02-01T00:00:00+05:00"},
       "allowed": true, "payment": true, "starts_at": "2027-02-01T00:00:00+05:00", "waiting": null,
       "storage": {"used_bytes": 32212254720, "total_bytes": 21474836480, "over": true, "over_bytes": 10737418240, "addons_lost": true},
       "monthly_minutes": {"used": 820, "limit": 600, "over": true},
       "devices": {"used": 3, "limit": 5, "over": false},
       "seats": {"used": 4, "limit": 1, "over": true},
       "retention_days": {"now": 365, "new": 30, "shorter": true, "scope": "all", "recordings": 12,
         "bytes": 1503238553, "warn_days": 3, "trash_days": 7,
         "message": "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 12 recordings, 1.4 GB."},
       "needs_confirm": true,
       "features_lost": ["team", "premium_engines", "live_translate", "ai_notes"]}}"""

    private fun preview(json: String = sample) = ApiJson.decodeFromString(PlanChangeResponse.serializer(), json).data

    private val names = mapOf("team" to "Team workspace", "live_translate" to "Live Translate", "ai_notes" to "AI notes")

    @Test
    fun `the docs' sample reads into the rows in the web's order, with the features by their names`() {
        val rows = PlanChangeRules.rows(preview(), names)
        assertEquals(
            listOf(
                Row.Starts("2027-02-01T00:00:00+05:00", payment = true),
                Row.Storage(32212254720, 21474836480, over = true),
                Row.Minutes(820, 600, over = true),
                Row.Devices(3, 5, over = false),
                Row.Seats(4, 1, over = true),
                Row.Keep(
                    30,
                    "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 12 recordings, 1.4 GB."
                ),
                // A feature the entitlements don't name keeps its key's words, never a blank.
                Row.Lost(listOf("Team workspace", "Premium engines", "Live Translate", "AI notes"), addons = true)
            ),
            rows
        )
    }

    @Test
    fun `limits the new plan does not have, or keeping that is not shorter, leave their rows out`() {
        val p = preview(
            """{"data":{"change":"lower","payment":false,"starts_at":null,
              "storage":{"used_bytes":10,"total_bytes":null,"over":false},
              "monthly_minutes":{"used":0,"limit":0,"over":false},
              "devices":{"used":1,"limit":null,"over":false},
              "seats":{"used":1,"limit":1,"over":false},
              "retention_days":{"now":30,"new":30,"shorter":false,"message":null},
              "needs_confirm":false,"features_lost":[]}}"""
        )
        assertEquals(listOf<Row>(Row.Starts(null, payment = false)), PlanChangeRules.rows(p, emptyMap()))
    }

    private fun error(status: Int, body: String): ApiException {
        val json = ApiJson.parseToJsonElement(body).jsonObject
        val plan = (json["plan"] as? kotlinx.serialization.json.JsonPrimitive)?.content
        return ApiException(
            status,
            json["message"].toString(),
            (json["code"] as kotlinx.serialization.json.JsonPrimitive).content,
            planKey = plan,
            body = json
        )
    }

    @Test
    fun `asking is refused in words of its own for each of the server's three answers`() {
        assertEquals(
            PlanAsk.NotAllowed,
            PlanAsk.of(error(403, """{"code":"not_allowed","message":"Only the workspace's owner or an admin can change its plan."}"""))
        )
        assertEquals(
            PlanAsk.Waiting("pro", "2027-02-01T00:00:00+05:00"),
            PlanAsk.of(error(409, """{"code":"plan_change_waiting","message":"x","plan":"pro","starts_at":"2027-02-01T00:00:00+05:00"}"""))
        )
        assertEquals(
            PlanAsk.NeedsConfirm("Recordings older than 30 days will move to Trash."),
            PlanAsk.of(
                error(
                    422,
                    """{"code":"needs_confirm","message":"m","retention_days":{"new":30,"shorter":true,"message":"Recordings older than 30 days will move to Trash."}}"""
                )
            )
        )
        // Anything else is the usual failure.
        assertNull(PlanAsk.of(error(429, """{"code":"rate_limited","message":"Too many."}""")))
    }

    @Test
    fun `cancelling a waiting change names started, none waiting and not allowed`() {
        assertEquals(PlanCancel.Started, PlanCancel.of(error(409, """{"code":"plan_change_started","message":"x"}""")))
        assertEquals(PlanCancel.NoneWaiting, PlanCancel.of(error(404, """{"code":"not_found","message":"x"}""")))
        assertEquals(PlanCancel.NotAllowed, PlanCancel.of(error(403, """{"code":"not_allowed","message":"x"}""")))
        assertNull(PlanCancel.of(error(429, """{"code":"rate_limited","message":"x"}""")))
    }
}
