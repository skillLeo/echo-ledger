package com.echoledger.mobile.core

import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.EntitlementsDto
import com.echoledger.mobile.data.PlanOfferDto
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Lower plans as well as higher ones (contract 2.0.0-ap, docs/API.md "Changing plan"): the server marks each plan card
 * `current`, `higher` or `lower` and the phone ranks on that alone; an older server sends no mark, so only the plans
 * above show, as before. `plan.next` is the change waiting to start.
 */
class PlanStateChangeTest {
    private val entitlements = """{
        "plan":{"key":"business","name":"Business","expires_at":"2027-02-01T00:00:00+05:00",
          "next":{"key":"pro","name":"Pro","starts_at":"2027-02-01T00:00:00+05:00","until":null}},
        "plans":[
          {"key":"free","name":"Free","price_pkr":null,"change":"lower"},
          {"key":"pro","name":"Pro","price_pkr":2999,"change":"lower"},
          {"key":"business","name":"Business","price_pkr":12499,"change":"current"}
        ]}"""

    private fun state() =
        PlanState.withEntitlements(PlanState(role = "owner"), ApiJson.decodeFromString(EntitlementsDto.serializer(), entitlements))

    @Test
    fun `the server's marks decide which plans are higher and which are lower, the nearest lower plan first`() {
        val s = state()
        // Business is the top plan: nothing above it.
        assertTrue(s.higherPlans.isEmpty())
        assertTrue(s.isTop)
        assertEquals(listOf("pro", "free"), s.lowerPlans.map { it.key })
    }

    @Test
    fun `free is never offered as a higher plan, whatever the order`() {
        val s = PlanState(
            key = "pro",
            offers = listOf(
                PlanOfferDto("pro", "Pro", pricePkr = 2999, change = "current"),
                PlanOfferDto("free", "Free", change = "lower"),
                PlanOfferDto("business", "Business", pricePkr = 12499, change = "higher")
            )
        )
        assertEquals(listOf("business"), s.higherPlans.map { it.key })
        assertEquals(listOf("free"), s.lowerPlans.map { it.key })
    }

    @Test
    fun `an older server sends no marks, so only the plans above show and none below`() {
        val s = PlanState(
            key = "pro",
            offers = listOf(
                PlanOfferDto("free", "Free"),
                PlanOfferDto("pro", "Pro", pricePkr = 2999),
                PlanOfferDto("business", "Business", pricePkr = 12499)
            )
        )
        assertEquals(listOf("business"), s.higherPlans.map { it.key })
        assertTrue(s.lowerPlans.isEmpty())
    }

    @Test
    fun `the change waiting to start comes from plan next, and is gone when the server says null`() {
        val s = state()
        assertEquals("Pro", s.next?.name)
        assertEquals("2027-02-01T00:00:00+05:00", s.next?.startsAt)
        val none = PlanState.withEntitlements(
            s,
            ApiJson.decodeFromString(EntitlementsDto.serializer(), """{"plan":{"key":"business","name":"Business"}}""")
        )
        assertNull(none.next)
    }
}
